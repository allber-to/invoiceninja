import http from 'node:http';

const events = [];
let customers = 0;
let cards = 0;
let failCard = false;
let failDelete = false;
let failCustomer = false;
let brand = 'Visa';
let orders = 0;
let orderMode = {};
const orderResponses = new Map();
const disconnects = new Map();
const timeouts = new Map();
const retryStatuses = new Map();
let lookupHidden = false;
let lookupAmbiguous = false;
let lookupPrimaryEmpty = false;
let lookupPrimaryAmbiguous = false;
let lookupIncomplete = false;
let refundMode = {};
let chargeGetStatus = 0;
let refunds = 0;
let outgoing = 0;
const refundResponses = new Map();
const chargesWithoutOrder = new Set();
http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://stub');
  const send = (status, body = {}) => {
    res.writeHead(status, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(body));
  };
  if (url.pathname === '/__state') return send(200, { events, customers, cards, orders, refunds, outgoing });
  if (url.pathname === '/__outgoing') { outgoing++; return send(200); }
  if (url.pathname === '/__refund') { refundMode = Object.fromEntries(url.searchParams); return send(200); }
  if (url.pathname === '/__charge-get') { chargeGetStatus = Number(url.searchParams.get('status')); return send(200); }
  if (url.pathname === '/__charge') {
    const order = [...orderResponses.values()].find(order => order.charges[0].id === url.searchParams.get('id'));
    if (!order) return send(404);
    const charge = order.charges[0];
    for (const [key, value] of url.searchParams) {
      if (['status', 'currency', 'payment_method'].includes(key)) charge[key] = value;
      if (['amount', 'paid_amount', 'canceled_amount'].includes(key)) charge[key] = Number(value);
      if (key === 'customer') charge.customer = { id: value };
      if (key === 'metadata_hash') order.metadata.payment_hash = value;
      if (key === 'extra_charge') order.charges.push({ ...charge, id: 'ch_Ambiguous009B' });
      if (key === 'no_order') chargesWithoutOrder.add(charge.id);
    }
    return send(200);
  }
  if (url.pathname === '/__fail-card') { failCard = true; return send(200); }
  if (url.pathname === '/__fail-delete') { failDelete = true; return send(200); }
  if (url.pathname === '/__fail-customer') { failCustomer = true; return send(200); }
  if (url.pathname === '/__brand') { brand = url.searchParams.get('value'); return send(200); }
  if (url.pathname === '/__lookup') { lookupHidden = url.searchParams.get('hidden') === 'true'; lookupAmbiguous = url.searchParams.get('ambiguous') === 'true'; lookupPrimaryEmpty = url.searchParams.get('primary_empty') === 'true'; lookupPrimaryAmbiguous = url.searchParams.get('primary_ambiguous') === 'true'; lookupIncomplete = url.searchParams.get('incomplete') === 'true'; return send(200); }
  if (url.pathname === '/__order') { orderMode = Object.fromEntries(url.searchParams); return send(200); }
  let raw = '';
  for await (const chunk of req) raw += chunk;
  let body;
  try { body = raw ? JSON.parse(raw) : {}; } catch { return send(400); }
  const event = { method: req.method, path: url.pathname, keys: Object.keys(body) };
  events.push(event);
  if (!req.headers.authorization?.startsWith('Basic ')) return send(401);
  if (req.method === 'GET' && /^\/core\/v5\/orders\/or_\w+$/.test(url.pathname)) {
    const order = [...orderResponses.values()].find(order => url.pathname.endsWith('/' + order.id));
    return send(order ? 200 : 404, order);
  }
  if (/^\/core\/v5\/charges\/ch_\w+$/.test(url.pathname)) {
    const order = [...orderResponses.values()].find(order => url.pathname.endsWith('/' + order.charges[0].id));
    if (!order) return send(404);
    const charge = order.charges[0];
    const response = () => ({ ...charge, ...(chargesWithoutOrder.has(charge.id) ? {} : { order: { id: order.id } }) });
    if (req.method === 'GET') {
      if (chargeGetStatus) { const status = chargeGetStatus; chargeGetStatus = 0; return send(status); }
      return send(200, response());
    }
    if (req.method === 'DELETE') {
      const key = req.headers['idempotency-key'];
      Object.assign(event, { idempotencyKey: key, amount: body.amount });
      if (!key || !Number.isInteger(body.amount) || body.amount < 1) return send(422);
      if (refundResponses.has(key)) return send(200, refundResponses.get(key));
      const mode = refundMode; refundMode = {};
      if (mode.status) return send(Number(mode.status), { message: 'Untrusted refund failure' });
      if (!mode.unconfirmed) {
        if ((charge.canceled_amount || 0) + body.amount > charge.paid_amount) return send(422);
        charge.canceled_amount = (charge.canceled_amount || 0) + body.amount;
        charge.status = charge.canceled_amount === charge.paid_amount ? 'canceled' : 'paid';
        charge.last_transaction = { status: 'refunded', success: true };
        refunds++;
        refundResponses.set(key, response());
      }
      if (mode.timeout) await new Promise(resolve => setTimeout(resolve, 21000));
      if (mode.disconnect) return req.socket.destroy();
      return send(200, response());
    }
  }
  if (req.method === 'POST' && url.pathname === '/core/v5/customers') {
    event.idempotencyKey = req.headers['idempotency-key'];
    if (failCustomer) { failCustomer = false; return send(422, { message: 'Untrusted customer rejection details' }); }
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
  if (req.method === 'GET' && url.pathname === '/core/v5/orders') {
    event.code = url.searchParams.get('code');
    const matches = [...orderResponses.values()].filter(order => (!event.code || order.code === event.code) && order.customer.id === url.searchParams.get('customer_id'));
    if (lookupPrimaryAmbiguous && event.code?.startsWith('invoice_')) {
      const last = [...orderResponses.values()].at(-1); return send(200, { data: [last, last] });
    }
    if (!event.code) {
      const page = Number(url.searchParams.get('page') || 1);
      return send(200, { data: matches.slice((page - 1) * 30, page * 30), paging: lookupIncomplete || matches.length > page * 30 ? { next: 'next' } : {} });
    }
    return send(200, { data: lookupHidden || (lookupPrimaryEmpty && event.code?.startsWith('invoice_')) ? [] : lookupAmbiguous ? [...matches, ...matches] : matches, paging: lookupIncomplete ? { next: 'next' } : {} });
  }
  if (req.method === 'POST' && url.pathname === '/core/v5/orders') {
    const key = req.headers['idempotency-key'];
    const payment = body.payments?.[0];
    const card = payment?.credit_card;
    const address = card?.card?.billing_address;
    const validCvv = card?.card?.cvv === String(9900 + 97);
    Object.assign(event, { idempotencyKey: key, amount: payment?.amount, installments: card?.installments,
      cvvPresent: Object.hasOwn(card?.card || {}, 'cvv'), recurrenceCycle: card?.recurrence_cycle, paymentOrigin: card?.payment_origin,
      cardId: card?.card_id, cardToken: card?.card_token, cvvMatched: validCvv, currency: body.currency,
      customerId: body.customer_id, code: body.code, metadata: body.metadata, address });
    if (!key || payment.payment_method !== 'credit_card' || card.installments !== 1 || body.currency !== 'BRL'
      || payment.amount !== body.items[0].amount || !Number.isInteger(payment.amount)
      || (address && (!address.line_1 || !address.city || !/^[A-Z]{2}$/.test(address.state) || !/^[0-9]{8}$/.test(address.zip_code) || address.country !== 'BR'))
      || (!!card.card_id === !!card.card_token) || (event.cvvPresent && !validCvv)) return send(422);
    if ((disconnects.get(key) || 0) > 0) { disconnects.set(key, disconnects.get(key) - 1); return req.socket.destroy(); }
    if ((timeouts.get(key) || 0) > 0) { timeouts.set(key, timeouts.get(key) - 1); await new Promise(resolve => setTimeout(resolve, 21000)); }
    if (retryStatuses.has(key)) { const status = retryStatuses.get(key); retryStatuses.delete(key); return send(status); }
    if (orderResponses.has(key)) return send(200, orderResponses.get(key));
    const mode = orderMode; orderMode = {};
    orders++;
    if (mode.delay) await new Promise(resolve => setTimeout(resolve, Number(mode.delay)));
    if (['401', '403'].includes(mode.status)) return send(Number(mode.status));
    if (mode.status === 'rejected') return send(422, { message: 'Untrusted validation details' });
    if (mode.status === 'unavailable') return send(503, { message: 'Do not echo or log request details' });
    const amount = mode.amount ? Number(mode.amount) : payment.amount;
    const status = mode.status || 'paid';
    const result = { id: `or_Stub${orders}`, code: body.code, metadata: body.metadata, currency: 'BRL', customer: { id: body.customer_id }, charges: [{
      id: `ch_Stub${orders}`, currency: mode.currency || 'BRL', customer: { id: body.customer_id }, payment_method: 'credit_card',
      status, amount: payment.amount, ...(status === 'paid' ? { paid_amount: amount } : {}),
      last_transaction: { acquirer_return_code: '1016', acquirer_message: 'untrusted internal detail',
        card: { id: card.card_id || `card_Order${orders}`, brand: 'Visa', last_four_digits: '1111', exp_month: 12, exp_year: 2030,
          untrusted_field: 'must not persist' } },
    }] };
    if (mode.card === 'missing') delete result.charges[0].last_transaction.card;
    if (mode.card === 'incomplete') delete result.charges[0].last_transaction.card.last_four_digits;
    orderResponses.set(key, result);
    if (mode.retry_status) retryStatuses.set(key, Number(mode.retry_status));
    if (mode.disconnect) { disconnects.set(key, Number(mode.disconnect) - 1); return req.socket.destroy(); }
    if (mode.timeout) { timeouts.set(key, Number(mode.timeout) - 1); await new Promise(resolve => setTimeout(resolve, 21000)); }
    return send(200, result);
  }
  if (req.method === 'DELETE' && /^\/core\/v5\/customers\/cus_\w+\/cards\/card_\w+$/.test(url.pathname)) {
    if (failDelete) { failDelete = false; return send(503, { message: 'Untrusted delete error' }); }
    res.writeHead(204); return res.end();
  }
  return send(404);
}).listen(8080, '0.0.0.0', () => console.log('Pagar.me stub ready; request bodies and auth are never logged'));
