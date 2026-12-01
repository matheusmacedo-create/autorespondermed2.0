# autorespondermed2.0

Responder de MED da Unico.Pag: liga as contas Woovi (e Transfeera) dos sellers à operação da Unico.Pag e responde as
contestações de Pix (MED, Mecanismo Especial de Devolução) pela API da instituição da conta. Mesmo desenho do KYC
(`unico-pag/unicopag-kyc`): link público por token para o seller, fila de análise no painel, trilha de
eventos e alertas no Discord. Aqui o "onboarding" é o caso de MED e o "documento" é a evidência.

## Stack
- Laravel 12, PHP ^8.2, Filament 4 (painel em `/admin`), Livewire 3 (formulário público), dompdf.
- Produção: MySQL/MariaDB + fila em banco, como o KYC. Testes: SQLite isolado por processo.

## Comandos
- Setup: `composer setup`. Dev (server + fila + logs + vite): `composer run dev`.
- Testes: `composer test` (`php artisan test`). PHPUnit, sem Pest. Estilo: `./vendor/bin/pint`.
- Usuário do painel: `php artisan make:filament-user` (o primeiro vira Super Admin; os demais ganham papel em
  Sistema > Usuários). Demo local: `php artisan db:seed --class=MedDemoSeeder`.
- Agendados (precisam do cron `schedule:run`): `med:sincronizar` (de hora em hora) e `med:alertar-prazos`.
- `med:registrar-webhooks` cadastra os eventos `OPENPIX:DISPUTE_*` nas contas Woovi.
- `med:importar-contas` (de hora em hora, com `WOOVI_MASTER_APP_ID`): lista as subcontas pela API de parceiro
  da Woovi, cria em cada uma um aplicativo só com os escopos do MED e já liga webhooks e MEDs. Conta que já
  existe nunca ganha chave nova (o `POST /partner/application` não é idempotente); conta ativa sem CPF/CNPJ
  trava a criação; nunca há aplicativo "sem escopos" (acesso total).
- Janela de trabalho (`MED_JANELA_DIAS`, 14): fila, painel, sincronização e `med:montar-dossie --abertos` só
  veem os MEDs abertos nesse período (`Dispute::inWindow()`). `med:podar --confirmar [--conta=ID]` apaga os de
  fora e as contas de demonstração; caso já enviado à Woovi nunca sai.
- Aviso ao lojista desligado (`MED_AVISO_LOJISTA=false`): nem e-mail nem WhatsApp até a operação estar
  organizada; `SellerNotifier::enabled()` corta todos os caminhos e esconde as ações de aviso da ficha.
- `med:responder [--incluir-vencidos] [--automatico] [--usuario=email] [--confirmar]`: responde em lote os MEDs
  prontos e relê cada caso na Woovi antes; sem `--confirmar` só lista e diz por que cada caso fica. Nunca sai: dado
  incoerente (transação não conferida, valor contestado ou da venda diferente do Pix, devolução feita), rascunho de
  regras antigas (`RULES_VERSION`), prazo da Woovi (`MED_PRAZO_WOOVI_HORAS`, 96h) vencido, caso que a Woovi já
  recusou por prazo ou que falhou 3 vezes em 24h, loja com captura de política em andamento. Chargeback sai igual ao
  MED (decisão da operação em 06/11/2026; a carta fecha pedindo o indeferimento da contestação). Caso fraco
  (pagador diferente do cliente, venda não localizada, KYC não aprovado, IA "não defender") só com
  `MED_DEFENDER_NAO_RECOMENDADOS` (decisão da operação em 28/10/2026). `MED_RESPOSTA_AUTOMATICA` roda isso de hora
  em hora (minuto 20) como sistema e pede rascunho novo a quem só falta o rascunho. `med:resultados` cruza as
  decisões da Woovi com a recomendação da IA no envio (guardada no evento) e por loja. `med:placar` é o placar em
  texto (respondidos, aguardando, ganhos e perdidos em R$, o que ficou sem resposta) - a mesma conta
  (`App\Support\MedScoreboard`) do widget "Resultado das respostas" do painel. O "sem resposta" cobra os tipos que o
  `med:responder` responde: a lista é uma só (`Dispute::DEFENDED_TYPES`, MED e chargeback) - tipo novo entra lá. Prazo
  ("ainda no prazo", "prazo vencido") é só do que ainda espera resposta (`DisputeStatus::awaitsResponse()`).
- `med:diagnostico` confere o ambiente de verdade (worker, cron pelo batimento, e-mail, chaves). Deploy no
  Forge, igual ao KYC: `doc/DEPLOY_FORGE.md` e `deploy/forge-deploy.sh`.

