<div class="rounded-lg border bg-white p-5" id="pagarme-payment" wire:ignore>
    @if(isset($payment_error))
        <p role="alert" class="alert alert-failure">{{ $payment_error }}</p>
    @else
        @include('portal.ninja2020.gateways.includes.payment_details')
        <p id="pagarme-error" role="alert" class="alert alert-failure mb-4" hidden></p>
        <label for="pagarme-source">Pagar com</label>
        <select id="pagarme-source" class="input w-full mb-4">
            <option value="">Novo cartão</option>
            @foreach($tokens as $token)
                <option value="{{ $token->hashed_id }}">{{ $token->meta->brand }} •••• {{ $token->meta->last4 }}</option>
            @endforeach
        </select>
        <form id="pagarme-card" data-pagarmecheckout-form>
            @include('portal.ninja2020.gateways.pagarme.card_fields')
            @include('portal.ninja2020.gateways.includes.save_card')
            <button id="pagarme-pay-new" type="submit" disabled class="button button-primary">Pagar agora</button>
        </form>
        <form id="pagarme-saved" hidden>
            <label for="pagarme-saved-cvv">Código de segurança (CVV)</label>
            <input id="pagarme-saved-cvv" type="password" inputmode="numeric" autocomplete="cc-csc" pattern="[0-9]{3,4}" maxlength="4" required class="input w-full mb-4">
            <button id="pagarme-pay-saved" type="submit" class="button button-primary">Pagar agora</button>
        </form>
        <form id="pagarme-response" method="post" action="{{ route('client.payments.response') }}">
            @csrf
            <input type="hidden" name="payment_hash" value="{{ $payment_hash }}">
            <input type="hidden" name="company_gateway_id" value="{{ $gateway->company_gateway->id }}">
            <input type="hidden" name="payment_method_id" value="1">
            <input type="hidden" name="amount_with_fee" value="{{ $total['amount_with_fee'] }}">
            <input type="hidden" name="currency" value="BRL">
        </form>
    @endif
</div>
@if(!isset($legacy) && !isset($payment_error))
    @script
        @include('portal.ninja2020.gateways.pagarme.pay_script')
    @endscript
@endif
