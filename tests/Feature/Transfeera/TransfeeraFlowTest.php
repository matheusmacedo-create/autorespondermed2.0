<?php

namespace Tests\Feature\Transfeera;

use App\Actions\Med\BuildDossierAction;
use App\Actions\Med\GenerateDefenseLetterAction;
use App\Actions\Med\RegisterWooviWebhooksAction;
use App\Actions\Med\SendEvidenceToWooviAction;
use App\Actions\Med\SyncAccountDisputesAction;
use App\Actions\Med\SyncDisputeAction;
use App\Console\Commands\RespondDisputesCommand;
use App\Enums\DisputeEventType;
use App\Enums\DisputeStatus;
use App\Enums\DossierSource;
use App\Enums\EvidenceKind;
use App\Enums\Provider;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\WooviAccount;
use App\Models\WooviWebhookCall;
use App\Services\Transfeera\AttachmentBundler;
use App\Services\Woovi\WooviException;
use App\Support\MedScoreboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * MED na Transfeera, de ponta a ponta com a API falsa: webhook e sincronização criam
 * o caso, o dossiê lê o Pix recebido e a resposta sai numa chamada só.
 */
class TransfeeraFlowTest extends TestCase
{
    use RefreshDatabase;

    private const E2E = 'E18236120202611201845s0133872GZA';

    private const INFRACTION_ID = '1eff300e-c113-6a7e-a8e4-f8c7d2c22fce';

    private const PAYER_CPF = '59136846058';

    private WooviAccount $account;

