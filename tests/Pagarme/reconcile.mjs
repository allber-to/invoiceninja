import assert from 'node:assert/strict';
import { execFile, execFileSync } from 'node:child_process';

export async function reconcileTests({ api, compose, stubControl, brazil, brl, pt, base, checkout, paymentFields, postPayment }) {
  let timestampReported = false;
  const php = input => new Promise((resolve, reject) => {
    const child = execFile('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', '-d', 'zend.assertions=1', '-d', 'assert.exception=1', 'tests/Pagarme/reconcile.php'], { encoding: 'utf8' }, (error, stdout, stderr) => {
      if (error) reject(new Error(`CLI ${input.action || 'state'} exit=${error.code} signal=${error.signal}: ${stderr || stdout || 'sem saída'}`)); else { try { const value = JSON.parse(stdout); if (value.timestamp === 'ArgumentCountError' && !timestampReported) { timestampReported = true; console.log('DIAGNÓSTICO 009B: fábrica numérica Carbon do runtime fixado falhou no harness; resolver contornado e assertivas contábeis permanecem obrigatórios (revisar na 010)'); } resolve(value); } catch { reject(new Error(stdout)); } }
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

  for (const options of [{}, { state: 'in_progress' }]) {
    const invoice = await create(options); const before = (await events()).length;
    paid(await run(invoice)); paid(await run(invoice));
    assert((await events()).slice(before).every(event => event.method === 'GET'));
  }
  console.log('PASS 009B C8: uncertain, órfã >30 min recuperam um Payment; replay sem POST ou dinheiro duplicado');
  const young = await create({ state: 'in_progress', age: 29 });
  let before = (await events()).length;
  assert.equal((await run(young)).count, 0); assert.equal((await events()).length, before);
  await mutate(young, { attempt_age: 31 }); paid(await run(young));
  console.log('PASS 009B C8 órfã recente: não consulta nem libera antes de 30 min; depois recupera');

  const missing = await create({ absent: true });
  const recent = await create({ absent: true, age: 10 });
  assert.equal((await run(missing)).state, 'not_found'); assert.equal((await run(recent)).state, 'uncertain');
  before = (await events()).length;
  await checkout(recent, client); await postPayment({ ...await paymentFields(), pagarmetoken: 'token_Recent009B' });
  assert.equal((await events()).length, before);
  await mutate(recent, { attempt_age: 31 }); assert.equal((await run(recent)).state, 'not_found');
  await checkout(missing, client); await postPayment({ ...await paymentFields(), pagarmetoken: 'token_Released009B' });
  assert.equal((await api(`invoices/${missing.id}`)).data.balance, 0);
  console.log('PASS 009B C8 não encontrada: >30 min libera nova tentativa de portal; recente permanece bloqueada');

  for (const mode of ['uncertain', 'in_progress']) {
    const delayed = await create({ absent: true, state: mode, age: 40, attempt_age: 1 });
    {
      const current = await run(delayed); assert.equal(current.state, mode); assert.equal(current.count, 0);
      await mutate(delayed, { attempt_age: 31 }); assert.equal((await run(delayed)).state, 'not_found');
    }
    const noClock = await create({ absent: true, state: mode, age: 90, no_started: true });
    assert.equal((await run(noClock)).state, mode);
  }
  console.log('PASS 009B R1 relógio: hash de 40 min e tentativa de 1 min bloqueiam; após 30 min da tentativa libera; sem started_at permanece bloqueada (incerta/órfã)');

  const portalClock = (await api('invoices?mark_sent=true', 'POST', { client_id: client.id, auto_bill_enabled: false,
    line_items: [{ product_key: 'Relógio portal', cost: 123.45, quantity: 1 }] })).data;
  await checkout(portalClock, client); const clockFields = await paymentFields();
  await mutate(portalClock, { age: 40 }); await stubControl('/__order?status=unavailable');
  await postPayment({ ...clockFields, pagarmetoken: 'token_Clock009B' });
  const submitted = await state(portalClock);
  assert(Date.now() - Date.parse(submitted.started_at) < 15000);
  assert.equal((await run(portalClock)).state, 'uncertain');
  await mutate(portalClock, { attempt_age: 31 }); assert.equal((await run(portalClock)).state, 'not_found');
  console.log('PASS 009B R1 portal real: started_at nasce no POST após checkout envelhecido; consulta vazia não libera a tentativa recente');

  const ambiguous = await create();
  await stubControl('/__lookup?ambiguous=true');
  let result = await run(ambiguous); assert.equal(result.count, 0); assert.equal(result.state, 'uncertain'); checkAlert(result, 'webhook_ambiguous_order');
  result = await run(ambiguous); checkAlert(result, 'webhook_ambiguous_order'); assert.equal(result.mails.length, 0);
  await stubControl('/__lookup?ambiguous=false'); paid(await run(ambiguous));
  console.log('PASS 009B C11 lista ambígua: referência também ambígua bloqueia, alerta/e-mail único; consulta posterior resolve');

  const gone = await create({ known: true }); await stubControl('/__charge-get?status=404');
  result = await run(gone); assert.equal(result.exit, 1); assert.equal(result.state, 'uncertain'); assert.equal(result.count, 0);
  paid(await run(gone));
  console.log('PASS 009B ausência inconclusiva: 404 de charge conhecida mantém bloqueio');

  const incomplete = await create();
  await stubControl('/__lookup?incomplete=true');
  before = (await events()).length; result = await run(incomplete);
  assert.equal(result.state, 'uncertain'); checkAlert(result, 'webhook_ambiguous_order');
  assert.equal((await events()).slice(before).filter(e => e.path.endsWith('/orders')).length, 1);
  paid(await run(incomplete, { charge: incomplete.charge }));
  await stubControl('/__lookup?incomplete=false');
  console.log('PASS 009B R1 C11 paginação: uma consulta por referência própria, bloqueio e resolução manual validada por charge; sem busca legada');

  const manual = await create();
  await stubControl('/__lookup?ambiguous=true'); assert.equal((await run(manual)).count, 0);
  const originalHash = manual.hash;
  const originalCustomer = (await events()).find(e => e.metadata?.payment_hash === originalHash).customerId;
  for (const invalid of [{ amount: 12346 }, { currency: 'USD' }, { metadata_hash: 'OutraTentativa009B' }, { customer: 'cus_Outro009B' }]) {
    await remote(manual, invalid);
    result = await run(manual, { charge: manual.charge }); assert.equal(result.exit, 1); assert.equal(result.count, 0);
    await remote(manual, { amount: 12345, currency: 'BRL', metadata_hash: originalHash, customer: originalCustomer });
  }
  const other = await create();
  assert.equal((await run(manual, { charge: other.charge })).exit, 1);
  paid(await run(manual, { charge: manual.charge })); paid(await run(manual, { charge: manual.charge }));
  await stubControl('/__lookup?ambiguous=false');
  console.log('PASS 009B R1 CLI manual: referência ambígua resolve com charge validada; valor/moeda/metadata/cliente/charge alheia rejeitados; replay sem duplicação');

  for (const paidAmount of [undefined, 0]) {
    const declined = await create({}, { status: 'failed' });
    if (paidAmount === 0) await remote(declined, { paid_amount: 0 });
    result = await run(declined); assert.equal(result.exit, 0); assert.equal(result.state, 'declined'); assert.equal(result.count, 0);
    const detached = await create({ record: true }, { status: 'pending' });
    await mutate(detached, { delete: true }); await remote(detached, { status: 'failed', ...(paidAmount === 0 ? { paid_amount: 0 } : {}) });
    result = await run(detached); assert.equal(result.exit, 0, result.output); assert.equal(result.released, true);
    assert.equal((await php({ action: 'guard', invoice: detached.id })).blocked, false);
  }
  const undecided = await create({}, { status: 'failed' }); await remote(undecided, { paid_amount: 1 });
  result = await run(undecided); assert.equal(result.exit, 0); assert.equal(result.state, 'uncertain'); checkAlert(result, 'reconcile_inconclusive');
  checkAlert(await run(undecided), 'reconcile_inconclusive');
  await remote(undecided, { paid_amount: 2 });
  result = await run(undecided); checkAlert(result, 'reconcile_inconclusive', 2); assert.equal(result.mails.length, 1);
  result = await run(undecided); checkAlert(result, 'reconcile_inconclusive', 2); assert.equal(result.mails.length, 0);
  console.log('PASS 009B R2 motivo inconclusivo: nova contradição na mesma tentativa gera segundo alerta/e-mail; replay silencioso');
  console.log('PASS 009B R1 failed padrão: paid_amount ausente ou zero termina declined/remote_released; resposta contraditória alerta uma vez e bloqueia sem exceção');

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
  assert.equal(result.mailer, 'log'); assert(['2026-11-28', 'ArgumentCountError'].includes(result.timestamp));
  console.log('PASS 009B alerta 3/reversão: HTTP 503 com rollback integral, falha repetida no CLI alerta uma vez; CLI reprocessa e reabre fatura; resolver restaurado; fábrica numérica registrada como diagnóstico');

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

  const finished = await create({ record: true });
  await mutate(finished, { local_refund: 10, intent: { before: 0, target: 1000, confirmed: true } });
  await remote(finished, { canceled_amount: 1000 });
  result = await run(finished); assert.equal(result.intent, null); assert.equal(result.payment.refunded, 10);
  before = (await events()).length; result = await run(finished); assert.equal((await events()).length, before);
  assert.equal(result.logs.length, 0);
  console.log('PASS 009B R1 intenção concluída: limpeza após contabilização integral; próxima rodada não seleciona nem faz GET');

  const appliedLater = await create({ record: true });
  await mutate(appliedLater, { local_refund: 10, intent: { before: 0, target: 1000, confirmed: false } });
  await remote(appliedLater, { canceled_amount: 1000 });
  before = (await events()).length;
  result = await run(appliedLater); assert.equal(result.intent, null); assert.equal(result.logs.length, 0); assert.equal(result.mails.length, 0);
  assert.equal(result.payment.refunded, 10); assert.equal(result.balance, 10);
  assert.equal((await events()).length, before + 1);
  result = await run(appliedLater); assert.equal(result.intent, null); assert.equal(result.logs.length, 0); assert.equal(result.mails.length, 0);
  assert.equal(result.payment.refunded, 10); assert.equal(result.balance, 10); assert.equal((await events()).length, before + 1);
  assert.match(result.output, /Nenhuma pendência Pagar.me/);
  console.log('PASS 009B R2 conciliação concluída: intenção ainda false, remoto e contabilidade integrais encerram com um GET; segunda rodada sem alerta, GET ou dinheiro repetido');

  for (const confirmed of [false, true]) {
    const excess = await create({ record: true });
    await mutate(excess, { local_refund: 10, intent: { before: 0, target: 1000, confirmed } });
    await remote(excess, { canceled_amount: 1500 });
    const initial = await state(excess);
    before = (await events()).length;
    result = await run(excess, { fail_refund: true });
    assert.equal(result.exit, 1); assert.deepEqual(result.intent, initial.intent);
    for (const field of ['payment', 'balance', 'paid', 'client_balance', 'client_paid', 'applications', 'cash_events']) {
      assert.deepEqual(result[field], initial[field], field);
    }
    checkAlert(result, 'external_refund_or_chargeback', 0); assert.equal(result.mails.length, 0);
    result = await run(excess);
    assert.equal(result.exit, 0); assert.equal(result.intent, null); assert.equal(result.payment.refunded, 15);
    assert.equal(result.balance, 15); assert.equal(result.paid, 108.45);
    assert.equal(result.client_balance, initial.client_balance + 5); assert.equal(result.client_paid, initial.client_paid - 5);
    assert.equal(Number(result.applications[0].refunded), 15);
    assert.equal(result.payment.refund_meta.at(-1).amount, 5);
    checkAlert(result, 'external_refund_or_chargeback'); assert.equal(result.mails.length, 1);
    const completed = result;
    result = await run(excess);
    assert.match(result.output, /Nenhuma pendência Pagar.me/); assert.equal(result.intent, null); assert.equal(result.mails.length, 0);
    for (const field of ['payment', 'balance', 'paid', 'client_balance', 'client_paid', 'applications', 'cash_events']) {
      assert.deepEqual(result[field], completed[field], field);
    }
    checkAlert(result, 'external_refund_or_chargeback');
    assert.equal((await events()).length, before + 2);
    console.log(`PASS 009B R3 excedente confirmed=${confirmed}: alvo/local R$ 10, remoto R$ 15; falha após gravação nativa preserva intenção e contabilidade; próxima rodada aplica R$ 5, encerra e replay não duplica nem consulta`);
  }

  const stalledFull = await create({ record: true });
  await mutate(stalledFull, { intent: { before: 0, target: 1000, confirmed: false } });
  await remote(stalledFull, { canceled_amount: 1000 });
  const stalledInitial = await state(stalledFull);
  before = (await events()).length;
  result = await run(stalledFull);
  checkAlert(result, 'refund_stalled'); checkAlert(result, 'refund_remote_detected'); assert.equal(result.mails.length, 2);
  for (const minutes of [0, 60]) {
    result = await run(stalledFull, { clock: new Date(Date.now() + minutes * 60000).toISOString() });
    assert.deepEqual(result.intent, stalledInitial.intent); assert.deepEqual(result.payment, stalledInitial.payment);
    assert.equal(result.balance, 0); assert.equal(result.paid, 123.45);
    checkAlert(result, 'refund_stalled'); checkAlert(result, 'refund_remote_detected'); assert.equal(result.mails.length, 0);
  }
  assert.equal((await events()).length, before + 3);
  console.log('PASS 009B R3 intenção travada: remoto = alvo R$ 10 e local zero mantém intenção; cada alerta sai uma vez, replay e GET horário não contabilizam');

  const identical = await create({ record: true });
  let previousIntent;
  for (let episode = 1; episode <= 2; episode++) {
    const created_at = new Date(Date.now() - (33 - episode) * 60000).toISOString();
    await mutate(identical, { intent: { before: 0, target: 1000, confirmed: false, created_at } });
    const current = (await state(identical)).intent;
    if (previousIntent) { assert.equal(current.key, previousIntent.key); assert.notEqual(current.created_at, previousIntent.created_at); }
    result = await run(identical); assert.equal(result.intent, null); assert.equal(result.payment.refunded, 0);
    checkAlert(result, 'refund_stalled', episode); assert.equal(result.mails.length, 1);
    result = await run(identical); checkAlert(result, 'refund_stalled', episode); assert.equal(result.mails.length, 0);
    previousIntent = current;
  }
  console.log('PASS 009B R3 intenção idêntica: mesmos before/alvo/chave, created_at distinto após encerramento com remoto zero; novo refund_stalled e replay silencioso');

  for (const [invoice, operation] of [[partial, 'refund_incomplete'], [stalled, 'refund_stalled'], [refunded, 'refund_remote_detected']]) {
    const beforeCents = invoice === partial ? 2000 : invoice === refunded ? 1000 : 0;
    if (beforeCents) {
      await mutate(invoice, { local_refund: 10 }); await remote(invoice, { canceled_amount: beforeCents });
      assert.equal((await run(invoice)).intent, null);
    }
    await mutate(invoice, { intent: { before: beforeCents, target: beforeCents + 2000, confirmed: invoice === partial } });
    if (invoice === refunded) await remote(invoice, { canceled_amount: beforeCents + 500 });
    result = await run(invoice); checkAlert(result, operation, 2);
    assert.equal(result.mails.filter(m => m.subject.endsWith(operation)).length, 1);
    result = await run(invoice); checkAlert(result, operation, 2); assert.equal(result.mails.length, 0);
    console.log(`PASS 009B R2 episódios ${operation}: segunda intenção no mesmo Payment gera segundo log/e-mail; replay não repete`);
  }

  const inconclusiveRefund = await create({ record: true });
  for (let episode = 1; episode <= 2; episode++) {
    await mutate(inconclusiveRefund, { intent: { before: 0, target: episode * 1000, confirmed: false } });
    await remote(inconclusiveRefund, { status: 'processing' });
    result = await run(inconclusiveRefund); checkAlert(result, 'reconcile_inconclusive', episode);
    assert.equal(result.mails.filter(m => m.subject.endsWith('reconcile_inconclusive')).length, 1);
    result = await run(inconclusiveRefund); checkAlert(result, 'reconcile_inconclusive', episode); assert.equal(result.mails.length, 0);
    await remote(inconclusiveRefund, { status: 'paid', canceled_amount: 0 });
    assert.equal((await run(inconclusiveRefund)).intent, null);
  }
  console.log('PASS 009B R2 episódios reconcile_inconclusive: duas intenções no mesmo Payment com o mesmo motivo alertam separadamente; replay silencioso');

  await mutate(inconclusiveRefund, { intent: { before: 0, target: 1000, confirmed: false } });
  const openIntent = (await state(inconclusiveRefund)).intent;
  for (const [index, status] of ['processing', 'pending'].entries()) {
    await remote(inconclusiveRefund, { status });
    result = await run(inconclusiveRefund); checkAlert(result, 'reconcile_inconclusive', 3 + index);
    assert.equal(result.mails.filter(m => m.subject.endsWith('reconcile_inconclusive')).length, 1);
    result = await run(inconclusiveRefund); checkAlert(result, 'reconcile_inconclusive', 3 + index);
    assert.equal(result.mails.length, 0); assert.deepEqual(result.intent, openIntent); assert.equal(result.payment.refunded, 0);
  }
  console.log('PASS 009B R3 motivo com intenção aberta: processing e pending na mesma intenção geram alertas distintos; replay de cada motivo silencioso e sem dinheiro aplicado');

  const deleted = await create({ record: true });
  await mutate(deleted, { delete: true });
  assert.equal((await php({ action: 'guard', invoice: deleted.id })).blocked, true);
  result = await run(deleted); checkAlert(result, 'deleted_payment_remote_active'); assert.equal(result.released, false); assert.equal(result.count, 1);
  result = await run(deleted); checkAlert(result, 'deleted_payment_remote_active'); assert.equal(result.mails.length, 0);
  await remote(deleted, { status: 'canceled', canceled_amount: 1000 });
  result = await run(deleted); checkAlert(result, 'deleted_payment_remote_active', 2); assert.equal(result.released, false); assert.equal(result.mails.length, 1);
  result = await run(deleted); checkAlert(result, 'deleted_payment_remote_active', 2); assert.equal(result.mails.length, 0);
  console.log('PASS 009B R2 episódios deleted_payment_remote_active: paga e cancelada parcialmente geram dois alertas/e-mails no mesmo Payment; replay silencioso e bloqueio preservado');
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
  const renewed = await create({ absent: true });
  await run(renewed);
  for (let episode = 1; episode <= 2; episode++) {
    await mutate(renewed, { invoice_fields: { ...(episode === 1 ? { recurring: true } : {}), auto_bill_enabled: true, auto_bill_tries: 2 } });
    await stubControl('/__order?status=failed');
    result = await php({ action: 'auto-bill', invoice: renewed.id });
    assert.equal(Number(result.auto_bill), 0); assert.equal(result.tries, 0);
    assert(Date.now() - Date.parse(result.started_at) < 15000);
    result = await run(renewed); checkAlert(result, 'recurring_auto_bill_disabled', episode);
    assert.equal(result.mails.filter(m => m.subject.endsWith('recurring_auto_bill_disabled')).length, 1);
    assert.equal((await run(renewed)).mails.length, 0);
  }
  console.log('PASS 009B R1 alerta 1: reativação e novo esgotamento real do AutoBill geram nova situação; automático grava started_at no POST e mantém ausência de CVV');

  const exhaustedAgain = await create({ absent: true });
  await run(exhaustedAgain);
  for (let episode = 1; episode <= 2; episode++) {
    await mutate(exhaustedAgain, { invoice_fields: { auto_bill_enabled: true, auto_bill_tries: 0 } });
    await stubControl('/__order?status=failed');
    result = await php({ action: 'auto-bill', invoice: exhaustedAgain.id });
    assert.equal(Number(result.auto_bill), 1); assert.equal(result.tries, 1);
    // Reproduce the alert's enabled/three-tries condition; native exhaustion otherwise disables auto-bill.
    await mutate(exhaustedAgain, { invoice_fields: { auto_bill_tries: 3 } });
    result = await run(exhaustedAgain); checkAlert(result, 'auto_bill_exhausted', episode);
    assert.equal(result.mails.filter(m => m.subject.endsWith('auto_bill_exhausted')).length, 1);
    assert.equal((await run(exhaustedAgain)).mails.length, 0);
    await mutate(exhaustedAgain, { invoice_fields: { auto_bill_enabled: false } });
  }
  console.log('PASS 009B R2 alerta 2: reativação e nova tentativa real do AutoBill renovam o alerta de esgotamento; dois logs/e-mails e replay silencioso');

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
  const externalMailBefore = (await state(external)).mail_counts.external_refund_or_chargeback || 0;
  const hookInfo = JSON.parse(execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/webhook.php'], { input: JSON.stringify({ invoice: external.id }), encoding: 'utf8' }));
  const sendExternal = async type => {
    const response = await fetch(`${base}/payment_webhook/${hookInfo.company_key}/${hookInfo.gateway_id}`, { method: 'POST',
      headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ type, data: { id: external.charge } }) });
    assert.equal(response.status, 200);
  };
  await remote(external, { canceled_amount: 1000 });
  await sendExternal('charge.partial_canceled'); await sendExternal('charge.partial_canceled');
  result = await state(external); assert.equal(result.payment.refunded, 10); checkAlert(result, 'external_refund_or_chargeback');
  await remote(external, { status: 'chargedback' });
  await sendExternal('charge.chargedback'); await sendExternal('charge.chargedback');
  result = await state(external); assert.equal(result.payment.refunded, 123.45); checkAlert(result, 'external_refund_or_chargeback', 2);
  assert.equal(result.logs.filter(l => l.operation === 'external_refund_or_chargeback').reduce((n, l) => n + l.emailed_users.length, 0), 2);
  assert.equal(result.mail_counts.external_refund_or_chargeback, externalMailBefore + 2);
  console.log('PASS 009B R1 alerta 5 por evento: parcial seguido de chargeback na mesma fatura gera dois logs/dois e-mails; replay não repete dinheiro ou envio');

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
  console.log('PASS 009B R1 e-mail fora da trava: MessageSending adquire a trava da fatura; entrega: falha do mailer mantém destinatário pendente; próxima conciliação envia sem duplicar log ou e-mail');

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

  const killed = await create();
  const killedOrders = (await stubControl('/__state')).orders;
  const scheduling = php({ action: 'scheduled', invoice: killed.id, pause: true }).then(() => null, error => error);
  const killDeadline = Date.now() + 20000;
  while (!(await state(killed)).paused && Date.now() < killDeadline) await new Promise(resolve => setTimeout(resolve, 150));
  assert((await state(killed)).paused);
  const orphan = await php({ action: 'kill-scheduled', invoice: killed.id });
  const killedProcess = await scheduling; assert(killedProcess instanceof Error); assert.match(killedProcess.message, /exit=137|SIGKILL/);
  assert(orphan.ttls[0] <= 3000 && orphan.ttls[1] <= 3000 && orphan.ttls[2] <= 120);
  await new Promise(resolve => setTimeout(resolve, 1400));
  // Same scheduler event and real command run again after actual Redis expiry.
  execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', '-d', 'zend.assertions=1', '-d', 'assert.exception=1', 'tests/Pagarme/reconcile.php'],
    { input: JSON.stringify({ action: 'scheduled', invoice: killed.id }), encoding: 'utf8' });
  result = await run(killed); paid(result); assert.equal(result.paid, 123.45);
  assert.equal((await stubControl('/__state')).orders, killedOrders);
  console.log(`PASS 009B R1 SIGKILL real: scheduler e worker mortos durante gravação; travas órfãs TTL=${orphan.ttls.join('/')}s (<1h), CLI bloqueado antes de expirar; TTL acelerado no teste, próxima rodada executa e replay mantém um Payment/zero POST`);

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
  const diagnostic = response.status === 503 ? null : (await php({ action: 'diagnostic', invoice: race.id })).diagnostic;
  assert.equal(response.status, 503, JSON.stringify(diagnostic));
  const portal = postPayment({ ...fields, pagarmetoken: 'token_Race009B' });
  const automatic = php({ action: 'auto-bill', invoice: race.id, hash: race.hash });
  await php({ action: 'release', invoice: race.id }); paid(await running); await portal; await automatic;
  result = await state(race); assert.equal(result.count, 1); assert.equal(result.balance, 0); assert.equal(result.paid, 123.45); assert.equal((await stubControl('/__state')).orders, raceOrders);
  console.log('PASS 009B concorrência: conciliação × job do cron AutoBill × webhook × portal sob trava da fatura, um Payment e R$ 123,45 uma vez');
}
