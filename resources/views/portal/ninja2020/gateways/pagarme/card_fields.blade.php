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
