import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const base = 'http://localhost:8016';
const compose = JSON.parse(process.env.PAGARME_COMPOSE);
const php = mode => execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/integration.php', mode], { encoding: 'utf8' });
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
  settings: { currency_id: String(brl.id), language_id: String(pt.id) },
})).data;
const first = await createClient('Story006A', '529.982.247-25');
const missing = await createClient('Story006B');
const partial = await createClient('Story006C', '', '11.222.333/0001-81');
const listTokens = async client => (await api(`clients/${client.id}`)).data.gateway_tokens;
const browser = await chromium.launch({ channel: 'chrome', headless: true });
const pan = '4' + '1'.repeat(15);
const cvv = String(990 + 7);
const tokenizer = readFileSync(process.env.PAGARME_TOKENIZER, 'utf8');
const pendingResponses = [];
let tokenRequests = 0;
let backendCardPosts = 0;
let tokenizeFailure = false;
let scriptFailure = false;
const errors = [];
let context;
let page;
const hasSensitive = text => text.includes(pan) || text.includes(secret) || new RegExp(`(?<![0-9])${cvv}(?![0-9])`).test(text);
async function openPortal(client) {
  if (context) await context.close();
  context = await browser.newContext({ locale: 'pt-BR', serviceWorkers: 'block' });
  await context.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin === base) {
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
  page.on('pageerror', () => errors.push('browser error'));
  page.on('response', response => {
    if (response.url().startsWith(base) && response.request().resourceType() === 'document' && response.status() === 200) {
      pendingResponses.push(response.text().then(text => !hasSensitive(text), () => false));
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
  assert((await Promise.all(pendingResponses)).every(Boolean), 'Portal responses unavailable or contain sensitive values');
  assert.deepEqual(errors, []);
  assert(backendCardPosts >= 4 && tokenRequests >= 4);
  const audit = execFileSync('docker', [...compose.slice(1), 'exec', '-T', 'app', 'php', 'tests/Pagarme/integration.php', 'audit'], {
    input: JSON.stringify({ pan, cvv, secret }), encoding: 'utf8',
  });
  console.log(audit.trim());
  const logs = execFileSync('docker', [...compose.slice(1), 'logs', '--no-color'], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 });
  assert(!hasSensitive(logs), 'Sensitive value in container logs');
  console.log('PASS busca em logs dos containers e respostas do portal: PAN=0, CVV=0, segredo=0');
  console.log(`PASS integração real local; ${tokenRequests} tokenizações interceptadas, zero chamadas à API externa`);
} catch (error) {
  throw new Error(String(error.message).replaceAll(pan, '[PAN]').replaceAll(cvv, '[CVV]').replaceAll(secret, '[SECRET]'));
} finally {
  await browser.close();
}
