import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
export async function automaticTests({ api, compose, stubControl, brazil, brl, pt, checkout, paymentFields, postPayment, cvv }) {
  const php = async input => {
    const child = execFile('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/automatic.php'], { encoding: 'utf8' });
    child.stdin.end(JSON.stringify(input));
    const output = await new Promise((resolve, reject) => {
      let stdout = '', stderr = '';
      child.stdout.on('data', chunk => { stdout += chunk; });
      child.stderr.on('data', chunk => { stderr += chunk; });
      child.on('error', reject);
      child.on('close', code => code === 0 ? resolve(stdout) : reject(new Error(stderr || `PHP exit ${code}`)));
    });
    return JSON.parse(output);
  };
  const client = (await api('clients', 'POST', {
    name: 'Story008', id_number: '390.533.447-05', country_id: String(brazil.id),
    address1: '100, Rua Teste', city: 'São Paulo', state: 'SP', postal_code: '01001-000',
    contacts: [{ first_name: 'Cobrança', email: 'story008@example.test' }],
    settings: { currency_id: String(brl.id), language_id: String(pt.id), client_online_payment_notification: false,
      auto_bill: 'off', use_credits_payment: 'off', use_unapplied_payment: 'off' },
  })).data;
  assert.deepEqual(await php({ action: 'setup', client: client.id }), { credits_off: true, recurrence_default: false });
  console.log('PASS 008 pré-condições: créditos e pagamentos não aplicados desligados; flag de recorrência false; dois cartões, um padrão');
  const updateClient = async values => api(`clients/${client.id}`, 'PUT', {
    ...values, settings: (await api(`clients/${client.id}`)).data.settings,
  });
  const state = invoice => php({ action: 'state', invoice: invoice.id });
  const job = (invoice, extra = {}) => php({ action: 'job', invoice: invoice.id, ...extra });
  const due = invoice => php({ action: 'due', invoice: invoice.id });
  const disable = invoice => php({ action: 'disable', invoice: invoice.id });
  const cron = invoice => php({ action: 'cron', invoice: invoice.id });
  const create = async (amount = 123.45, extra = {}) => (await api('invoices?mark_sent=true', 'POST', {
    client_id: client.id, line_items: [{ product_key: 'Story 008', cost: amount, quantity: 1 }], ...extra,
  })).data;
  const portal = async (invoice, amount) => {
    await checkout({ ...invoice, balance: amount }, client);
    const token = (await api(`clients/${client.id}`)).data.gateway_tokens.find(token => token.is_default);
    return { ...await paymentFields(), token: token.id, password: cvv };
  };
  const events = async () => (await stubControl('/__state')).events;
  const orders = async () => (await events()).filter(event => event.method === 'POST' && event.path.endsWith('/orders'));
  const paid = result => {
    assert.equal(Number(result.status), 4, JSON.stringify(result)); assert.equal(Number(result.balance), 0);
    assert.equal(result.payments.length, 1); assert.equal(result.payments[0].status, 4);
    assert.equal(result.tries, 0);
    assert(result.logs.filter(log => log.state === 'recorded').every(log => log.attempt_consumed === false));
  };
  let before = (await orders()).length;
  const recurring = await php({ action: 'recurring', client: client.id, on_send: false });
  assert.equal(Number(recurring.status), 2); assert.equal(Number(recurring.auto_bill), 1);
  assert.equal((await orders()).length, before);
  await due(recurring);
  paid(await cron(recurring));
  await cron(recurring);
  assert.equal((await orders()).length, before + 1);
  const firstOrder = (await orders()).at(-1);
  assert.equal(firstOrder.cardId, 'card_AutoDefault'); assert.equal(firstOrder.cvvPresent, false);
  assert.equal(firstOrder.amount, 12345); assert.equal(firstOrder.recurrenceCycle, undefined);
  assert.equal(firstOrder.paymentOrigin, undefined); assert.equal(firstOrder.address.zip_code, '01001000');
  console.log('PASS 008 C1: SendRecurring emite Enviada; AutoBillCron → AutoBill cobra no cartão padrão sem CVV; paga; segundo cron não cobra');

  const manual = await create(); before = (await orders()).length;
  await api('invoices/bulk', 'POST', { ids: [manual.id], action: 'auto_bill' });
  paid(await state(manual));
  assert.equal((await orders()).length, before + 1); assert.equal((await orders()).at(-1).cvvPresent, false);
  assert((await state(manual)).logs.some(log => log.state === 'recorded'));
  console.log('PASS 008 C2: POST /api/v1/invoices/bulk action=auto_bill; Payment COMPLETED, fatura paga e log 9001, sem CVV');

  const race = await create(); before = (await orders()).length;
  await stubControl('/__order?delay=8000');
  const results = await Promise.all([job(race), job(race)]);
  const errors = results.flatMap(result => result.failures);
  assert.deepEqual(errors, []);
  assert.equal((await orders()).length, before + 1);
  const raced = await state(race); paid(raced);
  assert.equal(raced.attempts.length, 1);
  assert.equal(results.flatMap(result => result.skipped).length, 1);
  assert(results.every(result => result.tries <= 1));
  console.log('PASS 008 C3: dois processos Docker simultâneos executam AutoBill real; uma chamada, um Payment; perdedor registra log sem hash nem tentativa consumida');

  const busyInvoice = await create(); before = (await events()).length;
  const busy = await php({ action: 'busy', invoice: busyInvoice.id });
  assert.equal(busy.tries, 0); assert.equal(busy.attempts.length, 0); assert.equal(busy.skipped.length, 2);
  assert.deepEqual(busy.failures, []); assert.deepEqual(busy.mails, []); assert.equal(busy.deliveries, 0);
  assert.equal((await events()).length, before);
  console.log('PASS 008 rodada 3 job perdedor e serviço direto: trava ocupada retorna sem exceção, PaymentHash, aviso ou API; auto_bill_tries permanece zero e há log');

  const halfInvoice = await create(100, { partial: 50 }); before = (await orders()).length;
  await stubControl('/__order?delay=1500');
  const halfResults = await Promise.all([job(halfInvoice), job(halfInvoice)]);
  const half = await state(halfInvoice);
  assert.equal(half.payments.length, 1); assert.equal(Number(half.payments[0].amount), 50);
  assert.equal(Number(half.balance), 50); assert.equal(Number(half.partial), 0); assert.equal(half.tries, 0);
  assert.equal(half.attempts.length, 1); assert.equal(halfResults.flatMap(result => result.skipped).length, 1);
  assert.equal((await orders()).length, before + 1);
  console.log('PASS 008 rodada 3 50/100: dois jobs concorrentes, uma cobrança de R$ 50, saldo R$ 50 e apenas um hash');

  const refusedRace = await create(); before = (await orders()).length;
  await stubControl('/__order?status=failed&delay=1500');
  const refusedResults = await Promise.all([job(refusedRace), job(refusedRace)]);
  const refusedErrors = refusedResults.flatMap(result => result.failures);
  assert.equal((await orders()).length, before + 1);
  assert.equal(refusedErrors.length, 1);
  assert.equal(refusedResults.flatMap(result => result.skipped).length, 1);
  assert(refusedErrors.some(error => error.includes('limite insuficiente')));
  assert.equal((await state(refusedRace)).payments.length, 0);
  assert.equal((await state(refusedRace)).tries, 1);
  console.log('PASS 008 C3 recusa concorrente: trava sem espera impede que o perdedor tente novamente após a recusa rápida do vencedor');

  for (const winner of [0, 1]) {
    const invoice = await create(100, { partial: 30 }); before = (await orders()).length;
    await php({ action: 'prepare', invoice: invoice.id });
    const prepared = await php({ action: 'prepare', invoice: invoice.id });
    assert.deepEqual(prepared.attempts.map(attempt => Number(attempt.amount)), [30, 30]);
    const resume = hash => php({ action: 'resume', invoice: invoice.id, hash });
    await resume(prepared.attempts[winner].hash);
    const stale = await resume(prepared.attempts[1 - winner].hash);
    assert.deepEqual(stale.failures, ['fatura já paga ou saldo alterado']);
    assert.equal(stale.payments.length, 1); assert.equal(Number(stale.payments[0].amount), 30);
    assert.equal(Number(stale.balance), 70); assert.equal(Number(stale.partial), 0);
    assert.equal(stale.attempts[1 - winner].invalidated, true);
    assert.equal((await orders()).length, before + 1);
    const fresh = await job(invoice);
    assert.equal(fresh.payments.length, 2); assert.equal(Number(fresh.balance), 0);
    assert.equal((await orders()).length, before + 2);
  }
  console.log('PASS 008 R2 parcial desatualizada: dois jobs preparam R$ 30 em fatura de R$ 100; ambas as ordens de execução cobram só uma parcial; intenção nova pode cobrar R$ 70');

  for (const partial of [30, 50]) {
    const lateInvoice = await create(100, { partial }); before = (await events()).length;
    const late = await php({ action: 'late-hash', invoice: lateInvoice.id });
    assert.deepEqual(late.failures, []); assert.equal(late.skipped.length, 1);
    assert.equal(late.payments.length, 1); assert.equal(Number(late.payments[0].amount), partial);
    assert.equal(Number(late.balance), 100 - partial); assert.equal(Number(late.partial), 0);
    assert.equal(late.attempts.length, 1); assert.equal(late.tries, 0);
    assert.equal(Number(late.attempts[0].amount), partial);
    assert.deepEqual((await events()).slice(before).map(event => [event.method, event.amount]), [['POST', partial * 100]]);
    console.log(`PASS 008 rodada 3 hash tardio ${partial}/100: job suspenso antes do INSERT mantém a trava; concorrente não calcula nem incrementa; retomada cobra uma vez`);
    const lateBalance = await job(lateInvoice);
    assert.equal(lateBalance.payments.length, 2); assert.equal(Number(lateBalance.balance), 0);
    assert.deepEqual((await orders()).slice(-2).map(order => order.amount), [partial * 100, (100 - partial) * 100]);
  }
  console.log('PASS 008 rodada 3 cobrança legítima: após o job terminar, nova intenção calcula o saldo de R$ 70 ou R$ 50; integral e recorrente preservadas em C1/C2');

  for (const partial of [30, 50]) {
    for (const path of ['AutoBill', 'TriggeredActions', 'PaymentSchedule']) {
      for (const winner of ['portal', 'automático']) {
        const invoice = await create(100, { partial });
        const fields = await portal(invoice, partial);
        if (path === 'PaymentSchedule') await php({ action: 'setup-schedule', invoice: invoice.id });
        const run = () => path === 'TriggeredActions'
          ? api(`invoices/${invoice.id}?auto_bill=true`, 'PUT', { public_notes: 'Edição concorrente da story 008' })
          : php({ action: path === 'PaymentSchedule' ? 'schedule' : 'job', invoice: invoice.id });
        before = (await events()).length;
        await stubControl('/__order?delay=3000');
        const running = winner === 'portal' ? postPayment(fields) : run();
        const deadline = Date.now() + 10000;
        while ((await events()).length === before) {
          assert(Date.now() < deadline, `${path}: vencedor não chegou ao stub`);
          await new Promise(resolve => setTimeout(resolve, 100));
        }
        if (winner === 'portal') {
          const held = await state(invoice);
          assert.equal(held.tries, 0); assert.equal(held.payments.length, 0);
          await run();
          const lost = await state(invoice);
          assert.equal(lost.tries, held.tries); assert.equal(lost.attempts.length, held.attempts.length);
          assert.equal(lost.skip_logs, held.skip_logs + 1); assert.equal(lost.payments.length, 0);
          assert.deepEqual(lost.logs, held.logs);
        } else {
          assert((await postPayment(fields)).includes('Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.'));
        }
        await running;
        const result = await state(invoice);
        assert.equal(result.payments.length, 1); assert.equal(Number(result.payments[0].amount), partial);
        assert.equal(Number(result.balance), 100 - partial); assert.equal(result.tries, 0);
        assert.equal(result.attempts.length, winner === 'portal' ? 1 : 2);
        assert.deepEqual((await events()).slice(before).map(event => [event.method, event.amount]), [['POST', partial * 100]]);
      }
      console.log(`PASS 008 rodada 4 ${path} ${partial}/100 × portal nas duas ordens: um POST, um Payment, saldo correto; perdedor automático sem hash nem incremento de auto_bill_tries e com log`);
    }
  }

  for (const partial of [30, 50]) {
    const invoice = await create(100, { partial });
    const fields = await portal(invoice, partial);
    before = (await events()).length;
    const late = await php({ action: 'late-portal-hash', invoice: invoice.id });
    const hash = late.attempts.at(-1);
    assert.equal(hash.invalidated, false); assert.equal(Number(hash.amount), partial); assert.equal(hash.attempt, null);
    assert.equal(late.payments.length, 1); assert.equal(Number(late.balance), 100 - partial);
    assert.deepEqual((await events()).slice(before).map(event => [event.method, event.amount]), [['POST', partial * 100]]);
    before = (await events()).length;
    const message = await postPayment({ ...fields, payment_hash: hash.hash });
    assert(message.includes('Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.'));
    assert.equal((await events()).length, before);
    const result = await state(invoice);
    assert.equal(result.payments.length, 1); assert.equal(Number(result.balance), 100 - partial);
    assert.equal(result.tries, 0);
    console.log(`PASS 008 rodada 4 intenção tardia portal ${partial}/100: InstantPayment calcula, AutoBill paga, hash é INSERTado depois com relógio real; processamento pede reabertura sem API`);
  }

  for (const winner of ['automático', 'portal']) {
    const invoice = await create(100, { partial: 50 });
    const fields = await portal(invoice, 50); before = (await orders()).length;
    await stubControl('/__order?delay=2000');
    const running = winner === 'automático' ? job(invoice) : postPayment(fields);
    const deadline = Date.now() + 10000;
    while ((await orders()).length === before) {
      assert(Date.now() < deadline, 'Winner did not reach the local stub');
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    if (winner === 'automático') {
      assert((await postPayment(fields)).includes('Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.'));
    } else {
      const loser = await job(invoice);
      assert.equal(loser.skipped.length, 1); assert.equal(loser.tries, 0);
    }
    await running;
    const result = await state(invoice);
    assert.equal(result.payments.length, 1); assert.equal(Number(result.payments[0].amount), 50);
    assert.equal(Number(result.balance), 50); assert.equal((await orders()).length, before + 1);
    console.log(`PASS 008 rodada 3 exclusão job × portal (${winner} primeiro): mesma trava, uma cobrança de R$ 50 e saldo R$ 50, sem deadlock`);
  }

  for (const isolateTimestamp of [false, true]) {
    const invoice = await create(100, { partial: 30 });
    const fields = await portal(invoice, 30);
    await job(invoice);
    if (isolateTimestamp) await php({ action: 'stale-checkout', invoice: invoice.id, hash: fields.payment_hash });
    before = (await events()).length;
    assert((await postPayment(fields)).includes('Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.'));
    assert.equal((await events()).length, before);
    const result = await state(invoice);
    assert.equal(result.payments.length, 1); assert.equal(Number(result.balance), 70);
    console.log(`PASS 008 rodada 3 automático → portal: checkout aberto antes da parcial bloqueado por ${isolateTimestamp ? 'data anterior ao último pagamento, sem marca de invalidação' : 'invalidação'}; zero chamadas`);
  }

  for (const status of ['processing', 'pending']) {
    const invoice = await create(100, { partial: 30 });
    await stubControl('/__order?status=' + status); await job(invoice);
    const fields = await portal(invoice, 70); before = (await events()).length;
    assert((await postPayment(fields)).includes('aguarda confirmação'));
    assert.equal((await events()).length, before);
    assert.equal((await state(invoice)).payments.length, 1);
  }
  console.log('PASS 008 rodada 3 automático → portal: parcial processing/pending já recorded bloqueia novo checkout do saldo, sem API');

  for (const marker of ['payment', 'pivot']) {
    const invoice = await create(100, { partial: 30 });
    await stubControl('/__order?status=pending'); await job(invoice);
    const fields = await portal(invoice, 70);
    await php({ action: 'stale-checkout', invoice: invoice.id, hash: fields.payment_hash });
    const deleted = await php({ action: 'delete-marker', invoice: invoice.id, marker });
    before = (await events()).length;
    await postPayment(fields);
    assert.equal((await events()).length, before);
    await stubControl('/__charge?' + new URLSearchParams({ id: deleted.payments[0].reference, status: 'failed', paid_amount: 0 }));
    await php({ action: 'reconcile', invoice: invoice.id });
    await postPayment(fields);
    assert.deepEqual((await events()).slice(before).map(event => event.method), ['GET', 'POST']);
    assert.equal(Number((await state(invoice)).balance), 0);
  }
  console.log('PASS 008/009B portal: pagamento/vínculo excluído continua bloqueado; GET confirma falha remota antes de uma nova cobrança do saldo');

  const freshPortal = await create(100, { partial: 30 }); await job(freshPortal);
  const freshFields = await portal(freshPortal, 70);
  await php({ action: 'same-second-checkout', invoice: freshPortal.id, hash: freshFields.payment_hash });
  before = (await events()).length;
  assert((await postPayment(freshFields)).includes('Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.'));
  assert.equal((await events()).length, before);
  await php({ action: 'window-checkout', invoice: freshPortal.id, hash: freshFields.payment_hash });
  assert((await postPayment(freshFields)).includes('Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.'));
  assert.equal((await events()).length, before);
  console.log('PASS 008 rodada 4 janela fixa: pagamento exatamente 120 s antes do hash bloqueia o checkout sem API; PENDING/incerto e exclusões preservados');
  await php({ action: 'fresh-checkout', invoice: freshPortal.id, hash: freshFields.payment_hash });
  await postPayment(freshFields);
  assert.deepEqual((await events()).slice(before).map(event => [event.method, event.amount]), [['POST', 7000]]);
  assert.equal(Number((await state(freshPortal)).balance), 0);
  console.log('PASS 008 rodada 3 precisão temporal: hash anterior ao Payment, inclusive no mesmo segundo, bloqueia sem API; intenção posterior à janela de 120 s pode cobrar R$ 70');

  const portalPending = await create(100, { partial: 30 });
  const pendingFields = await portal(portalPending, 30);
  await stubControl('/__order?status=pending'); await postPayment(pendingFields);
  before = (await events()).length;
  const blockedJob = await job(portalPending);
  assert.deepEqual(blockedJob.failures, ['cobrança da fatura já em andamento']);
  assert.equal(blockedJob.payments.length, 1); assert.equal(Number(blockedJob.balance), 70);
  assert.equal((await events()).length, before);
  console.log('PASS 008 rodada 3 portal → automático: parcial PENDING do portal bloqueia o job, sem chamada ao stub');

  for (const source of ['automático', 'portal']) {
    const invoice = await create(100);
    const fields = await portal(invoice, 100);
    await stubControl('/__order?status=unavailable');
    if (source === 'automático') await job(invoice);
    else assert((await postPayment(fields)).includes('aguarda confirmação'));
    const newFields = await portal(invoice, 100); before = (await events()).length;
    assert((await postPayment(newFields)).includes('aguarda confirmação'));
    assert.equal((await events()).length, before);
    assert.equal((await state(invoice)).payments.length, 0);
    console.log(`PASS 008 rodada 3 tentativa incerta (${source}): novo checkout bloqueado sem Payment nem chamada à API`);
  }

  for (const mode of ['disconnect=1', 'timeout=true']) {
    const invoice = await create(); before = (await orders()).length;
    await stubControl('/__order?' + mode);
    paid(await job(invoice));
    const requests = (await orders()).slice(before);
    assert.equal(requests.length, 2); assert.equal(requests[0].idempotencyKey, requests[1].idempotencyKey);
    console.log(`PASS 008 transporte ${mode}: uma repetição com mesma Idempotency-Key; uma captura e um Payment`);
  }

  const uncertain = await create(); await due(uncertain); before = (await orders()).length;
  await stubControl('/__order?disconnect=2');
  let result = await job(uncertain);
  assert.deepEqual(result.failures, ['cobrança da fatura já em andamento']);
  assert.equal(result.payments.length, 0); assert.equal(Number(result.balance), 123.45);
  assert.equal(result.attempts[0].attempt.state, 'uncertain');
  const requests = (await orders()).slice(before);
  assert.equal(requests.length, 2); assert.equal(requests[0].idempotencyKey, requests[1].idempotencyKey);
  await stubControl('/__lookup?hidden=true');
  before = (await events()).length;
  result = await cron(uncertain);
  assert.deepEqual(result.failures, ['cobrança da fatura já em andamento']);
  assert.equal(result.payments.length, 0);
  assert.deepEqual((await events()).slice(before).map(event => event.method), ['GET']);
  console.log('PASS 008 C4 bloqueio: duas falhas de rede deixam tentativa incerta sem Payment; próximo cron consulta e não faz novo POST');
  await stubControl('/__lookup?hidden=false');
  before = (await orders()).length;
  paid(await cron(uncertain));
  assert.equal((await orders()).length, before);
  console.log('PASS 008 C4 resolução: GET por código/cliente + metadata do hash encontra captura anterior; registra Payment sem novo pedido');

  for (const status of [302, 400, 401, 403, 404, 412, 422, 429, 500, 503]) {
    const invoice = await create(); await due(invoice); before = (await orders()).length;
    await stubControl(`/__order?disconnect=1&retry_status=${status}`);
    result = await job(invoice);
    assert.equal(result.attempts[0].attempt.state, 'uncertain'); assert.equal(result.payments.length, 0);
    assert.equal(result.mails.length, 0); assert.equal(result.deliveries, 0);
    const retries = (await orders()).slice(before);
    assert.equal(retries.length, 2); assert.equal(retries[0].idempotencyKey, retries[1].idempotencyKey);
    if ([401, 403].includes(status)) assert.deepEqual(result.failures, ['O serviço de pagamento está temporariamente indisponível. Entre em contato com o suporte.']);
    const calls = (await events()).length;
    paid(await cron(invoice));
    assert.deepEqual((await events()).slice(calls).map(event => event.method), ['GET']);
  }
  console.log('PASS 008 R1 repetição: desconexão + HTTP 302/400/401/403/404/412/422/429/500/503 mantém uncertain sem Payment/aviso; próximo cron faz só GET e recupera captura');

  const retryDecline = await create(); await stubControl('/__order?status=failed&disconnect=1');
  result = await job(retryDecline);
  assert.equal(result.attempts[0].attempt.state, 'declined'); assert.equal(result.payments.length, 0);
  assert(result.mails.includes('PaymentFailedMailer'));
  console.log('PASS 008 R1 recusa definitiva: após desconexão, charge failed em resposta 2xx permite declined e aviso');

  const recoveredPending = await create(); await due(recoveredPending);
  await stubControl('/__order?status=pending&disconnect=2');
  result = await job(recoveredPending); assert.equal(result.payments.length, 0);
  before = (await orders()).length;
  result = await cron(recoveredPending);
  assert.equal(result.payments.length, 1); assert.equal(result.payments[0].status, 1);
  assert.equal(Number(result.balance), 0); assert.equal((await orders()).length, before);
  await cron(recoveredPending); assert.equal((await orders()).length, before);
  console.log('PASS 008 C4 análise: consulta resolve tentativa incerta em Payment PENDING; nenhum novo POST, inclusive no cron seguinte');

  const repeatedTimeout = await create(); before = (await orders()).length;
  await stubControl('/__order?timeout=2'); result = await job(repeatedTimeout);
  assert.equal(result.payments.length, 0); assert.equal(result.attempts[0].attempt.state, 'uncertain');
  assert.deepEqual(result.failures, ['cobrança da fatura já em andamento']);
  const timedRequests = (await orders()).slice(before);
  assert.equal(timedRequests.length, 2); assert.equal(timedRequests[0].idempotencyKey, timedRequests[1].idempotencyKey);
  console.log('PASS 008 timeout repetido: dois prazos HTTP de 20 s esgotados, mesma chave, tentativa incerta e nenhum Payment');

  const orphan = await create(); await stubControl('/__order?status=unavailable');
  await job(orphan); await php({ action: 'orphan', invoice: orphan.id });
  before = (await orders()).length;
  result = await job(orphan);
  assert.deepEqual(result.failures, ['cobrança da fatura já em andamento']);
  assert.equal(result.payments.length, 0); assert.equal(result.attempts[0].attempt.state, 'uncertain');
  assert.equal((await orders()).length, before);
  console.log('PASS 008 worker interrompido: tentativa in_progress sem resultado também bloqueia; consulta vazia não autoriza nova cobrança');

  const decline = await create(); await due(decline);
  await stubControl('/__order?status=failed');
  result = await cron(decline);
  assert.equal(Number(result.balance), 123.45); assert.equal(Number(result.status), 2); assert.equal(result.payments.length, 0);
  assert.equal(result.failures.length, 1); assert(result.failures[0].includes('limite insuficiente'));
  assert(result.mails.includes('PaymentFailedMailer'));
  assert(result.deliveries > 0, 'Failure email must reach the local log mail transport');
  assert(result.logs.some(log => log.state === 'declined' && log.message.includes('limite insuficiente')));
  assert.equal(result.tries, 1);
  console.log('PASS 008 C5: recusa mantém fatura Enviada/aberta; motivo seguro, sendFailureMail executado, log 9001 e tentativa consumida');
  const declinedHash = result.attempts[0].hash;
  before = (await events()).length;
  for (let i = 0; i < 2; i++) {
    result = await php({ action: 'resume', invoice: decline.id, hash: declinedHash });
    assert.equal(result.tries, 1); assert(result.failures[0].includes('limite insuficiente'));
    assert.equal(result.logs.at(-1).attempt_consumed, false);
  }
  assert.equal((await events()).length, before);
  assert.deepEqual(result.logs.filter(log => log.state === 'declined').map(log => log.attempt_consumed), [true, false, false]);
  console.log('PASS 008 rodada 2 replay: hash recusado executado mais duas vezes mantém contador 1; attempt_consumed true só na primeira falha, sem nova chamada ao stub');
  for (let i = 0; i < 2; i++) { await stubControl('/__order?status=failed'); result = await job(decline); }
  assert.equal(Number(result.auto_bill), 0); assert.equal(result.tries, 0); assert.equal(result.payments.length, 0);
  console.log('PASS 008 D5: três recusas desligam auto-bill pelo core; nenhum Payment');

  for (const status of ['processing', 'pending']) {
    const invoice = await create(); await due(invoice); await stubControl('/__order?status=' + status);
    result = await cron(invoice);
    assert.equal(result.payments.length, 1); assert.equal(result.payments[0].status, 1);
    assert.equal(Number(result.balance), 0); assert.equal(result.tries, 0);
    before = (await orders()).length; await cron(invoice); assert.equal((await orders()).length, before);
  }
  console.log('PASS 008 C6: processing e pending criam Payment PENDING; saldo zero e contador zerado; cron seguinte não cobra');

  for (const status of ['processing', 'pending']) {
    const invoice = await create(100, { partial: 30 });
    await stubControl('/__order?status=' + status); result = await job(invoice);
    assert.equal(result.payments.length, 1); assert.equal(result.payments[0].status, 1);
    assert.equal(Number(result.payments[0].amount), 30); assert.equal(Number(result.balance), 70);
    assert.equal(Number(result.partial), 0);
    await due(invoice); before = (await events()).length;
    result = await cron(invoice);
    assert.deepEqual(result.failures, ['cobrança da fatura já em andamento']);
    assert.equal(result.payments.length, 1); assert.equal(Number(result.balance), 70);
    assert.equal((await events()).length, before);
    await disable(invoice);
  }
  console.log('PASS 008 R3 parcial em análise: processing/pending de R$ 30 deixa R$ 70; vencimento atingido e cron bloqueado sem chamada à API');

  for (const deletion of ['admin', 'payment', 'pivot']) {
    const invoice = await create(100, { partial: 30 });
    await stubControl('/__order?status=pending'); result = await job(invoice);
    await due(invoice); before = (await events()).length;
    result = await cron(invoice);
    assert.deepEqual(result.failures, ['cobrança da fatura já em andamento']);
    assert.equal((await events()).length, before);
    const reference = result.payments[0].reference;
    const deleted = await php({ action: 'delete-marker', invoice: invoice.id, marker: deletion });
    if (deletion === 'admin') {
      assert.equal(Number(deleted.balance), 100);
      assert(deleted.payments.every(payment => payment.is_deleted || payment.pivot_deleted_at));
    }
    result = await cron(invoice);
    assert.deepEqual(result.failures, ['cobrança da fatura já em andamento']);
    assert.equal((await events()).length, before);
    await stubControl('/__charge?' + new URLSearchParams({ id: reference, status: 'failed', paid_amount: 0 }));
    await php({ action: 'reconcile', invoice: invoice.id });
    result = await cron(invoice);
    assert.deepEqual(result.failures, []); assert.equal(Number(result.balance), 0);
    const active = result.payments.filter(payment => !payment.is_deleted && !payment.pivot_deleted_at);
    assert.equal(active.length, 1); assert.equal(active[0].status, 4);
    assert.equal(Number(active[0].amount), deletion === 'admin' ? 100 : 70);
    assert.deepEqual((await events()).slice(before).map(event => event.method), ['GET', 'POST']);
    console.log(`PASS 008/009B PENDING excluído (${deletion}): exclusão mantém bloqueio; GET confirma falha remota, depois cron cobra uma vez`);
  }

  await updateClient({ address1: '' });
  const missing = await create(); result = await job(missing); paid(result);
  assert.equal((await orders()).at(-1).address, undefined);
  assert(result.logs.some(log => log.state === 'billing_address_omitted'));
  await updateClient({ address1: '100, Rua Teste', state: 'São Paulo' });
  const invalid = await create(); result = await job(invalid); paid(result);
  assert.equal((await orders()).at(-1).address, undefined);
  assert(result.logs.some(log => log.state === 'billing_address_omitted'));
  await updateClient({ state: 'SP' });
  console.log('PASS 008 endereço: ausente ou inválido é omitido; cobrança concluída e aviso no log; endereço válido enviado');

  const marked = await create(); paid(await job(marked, { recurrence: true }));
  assert.equal((await orders()).at(-1).recurrenceCycle, 'subsequent');
  assert.deepEqual((await orders()).at(-1).paymentOrigin, { charge_id: 'ch_AutoOrigin' });
  console.log('PASS 008 D6: flag ligada usa recurrence_cycle=subsequent e origem do meta; desligada omite ambos');

  const emitted = await php({ action: 'recurring', client: client.id, on_send: true }); paid(emitted);
  assert.equal((await orders()).at(-1).cvvPresent, false);
  console.log('PASS 008 emissão: SendRecurring com auto_bill_date=on_send_date cobra e paga antes do vencimento, sem CVV');

  const partial = await create(); await stubControl('/__order?amount=10000');
  result = await job(partial); assert.equal(Number(result.payments[0].amount), 100); assert.equal(Number(result.balance), 23.45);
  await disable(partial);
  console.log('PASS 008 valor capturado: pedido 12345 com paid_amount=10000 gera Payment de 100,00 e saldo de 23,45');

  for (const status of ['401', '403']) {
    const invoice = await create(); before = (await orders()).length;
    await stubControl('/__order?status=' + status); result = await job(invoice);
    assert.equal(result.payments.length, 0); assert.equal((await orders()).length, before + 1);
    assert(result.logs.some(log => log.http_status === Number(status)));
    assert.deepEqual(result.failures, ['O serviço de pagamento está temporariamente indisponível. Entre em contato com o suporte.']);
    assert.equal(result.mails.length, 0); assert.equal(result.deliveries, 0);
    result = await php({ action: 'resume', invoice: invoice.id, hash: result.attempts[0].hash });
    assert.equal(result.mails.length, 0); assert.equal(result.deliveries, 0);
    assert.equal((await orders()).length, before + 1);
  }
  console.log('PASS 008 R4 401/403: serviço indisponível, status só no log; zero Payment, retentativa ou aviso ao cliente, inclusive replay do hash');

  const excessive = await create(); await due(excessive);
  const rejectionCount = (await state(excessive)).amount_rejections;
  await stubControl('/__order?amount=12346'); result = await job(excessive);
  assert.equal(result.payments.length, 0); assert.equal(Number(result.balance), 123.45);
  assert.equal(result.attempts[0].attempt.state, 'uncertain'); assert.equal(result.amount_rejections, rejectionCount + 1);
  before = (await events()).length; result = await cron(excessive);
  assert.deepEqual((await events()).slice(before).map(event => event.method), ['GET']);
  assert.equal(result.payments.length, 0); assert.equal(result.attempts[0].attempt.state, 'uncertain');
  await disable(excessive);
  console.log('PASS 008 R5 captura excedente: um centavo acima de amount_with_fee mantém uncertain, log e saldo intacto; consulta também rejeita sem Payment');

  for (const newAmount of [0, 80]) {
    const invoice = await create(100);
    const prepared = await php({ action: 'prepare', invoice: invoice.id });
    if (newAmount === 0) await job(invoice);
    else await api(`invoices/${invoice.id}`, 'PUT', { line_items: [{ product_key: 'Saldo alterado', cost: newAmount, quantity: 1 }] });
    before = (await events()).length;
    result = await php({ action: 'resume', invoice: invoice.id, hash: prepared.attempts[0].hash });
    assert.deepEqual(result.failures, ['fatura já paga ou saldo alterado']);
    assert.equal((await events()).length, before);
    if (newAmount === 0) assert.equal(result.logs.at(-1).attempt_consumed, false);
  }
  console.log('PASS 008 R6 fatura paga/saldo alterado: mensagem própria, sem chamada remota; replay sem tentativa do core não marca consumo');

  for (const invoice of [recurring, manual, race, uncertain, decline, missing, invalid]) {
    const logs = (await state(invoice)).logs;
    assert(logs.filter(log => !['blocked', 'declined'].includes(log.state)).every(log => log.attempt_consumed === false));
    const consumed = logs.filter(log => log.attempt_consumed).map(log => log.payment_hash);
    assert.equal(consumed.length, new Set(consumed).size, 'Each input hash may consume an attempt only once, including failed lookups');
  }
  assert((await state(decline)).logs.some(log => log.state === 'declined' && log.attempt_consumed === true));
  console.log('PASS 008 R7 consumo: sucesso, recuperação, endereço omitido e transporte não marcam tentativa consumida; saída de falha real marca');

  await php({ action: 'no-origin', client: client.id });
  const noOrigin = await create(); before = (await events()).length;
  result = await job(noOrigin, { recurrence: true });
  assert(result.failures[0].includes('origem válida')); assert.equal((await events()).length, before);
  console.log('PASS 008 D6 sem origem: flag ligada bloqueia antes da API; não inventa referência');
}