    /** Liga para a Transfeera responder 404 na consulta da cobrança ({@see fakeCompleteCase()}). */
    private bool $qrCodeMissing = false;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Mail::fake();
        $this->account = WooviAccount::factory()->transfeera()->create(['unicopag_account_id' => '4321']);
    }

    /**
     * Exemplo de infração da doc da Transfeera.
     *
     * @return array<string, mixed>
     */
    private function infraction(array $overrides = []): array
    {
        return array_merge([
            'id' => self::INFRACTION_ID,
            'status' => 'pending',
            'analysis_status' => 'pending',
            'analysis_due_date' => now()->addDays(3)->toIso8601String(),
            'analysis_date' => null,
            'situation_type' => 'scam',
            'transaction_id' => self::E2E,
            'amount' => 25000,
            'infraction_date' => now()->subHours(2)->toIso8601String(),
            'infraction_description' => 'Cliente relata que comprou e não recebeu o produto.',
            'payer_name' => 'João da Silva',
            'payer_tax_id' => self::PAYER_CPF,
            'is_first_layer' => true,
            'txid' => '6e43085c2bee41cb83029bb898f90da6',
        ], $overrides);
    }

    private function postWebhook(array $data, ?string $secret = 'segredo-do-webhook', ?string $key = null)
    {
        $body = json_encode(['id' => 'evt-1', 'version' => 'v1', 'account_id' => 'acc-1', 'object' => 'Infraction', 'date' => now()->toIso8601String(), 'data' => $data]);
        $timestamp = (string) now()->getTimestampMs();
        $headers = ['CONTENT_TYPE' => 'application/json'];

        if ($secret !== null) {
            $headers['HTTP_TRANSFEERA_SIGNATURE'] = "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
        }

        return $this->call('POST', '/api/webhooks/transfeera/'.($key ?? $this->account->webhook_key), [], [], [], $headers, $body);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function fakeApi(array $extra = []): void
    {
        // Os fixos primeiro: um '*' em $extra não pode engolir o login e a infração.
        Http::fake([
            'login.transfeera.test/authorization' => Http::response(['access_token' => 'token-abc', 'expires_in' => 1800]),
            'api.transfeera.test/med/infractions/'.self::INFRACTION_ID => Http::response($this->infraction()),
        ] + $extra);
    }

    private function openCase(array $attributes = []): Dispute
    {
        return Dispute::factory()->submitted()->create($attributes + [
            'woovi_account_id' => $this->account->id,
            'end_to_end_id' => self::E2E,
            'woovi_dispute_id' => self::INFRACTION_ID,
            'woovi_status' => 'PENDING',
            'value' => 25000,
            'defense_text' => 'A venda é legítima e o pedido está dentro do prazo de entrega.',
        ]);
    }

    public function test_webhook_opens_the_case_with_the_deadline_of_the_infraction(): void
    {
        $due = now()->addDays(3)->startOfSecond();

        $this->postWebhook($this->infraction(['analysis_due_date' => $due->toIso8601String()]))
            ->assertOk()
            ->assertJson(['received' => true]);

        $dispute = Dispute::sole();

        $this->assertSame($this->account->id, $dispute->woovi_account_id);
        $this->assertSame(Provider::TRANSFEERA, $dispute->provider());
        $this->assertSame(self::INFRACTION_ID, $dispute->woovi_dispute_id);
        $this->assertSame(self::E2E, $dispute->end_to_end_id);
        $this->assertSame('MED', $dispute->type);
        $this->assertSame('PENDING', $dispute->woovi_status);
        $this->assertSame(DisputeStatus::PENDING_SELLER, $dispute->status);
        $this->assertSame(25000, $dispute->value);
        $this->assertSame('SCAM', $dispute->situation_type);
        $this->assertTrue($due->equalTo($dispute->respond_by));
        // O CPF de quem pagou não fica no caso em texto aberto.
        $this->assertStringNotContainsString(self::PAYER_CPF, json_encode($dispute->raw));
        // Nem na chamada do webhook guardada crua (o resto do corpo fica para reprocessar).
        $call = WooviWebhookCall::sole();
        $this->assertStringNotContainsString(self::PAYER_CPF, $call->payload);
        $this->assertSame(self::INFRACTION_ID, $call->decodedPayload()['data']['id']);
        $this->assertNotEmpty($call->decodedPayload()['data']['payer_tax_id']);
        $this->assertDatabaseHas('dispute_events', ['dispute_id' => $dispute->id, 'event' => DisputeEventType::RECEIVED->value, 'source' => 'transfeera']);
    }

    public function test_dates_with_the_brazilian_offset_keep_the_right_instant(): void
    {
        // Como a API real manda: -03:00. 15:07 em Brasília são 18:07 UTC.
        $this->postWebhook($this->infraction([
            'infraction_date' => '2026-11-26T15:07:10.452-03:00',
            'analysis_due_date' => '2026-11-30T15:07:10.452-03:00',
        ]))->assertOk();

        $dispute = Dispute::sole();

        $this->assertSame('2026-11-26 18:07:10', $dispute->opened_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 18:07:10', $dispute->respond_by->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('30/11 15:07', $dispute->respond_by->timezone('America/Sao_Paulo')->format('d/m H:i'));
    }

    public function test_webhook_without_valid_signature_is_refused(): void
    {
        $this->postWebhook($this->infraction(), secret: 'segredo-errado')->assertUnauthorized();
        $this->postWebhook($this->infraction(), secret: null)->assertUnauthorized();

        $this->assertSame(0, Dispute::count());
        $this->assertDatabaseHas('dispute_events', ['event' => DisputeEventType::WEBHOOK_REJECTED->value, 'source' => 'transfeera']);
    }

    public function test_each_webhook_route_only_serves_accounts_of_its_institution(): void
    {
        $woovi = WooviAccount::factory()->create();

        $this->postWebhook($this->infraction(), key: $woovi->webhook_key)->assertNotFound();
        $this->postJson('/api/webhooks/woovi/'.$this->account->webhook_key, ['event' => 'OPENPIX:DISPUTE_CREATED'])->assertNotFound();
    }

    public function test_agreed_means_the_seller_lost_and_disagreed_that_he_won(): void
    {
        $this->postWebhook($this->infraction())->assertOk();
        $this->postWebhook($this->infraction(['status' => 'agreed', 'analysis_status' => 'rejected']))->assertOk();

        $this->assertSame(DisputeStatus::ACCEPTED, Dispute::sole()->status);
        $this->assertNotNull(Dispute::sole()->closed_at);

        $this->postWebhook($this->infraction(['id' => 'outra-infracao', 'transaction_id' => 'E18236120202611201900s0133872GZB', 'status' => 'disagreed']))->assertOk();

        $this->assertSame(DisputeStatus::REJECTED, Dispute::query()->where('woovi_dispute_id', 'outra-infracao')->sole()->status);
    }

    public function test_infraction_already_answered_in_the_transfeera_panel_leaves_the_queue(): void
    {
        config(['med.dossie.habilitado' => true]);
        Http::fake();

        $this->postWebhook($this->infraction(['analysis_status' => 'rejected']))->assertOk();

        $dispute = Dispute::sole();

        $this->assertSame(DisputeStatus::EVIDENCE_SENT, $dispute->status);
        // Não foi este sistema que respondeu: não entra nos respondidos do placar.
        $this->assertNull($dispute->evidence_sent_at);
        $this->assertNull($dispute->seller_notified_at);
        Http::assertNothingSent();
    }

    public function test_sync_lists_the_infractions_following_the_cursor_and_authenticates(): void
    {
        Http::fake([
            'login.transfeera.test/authorization' => Http::response(['access_token' => 'token-abc', 'expires_in' => 1800]),
            'api.transfeera.test/med/infractions*' => Http::sequence()
                ->push(['items' => [$this->infraction()], 'meta' => ['next' => 'cursor-2']])
                ->push(['items' => [$this->infraction(['id' => 'infracao-2', 'transaction_id' => 'E18236120202611201900s0133872GZB'])], 'meta' => ['next' => null]]),
        ]);

        $result = app(SyncAccountDisputesAction::class)->handle($this->account, 14);

        $this->assertSame(['seen' => 2, 'created' => 2], $result);
        $this->assertSame(2, Dispute::count());
        $this->assertNotNull($this->account->fresh()->last_synced_at);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/authorization')
            && $request['grant_type'] === 'client_credentials'
            && filled($request['client_id']) && filled($request['client_secret'])
            && $request->header('User-Agent')[0] === 'Unico Pag (med@unicopag.test)');
        // O filtro de data vai sem hora: com hora a API real responde 400.
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'infraction_date__gte='.now()->timezone('America/Sao_Paulo')->subDays(14)->toDateString().'&'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'page_cursor=cursor-2')
            && $request->hasHeader('Authorization', 'Bearer token-abc')
            && $request->header('User-Agent')[0] === 'Unico Pag (med@unicopag.test)');
        Http::assertSentCount(3);
    }

    public function test_subaccount_asks_the_token_with_its_scope(): void
    {
        $this->account->update(['woovi_company_id' => '806cafe8-f245-4aee-8785-2f385604454f']);
        Http::fake([
            'login.transfeera.test/authorization' => Http::response(['access_token' => 'token-sub', 'expires_in' => 1800]),
            'api.transfeera.test/med/infractions*' => Http::response(['items' => [], 'meta' => []]),
        ]);

        app(SyncAccountDisputesAction::class)->handle($this->account->fresh(), 14);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/authorization')
            && $request['scope'] === 'account_id:806cafe8-f245-4aee-8785-2f385604454f');
    }

    public function test_rereading_a_case_applies_the_final_decision(): void
    {
        $dispute = $this->openCase(['status' => DisputeStatus::EVIDENCE_SENT, 'evidence_sent_at' => now()]);
        Http::fake([
            'login.transfeera.test/authorization' => Http::response(['access_token' => 'token-abc', 'expires_in' => 1800]),
            'api.transfeera.test/med/infractions/'.self::INFRACTION_ID => Http::response($this->infraction(['status' => 'disagreed', 'analysis_status' => 'rejected'])),
        ]);

        $dispute = app(SyncDisputeAction::class)->handle($dispute);

        $this->assertSame(DisputeStatus::REJECTED, $dispute->status);
        $this->assertSame('DISAGREED', $dispute->woovi_status);
        // Caso respondido por este sistema continua no placar.
        $this->assertNotNull($dispute->evidence_sent_at);
    }

    public function test_answer_is_one_multipart_call_rejecting_the_infraction(): void
    {
        $dispute = $this->openCase();
        DisputeEvidence::factory()->for($dispute)->create();
        DisputeEvidence::factory()->for($dispute)->create(['original_name' => 'conversa.webp', 'mime_type' => 'image/webp']);
        $this->fakeApi(['api.transfeera.test/med/infractions/*/analysis' => Http::response($this->infraction(['analysis_status' => 'rejected']))]);

        $sent = app(SendEvidenceToWooviAction::class)->handle($dispute, userId: null);

        // A carta de defesa + a nota; o WEBP não é aceito pela Transfeera e fica fora.
        $this->assertSame(2, $sent);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/med/infractions/'.self::INFRACTION_ID.'/analysis')) {
                return false;
            }

            $parts = collect($request->data());
            $field = fn (string $name) => $parts->firstWhere('name', $name)['contents'] ?? null;
            $files = $parts->where('name', 'attachments')->values();

            // A Transfeera aceita um arquivo só: carta e nota vão juntas num zip.
            if ($files->count() !== 1 || $files[0]['filename'] !== AttachmentBundler::NAME) {
                return false;
            }

            $path = tempnam(sys_get_temp_dir(), 'zip-test-');
            file_put_contents($path, $files[0]['contents']);
            $zip = new ZipArchive;
            // Arquivo que não abre é zip quebrado, não "pedido não enviado".
            $this->assertTrue($zip->open($path), 'O anexo enviado não é um zip válido.');
            $names = [$zip->getNameIndex(0), $zip->getNameIndex(1)];
            $count = $zip->numFiles;
            $zip->close();
            unlink($path);

            return $request->isMultipart()
                && $request->method() === 'POST'
                && $field('analysis') === 'rejected'
                && $field('analysis_description') === 'A venda é legítima e o pedido está dentro do prazo de entrega.'
                && $count === 2
                && str_starts_with($names[0], '01-carta-de-defesa-')
                && $names[1] === '02-nota.pdf';
        });

        $dispute->refresh();
        $this->assertSame(DisputeStatus::EVIDENCE_SENT, $dispute->status);
        $this->assertNotNull($dispute->evidence_sent_at);
        $this->assertSame(1, $dispute->evidences()->whereNull('sent_at')->count());
        $this->assertNotNull($dispute->evidences()->where('kind', EvidenceKind::DEFENSE_LETTER->value)->sole()->sent_at);
        $this->assertDatabaseHas('dispute_events', ['dispute_id' => $dispute->id, 'event' => DisputeEventType::EVIDENCE_SENT->value]);
    }

    public function test_single_evidence_goes_as_it_is_without_zip(): void
    {
        // Sem relato, parecer nem texto de defesa não há carta: vai só a nota.
        $dispute = $this->openCase(['defense_text' => null, 'seller_statement' => null]);
        DisputeEvidence::factory()->for($dispute)->create();
        $this->fakeApi(['api.transfeera.test/med/infractions/*/analysis' => Http::response($this->infraction(['analysis_status' => 'rejected']))]);

        $this->assertSame(1, app(SendEvidenceToWooviAction::class)->handle($dispute, userId: null));

        Http::assertSent(function (Request $request): bool {
            $files = collect($request->data())->where('name', 'attachments')->values();

            return str_ends_with($request->url(), '/analysis') && $files->count() === 1 && $files[0]['filename'] === 'nota.pdf';
        });
    }

    public function test_without_zip_support_nothing_is_sent_when_there_is_more_than_one_file(): void
    {
        // A análise não pode ser completada depois: mandar só a carta deixaria a nota
        // de fora para sempre. Sem conseguir juntar os anexos, o envio não sai.
        $this->app->bind(AttachmentBundler::class, fn () => new class extends AttachmentBundler
        {
            protected function zipAvailable(): bool
            {
                return false;
            }
        });

        $dispute = $this->openCase();
        DisputeEvidence::factory()->for($dispute)->create();
        $this->fakeApi(['api.transfeera.test/med/infractions/*/analysis' => Http::response($this->infraction(['analysis_status' => 'rejected']))]);

        try {
            app(SendEvidenceToWooviAction::class)->handle($dispute, userId: null);
            $this->fail('Deveria recusar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('extensão zip', $e->getMessage());
        }

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/analysis'));

        $dispute->refresh();
        $this->assertSame(DisputeStatus::SELLER_SUBMITTED, $dispute->status);
        $this->assertNull($dispute->evidence_sent_at);
        $this->assertSame(0, $dispute->evidences()->whereNotNull('sent_at')->count());
        $this->assertDatabaseHas('dispute_events', ['dispute_id' => $dispute->id, 'event' => DisputeEventType::EVIDENCE_SEND_FAILED->value, 'level' => 'error']);
        // Falha de ambiente não pode ser lida como recusa por prazo.
        $this->assertNotContains('a Woovi recusou por prazo expirado', RespondDisputesCommand::blockers($dispute, true));
    }

    public function test_without_zip_support_a_single_file_still_goes(): void
    {
        $this->app->bind(AttachmentBundler::class, fn () => new class extends AttachmentBundler
        {
            protected function zipAvailable(): bool
            {
                return false;
            }
        });

        $dispute = $this->openCase(['defense_text' => null, 'seller_statement' => null]);
        DisputeEvidence::factory()->for($dispute)->create();
        $this->fakeApi(['api.transfeera.test/med/infractions/*/analysis' => Http::response($this->infraction(['analysis_status' => 'rejected']))]);

        $this->assertSame(1, app(SendEvidenceToWooviAction::class)->handle($dispute, userId: null));
    }

    public function test_attachment_limit_keeps_room_for_the_zip_only_when_there_is_one(): void
    {
        config(['services.transfeera.attachments_max_bytes' => 70_000]);
        $this->fakeApi([
            'api.transfeera.test/med/infractions/*/analysis' => Http::response($this->infraction(['analysis_status' => 'rejected'])),
            'api.transfeera.test/med/infractions/segunda-infracao' => Http::response($this->infraction(['id' => 'segunda-infracao'])),
        ]);

        // Um arquivo só vai como está e pode usar o limite inteiro.
        $single = $this->openCase(['defense_text' => null, 'seller_statement' => null]);
        DisputeEvidence::factory()->for($single)->create(['original_name' => 'grande.pdf', 'size' => 69_000]);

        $this->assertSame(1, app(SendEvidenceToWooviAction::class)->handle($single, userId: null));

        // Dois juntos viram zip: o conjunto precisa caber com a folga, e o que sobra sai do fim.
        $two = $this->openCase(['woovi_dispute_id' => 'segunda-infracao', 'end_to_end_id' => 'E18236120202611201900s0133872GZB', 'defense_text' => null, 'seller_statement' => null]);
        DisputeEvidence::factory()->for($two)->create(['original_name' => 'primeiro.pdf', 'size' => 3_000]);
        DisputeEvidence::factory()->for($two)->create(['original_name' => 'segundo.pdf', 'size' => 4_000]);

        $this->assertSame(1, app(SendEvidenceToWooviAction::class)->handle($two, userId: null));

        $this->assertNotNull($two->evidences()->where('original_name', 'primeiro.pdf')->sole()->sent_at);
        $this->assertNull($two->evidences()->where('original_name', 'segundo.pdf')->sole()->sent_at);
        $this->assertTrue($two->events()->where('event', DisputeEventType::EVIDENCE_SEND_FAILED->value)->where('level', 'warning')->where('message', 'like', '%segundo.pdf%')->exists());
        Http::assertSent(function (Request $request): bool {
            $files = collect($request->data())->where('name', 'attachments')->values();

            return str_ends_with($request->url(), '/analysis') && $files->count() === 1 && $files[0]['filename'] === 'primeiro.pdf';
        });
    }

    public function test_infraction_already_analyzed_is_never_answered_again(): void
    {
        $dispute = $this->openCase();
        DisputeEvidence::factory()->for($dispute)->create();
        Http::fake([
            'login.transfeera.test/authorization' => Http::response(['access_token' => 'token-abc', 'expires_in' => 1800]),
            'api.transfeera.test/med/infractions/'.self::INFRACTION_ID => Http::response($this->infraction(['analysis_status' => 'accepted'])),
        ]);

        try {
            app(SendEvidenceToWooviAction::class)->handle($dispute, userId: null);
            $this->fail('Deveria recusar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('já tem uma análise', $e->getMessage());
        }

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/analysis'));
        $this->assertNull($dispute->fresh()->evidence_sent_at);
    }

    public function test_refused_answer_keeps_the_case_open_and_the_evidence_unsent(): void
    {
        $dispute = $this->openCase();
        DisputeEvidence::factory()->for($dispute)->create();
        $this->fakeApi(['api.transfeera.test/med/infractions/*/analysis' => Http::response([
            'code' => 'payload_invalid', 'message' => 'The payload is invalid.',
            'errors' => [['message' => 'analysis_description is too long', 'field' => 'analysis_description']],
        ], 400)]);

        try {
            app(SendEvidenceToWooviAction::class)->handle($dispute, userId: null);
            $this->fail('Deveria falhar.');
        } catch (WooviException $e) {
            $this->assertSame(400, $e->status);
            $this->assertStringContainsString('analysis_description is too long', $e->getMessage());
        }

        $dispute->refresh();
        $this->assertSame(DisputeStatus::SELLER_SUBMITTED, $dispute->status);
        $this->assertSame(0, $dispute->evidences()->whereNotNull('sent_at')->count());
        $this->assertDatabaseHas('dispute_events', ['dispute_id' => $dispute->id, 'event' => DisputeEventType::EVIDENCE_SEND_FAILED->value, 'level' => 'error']);
    }

    public function test_answer_registered_despite_the_error_counts_as_sent(): void
    {
        $dispute = $this->openCase();
        DisputeEvidence::factory()->for($dispute)->create();
        Http::fake([
            'login.transfeera.test/authorization' => Http::response(['access_token' => 'token-abc', 'expires_in' => 1800]),
            // Antes do envio: pendente. Depois do erro: a análise ficou registrada.
            'api.transfeera.test/med/infractions/'.self::INFRACTION_ID => Http::sequence()
                ->push($this->infraction())
                ->push($this->infraction(['analysis_status' => 'rejected'])),
            'api.transfeera.test/med/infractions/*/analysis' => Http::response(['message' => 'Gateway Timeout'], 504),
        ]);

        $this->assertSame(2, app(SendEvidenceToWooviAction::class)->handle($dispute, userId: null));
        $this->assertSame(DisputeStatus::EVIDENCE_SENT, $dispute->fresh()->status);
    }

    public function test_long_defense_is_cut_and_points_to_the_letter(): void
    {
        config(['services.transfeera.description_max' => 300]);
        $dispute = $this->openCase(['defense_text' => str_repeat('Venda legítima. ', 100)]);
        DisputeEvidence::factory()->for($dispute)->create();
        $this->fakeApi(['api.transfeera.test/med/infractions/*/analysis' => Http::response($this->infraction(['analysis_status' => 'rejected']))]);

        app(SendEvidenceToWooviAction::class)->handle($dispute, userId: null);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/analysis')) {
                return false;
            }

            $text = collect($request->data())->firstWhere('name', 'analysis_description')['contents'];

            return mb_strlen($text) <= 300 && str_ends_with($text, 'carta de defesa anexa.');
        });
    }

    public function test_letter_names_the_transfeera_on_the_receipt_and_lists_each_system_document_once(): void
    {
        $dispute = $this->openCase();
        $system = fn (EvidenceKind $kind, string $source, array $extra = []): DisputeEvidence => DisputeEvidence::factory()->for($dispute)->create($extra + [
            'kind' => $kind, 'uploaded_by' => 'system', 'source' => $source, 'description' => 'Reunido no dossiê',
        ]);
        $system(EvidenceKind::PIX_RECEIPT, 'woovi_receipt', ['sent_at' => now()]);
        // O registro da venda mudou depois de enviado: o caso guarda os dois (o que foi
        // enviado não muda), a carta lista só o que vale.
        $system(EvidenceKind::SALE_RECORD, 'sale_record', ['sent_at' => now(), 'description' => 'Registro sem o pedido']);
        $system(EvidenceKind::SALE_RECORD, 'sale_record', ['description' => 'Registro com o pedido']);
        // Documento do lojista não tem versão: os dois ficam.
        DisputeEvidence::factory()->for($dispute)->count(2)->create();

        $data = null;
        View::composer('pdf.defense-letter', function ($view) use (&$data): void {
            $data ??= $view->getData();
        });

        app(GenerateDefenseLetterAction::class)->handle($dispute->fresh());

        $this->assertSame([
            'Comprovante oficial do Pix recebido (Transfeera)',
            EvidenceKind::SALE_RECORD->label(),
            EvidenceKind::INVOICE->label(),
            EvidenceKind::INVOICE->label(),
        ], array_column($data['evidences'], 'kind'));
        $this->assertSame(
            ['Reunido no dossiê', 'Registro com o pedido', 'Nota fiscal da venda', 'Nota fiscal da venda'],
            array_column($data['evidences'], 'description'),
        );
        $this->assertStringNotContainsString('Woovi', view('pdf.defense-letter', $data)->render());
    }

    public function test_registering_the_webhook_stores_the_signing_secret(): void
    {
        $this->account->forceFill(['webhook_secret' => null, 'webhooks_registered_at' => null])->save();
        Http::fake([
            'login.transfeera.test/authorization' => Http::response(['access_token' => 'token-abc', 'expires_in' => 1800]),
            'api.transfeera.test/webhook' => function (Request $request) {
                return $request->method() === 'GET'
                    ? Http::response([['id' => 'outro', 'url' => 'https://outro.sistema/webhook', 'object_types' => ['Transfer'], 'signature_secret' => 'de-outro']])
                    : Http::response(['id' => 'wh-1', 'signature_secret' => 'segredo-novo']);
            },
        ]);

        $created = app(RegisterWooviWebhooksAction::class)->handle($this->account->fresh());

        $this->assertSame(['Infraction'], $created);
        $this->assertSame('segredo-novo', $this->account->fresh()->webhook_secret);
        $this->assertNotNull($this->account->fresh()->webhooks_registered_at);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/webhook')
            && $request['url'] === $this->account->webhookUrl() && $request['object_types'] === ['Infraction']);
        // O segredo não fica em texto aberto no banco.
        $this->assertStringNotContainsString('segredo-novo', (string) $this->account->fresh()->getRawOriginal('webhook_secret'));
    }

    public function test_existing_webhook_without_a_known_secret_is_reported(): void
    {
        $this->account->forceFill(['webhook_secret' => null, 'webhooks_registered_at' => null])->save();
        Http::fake([
            'login.transfeera.test/authorization' => Http::response(['access_token' => 'token-abc', 'expires_in' => 1800]),
            // Como em produção: a listagem traz o webhook sem o segredo.
            'api.transfeera.test/webhook' => Http::response([['id' => 'wh-1', 'url' => $this->account->webhookUrl(), 'object_types' => ['Infraction'], 'signature_secret' => null]]),
        ]);

        try {
            app(RegisterWooviWebhooksAction::class)->handle($this->account->fresh());
            $this->fail('Deveria avisar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Apague esse webhook na Transfeera', $e->getMessage());
        }

        $this->assertNull($this->account->fresh()->webhooks_registered_at);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && str_contains($request->url(), '/webhook'));
    }

    public function test_dossier_reads_the_received_pix_and_checks_the_payer_against_the_order(): void
    {
        config([
            'services.unicopag.key' => 'chave-med',
            'services.unicopag.sale_endpoint' => '/api/med/sales/lookup?correlation_id={correlation_id}&end_to_end_id={end_to_end_id}&txid={txid}',
        ]);
        $dispute = $this->openCase(['status' => DisputeStatus::PENDING_SELLER, 'seller_submitted_at' => null, 'seller_statement' => null]);

        $this->fakeApi([
            'api.transfeera.test/pix/cashin/*/refund' => Http::response(['entries' => []]),
            'api.transfeera.test/pix/cashin/*' => Http::response([
                'id' => '7109aea8', 'value' => 250.00, 'type' => 'DEPOSIT', 'end2end_id' => self::E2E,
                'txid' => '6e43085c2bee41cb83029bb898f90da6', 'integration_id' => 'pedido-42',
                'receipt_file_url' => 'https://api.transfeera.com/pub/receipt/abc',
                'payer' => ['name' => 'João da Silva', 'document' => '***.368.460-**', 'bank' => ['name' => 'Banco ltda']],
                'receiver' => ['name' => 'UNICO PAG LTDA'],
            ]),
            'api.transfeera.com/pub/receipt/*' => Http::response('%PDF-1.4 comprovante transfeera', 200, ['Content-Type' => 'application/pdf']),
            'unico-api.test/api/med/sales/lookup*' => Http::response(['data' => [
                'matched_by' => 'correlation_id', 'account_id' => '4321', 'amount_total' => 25000, 'payment_status' => 'paid',
                'paid_at' => '2026-11-20T18:45:00.000Z',
                'customer' => ['name' => 'João da Silva', 'document' => '591.368.460-58'],
                'order' => ['id' => '42', 'items' => [['name' => 'Fone bluetooth X1', 'quantity' => 1, 'unit_amount' => 25000]]],
                'fulfillment' => ['status' => 'shipped', 'tracking_code' => 'QB123456789BR'],
            ]]),
            '*' => Http::response([], 404),
        ]);

        $dispute = app(BuildDossierAction::class)->handle($dispute);

        $transaction = $dispute->sourcePayload(DossierSource::WOOVI_TRANSACTION);
        $this->assertSame(25000, $transaction['value']);
        $this->assertSame('2026-11-20T18:45:00+00:00', $transaction['time']);
        // O documento do Pix veio mascarado: vale o da infração.
        $this->assertSame(self::PAYER_CPF, $transaction['payer']['taxID']['taxID']);
        $this->assertSame('SCAM', $dispute->sourcePayload(DossierSource::WOOVI_FUNDS_RECOVERY)['situationType']);
        $this->assertSame(['refunds' => []], $dispute->sourcePayload(DossierSource::WOOVI_REFUNDS));

        $checks = collect($dispute->dossier_match['checks'])->keyBy('key');
        foreach (['transaction_found', 'value_matches', 'charge_linked', 'payer_is_customer', 'no_refund', 'sale_found', 'sale_amount_matches', 'delivery'] as $key) {
            $this->assertSame('ok', $checks[$key]['status'], $key);
        }
        $this->assertSame('Transação localizada na Transfeera', $checks['transaction_found']['label']);
        $this->assertSame('O CPF/CNPJ de quem pagou é o mesmo do cliente cadastrado no pedido.', $checks['payer_is_customer']['fact']);
        $this->assertTrue($dispute->dossier_match['ready']);

        $receipt = $dispute->evidences()->where('kind', EvidenceKind::PIX_RECEIPT->value)->sole();
        $this->assertSame('Comprovante emitido pela Transfeera, instituição do recebedor', $receipt->description);
        $this->assertTrue($dispute->evidences()->where('kind', EvidenceKind::SALE_RECORD->value)->exists());

        // A venda foi buscada pelo integration_id e pelo txid do Pix.
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'sales/lookup')
            && str_contains($request->url(), 'correlation_id=pedido-42')
            && str_contains($request->url(), 'txid=6e43085c2bee41cb83029bb898f90da6'));
    }

    /**
     * Cobrança Pix (QR Code) como a Transfeera devolve em `GET /pix/qrcode/{txid}`.
     *
     * @return array<string, mixed>
     */
    private function qrCode(array $overrides = []): array
    {
        return array_merge([
            'id' => '956c88b0-b548-4880-a40a-56ae3e356fe7',
            'qrcode_type' => 'COBRANCA_IMEDIATA',
            'status' => 'CONCLUIDA',
            'txid' => 'ybhgznw0msN2cnaw1Y9d000000',
            'integration_id' => 'ybhgznw0ms',
            'original_value' => 250.0,
            'payer_question' => 'Processamento de pagamento',
            'payer' => ['name' => 'João da Silva', 'document' => self::PAYER_CPF],
            'additional_info' => null,
            // Criada às 18:45:17 UTC e liquidada às 18:45:58 UTC, no mesmo minuto. A hora
            // que sai do endToEndId do caso é 18:45:00: por ela a cobrança pareceria
            // criada depois do pagamento.
            'created_at' => '2026-11-20T18:45:17.000Z',
            'settled_at' => '2026-11-20T15:45:58-03:00',
            'pix_received' => ['id' => 'cashin-1', 'value' => 250.0, 'end2end_id' => self::E2E, 'txid' => 'ybhgznw0msN2cnaw1Y9d000000'],
        ], $overrides);
    }

    /**
     * API falsa do caso completo: Pix, cobrança, e a venda que o unico-api só acha
     * pelo id da cobrança.
     *
     * @param  array<string, mixed>  $qrCode
     */
    private function fakeCompleteCase(array $qrCode, string $customerDocument = '591.368.460-58'): void
    {
        config([
            'services.unicopag.key' => 'chave-med',
            'services.unicopag.sale_endpoint' => '/api/med/sales/lookup?correlation_id={correlation_id}&end_to_end_id={end_to_end_id}&txid={txid}',
        ]);

        $this->fakeApi([
            'api.transfeera.test/pix/cashin/*/refund' => Http::response(['entries' => []]),
            'api.transfeera.test/pix/cashin/*' => Http::response([
                'value' => 250.00, 'end2end_id' => self::E2E, 'txid' => 'ybhgznw0msN2cnaw1Y9d000000', 'integration_id' => 'ybhgznw0ms',
                'payer' => ['name' => 'João da Silva', 'document' => '***.368.460-**'],
            ]),
            'api.transfeera.test/pix/qrcode/*' => fn () => $this->qrCodeMissing
                ? Http::response(['message' => 'Not Found'], 404)
                : Http::response($qrCode),
            'unico-api.test/api/med/sales/lookup*' => fn (Request $request) => str_contains($request->url(), 'correlation_id=956c88b0-b548-4880-a40a-56ae3e356fe7')
                ? Http::response(['data' => [
                    'matched_by' => 'correlation_id', 'account_id' => '5826', 'amount_total' => 25000, 'payment_status' => 'refunded',
                    'seller' => ['name' => 'ESTOKAZ LTDA', 'trade_name' => 'Mega Store', 'document' => '12345678000199', 'kyc_status' => 'approved'],
                    'customer' => ['name' => 'João da Silva', 'document' => $customerDocument],
                    'order' => ['id' => '#32367', 'product_type' => 'physical', 'items' => [['name' => 'Dentadura Premium', 'quantity' => 1, 'unit_amount' => 25000]]],
                    'fulfillment' => ['status' => 'pending'],
                ]])
                : Http::response(['message' => 'not found'], 404),
            // Com o lojista identificado pela venda, o KYC é consultado pela conta dele.
            'kyc.test/api/onboarding/status*' => fn (Request $request) => str_contains($request->url(), 'account_id=5826')
                ? Http::response(['success' => true, 'status' => 'approved'])
                : Http::response([], 404),
            '*' => Http::response([], 404),
        ]);
    }

    public function test_charge_found_by_the_txid_links_the_sale_and_completes_the_dossier(): void
    {
        $dispute = $this->openCase(['status' => DisputeStatus::PENDING_SELLER, 'seller_submitted_at' => null, 'seller_statement' => null]);
        $this->fakeCompleteCase($this->qrCode());

        $dispute = app(BuildDossierAction::class)->handle($dispute);

        // A cobrança foi buscada pelo txid do Pix, e a venda pelo id dela.
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pix/qrcode/ybhgznw0msN2cnaw1Y9d000000'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'sales/lookup')
            && str_contains($request->url(), 'correlation_id=956c88b0-b548-4880-a40a-56ae3e356fe7')
            && str_contains($request->url(), 'txid=ybhgznw0msN2cnaw1Y9d000000'));

        $charge = $dispute->sourcePayload(DossierSource::WOOVI_CHARGE);
        $this->assertSame('956c88b0-b548-4880-a40a-56ae3e356fe7', $charge['correlationID']);
        $this->assertSame(25000, $charge['value']);
        $this->assertSame(self::PAYER_CPF, $charge['customer']['taxID']['taxID']);

        // O lojista do caso vem da venda.
        $this->assertSame('Mega Store', $dispute->merchantName());
        $this->assertSame('5826', $dispute->merchant_account_id);
        $this->assertSame('Dentadura Premium', $dispute->products());

        $checks = collect($dispute->dossier_match['checks'])->keyBy('key');
        foreach (['transaction_found', 'value_matches', 'charge_linked', 'charge_before_payment', 'payer_is_customer', 'no_refund', 'sale_found', 'sale_amount_matches', 'kyc_approved'] as $key) {
            $this->assertSame('ok', $checks[$key]['status'], $key);
        }
        $this->assertSame('Quem pagou é o cliente da cobrança', $checks['payer_is_customer']['label']);
        $this->assertSame('O pagamento quitou uma cobrança gerada pelo recebedor para a venda, e não foi uma transferência avulsa.', $checks['charge_linked']['fact']);
        $this->assertTrue($dispute->dossier_match['ready']);

        // A hora do pagamento é a liquidação da cobrança (com os segundos), não o minuto do endToEndId.
        $this->assertSame('2026-11-20 18:45:58', $dispute->paidAt()->utc()->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('antes do pagamento', $checks['charge_before_payment']['detail']);

        // Na ficha as fontes aparecem com a instituição certa.
        $this->assertSame('Cobrança Pix (Transfeera)', DossierSource::WOOVI_CHARGE->labelFor($dispute->provider()));
        $this->assertSame('Alegação do MED (Transfeera)', DossierSource::WOOVI_FUNDS_RECOVERY->labelFor($dispute->provider()));
        $this->assertSame('Cobrança Pix (Woovi)', DossierSource::WOOVI_CHARGE->labelFor(Provider::WOOVI));
    }

    public function test_someone_else_paying_the_charge_is_a_divergence(): void
    {
        $dispute = $this->openCase();
        // O devedor da cobrança é o cliente do pedido; quem pagou (o da infração) é outro.
        $this->fakeCompleteCase($this->qrCode(['payer' => ['name' => 'Maria Cliente', 'document' => '12345678909']]), customerDocument: '123.456.789-09');

        $checks = collect(app(BuildDossierAction::class)->handle($dispute)->dossier_match['checks'])->keyBy('key');

        $this->assertSame('divergent', $checks['payer_is_customer']['status']);
        $this->assertSame('CPF/CNPJ de quem pagou é diferente do cliente da cobrança.', $checks['payer_is_customer']['detail']);
        $this->assertSame('ok', $checks['charge_linked']['status']);
    }

    public function test_charge_paid_by_another_pix_is_not_used(): void
    {
        $dispute = $this->openCase();
        $this->fakeCompleteCase($this->qrCode(['pix_received' => ['end2end_id' => 'E00000000202611201845outroPix00000']]));

        $dispute = app(BuildDossierAction::class)->handle($dispute);

        $this->assertNull($dispute->sourcePayload(DossierSource::WOOVI_CHARGE));
        // Sem a cobrança, a venda é procurada pelo integration_id do Pix (e não é achada aqui).
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'sales/lookup') && str_contains($request->url(), 'correlation_id=ybhgznw0ms&'));
        $this->assertNull($dispute->merchantName());
        // E a hora do pagamento volta a ser a do endToEndId.
        $this->assertSame('2026-11-20 18:45:00', $dispute->paidAt()->utc()->format('Y-m-d H:i:s'));
    }

    public function test_charge_missed_once_is_looked_up_again_and_then_links_the_sale(): void
    {
        $dispute = $this->openCase();

        // Primeira montagem: a Transfeera não devolve a cobrança. O caso fica sem a venda.
        $this->fakeCompleteCase($this->qrCode());
        $this->qrCodeMissing = true;

        $dispute = app(BuildDossierAction::class)->handle($dispute);

        $this->assertNull($dispute->sourcePayload(DossierSource::WOOVI_CHARGE));
        $this->assertNull($dispute->merchantName());

        // Montagem seguinte, sem pedir para refazer: a cobrança é procurada de novo e,
        // com o id dela, a venda que antes "não existia" é achada.
        $this->qrCodeMissing = false;

        $dispute = app(BuildDossierAction::class)->handle($dispute);

        $this->assertSame('956c88b0-b548-4880-a40a-56ae3e356fe7', $dispute->sourcePayload(DossierSource::WOOVI_CHARGE)['correlationID']);
        $this->assertSame('Mega Store', $dispute->merchantName());
        $this->assertSame('ok', collect($dispute->dossier_match['checks'])->firstWhere('key', 'sale_found')['status']);
    }

    public function test_payer_different_from_the_order_customer_is_a_divergence(): void
    {
        config(['services.unicopag.key' => 'chave-med', 'services.unicopag.sale_endpoint' => '/api/med/sales/lookup?end_to_end_id={end_to_end_id}']);
        $dispute = $this->openCase();

        $this->fakeApi([
            'api.transfeera.test/pix/cashin/*/refund' => Http::response(['entries' => [['type' => 'DEPOSIT_REFUND', 'value' => -250, 'error_code' => null, 'return_id' => 'D1']]]),
            'api.transfeera.test/pix/cashin/*' => Http::response(['value' => 250, 'end2end_id' => self::E2E, 'txid' => '', 'payer' => ['document' => self::PAYER_CPF]]),
            'unico-api.test/api/med/sales/lookup*' => Http::response(['data' => ['amount_total' => 25000, 'customer' => ['document' => '12345678909']]]),
            '*' => Http::response([], 404),
        ]);

        $checks = collect(app(BuildDossierAction::class)->handle($dispute)->dossier_match['checks'])->keyBy('key');

        $this->assertSame('divergent', $checks['payer_is_customer']['status']);
        // Devolução já feita na Transfeera trava como na Woovi.
        $this->assertSame('divergent', $checks['no_refund']['status']);
        // Sem txid, o Pix é avulso.
        $this->assertSame('missing', $checks['charge_linked']['status']);
    }

    public function test_scoreboard_separates_institutions_and_uses_the_infraction_deadline(): void
    {
        $woovi = WooviAccount::factory()->create(['last_synced_at' => now()]);
        $this->account->forceFill(['last_synced_at' => now()])->save();

        Dispute::factory()->count(2)->create(['woovi_account_id' => $woovi->id, 'status' => DisputeStatus::EVIDENCE_SENT, 'evidence_sent_at' => now()->subDay()]);
        $this->openCase(['status' => DisputeStatus::EVIDENCE_SENT, 'evidence_sent_at' => now()]);

        // Sem resposta, os dois abertos há 5 dias: o da Woovi já passou das 96h; o da
        // Transfeera vale o prazo da própria infração, que é amanhã.
        Dispute::factory()->create(['woovi_account_id' => $woovi->id, 'opened_at' => now()->subDays(5)]);
        $this->openCase(['woovi_dispute_id' => 'sem-resposta', 'status' => DisputeStatus::PENDING_SELLER, 'opened_at' => now()->subDays(5), 'respond_by' => now()->addDay()]);

        $this->artisan('med:placar')
            ->expectsOutputToContain(' · Transfeera lida às ')
            ->expectsOutputToContain('Respondidos desde')
            ->expectsOutputToContain('por instituição: Woovi 2 · Transfeera 1')
            ->expectsOutputToContain('ainda no prazo            1 · R$ 250,00')
            ->expectsOutputToContain('prazo vencido             1 · R$ 150,00')
            ->assertSuccessful();
    }

    public function test_scoreboard_charges_no_deadline_for_infractions_answered_in_the_transfeera_panel(): void
    {
        // Respondidas no painel da Transfeera: uma contestada, aberta há 6 dias e com o
        // prazo vencido há 2 (o caso reproduzido em 27/11), e uma aceita, ainda no prazo.
        $this->postWebhook($this->infraction([
            'id' => 'contestada-fora',
            'transaction_id' => 'E18236120202611211845s0133872GZB',
            'amount' => 12990,
            'analysis_status' => 'rejected',
            'infraction_date' => now()->subDays(6)->toIso8601String(),
            'analysis_due_date' => now()->subDays(2)->toIso8601String(),
        ]))->assertOk();
        $this->postWebhook($this->infraction([
            'id' => 'aceita-fora',
            'transaction_id' => 'E18236120202611251845s0133872GZC',
            'amount' => 19365,
            'analysis_status' => 'accepted',
        ]))->assertOk();

        // Sem resposta de ninguém: uma com o prazo correndo e uma de prazo perdido de verdade.
        $open = $this->openCase(['woovi_dispute_id' => 'no-prazo', 'status' => DisputeStatus::PENDING_SELLER, 'respond_by' => now()->addDay()]);
        $late = $this->openCase(['woovi_dispute_id' => 'vencida', 'value' => 9900, 'opened_at' => now()->subDays(6), 'respond_by' => now()->subDays(2)]);

        $board = MedScoreboard::make();
        $elsewhere = Dispute::query()->whereIn('woovi_dispute_id', ['contestada-fora', 'aceita-fora'])->orderBy('id')->pluck('id')->all();

        $this->assertCount(2, $elsewhere);
        $this->assertSame(
            ['ainda no prazo' => [$open->id], 'prazo vencido' => [$late->id], 'respondidos fora daqui' => $elsewhere],
            [
                'ainda no prazo' => $board->unansweredOpen(withinDeadline: true)->pluck('id')->all(),
                'prazo vencido' => $board->unansweredOpen(withinDeadline: false)->pluck('id')->all(),
                'respondidos fora daqui' => $board->answeredElsewhere()->pluck('id')->sort()->values()->all(),
            ],
        );

        $this->artisan('med:placar')
            // Quem respondeu não foi este sistema: os respondidos seguem zerados.
            ->expectsOutputToContain('Respondidos: 0 · R$ 0,00')
            ->expectsOutputToContain('aguardando decisão        0 · R$ 0,00')
            ->expectsOutputToContain('ainda no prazo            1 · R$ 250,00')
            ->expectsOutputToContain('prazo vencido             1 · R$ 99,00')
            ->expectsOutputToContain('respondidos fora daqui    2 · R$ 323,55')
            ->assertSuccessful();
    }

    public function test_infraction_answered_elsewhere_counts_as_decided_without_our_answer(): void
    {
        $accepted = ['id' => 'aceita-fora', 'transaction_id' => 'E18236120202611251845s0133872GZC', 'amount' => 9900, 'analysis_status' => 'accepted'];

        // Uma contestada e uma aceita no painel da Transfeera...
        $this->postWebhook($this->infraction(['analysis_status' => 'rejected']))->assertOk();
        $this->postWebhook($this->infraction($accepted))->assertOk();
        // ...e a decisão de cada uma: a contestada improcedente (o lojista ganhou), a
        // aceita procedente (perdeu).
        $this->postWebhook($this->infraction(['analysis_status' => 'rejected', 'status' => 'disagreed']))->assertOk();
        $this->postWebhook($this->infraction($accepted + ['status' => 'agreed']))->assertOk();

        $this->assertSame(
            [self::INFRACTION_ID => DisputeStatus::REJECTED, 'aceita-fora' => DisputeStatus::ACCEPTED],
            Dispute::query()->orderBy('id')->get()->mapWithKeys(fn (Dispute $dispute): array => [$dispute->woovi_dispute_id => $dispute->status])->all(),
        );
        // A decisão não vira resposta deste sistema.
        $this->assertSame(0, Dispute::query()->whereNotNull('evidence_sent_at')->count());
        $this->assertCount(0, MedScoreboard::make()->answeredElsewhere());

        $this->artisan('med:placar')
            // Ganho e perdido do placar são só do que este sistema respondeu.
            ->expectsOutputToContain('Respondidos: 0 · R$ 0,00')
            ->expectsOutputToContain('ganhos                    0 · R$ 0,00')
            ->expectsOutputToContain('perdidos                  0 · R$ 0,00')
            // Decididas sem defesa nossa: entram na comparação.
            ->expectsOutputToContain('decididos: ganhos         1 · R$ 250,00')
            ->expectsOutputToContain('decididos: perdidos       1 · R$ 99,00')
            ->doesntExpectOutputToContain('respondidos fora daqui')
            ->assertSuccessful();
    }

    public function test_batch_answer_uses_the_deadline_of_the_infraction(): void
    {
        config(['med.resposta_automatica.incluir_nao_defender' => true]);
        // Aberto há 10 dias: o prazo de 96h da Woovi não se aplica aqui.
        $open = $this->openCase(['opened_at' => now()->subDays(10), 'respond_by' => now()->addDay()]);
        $late = $this->openCase(['woovi_dispute_id' => 'vencida', 'opened_at' => now()->subDay(), 'respond_by' => now()->subHour()]);
        $delayed = $this->openCase(['woovi_dispute_id' => 'atrasada', 'respond_by' => now()->addDay(), 'raw' => ['analysisStatus' => 'delayed']]);

        $this->assertNotContains('prazo da Woovi expirado', RespondDisputesCommand::blockers($open, true));
        $this->assertNotContains('prazo da Transfeera expirado', RespondDisputesCommand::blockers($open, true));
        $this->assertContains('prazo da Transfeera expirado', RespondDisputesCommand::blockers($late, true));
        $this->assertContains('análise na Transfeera não está mais pendente (delayed)', RespondDisputesCommand::blockers($delayed, true));
    }
}