## Estrutura que importa
- `app/Actions/Med/` - as regras do fluxo (ingestão, defesa do seller, complemento, carta de defesa, envio à Woovi, sincronização).
- `app/Services/Woovi/` - cliente da API e verificação da assinatura do webhook.
- `app/Livewire/Med/SellerDefenseForm.php` - formulário público `/med/{token}`.
- `app/Filament/Resources/Disputes` (fila e ficha) e `WooviAccounts` (contas e AppIDs).
- `routes/api.php` - webhook da Woovi (um por conta), a ponte com o unico-api (X-API-Key) e as rotas de leitura do
  RiskOps do KYC (`/api/riskops/disputas`, chave própria `RISKOPS_API_KEY`; conta = `Dispute::platformAccountId()`,
  porque na conta mestre a conta Woovi não tem `unicopag_account_id`; nunca dado do pagador).

## Permissões
- spatie/laravel-permission, como o KYC. Catálogo em `app/Support/Permissions.php` (papéis Super Admin, Admin,
  Analista, Visualizador); a migração `2026_10_13_000002` cria tudo em todo deploy. Usuário sem papel não entra.
- Toda ação nova do painel precisa de `->visible(fn () => Permissions::allows(...))`: o Filament recusa no
  servidor chamar ação escondida (`PermissionsTest::test_forced_call_to_a_hidden_action_does_nothing`).

## Transfeera (segunda instituição)
- A conta tem `provider` (`woovi` | `transfeera`). Tabela e colunas `woovi_*` mantêm o nome: na Transfeera
  `app_id` = `client_id:client_secret`, `woovi_dispute_id` = id da infração, `woovi_status` = status dela,
  `webhook_secret` = segredo do webhook. Cliente e tradução em `app/Services/Transfeera/` (`InfractionMapper`
  converte a infração e o Pix recebido para os campos que o fluxo lê da Woovi).
- `agreed` = lojista **perdeu**; `disagreed` = **ganhou**. A resposta é `POST /med/infractions/{id}/analysis`
  com `analysis=rejected`, uma vez só (não edita nem completa) - por isso o envio relê a infração antes e depois
  de um erro - e com **um arquivo só**: mais de um anexo vai num `defesa-e-evidencias.zip` (`AttachmentBundler`;
  se o zip não puder ser montado, não envia nada - nunca só uma parte). Para conferir se o anexo chegou, o `GET`
  da infração traz `files` (nome e link assinado). O prazo é o `analysis_due_date` de cada
  infração (`respond_by`), não as 96h da Woovi.
- Texto que cita a instituição sai pelo `provider` do caso (`DossierSource::labelFor`, `EvidenceKind::label`):
  rótulo fixo "Woovi" em carta ou tela de caso da Transfeera é defeito.
- Infração já respondida no painel da Transfeera chega em "Resposta enviada" **sem** `evidence_sent_at` - é ele que
  separa o que este sistema respondeu, não preencha. No placar ela não é respondida nem prazo: sai na linha
  "respondidos fora daqui" do `med:placar` até a decisão e, decidida, nos decididos sem resposta nossa (KB seção 12).
- Webhook em `/api/webhooks/transfeera/{webhook_key}`, assinado por HMAC (`Transfeera-Signature`); o segredo só
  entra pela ação "Cadastrar webhooks". Em produção ela é recusada: a Transfeera aceita 1 webhook por tipo de objeto
  e o `Infraction` já é do unico-api (01/12/2026) - não apague o dele; a sincronização de hora em hora cobre. Leituras e resposta conferidas em produção: KB seção 12.
- A venda de um Pix da Transfeera sai pelo **id da cobrança (QR Code)**: `GET /pix/qrcode/{txid}` devolve a
  cobrança, e o `id` dela é o `correlation_id` que o unico-api conhece (`/api/med/sales/lookup`); txid,
  `integration_id` e endToEndId não acham nada. A cobrança entra na fonte `WOOVI_CHARGE` com o devedor (cliente do
  pedido) e a liquidação (`paidAt`) - a hora que sai do endToEndId só tem o minuto: não a compare com a criação da
  cobrança. Só vale a cobrança que o próprio Pix liquidou (`pix_received.end2end_id` igual ao do caso).

## WhatsApp (Kapso)
- Mesmo número oficial e mesma chave do KYC, webhook e segredo próprios (`/api/webhooks/kapso`). A Kapso manda
  ao webhook TODA mensagem do número: o MED só age em resposta a template dele (citado ou do mesmo telefone,
  ainda esperando). Não relaxe esse filtro - responderia conversas do KYC e do atendimento.
- Template primeiro, link só na resposta (janela de 24h da Meta). Pedido para parar bloqueia o telefone para
  sempre no WhatsApp; o e-mail continua.

