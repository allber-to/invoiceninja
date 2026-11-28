import assert from 'node:assert/strict';

export async function refundBrowserTest({ browser, apiToken, base, invoice, payment, stubControl }) {
  const frontend = 'http://127.0.0.1:3016';
  const context = await browser.newContext({ locale: 'pt-BR', serviceWorkers: 'block' });
  try {
    await context.route('**/*', route => [frontend, base].includes(new URL(route.request().url()).origin)
      ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(30000);
    await page.goto(frontend);
    await page.evaluate(token => localStorage.setItem('X-NINJA-TOKEN', token), apiToken);
    const path = `${frontend}/payments/${payment.id}/refund`;
    await page.goto(path);
    await page.getByText('Refund Payment', { exact: true }).waitFor();
    if (await page.getByRole('dialog').count()) await page.keyboard.press('Escape');
    await page.getByRole('combobox').first().click();
    await page.getByRole('option').filter({ hasText: `#${invoice.number}` }).click();
    await page.locator('input[inputmode="numeric"], input[type="number"]').fill('10');
    await page.getByRole('switch').nth(1).click();
    await page.waitForTimeout(600); // NumberInputField debounces edits for 500 ms.
    await stubControl('/__refund?status=422');
    let navigations = 0;
    page.on('framenavigated', frame => { if (frame === page.mainFrame()) navigations++; });
    const responsePromise = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/payments/refund');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    const response = await responsePromise;
    assert.equal(response.status(), 422);
    const message = 'Não foi possível confirmar o estorno na Pagar.me. Aguarde a confirmação antes de tentar novamente.';
    await page.getByText(message, { exact: true }).first().waitFor();
    assert.equal(page.url(), path);
    assert.equal(navigations, 0, 'Refund error reloaded or redirected the admin');
    assert(await page.evaluate(token => localStorage.getItem('X-NINJA-TOKEN') === token, apiToken));
    const authStatus = await page.evaluate(async base => (await fetch(base + '/api/v1/payments', {
      headers: { 'X-Api-Token': localStorage.getItem('X-NINJA-TOKEN'), 'X-React': 'true', 'X-Requested-With': 'XMLHttpRequest' },
    })).status, base);
    assert.equal(authStatus, 200);
    console.log('PASS 009A R1 React/Playwright: tela real de reembolso, recusa no stub, erro visível 422, sem reload/logout, token preservado e consulta autenticada 200');
  } finally {
    await context.close();
  }
}
