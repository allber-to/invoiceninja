@extends('portal.ninja2020.layout.payments', ['gateway_title' => 'Pagar.me', 'card_title' => 'Pagar com cartão'])
@section('gateway_content')
    @include('portal.ninja2020.gateways.pagarme.pay', ['legacy' => true])
@endsection
@section('gateway_footer')
    @unless(isset($payment_error))
        @include('portal.ninja2020.gateways.pagarme.pay_script')
    @endunless
@endsection