## Dossiê automático
- Ao receber o MED, `BuildDossierAction` puxa Woovi (transação, cobrança, devoluções, comprovante), unico-api
  (venda por `/api/med/sales/lookup` e cadastro) e KYC (status), gera evidências `uploaded_by=system` e roda a
  conferência (`MatchDossierAction`). Na defesa do seller, `ProcessSellerDefense` completa, reconfere e decide o
  envio automático (`AutoSendDisputeAction`, com travas). Detalhes e contrato do unico-api: KB seção 8.
- Documento gerado só muda pelo `StoreSystemEvidence` (troca o correlationID quando o conteúdo muda; o que foi
  enviado nunca muda). Só item ok da conferência vai para a carta. PII do pagador: payload criptografado,
  PDFs mascarados (`App\Support\Mask`), nada no link público nem no Discord.
- Conta mestre: todos os MEDs caem numa conta Woovi só. O lojista do caso vem da venda (`seller` + `account_id`,
  guardado em `disputes.merchant`/`merchant_account_id`); aviso, carta, link e IA usam `Dispute::seller()`, nunca
  o contato da conta direto. Cadastro e KYC usam `Dispute::platformAccountId()`.

## Lojas (políticas do site)
- `MerchantStoreAction`: no fim da montagem do dossiê acha o site do lojista (cadastro do unico-api
  `register.website`, depois KYC `KYC_STORE_ENDPOINT`, depois venda), captura entrega/termos/trocas em PDF uma
  vez por loja (`CaptureMerchantStore`, Chromium em `storage/browser`, doc/DEPLOY_FORGE.md 5.1), anexa como
  evidência `store_policy` e a IA lê o texto. Recaptura depois de `MED_LOJAS_RECAPTURAR_DIAS`. Tela "Lojas" no
  painel para corrigir a URL. O script bloqueia rede interna (a URL vem de cadastro de terceiro).

## Defesa com IA
- Com `MED_IA_AUTOMATICA`, o fim da montagem do dossiê já enfileira o rascunho (uma vez por caso).
- Carta no formato da Compliance (`config('med.defesa')`): cabeçalho (requerente mascarado, data, valor, produto),
  corpo = `defense_text`, canais oficiais, pedido de indeferimento, "Compliance Único Pag"; fatos e evidências
  em anexo. A IA escreve só o corpo, no estilo do modelo real que está no `ClaudeDefenseWriter`, com os dias úteis
  entre o pagamento e o MED (`BusinessDays`). Prazo ou "política da loja" só com a política capturada do site ou
  com `MED_POLITICA_PADRAO_CONFIRMADA` - a carta vai ao banco, política não conferida não pode ser afirmada. Mudou
  regra do que a carta afirma: suba `RULES_VERSION`.
- "Gerar defesa com IA" na ficha (job `GenerateAiDefense`, aviso no sininho): `GenerateAiDefenseAction` monta o caso
  só com fatos ok da conferência, pendências, evidências, relato do seller e - com a feature "MED API" - o relato
  de quem contestou (`/funds-recovery/{id}/infraction-reports`); `ClaudeDefenseWriter` (SDK oficial, JSON Schema,
  `fallbacks: 'default'`) devolve narrativa, argumentos, pontos fracos, provas que faltam e recomendação.
- Nada vai à Woovi pela IA: o texto (`disputes.defense_text`) é do analista, entra na carta como "Defesa da
  ÚnicoPag" e sai pelo "Enviar à Woovi" de sempre. Rascunho novo nunca sobrescreve texto editado. Nenhum dado
  do pagador vai ao modelo. Testes trocam o `DefenseWriter` por um falso (o SDK não passa pelo `Http::fake`).

## Armadilhas
- O webhook de disputa da Woovi **não diz de qual conta veio**: a conta sai da `webhook_key` na URL. Não
  troque por uma URL única.
- Um caso é uma disputa da Woovi (`woovi_dispute_id`), não um Pix: o mesmo `endToEndId` pode ter MED e
  chargeback, ou um MED cancelado e outro aberto depois. O `GET /dispute/{id}` só aceita o `endToEndId` e devolve a
  disputa mais antiga do Pix - nunca aplique o que ele devolve sem conferir o `id` (KB 2.5).
- Na Woovi, `ACCEPTED` = devolução aceita (seller **perdeu**); `REJECTED` = contestação recusada (seller
  **ganhou**). O enum `DisputeStatus` documenta isso - não inverter nos textos.
- Verifique a assinatura sobre o **corpo bruto** (`$request->getContent()`), nunca sobre JSON reserializado.

## Base de conhecimento (ler e manter)
`doc/MED_KNOWLEDGE_BASE.md` registra o contrato da Woovi como foi conferido, as decisões e o que ainda está
em aberto. Leia antes de mexer no fluxo; atualize quando descobrir algo não óbvio (mesma regra do KYC).
