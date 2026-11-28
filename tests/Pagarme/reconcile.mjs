import assert from 'node:assert/strict';
import { execFile, execFileSync } from 'node:child_process';

export async function reconcileTests({ api, compose, stubControl, brazil, brl, pt, base, checkout, paymentFields, postPayment }) {
  const php = input => new Promise((resolve, reject) => {
    const child = execFile('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', '-d', 'zend.assertions=1', '-d', 'assert.exception=1', 'tests/Pagarme/reconcile.php'], { encoding: 'utf8' }, (error, stdout, stderr) => {
      if (error) reject(new Error(`CLI ${input.action || 'state'} exit=${error.code} signal=${error.signal}: ${stderr || stdout || 'sem saída'}`)); else { try { resolve(JSON.parse(stdout)); } catch { reject(new Error(stdout)); } }
    }); child.stdin.end(JSON.stringify(input));
  });
  const client = (await api('clients', 'POST', {
    name: 'Story009B', id_number: '82731564946', country_id: String(brazil.id),
    address1: '100, Rua Teste', city: 'São Paulo', state: 'SP', postal_code: '01001-000',
    contacts: [{ first_name: 'Conciliação', email: 'story009b@example.test' }],
    settings: { currency_id: String(brl.id), language_id: String(pt.id), client_online_payment_notification: false,
      auto_bill: 'off', use_credits_payment: 'off', use_unapplied_payment: 'off' },
  })).data;
  const create = async (options = {}, remote = {}, amount = 123.45) => {
    const invoice = (await api('invoices?mark_sent=true', 'POST', { client_id: client.id, auto_bill_enabled: false,
      line_items: [{ product_key: 'Story 009B', cost: amount, quantity: 1 }] })).data;
    await stubControl('/__order?' + new URLSearchParams(remote));
    Object.assign(invoice, await php({ action: 'seed', invoice: invoice.id, ...options }));
    return invoice;
  };
  const state = invoice => php({ invoice: invoice.id, hash: invoice.hash });
  const run = (invoice, extra = {}) => php({ action: 'run', invoice: invoice.id, hash: invoice.hash, ...extra });
  const mutate = (invoice, extra) => php({ action: 'mutate', invoice: invoice.id, hash: invoice.hash, ...extra });
  const remote = (invoice, fields) => stubControl('/__charge?' + new URLSearchParams({ id: invoice.charge, ...fields }));
  const events = async () => (await stubControl('/__state')).events;
  const checkAlert = (result, operation, count = 1) => {
    const logs = result.logs.filter(log => log.operation === operation && log.pagarme_alert_key);
    assert.equal(logs.length, count, operation);
    for (const log of logs) assert(log.emailed_users.length > 0, `${operation}: recipients persisted`);
    if (count) assert.equal(result.mail_log[operation], true, `${operation}: email in log`);
  };
  const paid = result => { assert.equal(result.exit, 0, result.output); assert.equal(result.count, 1); assert.equal(result.payment.status, 4); assert.equal(result.balance, 0); };
  const schedule = execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'artisan', 'schedule:list', '--no-ansi'], { encoding: 'utf8' });
  const scheduled = schedule.split('\n').find(line => line.includes('pagarme:reconcile') || line.includes('pagarme-reconcile'));
  assert(scheduled && scheduled.replace(/\s+/g, ' ').includes('0 * * * *'), schedule);
  console.log(scheduled.trim());
  console.log('PASS 009B agendamento: schedule:list registra pagarme:reconcile a cada hora');

  for (const options of [{}, { state: 'in_progress' }, { legacy: true }]) {
    const invoice = await create(options); const before = (await events()).length;
    paid(await run(invoice)); paid(await run(invoice));
    assert((await events()).slice(before).every(event => event.method === 'GET'));
  }
  console.log('PASS 009B C8: uncertain, órfã >30 min e referência legada recuperam um Payment; replay sem POST ou dinheiro duplicado');
  const young = await create({ state: 'in_progress', age: 29 });
  let before = (await events()).length;
  assert.equal((await run(young)).count, 0); assert.equal((await events()).length, before);
  await mutate(young, { age: 31 }); paid(await run(young));
  console.log('PASS 009B C8 órfã recente: não consulta nem libera antes de 30 min; depois recupera');

  const missing = await create({ absent: true });
  const recent = await create({ absent: true, age: 10 });
  assert.equal((await run(missing)).state, 'not_found'); assert.equal((await run(recent)).state, 'uncertain');
  before = (await events()).length;
  await checkout(recent, client); await postPayment({ ...await paymentFields(), pagarmetoken: 'token_Recent009B' });
  assert.equal((await events()).length, before);
  await mutate(recent, { age: 31 }); assert.equal((await run(recent)).state, 'not_found');
  await checkout(missing, client); await postPayment({ ...await paymentFields(), pagarmetoken: 'token_Released009B' });
  assert.equal((await api(`invoices/${missing.id}`)).data.balance, 0);
  console.log('PASS 009B C8 não encontrada: >30 min libera nova tentativa de portal; recente permanece bloqueada');

  for (const lookup of ['primary_empty', 'primary_ambiguous']) {
    const fallback = await create();
    await stubControl('/__lookup?' + lookup + '=true'); before = (await events()).length;
    paid(await run(fallback));
    const lookups = (await events()).slice(before).filter(event => event.path.endsWith('/orders'));
    assert(lookups.some(event => event.code === fallback.hash));
    await stubControl('/__lookup?hidden=false');
  }
  console.log('PASS 009B C11 lista vazia/ambígua: consulta code da tentativa, confirma pedido/charge e aplica sem cobrança nova');

  const ambiguous = await create();
  await stubControl('/__lookup?ambiguous=true');
  let result = await run(ambiguous); assert.equal(result.count, 0); assert.equal(result.state, 'uncertain'); checkAlert(result, 'webhook_ambiguous_order');
  result = await run(ambiguous); checkAlert(result, 'webhook_ambiguous_order'); assert.equal(result.mails.length, 0);
  await stubControl('/__lookup?ambiguous=false'); paid(await run(ambiguous));
  console.log('PASS 009B C11 lista ambígua: referência também ambígua bloqueia, alerta/e-mail único; consulta posterior resolve');

  const oldMissing = await create({ legacy: true, absent: true });
  result = await run(oldMissing); assert.equal(result.state, 'not_found');
  const gone = await create({ known: true }); await stubControl('/__charge-get?status=404');
  result = await run(gone); assert.equal(result.exit, 1); assert.equal(result.state, 'uncertain'); assert.equal(result.count, 0);
  paid(await run(gone));
  console.log('PASS 009B ausência inconclusiva: referência legada ausente em listagem completa libera; 404 de charge conhecida mantém bloqueio');

  const incomplete = await create({ legacy: true, absent: true });
  await stubControl('/__lookup?incomplete=true');
  before = (await events()).length; result = await run(incomplete);
  assert.equal(result.state, 'uncertain'); checkAlert(result, 'webhook_ambiguous_order');
  assert.equal((await events()).slice(before).filter(e => e.path.endsWith('/orders')).length, 3);
  await stubControl('/__lookup?incomplete=false');
  console.log('PASS 009B C11 paginação: listagem legada incompleta para após duas páginas, alerta e não libera tentativa');

  const pending = await create({ record: true }, { status: 'pending' });
  result = await run(pending); assert.equal(result.payment.status, 1); assert.equal(result.logs.length, 0);
  await remote(pending, { status: 'paid', paid_amount: 12345 }); paid(await run(pending));
  const pendingRecovery = await create({}, { status: 'pending' });
  result = await run(pendingRecovery); assert.equal(result.payment.status, 1); assert.equal(result.count, 1);
  console.log('PASS 009B PENDING sem webhook: em análise não alerta; pagamento aprovado conclui; uncertain remoto pendente vira um PENDING');

  const reversal = await create({ record: true }, { status: 'pending' });
  await remote(reversal, { status: 'failed', paid_amount: 0 });
  const rollback = JSON.parse(execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/webhook.php'], { input: JSON.stringify({ action: 'rollback', invoice: reversal.id }), encoding: 'utf8' }));
  const failedWebhook = await fetch(`${base}/payment_webhook/${rollback.company_key}/${rollback.gateway_id}`, { method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Pagarme-Test': '1' }, body: JSON.stringify({ type: 'charge.payment_failed', data: { id: reversal.charge } }) });
  assert.equal(failedWebhook.status, 503);
  result = await state(reversal); assert.equal(result.balance, 0); assert.equal(result.payment.status, 1); assert.equal(result.logs.filter(l => l.operation === 'pending_reversal_failed').length, 0);
  result = await run(reversal, { fail_reversal: true }); assert.equal(result.exit, 1); checkAlert(result, 'pending_reversal_failed'); assert.equal(result.balance, 0);
  result = await run(reversal); assert.equal(result.exit, 0, result.output); assert.equal(result.balance, 123.45); assert.equal(result.payment.status, 3); checkAlert(result, 'pending_reversed');
  result = await run(reversal); checkAlert(result, 'pending_reversed'); checkAlert(result, 'pending_reversal_failed'); assert.equal(result.mails.length, 0);
  assert.equal(result.mailer, 'log'); assert.equal(result.timestamp, '2026-11-28');
  console.log('PASS 009B alerta 3/reversão: HTTP 503 com rollback integral, falha repetida no CLI alerta uma vez; CLI reprocessa e reabre fatura; Carbon/resolver conferidos');

  const partial = await create({ record: true });
  await mutate(partial, { local_refund: 10, intent: { before: 0, target: 2000, confirmed: true } });
  await remote(partial, { canceled_amount: 2000 });
  before = (await events()).length;
  result = await run(partial); checkAlert(result, 'refund_incomplete'); assert.equal(result.payment.refunded, 10);
  checkAlert(await run(partial), 'refund_incomplete'); assert.equal((await events()).length, before);
  const stalled = await create({ record: true });
  await mutate(stalled, { intent: { before: 0, target: 1000, confirmed: false } });
  result = await run(stalled); checkAlert(result, 'refund_stalled'); assert.equal(result.intent, null); assert.equal(result.payment.refunded, 0);
  const refunded = await create({ record: true });
  await mutate(refunded, { intent: { before: 0, target: 1000, confirmed: false } });
  await remote(refunded, { canceled_amount: 500 });
  result = await run(refunded); checkAlert(result, 'refund_remote_detected'); assert(result.intent); assert.equal(result.payment.refunded, 0);
  result = await run(refunded); checkAlert(result, 'refund_remote_detected'); assert.equal(result.mails.length, 0);
  const freshIntent = await create({ record: true });
  await mutate(freshIntent, { intent: { before: 0, target: 1000, confirmed: false, created_at: new Date().toISOString() } });
  before = (await events()).length; result = await run(freshIntent); assert.equal(result.logs.length, 0); assert(result.intent); assert.equal((await events()).length, before);
  console.log('PASS 009B intenções: confirmada parcial alerta; parada faz GET, só libera remoto zero; estorno parcial permanece bloqueado; recente não alerta');

  const deleted = await create({ record: true });
  await mutate(deleted, { delete: true });
  assert.equal((await php({ action: 'guard', invoice: deleted.id })).blocked, true);
  result = await run(deleted); checkAlert(result, 'deleted_payment_remote_active'); assert.equal(result.released, false); assert.equal(result.count, 1);
  await remote(deleted, { status: 'canceled', canceled_amount: 12345 });
  result = await run(deleted); assert.equal(result.released, true); assert.equal(result.balance, 123.45);
  assert.equal((await php({ action: 'guard', invoice: deleted.id })).blocked, false);
  console.log('PASS 009B exclusão local/CLI: charge paga continua bloqueada; GET de cancelamento integral libera, sem ressuscitar Payment');

  for (const [operation, fields, amount] of [
    ['recurring_auto_bill_disabled', { recurring: true, auto_bill_enabled: false }, 123.45],
    ['auto_bill_exhausted', { auto_bill_enabled: true, auto_bill_tries: 3 }, 123.45],
    ['auto_bill_small_balance', { auto_bill_enabled: true }, 0.99],
  ]) {
    const invoice = await create({ absent: true }, {}, amount);
    await mutate(invoice, { invoice_fields: fields });
    result = await run(invoice); checkAlert(result, operation); assert.equal(result.mails.filter(mail => mail.subject.endsWith(operation)).length, 1);
    result = await run(invoice); checkAlert(result, operation); assert.equal(result.mails.length, 0);
    assert(result.logs.every(log => (log.emailed_users || []).length === 1));
    console.log(`PASS 009B C9 ${operation}: log 9001 e MAIL_MAILER=log ao administrador; deduplicação persistente em outro processo`);
  }
  const quiet = await create({ absent: true }, {}, 1);
  await mutate(quiet, { invoice_fields: { auto_bill_enabled: true, auto_bill_tries: 2 } });
  result = await run(quiet); assert.equal(result.logs.length, 0); assert.equal(result.mails.length, 0);
  await mutate(quiet, { invoice_fields: { auto_bill_enabled: false, balance: 0.99 } });
  result = await run(quiet); assert.equal(result.logs.length, 0);
  const settled = await create({ record: true });
  await mutate(settled, { invoice_fields: { recurring: true, auto_bill_enabled: true, auto_bill_tries: 3 } });
  result = await run(settled); assert.equal(result.logs.length, 0); assert.equal(result.mails.length, 0);
  await mutate(settled, { invoice_fields: { auto_bill_enabled: false } });
  assert.equal((await run(settled)).logs.length, 0);
  console.log('PASS 009B C9 negativos: fatura avulsa desligada, duas tentativas e R$ 1 não alertam; centavos com auto-bill desligado não alertam');

  for (const [mode, operations] of [[{ amount: 12346 }, ['order_amount_exceeded', 'paid_amount_currency_mismatch']], [{ currency: 'USD' }, ['paid_amount_currency_mismatch']]]) {
    const invoice = await create({}, mode); result = await run(invoice); assert.equal(result.count, 0);
    for (const operation of operations) checkAlert(result, operation);
    result = await run(invoice); assert.equal(result.mails.length, 0);
  }
  console.log('PASS 009B C10 alertas 4/7: valor excedente e moeda divergente sem Payment; log/e-mail uma vez; captura exata sem alerta');
  const external = await create({ record: true });
  await remote(external, { canceled_amount: 1000 });
  // Manual scope also consults completed payments.
  await mutate(external, { intent: { before: 0, target: 0, confirmed: true } });
  result = await run(external); assert.equal(result.payment.refunded, 10); checkAlert(result, 'external_refund_or_chargeback');
  result = await run(external); checkAlert(result, 'external_refund_or_chargeback'); assert.equal(result.payment.refunded, 10); assert.equal(result.mails.length, 0);
  console.log('PASS 009B alerta 5: estorno externo contabilizado uma vez, log/e-mail deduplicados e replay sem novo dinheiro');

  const auth = await create({ record: true });
  const authBefore = (await state(auth)).auth_logs;
  for (const status of [401, 403, 401]) {
    await stubControl('/__charge-get?status=' + status);
    result = await php({ action: 'auth', invoice: auth.id, clock: '2031-01-01 10:00:00' });
  }
  assert.equal(result.auth_logs, authBefore + 1); assert.equal(result.mails.length, 0);
  await stubControl('/__charge-get?status=403');
  result = await php({ action: 'auth', invoice: auth.id, clock: '2031-01-01 11:00:00' });
  assert.equal(result.auth_logs, authBefore + 2); assert.equal(result.mails.length, 1);
  const sameCompany = await create({ record: true });
  await stubControl('/__charge-get?status=401');
  result = await php({ action: 'auth', invoice: sameCompany.id, clock: '2031-01-01 11:00:00' });
  assert.equal(result.auth_logs, authBefore + 2); assert.equal(result.mails.length, 0);
  await stubControl('/__charge-get?status=400');
  result = await php({ action: 'auth', invoice: auth.id, clock: '2031-01-01 12:00:00' });
  assert.equal(result.auth_logs, authBefore + 2); assert.equal(result.mails.length, 0);
  console.log('PASS 009B C10 alerta 8: 401/403 uma vez por empresa/hora, renova na hora seguinte; 400 não alerta');

  const mailRetry = await create({ absent: true });
  await mutate(mailRetry, { invoice_fields: { auto_bill_enabled: true, auto_bill_tries: 3 } });
  result = await run(mailRetry, { fail_mail: true });
  assert.equal(result.logs.filter(l => l.operation === 'auto_bill_exhausted' && l.mail_pending).length, 1);
  result = await run(mailRetry); checkAlert(result, 'auto_bill_exhausted'); assert.equal(result.mails.length, 1);
  result = await run(mailRetry); assert.equal(result.mails.length, 0);
  console.log('PASS 009B entrega: falha do mailer mantém destinatário pendente; próxima conciliação envia sem duplicar log ou e-mail');

  for (const operation of ['webhook_unmatched_order', 'webhook_ambiguous_order', 'webhook_incompatible_attempt', 'webhook_incompatible_balance']) {
    const invoice = await create();
    if (operation === 'webhook_unmatched_order') await remote(invoice, { no_order: true });
    if (operation === 'webhook_ambiguous_order') await remote(invoice, { extra_charge: true });
    if (operation === 'webhook_incompatible_attempt') await mutate(invoice, { attempt_state: 'declined' });
    if (operation === 'webhook_incompatible_balance') await mutate(invoice, { invoice_fields: { balance: 1 } });
    const info = JSON.parse(execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/webhook.php'], { input: JSON.stringify({ invoice: invoice.id }), encoding: 'utf8' }));
    const countBefore = (await state(invoice)).company_alerts.filter(l => l.operation === operation).length;
    const isOrder = operation === 'webhook_ambiguous_order';
    const count = (await stubControl('/__state')).orders;
    for (let replay = 0; replay < 2; replay++) {
      const response = await fetch(`${base}/payment_webhook/${info.company_key}/${info.gateway_id}`, { method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ type: isOrder ? 'order.paid' : 'charge.paid', data: { id: isOrder ? `or_Stub${count}` : invoice.charge } }) });
      assert.equal(response.status, 200);
    }
    result = await state(invoice); assert.equal(result.count, 0);
    const logs = result.company_alerts.filter(l => l.operation === operation);
    assert.equal(logs.length, countBefore + 1); assert(logs.at(-1).emailed_users.length > 0); assert(result.mail_log[operation]);
  }
  console.log('PASS 009B alertas herdados: unmatched_order, ambiguous_order e incompatible_attempt/balance com e-mail e deduplicação após replay HTTP');

  result = await php({ action: 'overlap', invoice: auth.id }); assert.equal(result.exit, 1); assert(result.output.includes('já em andamento'));
  console.log('PASS 009B sobreposição: trava global impede segunda conciliação inclusive por CLI');

  await php({ action: 'members', invoice: auth.id });
  const recipients = await create({ absent: true });
  await mutate(recipients, { invoice_fields: { auto_bill_enabled: true, auto_bill_tries: 3 } });
  result = await run(recipients); checkAlert(result, 'auto_bill_exhausted');
  const addresses = result.mails.flatMap(mail => mail.to);
  assert(addresses.includes('009b-admin@example.test')); assert(!addresses.includes('009b-staff@example.test'));
  assert(!addresses.includes('009b-removed@example.test')); assert.equal(addresses.length, 2);
  assert.equal((await run(recipients)).mails.length, 0);
  console.log('PASS 009B destinatários: proprietário e administrador ativos recebem uma vez; membro comum e vínculo excluído não recebem');

  const race = await create();
  const raceOrders = (await stubControl('/__state')).orders;
  await checkout(race, client); const fields = await paymentFields();
  const running = run(race, { pause: true });
  const deadline = Date.now() + 15000;
  while (!(await state(race)).paused && Date.now() < deadline) await new Promise(resolve => setTimeout(resolve, 150));
  assert((await state(race)).paused);
  const hookState = JSON.parse(execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/webhook.php'], { input: JSON.stringify({ invoice: race.id }), encoding: 'utf8' }));
  const response = await fetch(`${base}/payment_webhook/${hookState.company_key}/${hookState.gateway_id}`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ type: 'charge.paid', data: { id: race.charge } }) });
  assert.equal(response.status, 503);
  const portal = postPayment({ ...fields, pagarmetoken: 'token_Race009B' });
  const automatic = php({ action: 'auto-bill', invoice: race.id, hash: race.hash });
  await php({ action: 'release', invoice: race.id }); paid(await running); await portal; await automatic;
  result = await state(race); assert.equal(result.count, 1); assert.equal(result.balance, 0); assert.equal(result.paid, 123.45); assert.equal((await stubControl('/__state')).orders, raceOrders);
  console.log('PASS 009B concorrência: conciliação × job do cron AutoBill × webhook × portal sob trava da fatura, um Payment e R$ 123,45 uma vez');
}
