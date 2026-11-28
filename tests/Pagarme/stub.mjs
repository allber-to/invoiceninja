import http from 'node:http';

const events = [];
let customers = 0;
let cards = 0;
let failCard = false;
let failDelete = false;
let failCustomer = false;
let brand = 'Visa';
http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://stub');
  const send = (status, body = {}) => {
    res.writeHead(status, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(body));
  };
  if (url.pathname === '/__state') return send(200, { events, customers, cards });
  if (url.pathname === '/__fail-card') { failCard = true; return send(200); }
  if (url.pathname === '/__fail-delete') { failDelete = true; return send(200); }
  if (url.pathname === '/__fail-customer') { failCustomer = true; return send(200); }
  if (url.pathname === '/__brand') { brand = url.searchParams.get('value'); return send(200); }
  let raw = '';
  for await (const chunk of req) raw += chunk;
  let body;
  try { body = raw ? JSON.parse(raw) : {}; } catch { return send(400); }
  const event = { method: req.method, path: url.pathname, keys: Object.keys(body) };
  events.push(event);
  if (!req.headers.authorization?.startsWith('Basic ')) return send(401);
  if (req.method === 'POST' && url.pathname === '/core/v5/customers') {
    event.idempotencyKey = req.headers['idempotency-key'];
    if (failCustomer) { failCustomer = false; return send(422); }
    if (!body.document || !body.type) return send(422);
    customers++;
    return send(200, { id: `cus_Stub${customers}` });
  }
  if (req.method === 'POST' && /^\/core\/v5\/customers\/cus_\w+\/cards$/.test(url.pathname)) {
    if (Object.keys(body).some(key => !['token', 'billing_address'].includes(key))) return send(422);
    if (!/^token_\w+$/.test(body.token)) return send(422);
    if (failCard) { failCard = false; return send(412, { message: 'Untrusted error body must never be logged' }); }
    cards++;
    return send(200, { id: `card_Stub${cards}`, brand, last_four_digits: '1111', exp_month: 12, exp_year: 2030 });
  }
  if (req.method === 'DELETE' && /^\/core\/v5\/customers\/cus_\w+\/cards\/card_\w+$/.test(url.pathname)) {
    if (failDelete) { failDelete = false; return send(503, { message: 'Untrusted delete error' }); }
    res.writeHead(204); return res.end();
  }
  return send(404);
}).listen(8080, '0.0.0.0', () => console.log('Pagar.me stub ready; request bodies and auth are never logged'));
