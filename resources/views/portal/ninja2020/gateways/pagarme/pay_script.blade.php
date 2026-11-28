<script>
(() => {
    const form = document.getElementById('pagarme-card');
    const saved = document.getElementById('pagarme-saved');
    const source = document.getElementById('pagarme-source');
    const button = document.getElementById('pagarme-pay-new');
    const savedButton = document.getElementById('pagarme-pay-saved');
    const error = document.getElementById('pagarme-error');
    const response = document.getElementById('pagarme-response');
    let ready = false;
    let busy = false;
    const fail = () => {
        ready = false;
        busy = false;
        button.disabled = true;
        form.reset();
        // shortcut: the official tokenizer retains failed requests; reload until its retry counter is fixed.
        error.textContent = 'Não foi possível tokenizar o cartão. Recarregue a página, confira os dados e tente novamente.';
        error.hidden = false;
    };
    source.addEventListener('change', () => {
        form.hidden = !!source.value;
        saved.hidden = !source.value;
        form.reset();
        saved.reset();
    });
    const submit = (fields) => {
        for (const [name, value] of Object.entries(fields)) {
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = name; input.value = value;
            response.appendChild(input);
        }
        form.reset(); saved.reset();
        button.disabled = savedButton.disabled = source.disabled = true;
        response.submit();
        // Submission has serialized the body; clear CVV from the current DOM immediately.
        response.querySelectorAll('[name="password"]').forEach(input => input.remove());
    };
    saved.addEventListener('submit', event => {
        event.preventDefault();
        if (busy || !saved.reportValidity()) return;
        busy = true;
        // The native CSRF/validation handler excludes password from session flash data.
        submit({ token: source.value, password: document.getElementById('pagarme-saved-cvv').value });
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!ready || busy || source.value || !form.reportValidity()) {
            event.stopImmediatePropagation();
            return;
        }
        busy = true;
        button.disabled = true;
        source.disabled = true;
        error.hidden = true;
    }, true);
    const script = document.createElement('script');
    script.src = 'https://checkout.pagar.me/v1/tokenizecard.js';
    script.setAttribute('data-pagarmecheckout-app-id', @json($gateway->company_gateway->getConfigField('publicKey')));
    script.onerror = fail;
    script.onload = () => {
        try {
            PagarmeCheckout.init(data => {
                const token = data.pagarmetoken || data['pagarmetoken-0'];
                if (typeof token !== 'string' || !/^token_[a-zA-Z0-9]{1,100}$/.test(token)) { fail(); return false; }
                submit({ pagarmetoken: token, store_card: document.querySelector('[name="token-billing-checkbox"]:checked')?.value || 'false' });
                return false;
            }, fail);
            ready = true;
            button.disabled = false;
        } catch (_) { fail(); }
    };
    document.body.appendChild(script);
})();
</script>
