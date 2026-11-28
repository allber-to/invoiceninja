@extends('portal.ninja2020.layout.payments', ['gateway_title' => 'Pagar.me', 'card_title' => 'Adicionar cartão'])

@section('gateway_content')
    @if(isset($document_error))
        <p role="alert" class="alert alert-failure">{{ $document_error }}</p>
    @else
        <p id="pagarme-error" role="alert" class="alert alert-failure mb-4" hidden></p>
        <form id="pagarme-card" data-pagarmecheckout-form>
            {{-- No names: even a native form submission must never send card data to this server. --}}
            <label for="pagarme-holder">Nome no cartão</label>
            <input id="pagarme-holder" data-pagarmecheckout-element="holder_name" autocomplete="cc-name" required class="input w-full mb-4">
            <label for="pagarme-number">Número do cartão</label>
            <input id="pagarme-number" data-pagarmecheckout-element="number" inputmode="numeric" autocomplete="cc-number" required class="input w-full mb-4">
            <label for="pagarme-month">Mês de validade</label>
            <input id="pagarme-month" data-pagarmecheckout-element="exp_month" inputmode="numeric" autocomplete="cc-exp-month" pattern="0?[1-9]|1[0-2]" maxlength="2" required class="input w-full mb-4">
            <label for="pagarme-year">Ano de validade (4 dígitos)</label>
            <input id="pagarme-year" data-pagarmecheckout-element="exp_year" inputmode="numeric" autocomplete="cc-exp-year" pattern="[0-9]{4}" maxlength="4" required class="input w-full mb-4">
            <label for="pagarme-cvv">Código de segurança</label>
            <input id="pagarme-cvv" type="password" data-pagarmecheckout-element="cvv" inputmode="numeric" autocomplete="cc-csc" pattern="[0-9]{3,4}" maxlength="4" required class="input w-full mb-4">
            <button id="pagarme-add" type="submit" disabled class="button button-primary">Adicionar cartão</button>
        </form>
        <form id="pagarme-response" method="post" action="{{ route('client.payment_methods.store', ['method' => App\Models\GatewayType::CREDIT_CARD]) }}">
            @csrf
            <input type="hidden" id="pagarme-token">
        </form>
    @endif
@endsection

@section('gateway_footer')
    @unless(isset($document_error))
        <script>
            (() => {
                const form = document.getElementById('pagarme-card');
                const button = document.getElementById('pagarme-add');
                const error = document.getElementById('pagarme-error');
                let ready = false;
                let busy = false;
                const fail = () => {
                    busy = false;
                    ready = false;
                    button.disabled = true;
                    form.reset();
                    // shortcut: the official script retains failed requests; reload until its retry counter is fixed.
                    error.textContent = 'Não foi possível tokenizar o cartão. Recarregue a página, confira os dados e tente novamente.';
                    error.hidden = false;
                };
                form.addEventListener('submit', (event) => {
                    event.preventDefault();
                    if (!ready || busy) {
                        event.stopImmediatePropagation();
                        return;
                    }
                    busy = true;
                    button.disabled = true;
                    error.hidden = true;
                }, true);
                const script = document.createElement('script');
                script.src = 'https://checkout.pagar.me/v1/tokenizecard.js';
                script.setAttribute('data-pagarmecheckout-app-id', @json($gateway->company_gateway->getConfigField('publicKey')));
                script.onerror = fail;
                script.onload = () => {
                    try {
                        PagarmeCheckout.init((data) => {
                            const token = data.pagarmetoken || data['pagarmetoken-0'];
                            if (typeof token !== 'string' || !/^token_[a-zA-Z0-9]{1,100}$/.test(token)) {
                                fail();
                                return false;
                            }
                            document.getElementById('pagarme-token').name = 'pagarmetoken';
                            document.getElementById('pagarme-token').value = token;
                            form.reset();
                            document.getElementById('pagarme-response').submit();
                            return false;
                        }, fail);
                        ready = true;
                        button.disabled = false;
                    } catch (_) {
                        fail();
                    }
                };
                document.body.appendChild(script);
            })();
        </script>
    @endunless
@endsection
