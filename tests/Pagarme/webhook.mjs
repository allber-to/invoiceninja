import assert from 'node:assert/strict';
import { refundBrowserTest } from './refund-browser.mjs';
import { execFileSync } from 'node:child_process';

export async function webhookTests({ browser, api, apiToken, base, compose, stubControl, brazil, brl, pt, checkout, paymentFields, postPayment }) {
  const php = input => JSON.parse(execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/webhook.php'], {
    input: JSON.stringify(input), encoding: 'utf8',
  }));
  const reconcile = (invoice, extra = {}) => JSON.parse(execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', '-d', 'zend.assertions=1', '-d', 'assert.exception=1', 'tests/Pagarme/reconcile.php'], {
    input: JSON.stringify({ invoice: invoice.id, ...extra }), encoding: 'utf8',
  }));
  const client = (await api('clients', 'POST', {
    name: 'Story009A', id_number: '643.582.197-64', country_id: String(brazil.id),
    address1: '100, Rua Teste', city: 'São Paulo', state: 'SP', postal_code: '01001-000',
    contacts: [{ first_name: 'Webhook', email: 'story009a@example.test' }],
    settings: { currency_id: String(brl.id), language_id: String(pt.id), client_online_payment_notification: false,
      auto_bill: 'off', use_credits_payment: 'off', use_unapplied_payment: 'off' },
  })).data;
  const state = invoice => php({ invoice: invoice.id, hash: invoice.hash });
  const remote = (invoice, fields) => stubControl('/__charge?' + new URLSearchParams({ id: invoice.charge, ...fields }));
  const events = async () => (await stubControl('/__state')).events;
  const create = async (mode = {}) => {
    const invoice = (await api('invoices?mark_sent=true', 'POST', {
      client_id: client.id, auto_bill_enabled: false, line_items: [{ product_key: 'Story 009A', cost: 123.45, quantity: 1 }],
    })).data;
    await checkout(invoice, client);
    await stubControl('/__order?' + new URLSearchParams(mode));
    await postPayment({ ...await paymentFields(), pagarmetoken: 'token_Story009A' });
    const count = (await stubControl('/__state')).orders;
    invoice.charge = `ch_Stub${count}`; invoice.order = `or_Stub${count}`;
    return invoice;
  };
  const post = async (path, body, auth = false, instrument = false) => {
    const response = await fetch(base + path, { method: 'POST', signal: AbortSignal.timeout(30000),
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-React': 'true', ...(auth ? { 'X-Api-Token': apiToken } : {}), ...(instrument ? { 'X-Pagarme-Test': '1' } : {}) },
      body: JSON.stringify(body) });
    const text = await response.text();
    assert(!text.includes('RAW_WEBHOOK_009A') && !text.includes('Untrusted refund failure'));
    return { status: response.status, text };
  };
  const webhook = async (invoice, type = 'charge.paid', extra = {}, instrument = false) => {
    const local = state(invoice);
    const data = type === 'chargeback.received' ? { charge_id: invoice.charge }
      : { id: type.startsWith('order.') ? invoice.order : invoice.charge };
    return post(`/payment_webhook/${local.company_key}/${local.gateway_id}`, {
      type, data: { ...data, amount: 1, status: 'paid', currency: 'USD', marker: 'RAW_WEBHOOK_009A', ...extra },
    }, false, instrument);
  };
  // Exact URL/body shape submitted by React Refund.tsx.
  const refund = (invoice, amount, instrument = false) => post('/api/v1/payments/refund?&email_receipt=false&gateway_refund=true', {
    id: state(invoice).payment.id, invoices: [{ invoice_id: invoice.id, amount, id: '' }],
    date: new Date().toISOString().slice(0, 10),
  }, true, instrument);
  const safeError = result => {
    assert.equal(result.status, 422);
    const message = 'Não foi possível confirmar o estorno na Pagar.me. Aguarde a confirmação antes de tentar novamente.';
    assert.deepEqual(JSON.parse(result.text), { message: 'The given data was invalid.', errors: { invoices: [message] } });
  };

  const pending = await create({ status: 'pending' });
  assert.equal(state(pending).payment.status, 1);
  let before = (await events()).length;
  assert.equal((await webhook(pending, 'unknown.event')).status, 200);
  assert.equal((await webhook(pending, 'charge.paid', { id: '../../credentials' })).status, 200);
  assert.equal((await events()).length, before);
  assert.equal((await webhook(pending)).status, 200);
  assert.equal(state(pending).payment.status, 1);
  await stubControl('/__charge-get?status=503');
  assert.equal((await webhook(pending)).status, 503);
  assert.equal(state(pending).payment.status, 1);
  assert.equal((await webhook(pending, 'charge.paid', { id: 'ch_NotFound009A' })).status, 200);
  console.log('PASS 009A C1: status/valor/moeda forjados não alteram PENDING; desconhecido e ID inválido sem API; GET 503 sem efeito e 404 ignorado; resposta sem corpo refletido');

  const eventNames = ['order.paid', 'order.payment_failed', 'order.canceled', 'charge.paid', 'charge.payment_failed',
    'charge.pending', 'charge.processing', 'charge.refunded', 'charge.partial_canceled', 'charge.chargedback', 'chargeback.received',
    'charge.antifraud_approved', 'charge.antifraud_reproved', 'charge.antifraud_manual', 'charge.antifraud_pending'];
  const statics = await api('statics');
  assert.deepEqual((statics.data || statics).gateways.find(g => String(g.id) === '9001').options['1'].webhooks, eventNames);
  for (const event of eventNames) {
    before = (await events()).length;
    assert.equal((await webhook(pending, event)).status, 200, event);
    const calls = (await events()).slice(before);
    assert(calls.some(call => call.method === 'GET' && call.path.endsWith('/' + pending.charge)), event);
    assert.equal(state(pending).payment.status, 1, event);
  }
  console.log('PASS 009A eventos: os 15 nomes oficiais registrados consultam a charge; nenhum nome substitui o estado remoto, inclusive antifraude e os dois chargebacks');

  await remote(pending, { status: 'paid', paid_amount: 12345 });
  assert.equal((await webhook(pending, 'charge.antifraud_approved')).status, 200);
  assert.equal((await webhook(pending)).status, 200);
  assert.equal(state(pending).payment.status, 4); assert.equal(state(pending).balance, 0); assert.equal(state(pending).payment_count, 1);
  for (const [status, event] of [['failed', 'charge.antifraud_reproved'], ['canceled', 'order.canceled'], ['failed', 'charge.payment_failed']]) {
    const invoice = await create({ status: 'processing' });
    await api(`invoices/${invoice.id}`, 'PUT', { auto_bill_enabled: true });
    assert.equal(state(invoice).auto_bill, true);
    await remote(invoice, { status });
    assert.equal((await webhook(invoice, event)).status, 200, JSON.stringify(state(invoice).failures));
    assert.equal((await webhook(invoice, event)).status, 200);
    const local = state(invoice);
    assert.equal(local.payment.status, 3); assert.equal(local.payment.deleted, true);
    assert.equal(local.status, 2); assert.equal(local.balance, 123.45); assert.equal(local.auto_bill, false);
    assert.equal(local.logs.filter(log => log.operation === 'pending_reversed').length, 1);
  }
  console.log('PASS 009A C3: aprovação conclui PENDING uma vez; reprovação/falha/cancelamento excluem pelo serviço nativo, marcam FAILED, reabrem a fatura, desligam auto-bill e gravam um log 9001');

  const recovered = await create({ disconnect: 1 });
  assert.equal(state(recovered).payment, null);
  const raced = await Promise.all([webhook(recovered), webhook(recovered)]);
  assert(raced.every(response => [200, 503].includes(response.status)));
  assert.equal((await webhook(recovered)).status, 200);
  let local = state(recovered);
  assert.equal(local.payment_count, 1); assert.equal(local.payment.amount, 123.45); assert.equal(local.balance, 0);
  assert.equal(local.attempt.state, 'recorded');
  const posts = (await events()).filter(e => e.method === 'POST' && e.path.endsWith('/orders'));
  assert.equal(posts.filter(e => e.metadata.payment_hash === local.hash).length, 1);
  console.log('PASS 009A C2/C7: captura após desconexão sem Payment recuperada pela metadata; webhooks concorrentes e replay produzem um Payment, saldo zero e nenhum novo POST de cobrança');

  for (const change of [{ paid_amount: 12344 }, { paid_amount: 12346 }, { currency: 'USD' }]) {
    const invoice = await create({ disconnect: 1 });
    await remote(invoice, change);
    assert.equal((await webhook(invoice)).status, 200);
    local = state(invoice);
    assert.equal(local.payment, null); assert.equal(local.balance, 123.45);
    assert(local.logs.some(log => log.operation === 'paid_amount_currency_mismatch'));
  }
  for (const attempt of ['declined', 'recorded', 'not_started']) {
    const invoice = await create({ disconnect: 1 });
    php({ action: 'attempt', invoice: invoice.id, state: attempt });
    assert.equal((await webhook(invoice)).status, 200);
    assert.equal(state(invoice).payment, null); assert.equal(state(invoice).balance, 123.45);
  }
  const foreign = await create({ disconnect: 1 });
  await remote(foreign, { customer: 'cus_Foreign009A' });
  assert.equal((await webhook(foreign)).status, 200); assert.equal(state(foreign).payment, null);
  const unrelated = await create({ disconnect: 1 });
  await remote(unrelated, { no_order: 1 });
  assert.equal((await webhook(unrelated)).status, 200); assert.equal(state(unrelated).payment, null);
  console.log('PASS 009A C7: valor menor/maior e moeda divergente não aplicam e geram alerta 4; tentativa incompatível e cliente remoto diferente também bloqueiam');

  const panel = await create();
  assert.equal((await refund(panel, 20)).status, 200);
  local = state(panel); assert.equal(local.payment.refunded, 20); assert.equal(local.payment.status, 5); assert.equal(local.balance, 20);
  before = (await events()).filter(e => e.method === 'DELETE').length;
  assert.equal((await webhook(panel, 'charge.partial_canceled')).status, 200);
  assert.equal(state(panel).payment.refunded, 20); assert.equal(state(panel).balance, 20);
  assert.equal((await refund(panel, 103.45)).status, 200);
  assert.equal((await webhook(panel, 'charge.refunded')).status, 200);
  local = state(panel); assert.equal(local.payment.refunded, 123.45); assert.equal(local.payment.status, 6); assert.equal(local.balance, 123.45);
  assert.equal((await events()).filter(e => e.method === 'DELETE').length, before + 1);
  assert(!local.logs.some(log => log.operation === 'external_refund_or_chargeback'));
  console.log('PASS 009A C4/C6: painel estorna parcial e restante total por DELETE; webhook do mesmo estorno não altera valor, saldo ou contador e não gera alerta externo');

  for (const mode of [{ status: 422 }, { status: 503 }, { unconfirmed: 1 }]) {
    const invoice = await create();
    await stubControl('/__refund?' + new URLSearchParams(mode));
    safeError(await refund(invoice, 10));
    local = state(invoice); assert.equal(local.payment.refunded, 0); assert.equal(local.payment.status, 4); assert.equal(local.balance, 0);
    if (mode.status === 422) {
      assert.equal((await refund(invoice, 15)).status, 200);
      assert.equal(state(invoice).payment.refunded, 15);
    }
  }
  console.log('PASS 009A C4 erro: HTTP 422/503 e resposta sem confirmação respondem 422 com mensagem segura no campo invoices do React; pagamento e fatura permanecem sem estorno');

  for (const unconfirmed of [false, true]) {
    const invoice = await create();
    await stubControl('/__refund?timeout=1' + (unconfirmed ? '&unconfirmed=1' : ''));
    before = (await events()).length;
    const result = await refund(invoice, 10);
    if (unconfirmed) safeError(result); else assert.equal(result.status, 200);
    let calls = (await events()).slice(before);
    assert.deepEqual(calls.map(call => call.method), ['GET', 'DELETE', 'GET']);
    assert.equal(state(invoice).payment.refunded, unconfirmed ? 0 : 10);
    if (unconfirmed) {
      const intent = state(invoice).refund_intent;
      assert.equal((await refund(invoice, 10)).status, 200);
      assert.equal(state(invoice).refund_intent.created_at, intent.created_at);
      calls = (await events()).slice(before).filter(call => call.method === 'DELETE');
      assert.equal(calls.length, 2); assert.equal(calls[0].idempotencyKey, calls[1].idempotencyKey);
    }
    assert.equal((await webhook(invoice, 'charge.refunded')).status, 200);
    assert.equal(state(invoice).payment.refunded, 10); assert.equal(state(invoice).balance, 10);
  }
  console.log('PASS 009A C5: timeout real de 20 s consulta GET; só confirma com canceled_amount correto; sem confirmação não aplica e repetição usa a mesma Idempotency-Key');

  const external = await create();
  await remote(external, { canceled_amount: 5000 });
  assert.equal((await webhook(external, 'charge.refunded')).status, 200);
  assert.equal((await webhook(external, 'charge.refunded')).status, 200);
  local = state(external); assert.equal(local.payment.refunded, 50); assert.equal(local.balance, 50);
  assert.equal(local.logs.filter(log => log.operation === 'external_refund_or_chargeback').length, 1);
  assert(local.payment.refund_meta.every(meta => meta.via_webhook === true));
  await remote(external, { status: 'canceled', canceled_amount: 12345 });
  assert.equal((await webhook(external, 'order.canceled')).status, 200);
  assert.equal(state(external).payment.refunded, 123.45); assert.equal(state(external).balance, 123.45);
  const recoveredRefund = await create({ disconnect: 1 });
  await remote(recoveredRefund, { canceled_amount: 2000 });
  assert.equal((await webhook(recoveredRefund, 'charge.refunded')).status, 200);
  assert.equal(state(recoveredRefund).payment_count, 1);
  assert.equal(state(recoveredRefund).payment.refunded, 20); assert.equal(state(recoveredRefund).balance, 20);
  for (const event of ['charge.chargedback', 'chargeback.received']) {
    const invoice = await create();
    await remote(invoice, { status: 'chargedback' });
    assert.equal((await webhook(invoice, event)).status, 200);
    assert.equal((await webhook(invoice, event, event === 'chargeback.received' ? { charge_id: undefined, charge: { id: invoice.charge } } : {})).status, 200);
    local = state(invoice); assert.equal(local.payment.refunded, 123.45); assert.equal(local.balance, 123.45); assert.equal(local.payment.status, 6);
    assert.equal(local.logs.filter(log => log.operation === 'external_refund_or_chargeback').length, 1);
  }
  console.log('PASS 009A C6: estorno externo parcial/total e ambos os eventos de chargeback refletem apenas o delta via refundPayment/via_webhook e geram alerta 5 sem duplicação');

  const gap = await create();
  php({ action: 'refund-gap', invoice: gap.id });
  assert.equal((await webhook(gap, 'charge.refunded')).status, 503);
  assert.equal((await refund(gap, 10)).status, 422);
  assert.equal(state(gap).payment.refunded, 0);
  php({ action: 'finish-gap', invoice: gap.id });
  assert.equal((await webhook(gap, 'charge.refunded')).status, 200);
  assert.equal(state(gap).payment.refunded, 10); assert.equal(state(gap).balance, 10);
  assert.equal(state(gap).refund_intent, null);
  console.log('PASS 009A concorrência: webhook e outro estorno bloqueados entre confirmação remota e gravação nativa; depois da gravação, replay sem dupla contagem');

  const changed = await create();
  await stubControl('/__refund?unconfirmed=1');
  assert.equal((await refund(changed, 10)).status, 422);
  await remote(changed, { canceled_amount: 500 });
  assert.equal((await webhook(changed, 'charge.refunded')).status, 200);
  assert.equal(state(changed).payment.refunded, 5);
  assert.equal(state(changed).refund_intent.target, 1000);
  assert.equal(state(changed).logs.filter(log => log.operation === 'external_refund_or_chargeback').length, 1);
  before = (await events()).length;
  assert.equal((await refund(changed, 5)).status, 422);
  assert.equal((await events()).length, before);
  await remote(changed, { canceled_amount: 1000 });
  assert.equal((await webhook(changed, 'charge.refunded')).status, 200);
  assert.equal(state(changed).payment.refunded, 10); assert.equal(state(changed).balance, 10);
  assert.equal(state(changed).refund_intent, null);
  assert.equal(state(changed).logs.filter(log => log.operation === 'external_refund_or_chargeback').length, 1);
  console.log('PASS 009A estorno incerto: devolução externa intermediária não autoriza nova chave para o mesmo total; nenhuma segunda chamada DELETE e aplicação apenas do delta confirmado');

  const confirmedLater = await create();
  await stubControl('/__refund?unconfirmed=1');
  safeError(await refund(confirmedLater, 10));
  assert.equal(state(confirmedLater).refund_intent.confirmed, false);
  assert.equal(state(confirmedLater).payment.refunded, 0);
  await remote(confirmedLater, { canceled_amount: 1000 });
  assert.equal((await webhook(confirmedLater, 'charge.refunded')).status, 200);
  local = state(confirmedLater);
  assert.equal(local.balance, 10); assert.equal(local.payment.refunded, 10);
  assert(!local.logs.some(log => log.operation === 'external_refund_or_chargeback'));
  assert.equal(local.refund_intent, null);
  before = (await events()).length;
  for (const minutes of [31, 91]) {
    const reconciled = reconcile(confirmedLater, { action: 'run', clock: new Date(Date.now() + minutes * 60000).toISOString() });
    assert.equal(reconciled.exit, 0); assert.equal(reconciled.intent, null);
    assert.match(reconciled.output, /Nenhuma pendência Pagar.me/);
    assert.equal(reconciled.logs.length, 0); assert.equal(reconciled.mails.length, 0);
    const after = state(confirmedLater);
    for (const field of ['balance', 'paid_to_date', 'client_balance', 'client_paid', 'payment', 'applications', 'cash_events']) {
      assert.deepEqual(after[field], local[field], field);
    }
  }
  assert.equal((await events()).length, before);
  console.log('PASS 009B R2 intenção tardia: webhook confirma R$ 10 e encerra intenção; duas conciliações após 30 min sem pendência, alerta, GET ou reaplicação financeira');
  await remote(confirmedLater, { canceled_amount: 1500 });
  assert.equal((await webhook(confirmedLater, 'charge.refunded')).status, 200);
  assert.equal(state(confirmedLater).logs.filter(log => log.operation === 'external_refund_or_chargeback').length, 1);
  console.log('PASS 009A R1 alerta 5: intenção do painel confirmada só por webhook não é externa; delta além do alvo gera alerta');

  const openExcess = await create();
  await stubControl('/__refund?unconfirmed=1');
  safeError(await refund(openExcess, 10));
  reconcile(openExcess, { action: 'mutate', local_refund: 10 });
  await remote(openExcess, { canceled_amount: 1500 });
  const initialExcess = state(openExcess);
  assert.equal(initialExcess.refund_intent.target, 1000); assert.equal(initialExcess.refund_intent.confirmed, false);
  const mailBefore = reconcile(openExcess).mail_counts.external_refund_or_chargeback || 0;
  php({ action: 'rollback', invoice: openExcess.id });
  assert.equal((await webhook(openExcess, 'charge.refunded', {}, true)).status, 503);
  local = state(openExcess); assert.deepEqual(local.refund_intent, initialExcess.refund_intent);
  for (const field of ['balance', 'paid_to_date', 'client_balance', 'client_paid', 'payment', 'applications', 'cash_events']) {
    assert.deepEqual(local[field], initialExcess[field], field);
  }
  assert(!local.logs.some(log => log.operation === 'external_refund_or_chargeback'));
  assert.equal(reconcile(openExcess).mail_counts.external_refund_or_chargeback || 0, mailBefore);
  assert.equal((await webhook(openExcess, 'charge.refunded')).status, 200);
  local = state(openExcess);
  assert.equal(local.refund_intent, null); assert.equal(local.payment.refunded, 15); assert.equal(local.balance, 15);
  assert.equal(local.paid_to_date, 108.45);
  assert.equal(local.client_balance, initialExcess.client_balance + 5); assert.equal(local.client_paid, initialExcess.client_paid - 5);
  assert.equal(Number(local.applications[0].refunded), 15); assert.equal(local.payment.refund_meta.at(-1).amount, 5);
  assert.equal(local.logs.filter(log => log.operation === 'external_refund_or_chargeback').length, 1);
  const notified = local.logs.find(log => log.operation === 'external_refund_or_chargeback').emailed_users;
  assert(notified.length > 0); assert.equal(new Set(notified).size, notified.length);
  assert.equal((await webhook(openExcess, 'charge.refunded')).status, 200);
  const replayExcess = state(openExcess); assert.equal(replayExcess.refund_intent, null);
  for (const field of ['balance', 'paid_to_date', 'client_balance', 'client_paid', 'payment', 'applications', 'cash_events', 'logs']) {
    assert.deepEqual(replayExcess[field], local[field], field);
  }
  assert.equal(reconcile(openExcess).mail_counts.external_refund_or_chargeback, mailBefore + notified.length);
  console.log('PASS 009B R3 webhook excedente: intenção aberta, alvo/local R$ 10 e remoto R$ 15; HTTP 503 preserva intenção e contabilidade; reentrega aplica só R$ 5, encerra após contabilizar e alerta 5 uma vez');

  for (const competitor of ['panel', 'webhook']) {
    const invoice = (await api('invoices?mark_sent=true', 'POST', {
      client_id: client.id, line_items: [{ product_key: 'Concorrência 009A', cost: 100, quantity: 1 }],
    })).data;
    const firstState = php({ action: 'seed', invoice: invoice.id, amount: 50 });
    const first = { ...invoice, hash: firstState.hash, charge: firstState.payment.reference };
    const secondState = php({ action: 'seed', invoice: invoice.id, amount: 50 });
    const second = { ...invoice, hash: secondState.hash, charge: secondState.payment.reference };
    const initial = state(first);
    assert.equal(initial.balance, 0); assert.equal(initial.paid_to_date, 100);
    php({ action: 'pause', invoice: first.id, hash: first.hash });
    const pendingRefund = refund(first, 10, true);
    for (let i = 0; i < 40 && !state(first).paused; i++) await new Promise(resolve => setTimeout(resolve, 100));
    assert(state(first).paused, 'Native accounting did not reach the post-driver barrier');
    let pendingCompetitor;
    const callsBefore = (await events()).length;
    if (competitor === 'panel') {
      let finished = false;
      pendingCompetitor = refund(second, 20).then(result => { finished = true; return result; });
      await new Promise(resolve => setTimeout(resolve, 400));
      assert.equal(finished, false);
    } else {
      await remote(second, { canceled_amount: 2000 });
      assert.equal((await webhook(second, 'charge.refunded')).status, 503);
    }
    assert.equal((await events()).length, callsBefore, 'Competing operation escaped the invoice lock');
    assert.equal(state(second).payment.refunded, 0);
    php({ action: 'release', invoice: first.id, hash: first.hash });
    assert.equal((await pendingRefund).status, 200);
    assert.equal((await (pendingCompetitor || webhook(second, 'charge.refunded'))).status, 200);
    local = state(first);
    assert.equal(local.balance, 30); assert.equal(local.paid_to_date, 70);
    assert.equal(local.client_balance, initial.client_balance + 30);
    assert.equal(local.client_paid, initial.client_paid - 30);
    assert.equal(local.payment.refunded, 10); assert.equal(state(second).payment.refunded, 20);
    assert.equal(local.applications.reduce((sum, item) => sum + Number(item.refunded), 0), 30);
    assert.equal(local.applications.reduce((sum, item) => sum + Number(item.amount), 0), 100);
    console.log(`PASS 009A R1 concorrência painel × ${competitor === 'panel' ? 'painel' : 'webhook'}: Payments 50+50; pausa após retorno do driver; estornos 10+20, saldo 30, pago 70, cliente e aplicações consistentes`);
  }

  const reactInvoice = await create();
  await refundBrowserTest({ browser, apiToken, base, invoice: reactInvoice, payment: state(reactInvoice).payment, stubControl });
  assert.equal(state(reactInvoice).balance, 0); assert.equal(state(reactInvoice).payment.refunded, 0);

  for (const priorEvent of [false, true]) {
    const invoice = await create({ status: 'processing' });
    php({ action: priorEvent ? 'cash-event' : 'remove-cash-event', invoice: invoice.id });
    const initial = state(invoice);
    assert.equal(initial.cash_events, priorEvent ? 1 : 0);
    if (!priorEvent) php({ action: 'subscribe', invoice: invoice.id });
    php({ action: 'rollback', invoice: invoice.id });
    await remote(invoice, { status: 'failed' });
    const outgoing = (await stubControl('/__state')).outgoing;
    assert.equal((await webhook(invoice, 'charge.antifraud_reproved', {}, true)).status, 503);
    const rolledBack = state(invoice);
    assert(rolledBack.failures.some(failure => failure.exception_type === 'ArgumentCountError' && failure.exception_file === 'http.php'));
    for (const field of ['balance', 'paid_to_date', 'client_balance', 'client_paid', 'payment', 'applications', 'cash_events', 'auto_bill']) {
      assert.deepEqual(rolledBack[field], initial[field], 'Rollback failed for ' + field);
    }
    assert.equal((await stubControl('/__state')).outgoing, outgoing, 'Notification escaped rollback');
    assert.equal((await webhook(invoice, 'charge.antifraud_reproved', {}, true)).status, 200, JSON.stringify(state(invoice).failures));
    local = state(invoice);
    assert.equal(local.balance, 123.45); assert.equal(local.payment.status, 3); assert(local.payment.deleted);
    assert.equal(local.auto_bill, false);
    assert(local.outgoing_levels.length > 0 && local.outgoing_levels.every(level => level === 0));
    const delivered = (await stubControl('/__state')).outgoing;
    assert(delivered > outgoing);
    assert.equal((await webhook(invoice, 'charge.antifraud_reproved', {}, true)).status, 200);
    assert.equal((await stubControl('/__state')).outgoing, delivered);
    console.log(`PASS 009A R1 PENDING HTTP ${priorEvent ? 'com' : 'sem'} evento prévio: ArgumentCountError injetado após exclusão nativa reverte tudo e responde 503; zero avisos antes do commit; reentrega conclui e replay não repete`);
  }
}
