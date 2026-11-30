import assert from 'node:assert/strict';
import { automaticTests } from './automatic.mjs';
import { reconcileTests } from './reconcile.mjs';
import { webhookTests } from './webhook.mjs';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const base = 'http://localhost:8016';
const compose = JSON.parse(process.env.PAGARME_COMPOSE);
const php = (mode, input) => execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/integration.php', mode], { encoding: 'utf8', input });
let apiToken;
const api = async (path, method = 'GET', body) => {
  const response = await fetch(base + '/api/v1/' + path, {
    method, headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-React': 'true', ...(apiToken ? { 'X-Api-Token': apiToken } : {}) },
    ...(body ? { body: JSON.stringify(body) } : {}), signal: AbortSignal.timeout(30000),
  });
  assert.equal(response.status, 200, `${method} ${path.split('?')[0]} HTTP ${response.status}`);
  return response.json();
};
const stubControl = async path => JSON.parse(execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'pagarme-stub', 'node', '--input-type=module', '-e',
  `console.log(await (await fetch(${JSON.stringify('http://127.0.0.1:8080' + path)})).text())`], { encoding: 'utf8' }));
const state = () => stubControl('/__state');
const login = await api('login', 'POST', { email: process.env.PAGARME_TEST_EMAIL, password: process.env.PAGARME_TEST_PASSWORD });
apiToken = login.data[0].token.token;
const statics = await api('statics');
const data = statics.data || statics;
const gateway = data.gateways.find(item => String(item.id) === '9001');
assert(gateway && gateway.visible && gateway.provider === 'Pagarme');
const fields = typeof gateway.fields === 'string' ? JSON.parse(gateway.fields) : gateway.fields;
assert.deepEqual(Object.keys(fields), ['secretKey', 'publicKey', 'statementDescriptor']);
assert(gateway.options['1'].refund && gateway.options['1'].token_billing);
console.log('PASS /api/v1/statics: gateway 9001 visível, três credenciais e capacidades');
const brazil = data.countries.find(country => country.iso_3166_2 === 'BR');
const brl = data.currencies.find(currency => currency.code === 'BRL');
const pt = data.languages.find(language => language.locale === 'pt_BR');
const secret = 'sk_test_' + randomBytes(24).toString('hex');
const createdGateway = (await api('company_gateways', 'POST', {
  gateway_key: gateway.key, label: 'Pagar.me story 006',
  config: JSON.stringify({ secretKey: secret, publicKey: 'pk_test_Story006', statementDescriptor: 'ALLBERTO' }),
  fees_and_limits: { '1': { is_enabled: true, min_limit: -1, max_limit: -1, fee_amount: 0, fee_percent: 0 } },
  token_billing: 'always', always_show_required_fields: false,
})).data;
assert(createdGateway.id);
assert(JSON.stringify(createdGateway).includes(secret));
console.log('PASS critério 7: exceção administrativa nativa aceita pelos CTOs; secretKey não impresso nem persistido pela suíte');
console.log(php('checks').trim());
const createClient = async (name, document = '', vat = '') => (await api('clients', 'POST', {
  name, id_number: document, vat_number: vat, country_id: String(brazil.id),
  contacts: [{ first_name: 'Contato', last_name: 'Teste', email: `${name.toLowerCase()}@example.test` }],
  settings: { currency_id: String(brl.id), language_id: String(pt.id), client_online_payment_notification: false },
})).data;
const first = await createClient('Story006A', '529.982.247-25');
const missing = await createClient('Story006B');
const partial = await createClient('Story006C', '', '11.222.333/0001-81');
const listTokens = async client => (await api(`clients/${client.id}`)).data.gateway_tokens;
const browser = await chromium.launch({ channel: 'chrome', headless: true });
const pan = '4' + '1'.repeat(15);
const cvv = String(9900 + 97);
const tokenizer = readFileSync(process.env.PAGARME_TOKENIZER, 'utf8');
const pendingResponses = [];
const responseFailures = [];
let tokenRequests = 0;
let backendCardPosts = 0;
let tokenizeFailure = false;
let scriptFailure = false;
const errors = [];
let context;
let page;
const hasSensitive = text => text.includes(pan) || text.includes(secret) || new RegExp(`(?<![0-9])${cvv}(?![0-9])`).test(text.replace(/(?<![a-f0-9])(?:[a-f0-9]{32}|[a-f0-9]{64})(?![a-f0-9])/gi, '[HASH]'));
assert(!hasSensitive(createHash('sha256').update(JSON.stringify(['ch_Stub21', 'paid', 0])).digest('hex')));
assert(!hasSensitive(`2026_11_29_${'a'.repeat(14)}${cvv}${'b'.repeat(14)}.html`));
for (const value of [JSON.stringify({ password: cvv }), `password=${cvv}`, `cvv=${cvv}`, `prefix${cvv}suffix`, pan, secret]) assert(hasSensitive(value));
async function openPortal(client) {
  if (context) {
    await Promise.all(pendingResponses);
    await context.close();
  }
  context = await browser.newContext({ locale: 'pt-BR', serviceWorkers: 'block' });
  await context.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin === base) {
      if (request.method() === 'POST' && url.pathname === '/payments/process/response') {
        const posted = request.postData() || '';
        const fields = new URLSearchParams(posted);
        assert(!posted.includes(pan) && !posted.includes(secret), 'PAN/secret sent to payment backend');
        if (fields.has('pagarmetoken')) {
          assert(!hasSensitive(posted), 'New card sent raw CVV to backend');
          assert(!['number', 'cvv', 'password', 'holder_name', 'exp_month', 'exp_year'].some(key => fields.has(key)), 'Raw card fields in token payment');
        }
      }
      if (request.method() === 'POST' && url.pathname === '/client/payment_methods') {
        const posted = request.postData() || '';
        assert(!hasSensitive(posted), 'Sensitive value sent to backend');
        assert(!/number|cvv|holder_name|exp_month|exp_year/.test(posted), 'Raw card field sent to backend');
        backendCardPosts++;
      }
      return route.continue();
    }
    if (request.url() === 'https://checkout.pagar.me/v1/tokenizecard.js') {
      if (scriptFailure) return route.abort();
      return route.fulfill({ status: 200, contentType: 'application/javascript', body: tokenizer });
    }
    if ((url.hostname === 'api.mundipagg.com' && url.pathname === '/core/v1/tokens') || (url.hostname === 'api.pagar.me' && url.pathname === '/core/v5/tokens')) {
      assert.equal(url.searchParams.get('appId'), 'pk_test_Story006');
      assert.equal(request.headers().authorization, undefined);
      if (request.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: { 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': 'content-type' } });
      const sent = request.postDataJSON();
      assert(sent.card.number === pan && sent.card.cvv === cvv, 'Official script did not tokenize in browser');
      tokenRequests++;
      return route.fulfill({ status: tokenizeFailure ? 422 : 200, contentType: 'application/json',
        headers: { 'Access-Control-Allow-Origin': '*' },
        body: JSON.stringify(tokenizeFailure ? { message: 'Simulated rejection' } : { id: `token_Browser${tokenRequests}` }),
      });
    }
    return route.abort();
  });
  page = await context.newPage();
  page.setDefaultTimeout(15000);
  page.on('pageerror', error => errors.push(error.message));
  page.on('response', response => {
    if (response.url().startsWith(base) && response.request().resourceType() === 'document' && response.status() === 200) {
      pendingResponses.push(response.text().then(text => {
        if (!hasSensitive(text)) return true;
        responseFailures.push({ kind: 'sensitive', pan: text.includes(pan), secret: text.includes(secret),
          cvv_standalone: new RegExp(`(?<![a-zA-Z0-9])${cvv}(?![a-zA-Z0-9])`).test(text) });
        return false;
      }, () => { responseFailures.push({ kind: 'unavailable' }); return false; }));
    }
  });
  await page.goto(base + '/client/key_login/' + client.contacts[0].contact_key);
  await page.goto(base + '/client/payment_methods');
}
async function fillCard() {
  await page.goto(base + '/client/payment_methods/create?method=1');
  await page.locator('#pagarme-add').waitFor();
  await page.waitForFunction(() => !document.getElementById('pagarme-add').disabled);
  assert.equal(await page.locator('[data-pagarmecheckout-element][name]').count(), 0);
  await page.locator('#pagarme-holder').fill('CLIENTE TESTE');
  await page.locator('#pagarme-number').fill(pan);
  await page.locator('#pagarme-month').fill('12');
  await page.locator('#pagarme-year').fill('2030');
  await page.locator('#pagarme-cvv').fill(cvv);
}
async function addCard() {
  await fillCard();
  await page.locator('#pagarme-add').click();
  await page.waitForURL(base + '/client/payment_methods');
}
async function removeCard(token) {
  await page.goto(base + '/client/payment_methods/' + token.id);
  await page.locator('#open-delete-popup').click();
  await page.locator('[dusk="confirm-payment-removal"]').click();
  await page.waitForURL(base + '/client/payment_methods');
}
try {
  await openPortal(first);
  const beforeCsrf = await state();
  for (const method of ['GET', 'HEAD']) {
    const status = await page.evaluate(async method => (await fetch('/client/payment_methods/confirm?method=1&pagarmetoken=token_Query', { method })).status, method);
    assert.equal(status, 405, `${method} confirm must be rejected`);
    assert.deepEqual(await state(), beforeCsrf, `${method} contacted stub`);
    assert.equal((await listTokens(first)).length, 0, `${method} created a token`);
  }
  const csrfRejection = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/client/payment_methods');
  const csrfMessage = await page.evaluate(async () => (await fetch('/client/payment_methods?method=1', {
    method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'pagarmetoken=token_NoCsrf',
  })).text());
  // The native handler converts TokenMismatchException into a redirect with a flash message.
  assert.equal((await csrfRejection).status(), 302);
  assert(/Token de validação expirado|Validation token was expired/.test(csrfMessage), 'Native CSRF rejection message missing');
  assert.deepEqual(await state(), beforeCsrf);
  assert.equal((await listTokens(first)).length, 0);
  await page.evaluate(async () => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    await fetch('/client/payment_methods?method=1&pagarmetoken=token_QueryOnly', {
      method: 'POST', headers: { 'X-CSRF-TOKEN': csrf },
    });
  });
  assert.deepEqual(await state(), beforeCsrf);
  assert.equal((await listTokens(first)).length, 0);
  console.log('PASS CSRF: GET/HEAD confirm=405, POST sem CSRF rejeitado (302/mensagem nativa) e token só na query ignorado; zero chamadas ao stub/tokens criados');
  await addCard();
  let tokens = await listTokens(first);
  assert.equal(tokens.length, 1);
  assert.equal(tokens[0].token, 'card_Stub1');
  assert.equal(tokens[0].gateway_customer_reference, 'cus_Stub1');
  assert.equal(tokens[0].meta.brand.toLowerCase(), 'visa');
  assert.equal(tokens[0].meta.last4, '1111');
  assert.equal(Number(tokens[0].meta.exp_month), 12);
  assert.equal(Number(tokens[0].meta.exp_year), 2030);
  assert(tokens[0].is_default);
  assert((await page.locator('body').innerText()).includes('1111'));
  console.log('PASS cadastro pelo portal: script oficial, somente token ao backend; card_id/customer_id/meta e exibição');
  await stubControl('/__brand?value=Elo');
  await addCard();
  tokens = await listTokens(first);
  assert.equal(tokens.length, 2);
  assert.equal((await state()).customers, 1);
  assert.equal(tokens.find(token => token.is_default).token, 'card_Stub2');
  assert.equal(tokens.filter(token => token.is_default).length, 1);
  assert.equal(tokens.find(token => token.is_default).meta.brand, 'elo');
  console.log('PASS segundo cartão reutiliza customer_id e se torna o único padrão');
  await removeCard(tokens.find(token => token.token === 'card_Stub1'));
  assert.equal((await listTokens(first)).length, 1);
  assert((await state()).events.some(event => event.method === 'DELETE' && event.path.endsWith('/cus_Stub1/cards/card_Stub1')));
  console.log('PASS remoção pelo portal: DELETE no stub e registro local removido');
  await stubControl('/__fail-delete');
  await removeCard((await listTokens(first))[0]);
  assert.equal((await listTokens(first)).length, 0);
  console.log('PASS falha de DELETE remoto: remoção local preservada e log seguro');

  await openPortal(missing);
  const beforeMissing = (await state()).events.length;
  const beforeTokens = tokenRequests;
  await page.goto(base + '/client/payment_methods/create?method=1');
  assert((await page.locator('body').innerText()).includes('Complete seu cadastro com CPF ou CNPJ'));
  assert.equal(await page.locator('#pagarme-card').count(), 0);
  await page.evaluate(async () => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    await fetch('/client/payment_methods?method=1', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': csrf }, body: 'pagarmetoken=token_ManualMissingDocument' });
  });
  assert.equal((await state()).events.length, beforeMissing);
  assert.equal(tokenRequests, beforeTokens);
  console.log('PASS sem CPF/CNPJ: formulário bloqueado e POST direto sem chamada ao stub');

  await openPortal(partial);
  await stubControl('/__brand?value=Amex');
  await stubControl('/__fail-card');
  await addCard();
  assert((await page.locator('body').innerText()).includes('verificação do cartão foi recusada'));
  assert.equal((await listTokens(partial)).length, 0);
  const customersAfterDecline = (await state()).customers;
  await addCard();
  assert.equal((await state()).customers, customersAfterDecline);
  assert.equal((await listTokens(partial))[0].gateway_customer_reference, 'cus_Stub2');
  assert.equal((await listTokens(partial))[0].meta.brand, 'amex');
  console.log('PASS CNPJ alternativo, recusa 412, customer_id persistido e reutilizado na nova tentativa');
  console.log('PASS Visa, Elo e Amex: bandeiras persistidas e devolvidas na API usada pelo painel');

  const retryCustomer = await createClient('Story006D', '123.456.789-09');
  await openPortal(retryCustomer);
  const customerKeys = [];
  for (let attempt = 0; attempt < 3; attempt++) {
    if (attempt === 2) await api(`clients/${retryCustomer.id}`, 'PUT', { name: 'Story006Corrigido' });
    await stubControl('/__fail-customer');
    await addCard();
    customerKeys.push((await state()).events.filter(event => event.path === '/core/v5/customers').at(-1).idempotencyKey);
    assert.equal((await listTokens(retryCustomer)).length, 0);
  }
  assert.match(customerKeys[0], /^[a-f0-9]{64}$/);
  assert.equal(customerKeys[0], customerKeys[1]);
  assert.notEqual(customerKeys[1], customerKeys[2]);
  await stubControl('/__brand?value=Nova_Bandeira-42');
  await addCard();
  assert.equal((await listTokens(retryCustomer))[0].meta.brand, 'nova_bandeira-42');
  console.log('PASS idempotência do cliente: payload igual mantém chave após 422; cadastro corrigido muda chave; bandeira nova aceita');

  tokenizeFailure = true;
  await fillCard();
  const beforeFailure = (await state()).events.length;
  await page.locator('#pagarme-add').click();
  await page.locator('#pagarme-error').waitFor({ state: 'visible' });
  assert.equal((await state()).events.length, beforeFailure);
  tokenizeFailure = false;
  scriptFailure = true;
  await page.goto(base + '/client/payment_methods/create?method=1');
  await page.locator('#pagarme-error').waitFor({ state: 'visible' });
  assert(await page.locator('#pagarme-add').isDisabled());
  assert.equal((await state()).events.length, beforeFailure);
  console.log('PASS erro de tokenização/script indisponível: nenhuma chamada de cadastro ao backend');
  scriptFailure = false;
  await api(`clients/${first.id}`, 'PUT', { address1: '100, Rua Teste, Centro', city: 'São Paulo', state: 'SP', postal_code: '01001-000', settings: { currency_id: String(brl.id), language_id: String(pt.id), client_online_payment_notification: false } });
  const gatewayId = JSON.parse(php('gateway-ids'))[0];
  const createInvoice = async (client = first, amount = 123.45) => (await api('invoices?mark_sent=true', 'POST', {
    client_id: client.id, line_items: [{ product_key: 'Story 007', cost: amount, quantity: 1 }],
  })).data;
  const invoiceState = async invoice => (await api(`invoices/${invoice.id}`)).data;
  const payments = async invoice => (await api(`payments?client_id=${invoice.client_id}`)).data.filter(payment => payment.paymentables?.some(item => item.invoice_id === invoice.id));
  async function checkout(invoice, client = first) {
    await openPortal(client);
    await page.evaluate(({ invoice, gatewayId }) => {
      const form = document.createElement('form'); form.method = 'POST'; form.action = '/client/payments/process';
      const fields = { _token: document.querySelector('meta[name="csrf-token"]').content,
        company_gateway_id: gatewayId, payment_method_id: '1',
        'payable_invoices[0][invoice_id]': invoice.id, 'payable_invoices[0][amount]': String(invoice.balance).replace('.', ',') };
      for (const [name, value] of Object.entries(fields)) { const input = document.createElement('input'); input.name = name; input.value = value; form.appendChild(input); }
      document.body.appendChild(form); form.submit();
    }, { invoice, gatewayId });
    try { await page.locator('#pagarme-payment').waitFor(); } catch (error) {
      const message = await page.locator('[role=alert], .alert').allTextContents();
      throw new Error('Checkout did not render: ' + message.join(' ') + ' URL=' + page.url() + ' body=' + (await page.locator('body').innerText()).slice(0, 2500));
    }
  }
  async function paymentFields() {
    assert.equal(await page.locator('#pagarme-response').count(), 1, 'Payment form missing: ' + (await page.locator('#pagarme-payment').innerText()));
    return page.locator('#pagarme-response').evaluate(form => Object.fromEntries(new FormData(form)));
  }
  async function postPayment(fields) {
    const text = await page.evaluate(async fields => {
      if (fields._token !== 'expired') {
        const html = await (await fetch('/client/invoices')).text();
        fields._token = new DOMParser().parseFromString(html, 'text/html').querySelector('meta[name="csrf-token"]').content;
      }
      return (await fetch('/payments/process/response', {
        method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(fields),
      })).text();
    }, fields);
    assert(!hasSensitive(text), 'Sensitive value in payment response');
    return text;
  }
  async function concurrentPayments(attempts) {
    const sessions = await Promise.all(attempts.map(async fields => {
      const session = await browser.newContext();
      await session.request.get(base + '/client/key_login/' + first.contacts[0].contact_key);
      const html = await (await session.request.get(base + '/client/invoices')).text();
      assert(!hasSensitive(html));
      const csrf = html.match(/<meta name="csrf-token" content="([^"]+)"/)[1];
      return { session, fields: { ...fields, _token: csrf } };
    }));
    try {
      const results = await Promise.all(sessions.map(async ({ session, fields }) => {
        const response = await session.request.post(base + '/payments/process/response', { form: fields, maxRedirects: 0 });
        const body = await response.text();
        assert(!hasSensitive(body));
        assert.equal(response.status(), 302);
        assert.match(response.headers().location, /\/client\/(payments\/|invoices$)/, 'Rejected before driver');
        return response.headers().location;
      }));
      return results;
    } finally {
      await Promise.all(sessions.map(({ session }) => session.close()));
    }
  }
  async function payNew() {
    await page.waitForFunction(() => !document.getElementById('pagarme-pay-new').disabled);
    for (const [id, value] of Object.entries({ holder: 'CLIENTE TESTE', number: pan, month: '12', year: '2030', cvv })) {
      await page.locator(`#pagarme-${id}`).fill(value);
    }
    const previous = page.url();
    await page.locator('#pagarme-pay-new').click();
    try { await page.waitForURL(url => url.href !== previous); } catch (error) {
      const invalid = await page.locator('#pagarme-card :invalid').evaluateAll(elements => elements.map(element => ({ id: element.id, message: element.validationMessage })));
      throw new Error('New-card submission failed: ' + JSON.stringify({ invalid, errors, tokenRequests, errorText: await page.locator('#pagarme-error').innerText(), stub: await state() }));
    }
  }
  const paidInvoice = await createInvoice();
  await openPortal(first);
  await page.goto(base + '/client/invoices/' + paidInvoice.id);
  await page.locator('#pagarme-payment').waitFor();
  const newFields = await paymentFields();
  await payNew();
  let paid = await invoiceState(paidInvoice);
  assert.equal(Number(paid.balance), 0);
  assert.equal(String(paid.status_id), '4');
  let payment = (await payments(paidInvoice))[0];
  assert(payment, 'Payment missing');
  assert.equal(Number(payment.amount), 123.45);
  assert.equal(payment.transaction_reference, 'ch_Stub1');
  assert.equal(String(payment.status_id), '4');
  const order = (await state()).events.filter(event => event.path.endsWith('/orders')).at(-1);
  assert.equal(order.installments, 1); assert.equal(order.amount, 12345);
  assert.equal(order.idempotencyKey, newFields.payment_hash);
  assert(order.cardToken && !order.cardId && !order.cvvMatched);
  let savedToken = (await listTokens(first))[0];
  assert.equal(savedToken.token, 'card_Order1');
  console.log(php('origin', JSON.stringify({ card: savedToken.token, charge: payment.transaction_reference })).trim());
  assert(!JSON.stringify(savedToken.meta).includes('untrusted_field'));
  console.log('PASS 007 C1/C8: cartão novo tokenizado, pedido 1x/12345 centavos/chave=PaymentHash, charge como referência, fatura paga e origem no meta');

  const savedInvoice = await createInvoice();
  await checkout(savedInvoice);
  await page.locator('#pagarme-source').selectOption(savedToken.id);
  const beforeCvv = (await state()).events.length;
  await page.locator('#pagarme-pay-saved').click();
  assert.equal(await page.locator('#pagarme-saved-cvv').evaluate(input => input.validity.valueMissing), true);
  assert.equal((await state()).events.length, beforeCvv);
  const savedFields = { ...await paymentFields(), token: savedToken.id };
  const missingCvv = await postPayment(savedFields);
  assert(missingCvv.includes('Informe o código de segurança'));
  assert.equal((await state()).events.length, beforeCvv);
  const invalidCvv = await postPayment({ ...savedFields, password: 'invalid' });
  assert(invalidCvv.includes('Informe o código de segurança'));
  assert.equal((await state()).events.length, beforeCvv);
  const expiredCsrf = await postPayment({ ...savedFields, _token: 'expired', password: cvv });
  assert(/Token de validação expirado|Validation token was expired/.test(expiredCsrf));
  assert.equal((await state()).events.length, beforeCvv);
  console.log(execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/integration.php', 'audit-session'], { input: cvv, encoding: 'utf8' }).trim());
  await checkout(savedInvoice);
  await page.locator('#pagarme-source').selectOption(savedToken.id);
  await page.locator('#pagarme-saved-cvv').fill(cvv);
  await page.locator('#pagarme-saved').evaluate(form => {
    form.requestSubmit(); form.requestSubmit();
  });
  await page.waitForURL(url => !url.pathname.endsWith('/process'));
  assert.equal(Number((await invoiceState(savedInvoice)).balance), 0);
  const savedOrder = (await state()).events.filter(event => event.path.endsWith('/orders')).at(-1);
  assert.equal(savedOrder.cardId, savedToken.token); assert(savedOrder.cvvMatched && !savedOrder.cardToken);
  console.log('PASS 007 C2: salvo sem CVV bloqueado no navegador e servidor; CVV inválido rejeitado; com CVV usa card_id e paga');

  for (const card of ['missing', 'incomplete']) {
    const invoice = await createInvoice(); await checkout(invoice);
    const fields = { ...await paymentFields(), pagarmetoken: 'token_CardFailure' };
    const beforeTokens = await listTokens(first);
    const beforeLogs = JSON.parse(php('portal-state', fields.payment_hash)).logs.length;
    await stubControl(`/__order?card=${card}`);
    const result = await postPayment(fields);
    assert(!result.includes('aguarda confirmação'));
    const recorded = await payments(invoice);
    assert.equal(recorded.length, 1);
    assert.equal(String(recorded[0].status_id), '4');
    assert.equal(Number(recorded[0].amount), 123.45);
    assert.equal(String((await invoiceState(invoice)).status_id), '4');
    assert.equal(Number((await invoiceState(invoice)).balance), 0);
    assert.deepEqual(await listTokens(first), beforeTokens);
    const persisted = JSON.parse(php('portal-state', fields.payment_hash));
    assert.equal(persisted.attempt.state, 'recorded');
    assert.equal(persisted.attempt.charge_id, recorded[0].transaction_reference);
    assert.equal(persisted.logs.length, beforeLogs + 1);
    assert.deepEqual(persisted.logs.at(-1), { operation: 'portal_save_card', http_status: 0 });
  }
  console.log('PASS 007 R1 cartão ausente/incompleto: Payment COMPLETED, fatura paga, tentativa recorded, cartões preservados e log somente operação/status');

  for (const [failure, document] of [['customer', '111.444.777-35'], ['token', '935.411.347-80']]) {
    const client = await createClient(`Story007Retry${failure}`, document);
    await api(`clients/${client.id}`, 'PUT', { address1: '100, Rua Teste', city: 'São Paulo', state: 'SP', postal_code: '01001-000',
      settings: { currency_id: String(brl.id), language_id: String(pt.id), client_online_payment_notification: false } });
    const invoice = await createInvoice(client); await checkout(invoice, client);
    const fields = { ...await paymentFields(), pagarmetoken: 'token_Retry' };
    const before = await state();
    if (failure === 'customer') await stubControl('/__fail-customer');
    const result = await postPayment({ ...fields, pagarmetoken: failure === 'token' ? 'malformed' : fields.pagarmetoken });
    assert(result.includes(failure === 'customer' ? 'A Pagar.me recusou o cadastro. Confira os dados do cartão e do cliente.'
      : 'Não foi possível concluir a operação na Pagar.me. Tente novamente mais tarde.'));
    assert(!result.includes('aguarda confirmação') && !result.includes('Untrusted customer rejection details'));
    const after = await state();
    assert.equal(after.orders, before.orders);
    assert.equal(after.events.length, before.events.length + (failure === 'customer' ? 1 : 0));
    assert.equal(after.customers, before.customers);
    assert.equal((await payments(invoice)).length, 0);
    assert.equal(Number((await invoiceState(invoice)).balance), 123.45);
    assert.equal(JSON.parse(php('portal-state', fields.payment_hash)).attempt, null);
    await postPayment(fields);
    assert.equal((await state()).orders, before.orders + 1);
    assert.equal((await payments(invoice)).length, 1);
    assert.equal(Number((await invoiceState(invoice)).balance), 0);
    assert.equal(JSON.parse(php('portal-state', fields.payment_hash)).attempt.state, 'recorded');
    console.log(`PASS 007 R1 ${failure === 'customer' ? 'cliente recusado' : 'token malformado'}: mensagem segura, zero pedidos/tentativa incerta; mesmo hash permite corrigir e pagar`);
  }

  const declinedInvoice = await createInvoice();
  await checkout(declinedInvoice);
  await stubControl('/__order?status=failed');
  const declined = await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv });
  assert(declined.includes('Saldo ou limite insuficiente'));
  assert(!declined.includes('untrusted internal detail'));
  assert.equal(Number((await invoiceState(declinedInvoice)).balance), 123.45);
  assert.equal((await payments(declinedInvoice)).length, 0);
  console.log('PASS 007 C3: recusa traduzida por código; fatura aberta, zero pagamentos e sem texto interno');

  for (const status of ['processing', 'pending']) {
    const invoice = await createInvoice(); await checkout(invoice);
    await stubControl(`/__order?status=${status}`);
    await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv });
    const pending = (await payments(invoice))[0];
    assert.equal(String(pending.status_id), '1');
    assert.match(pending.transaction_reference, /^ch_/);
    assert.equal(Number((await invoiceState(invoice)).balance), 0);
  }
  console.log('PASS 007 C4: processing e pending geram Payment PENDING com charge; baixa nativa do saldo confirmada (D2)');

  const secondGateway = (await api('company_gateways', 'POST', {
    gateway_key: gateway.key, label: 'Pagar.me outro gateway', config: JSON.stringify({ secretKey: secret, publicKey: 'pk_test_Story006', statementDescriptor: 'ALLBERTO' }),
    fees_and_limits: { '1': { is_enabled: true, min_limit: -1, max_limit: -1, fee_amount: 0, fee_percent: 0 } }, token_billing: 'off',
  })).data;
  const secondGatewayId = JSON.parse(php('gateway-ids'))[1];
  const foreignGatewayToken = (await api('client_gateway_tokens', 'POST', {
    client_id: first.id, company_gateway_id: secondGateway.id, gateway_type_id: '1', token: 'card_ForeignGateway',
    gateway_customer_reference: 'cus_ForeignGateway', meta: { brand: 'visa', last4: '1111', exp_month: 12, exp_year: 2030, type: 1 },
  })).data;
  const tamperInvoice = await createInvoice(); await checkout(tamperInvoice);
  const tamperFields = { ...await paymentFields(), token: savedToken.id, password: cvv };
  const foreignClientToken = (await listTokens(partial))[0];
  const beforeTamper = (await state()).events.length;
  for (const change of [{ token: foreignClientToken.id }, { token: foreignGatewayToken.id }, { company_gateway_id: String(secondGatewayId) },
    { amount_with_fee: '0.01' }, { amount_with_fee: '123.451' }, { currency: 'USD' }]) {
    await postPayment({ ...tamperFields, ...change });
    assert.equal((await state()).events.length, beforeTamper);
  }
  assert.equal((await payments(tamperInvoice)).length, 0);
  console.log('PASS 007 C5: cartão de outro cliente/gateway, gateway trocado, valor e moeda adulterados; zero chamadas ao stub');

  const duplicateInvoice = await createInvoice(); await checkout(duplicateInvoice);
  const duplicateFields = { ...await paymentFields(), token: savedToken.id, password: cvv };
  const beforeDouble = (await state()).orders;
  await stubControl('/__order?delay=600');
  const duplicateLocations = await concurrentPayments([duplicateFields, duplicateFields]);
  assert.equal(duplicateLocations[0], duplicateLocations[1]);
  assert.equal((await state()).orders, beforeDouble + 1);
  assert.equal((await payments(duplicateInvoice)).length, 1);
  assert.equal((await state()).events.filter(event => event.path.endsWith('/orders') && event.idempotencyKey === duplicateFields.payment_hash).length, 1);
  console.log('PASS 007 C6: dois POST concorrentes, uma chamada de pedido, uma cobrança e um Payment');

  const competingInvoice = await createInvoice(); await checkout(competingInvoice);
  const firstAttempt = { ...await paymentFields(), token: savedToken.id, password: cvv };
  await checkout(competingInvoice);
  const secondAttempt = { ...await paymentFields(), token: savedToken.id, password: cvv };
  assert.notEqual(firstAttempt.payment_hash, secondAttempt.payment_hash);
  firstAttempt._token = secondAttempt._token;
  const beforeCompeting = (await state()).orders;
  await stubControl('/__order?delay=600');
  await concurrentPayments([firstAttempt, secondAttempt]);
  assert.equal((await state()).orders, beforeCompeting + 1);
  assert.equal((await payments(competingInvoice)).length, 1);
  console.log('PASS 007 D3: duas tentativas concorrentes com hashes diferentes reconferem saldo sob a mesma trava; uma cobrança');

  const addressInvoice = await createInvoice(partial);
  const beforeAddress = (await state()).events.length;
  await checkout(addressInvoice, partial);
  assert((await page.locator('body').innerText()).includes('endereço de cobrança válido'));
  assert.equal(await page.locator('#pagarme-card').count(), 0);
  // A complete checkout becomes invalid after the profile changes, so the server must revalidate it.
  const staleAddressInvoice = await createInvoice(); await checkout(staleAddressInvoice);
  const staleFields = { ...await paymentFields(), token: savedToken.id, password: cvv };
  for (const invalid of [{ state: 'São Paulo' }, { state: 'SP', postal_code: '123' }, { postal_code: '01001-000', city: '' }]) {
    await api(`clients/${first.id}`, 'PUT', { ...invalid, settings: { currency_id: String(brl.id), language_id: String(pt.id), client_online_payment_notification: false } });
    assert((await postPayment(staleFields)).includes('endereço de cobrança válido'));
    assert.equal((await state()).events.length, beforeAddress);
  }
  await api(`clients/${first.id}`, 'PUT', { state: 'SP', postal_code: '01001-000', city: 'São Paulo', settings: { currency_id: String(brl.id), language_id: String(pt.id), client_online_payment_notification: false } });
  console.log('PASS 007 endereço: cadastro incompleto bloqueia formulário; UF/CEP/cidade inválidos bloqueiam POST, zero chamadas');

  const partialInvoice = await createInvoice(); await checkout(partialInvoice);
  await stubControl('/__order?amount=10000');
  await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv });
  assert.equal(Number((await payments(partialInvoice))[0].amount), 100);
  assert.equal(Number((await invoiceState(partialInvoice)).balance), 23.45);
  console.log('PASS 007 D4: charge de 10000 em pedido de 12345 gera Payment de 100,00 e saldo de 23,45');

  const stalePartial = await createInvoice(first, 100);
  await api(`invoices/${stalePartial.id}`, 'PUT', { partial: 30 });
  await checkout({ ...stalePartial, balance: 30 });
  const firstPartial = { ...await paymentFields(), token: savedToken.id, password: cvv };
  await checkout({ ...stalePartial, balance: 30 });
  const secondPartial = { ...await paymentFields(), token: savedToken.id, password: cvv };
  const beforePartial = (await state()).orders;
  await postPayment(firstPartial);
  assert((await postPayment(secondPartial)).includes('Esta fatura acabou de receber um pagamento. Aguarde alguns minutos e abra a fatura novamente.'));
  assert.equal((await state()).orders, beforePartial + 1);
  assert.equal((await payments(stalePartial)).length, 1);
  assert.equal(Number((await payments(stalePartial))[0].amount), 30);
  assert.equal(Number((await invoiceState(stalePartial)).balance), 70);
  console.log('PASS 008 R2 regressão portal: duas intenções de R$ 30 para a mesma fatura de R$ 100; segunda invalidada e saldo preservado em R$ 70');

  for (const [policy, choice, shouldSave] of [['optin', 'false', false], ['optin', 'true', true], ['optout', 'true', true], ['optout', 'false', false], ['off', 'true', false]]) {
    await api(`company_gateways/${createdGateway.id}`, 'PUT', { gateway_key: gateway.key, token_billing: policy,
      config: JSON.stringify({ secretKey: secret, publicKey: 'pk_test_Story006', statementDescriptor: 'ALLBERTO' }) });
    const policyInvoice = await createInvoice(); await checkout(policyInvoice);
    const beforePolicy = (await listTokens(first)).length;
    if (policy !== 'off') {
      assert.equal(await page.locator('[name="token-billing-checkbox"]:checked').inputValue(), policy === 'optout' ? 'true' : 'false');
      await page.locator(`[name="token-billing-checkbox"][value="${choice}"]`).check();
      await payNew();
    } else {
      await postPayment({ ...await paymentFields(), pagarmetoken: 'token_PolicyOff', store_card: choice });
    }
    assert.equal(Number((await invoiceState(policyInvoice)).balance), 0);
    assert.equal((await listTokens(first)).length, beforePolicy + (shouldSave ? 1 : 0));
  }
  console.log('PASS 007 opção de salvar: always, optin, optout e off respeitados; off ignora store_card adulterado');

  await api(`company_gateways/${createdGateway.id}`, 'PUT', { gateway_key: gateway.key,
    config: JSON.stringify({ secretKey: secret, publicKey: 'pk_test_Story006', statementDescriptor: 'ALLBERTO' }),
    fees_and_limits: { '1': { is_enabled: true, min_limit: -1, max_limit: -1, fee_amount: 2, fee_percent: 0 } } });
  const feeInvoice = await createInvoice(); await checkout(feeInvoice);
  assert.equal(Number((await paymentFields()).amount_with_fee), 125.45);
  await stubControl('/__order?amount=100');
  await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv });
  const feePayment = (await payments(feeInvoice))[0];
  assert.equal(Number(feePayment.amount), 1);
  assert.equal(Number(feePayment.applied), 1);
  assert.equal(Number((await invoiceState(feeInvoice)).balance), 124.45);
  assert.equal((await state()).events.filter(event => event.path.endsWith('/orders')).at(-1).amount, 12545);
  for (const amount of [12545, 12546]) {
    const invoice = await createInvoice(); await checkout(invoice);
    const fields = { ...await paymentFields(), token: savedToken.id, password: cvv };
    await stubControl('/__order?amount=' + amount);
    const text = await postPayment(fields);
    if (amount === 12545) {
      assert.equal(Number((await payments(invoice))[0].amount), 125.45);
      assert.equal(Number((await invoiceState(invoice)).balance), 0);
    } else {
      assert(text.includes('aguarda confirmação'));
      assert.equal((await payments(invoice)).length, 0);
      assert.equal(Number((await invoiceState(invoice)).balance), 123.45);
      assert.equal(JSON.parse(php('portal-state', fields.payment_hash)).attempt.state, 'uncertain');
    }
  }
  console.log('PASS 008 R5 regressão portal/taxa: captura igual a amount_with_fee aceita; um centavo acima bloqueia sem Payment nem aplicação de taxa');
  await api(`company_gateways/${createdGateway.id}`, 'PUT', { gateway_key: gateway.key,
    config: JSON.stringify({ secretKey: secret, publicKey: 'pk_test_Story006', statementDescriptor: 'ALLBERTO' }),
    fees_and_limits: { '1': { is_enabled: true, min_limit: -1, max_limit: -1, fee_amount: 0, fee_percent: 0 } } });
  console.log('PASS 007 D4/taxa: pedido 12545 inclui taxa de 200; captura de 100 gera Payment/aplicação de 1,00 e saldo 124,45');

  const rejectedInvoice = await createInvoice(); await checkout(rejectedInvoice);
  await stubControl('/__order?status=rejected');
  assert((await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv })).includes('Confira seu cadastro e cartão'));
  assert.equal((await payments(rejectedInvoice)).length, 0);
  assert.equal(Number((await invoiceState(rejectedInvoice)).balance), 123.45);
  await checkout(rejectedInvoice);
  await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv });
  assert.equal((await payments(rejectedInvoice)).length, 1);
  console.log('PASS 007 HTTP 422: recusa segura sem pagamento; novo checkout pode corrigir e tentar novamente');

  for (const status of [401, 403]) {
    const invoice = await createInvoice(); await checkout(invoice);
    await stubControl('/__order?status=' + status);
    const text = await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv });
    assert(text.includes('O serviço de pagamento está temporariamente indisponível'));
    assert(!text.includes('Confira seu cadastro e cartão'));
    assert.equal((await payments(invoice)).length, 0);
  }
  console.log('PASS 008 R4 regressão portal: HTTP 401/403 informa indisponibilidade do serviço sem culpar cartão/cadastro');

  const uncertainInvoice = await createInvoice(); await checkout(uncertainInvoice);
  await stubControl('/__order?status=unavailable');
  const uncertainText = await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv });
  assert(uncertainText.includes('aguarda confirmação'));
  const afterUncertain = (await state()).events.length;
  await checkout(uncertainInvoice);
  assert((await postPayment({ ...await paymentFields(), token: savedToken.id, password: cvv })).includes('aguarda confirmação'));
  assert.equal((await state()).events.length, afterUncertain);
  assert.equal((await payments(uncertainInvoice)).length, 0);
  console.log('PASS 007 D3: HTTP 503 persiste tentativa incerta; novo PaymentHash da mesma fatura não chama o stub');

  await reconcileTests({ api, compose, stubControl, brazil, brl, pt, base, checkout, paymentFields, postPayment });

  await webhookTests({ browser, api, apiToken, base, compose, stubControl, brazil, brl, pt, checkout, paymentFields, postPayment });

  await automaticTests({ api, compose, stubControl, brazil, brl, pt, checkout, paymentFields, postPayment, cvv });

  assert((await Promise.all(pendingResponses)).every(Boolean), 'Portal response audit failed: ' + JSON.stringify(responseFailures));
  assert.deepEqual(errors, []);
  assert(backendCardPosts >= 4 && tokenRequests >= 4);
  const audit = execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/integration.php', 'audit'], {
    input: JSON.stringify({ pan, cvv, secret, webhook: 'RAW_WEBHOOK_009A' }), encoding: 'utf8',
  });
  console.log(audit.trim());
  const logs = execFileSync('docker', [...compose.slice(1), 'logs', '--no-color'], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 });
  assert(!hasSensitive(logs), 'Sensitive value in container logs');
  console.log('PASS busca em logs dos containers e respostas do portal: PAN=0, CVV=0, segredo=0');
  console.log(`PASS integração real local; ${tokenRequests} tokenizações interceptadas, zero chamadas à API externa`);
} catch (error) {
  throw new Error(String(error.stack || error.message).replaceAll(pan, '[PAN]').replaceAll(cvv, '[CVV]').replaceAll(secret, '[SECRET]'));
} finally {
  await browser.close();
}
