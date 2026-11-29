# Achados herdados — story 010 R1

Fonte: relatórios Gitleaks redigidos da rodada anterior; revalidação byte a byte contra o digest oficial, por arquitetura. Nenhum valor, trecho, fingerprint ou hash de segredo é incluído. Contagens representam ocorrências, não credenciais distintas.

“Inócuo” identifica metadados públicos, código ou placeholders; “pendente” identifica explicitamente todos os grupos cuja inutilidade como credencial não foi demonstrada. Estar em teste/documentação não comprova revogação. Nenhuma validação externa foi feita.

Decisão requerida dos CTOs/proprietário: aceitar os grupos pendentes como herança com justificativa, ou exigir saneamento upstream/imagem antes de publicar. Chromium: decidir sobre chaves compartilhadas e uso de serviços Google; Codecov: confirmar revogação/escopo; demais exemplos/fixtures: confirmar natureza sintética ou remoção na base. Não reutilizar nenhum desses valores.

Metadata/histórico (fora dos 650/648): quatro achados GPG_KEYS, identificadores de chaves públicas herdados, sem ampliação de ENV. Compactados aninhados não foram abertos pela varredura original.

| Tipo | Decisão | arm64 | amd64 |
| --- | --- | ---: | ---: |
| APP_KEY de exemplo para testes Dusk; nunca reutilizar | pendente | 1 | 1 |
| certificado público X.509; coincidência em base64 | inócuo | 2 | 2 |
| chave de API/cliente OAuth distribuída com Chromium | pendente | 2 | 0 |
| contexto não conclusivo; revisão manual obrigatória | pendente | 3 | 3 |
| documentação de argumento: delimitador PEM, sem chave | inócuo | 8 | 8 |
| exemplo de documentação (valor opaco sem prova de revogação) | pendente | 134 | 134 |
| exemplo/configuração OAuth de SDK (validade não demonstrada) | pendente | 12 | 12 |
| fixture de teste de vendor (validade externa não demonstrada) | pendente | 24 | 24 |
| fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 32 | 32 |
| identificador público de gateway (catálogo, sem autenticação) | inócuo | 207 | 207 |
| identificador/expressão de código ou opção de ferramenta | inócuo | 8 | 8 |
| identificador/expressão em bundle ou mapa de fontes | inócuo | 25 | 25 |
| marcador de formato de chave em detector/parser | inócuo | 4 | 4 |
| payload/comando de exemplo em comentário upstream | pendente | 12 | 12 |
| placeholder explícito de exemplo/teste | inócuo | 156 | 156 |
| schema/enum/UUID de validação/lista de domínios | inócuo | 19 | 19 |
| token de upload de cobertura herdado | pendente | 1 | 1 |

Cada linha abaixo agrupa **regra + caminho + tipo + decisão**, com linhas de origem e contagem por arquitetura. Todas as pendências estão explicitamente marcadas.

| Regra | Caminho | Linhas | Tipo | Decisão | arm64 | amd64 |
| --- | --- | --- | --- | --- | ---: | ---: |
| curl-auth-header | `var/www/html/app/Services/EDocument/Imports/MindeeEDocument.php` | 42 | payload/comando de exemplo em comentário upstream | pendente | 1 | 1 |
| curl-auth-header | `var/www/html/app/Services/EDocument/Imports/UblEDocument.php` | 38 | payload/comando de exemplo em comentário upstream | pendente | 1 | 1 |
| curl-auth-header | `var/www/html/app/Services/EDocument/Imports/ZugferdEDocument.php` | 46 | payload/comando de exemplo em comentário upstream | pendente | 1 | 1 |
| curl-auth-header | `var/www/html/openapi/api-docs.yaml` | 10681, 18278, 18370, 18431, 18494, 18571, 18624, 18684, 18743, 18802 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 10 | 10 |
| curl-auth-header | `var/www/html/openapi/api-docs.yaml` | 130, 4625, 5080, 10189, 10294, 10396, 10681, 11052, 11165, 11278, 11348, 11407, 11459, 11493, 11560, 11729, 11809, 12266, 12346, 12401, 12481, 12532, 12585, 12642, 12816, 12872, 13024, 13120, 13205, 13286, 13343, 13405, 13462, 13716, 13940, 14035, 14122, 14196, 14254, 14318, 14376, 14561, 14619, 14677, 14755, 14835, 14890, 14970, 15021, 15074, 15131, 15293, 15385, 15452, 15533, 15585, 15638, 15695, 15857, 16017, 16117, 16465, 16710, 16786, 16858, 16944, 16999, 17059, 17148, 17213, 17307, 17371, 17446, 17541, 17607, 17674, 17764, 17899 | placeholder explícito de exemplo/teste | inócuo | 78 | 78 |
| curl-auth-header | `var/www/html/openapi/paths.yaml` | 11, 4506, 4961 | placeholder explícito de exemplo/teste | inócuo | 3 | 3 |
| curl-auth-header | `var/www/html/openapi/paths/clients.yaml` | 18, 263, 339, 411, 497, 552, 612, 701, 766, 860, 924, 999, 1094, 1160 | placeholder explícito de exemplo/teste | inócuo | 14 | 14 |
| curl-auth-header | `var/www/html/openapi/paths/credits.yaml` | 17, 122, 224 | placeholder explícito de exemplo/teste | inócuo | 3 | 3 |
| curl-auth-header | `var/www/html/openapi/paths/invoices.yaml` | 21, 245, 340, 427, 501, 559, 623, 681, 866, 924, 982 | placeholder explícito de exemplo/teste | inócuo | 11 | 11 |
| curl-auth-header | `var/www/html/openapi/paths/locations.yaml` | 12, 125, 238, 308, 367, 419, 453 | placeholder explícito de exemplo/teste | inócuo | 7 | 7 |
| curl-auth-header | `var/www/html/openapi/paths/payments.yaml` | 17, 177, 277 | placeholder explícito de exemplo/teste | inócuo | 3 | 3 |
| curl-auth-header | `var/www/html/openapi/paths/products.yaml` | 17, 109, 170, 233, 310, 363, 423, 482, 541 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 9 | 9 |
| curl-auth-header | `var/www/html/openapi/paths/projects.yaml` | 17, 97, 152, 232, 283, 336, 393 | placeholder explícito de exemplo/teste | inócuo | 7 | 7 |
| curl-auth-header | `var/www/html/openapi/paths/purchase_orders.yaml` | 17, 107, 242 | placeholder explícito de exemplo/teste | inócuo | 3 | 3 |
| curl-auth-header | `var/www/html/openapi/paths/quotes.yaml` | 23, 175, 271, 356, 437, 494, 556, 613 | placeholder explícito de exemplo/teste | inócuo | 8 | 8 |
| curl-auth-header | `var/www/html/openapi/paths/recurring_invoices.yaml` | 20, 189, 269 | placeholder explícito de exemplo/teste | inócuo | 3 | 3 |
| curl-auth-header | `var/www/html/openapi/paths/tags.yaml` | 12 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| curl-auth-header | `var/www/html/openapi/paths/tags.yaml` | 12 | placeholder explícito de exemplo/teste | inócuo | 1 | 1 |
| curl-auth-header | `var/www/html/openapi/paths/tasks.yaml` | 18, 98, 153, 233, 284, 337, 394, 568 | placeholder explícito de exemplo/teste | inócuo | 8 | 8 |
| curl-auth-header | `var/www/html/openapi/paths/vendors.yaml` | 17, 109, 176, 257, 309, 362, 419 | placeholder explícito de exemplo/teste | inócuo | 7 | 7 |
| gcp-api-key | `etc/chromium.d/apikeys` | 3 | chave de API/cliente OAuth distribuída com Chromium | pendente | 1 | 0 |
| generic-api-key | `etc/chromium.d/apikeys` | 5 | chave de API/cliente OAuth distribuída com Chromium | pendente | 1 | 0 |
| generic-api-key | `tmp/public/main.dart.js.map` | 7 | identificador/expressão em bundle ou mapa de fontes | inócuo | 3 | 3 |
| generic-api-key | `tmp/public/main.foss.dart.js.map` | 7 | identificador/expressão em bundle ou mapa de fontes | inócuo | 1 | 1 |
| generic-api-key | `tmp/public/main.profile.dart.js` | 283048, 510462 | identificador/expressão em bundle ou mapa de fontes | inócuo | 2 | 2 |
| generic-api-key | `tmp/public/settings-D-yVd2IY.js` | 58, 64 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 11 | 11 |
| generic-api-key | `tmp/public/settings-D-yVd2IY.js` | 42, 58 | identificador/expressão em bundle ou mapa de fontes | inócuo | 19 | 19 |
| generic-api-key | `usr/bin/rsync-ssl` | 81 | identificador/expressão de código ou opção de ferramenta | inócuo | 1 | 1 |
| generic-api-key | `usr/include/linux/netfilter/nf_tables.h` | 1906 | identificador/expressão de código ou opção de ferramenta | inócuo | 1 | 1 |
| generic-api-key | `usr/include/linux/nl80211.h` | 5392 | identificador/expressão de código ou opção de ferramenta | inócuo | 1 | 1 |
| generic-api-key | `usr/lib/aarch64-linux-gnu/perl/5.40.1/CORE/cop.h` | 229 | identificador/expressão de código ou opção de ferramenta | inócuo | 1 | 0 |
| generic-api-key | `usr/lib/x86_64-linux-gnu/perl/5.40.1/CORE/cop.h` | 229 | identificador/expressão de código ou opção de ferramenta | inócuo | 0 | 1 |
| generic-api-key | `usr/local/include/php/ext/hash/xxhash/xxhash.h` | 3764, 3813, 3879, 3911 | identificador/expressão de código ou opção de ferramenta | inócuo | 4 | 4 |
| generic-api-key | `var/www/html/.env.dusk.example` | 5 | APP_KEY de exemplo para testes Dusk; nunca reutilizar | pendente | 1 | 1 |
| generic-api-key | `var/www/html/app/Console/Commands/CreateSingleAccount.php` | 724, 745, 766, 789, 810, 831, 853, 876, 897, 952, 973 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 11 | 11 |
| generic-api-key | `var/www/html/app/Http/Controllers/BrevoController.php` | 154, 178 | payload/comando de exemplo em comentário upstream | pendente | 2 | 2 |
| generic-api-key | `var/www/html/app/Http/Controllers/ClientPortal/HelcimAchSessionController.php` | 36 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/app/Http/Controllers/CompanyGatewayController.php` | 57, 59, 61 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 3 | 3 |
| generic-api-key | `var/www/html/app/Http/Controllers/Gateways/GoCardlessOAuthController.php` | 83, 91 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/app/Http/Controllers/SquareController.php` | 162, 170 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/app/Http/Controllers/StripeConnectController.php` | 98, 106 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/app/Jobs/Brevo/ProcessBrevoInboundWebhook.php` | 89, 113 | payload/comando de exemplo em comentário upstream | pendente | 2 | 2 |
| generic-api-key | `var/www/html/app/Jobs/Mailgun/ProcessMailgunWebhook.php` | 142, 221, 310, 404 | payload/comando de exemplo em comentário upstream | pendente | 4 | 4 |
| generic-api-key | `var/www/html/app/Jobs/Ninja/CheckACHStatus.php` | 158, 177, 196 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 3 | 3 |
| generic-api-key | `var/www/html/app/PaymentDrivers/PayFast/CreditCard.php` | 91 | contexto não conclusivo; revisão manual obrigatória | pendente | 1 | 1 |
| generic-api-key | `var/www/html/app/PaymentDrivers/PayFast/PaymentCompletedWebhook.php` | 61 | contexto não conclusivo; revisão manual obrigatória | pendente | 1 | 1 |
| generic-api-key | `var/www/html/app/PaymentDrivers/Rotessa/Jobs/TransactionReport.php` | 70 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/app/PaymentDrivers/SquarePaymentDriver.php` | 374 | payload/comando de exemplo em comentário upstream | pendente | 1 | 1 |
| generic-api-key | `var/www/html/app/Services/Client/PaymentMethod.php` | 129, 137 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/codecov.yml` | 2 | token de upload de cobertura herdado | pendente | 1 | 1 |
| generic-api-key | `var/www/html/database/factories/GatewayFactory.php` | 26 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2021_04_12_095424_stripe_connect_gateway.php` | 23 | contexto não conclusivo; revisão manual obrigatória | pendente | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2021_04_22_110240_add_property_to_checkout_gateway_config.php` | 18, 28 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/database/migrations/2021_08_14_054458_square_payment_driver.php` | 27 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2021_10_07_141737_razorpay.php` | 18 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2022_04_14_121548_forte_payment_gateway.php` | 28 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2022_05_08_004937_heal_stripe_gateway_configuration.php` | 26 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2022_09_21_012417_add_threeds_to_braintree.php` | 25 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2023_06_20_123355_add_paypal_rest_payment_driver.php` | 25 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2024_06_11_231143_add_rotessa_gateway.php` | 27 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2024_09_06_042040_cba_powerboard.php` | 45 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2025_01_22_013047_2025_01_22_add_verification_setting_to_gocardless.php` | 31, 37 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/database/migrations/2025_05_14_035605_add_signature_key_to_auth_net.php` | 15 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2026_02_15_000000_add_payware_gateway.php` | 24 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2026_03_17_add_processing_channel_to_checkout.php` | 14, 26, 47, 59 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 4 | 4 |
| generic-api-key | `var/www/html/database/migrations/2026_03_25_194800_add_helcim_gateway.php` | 22, 54 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/database/migrations/2026_03_30_000000_add_lawpay_gateway.php` | 25 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2026_05_15_000000_add_chip_gateway.php` | 20 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/migrations/2026_08_26_035659_add_client_id_to_checkout_gateway.php` | 13, 26 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/database/migrations/2026_09_08_062029_correct_imported_gocardless_sepa_gateway_type.php` | 16 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/database/seeders/PaymentLibrariesSeeder.php` | 29, 31, 34, 35, 36, 37, 38, 39, 41, 42, 43, 44, 45, 46, 47, 48, 50, 51, 53, 55, 56, 57, 58, 59, 60, 61, 62, 63, 64, 67, 68, 69, 70, 71, 72, 73, 74, 75, 76, 77, 78, 79, 80, 81, 82, 83, 84, 85, 86, 87, 88, 89, 92, 93, 94, 95, 96, 97, 98 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 59 | 59 |
| generic-api-key | `var/www/html/database/seeders/RandomDataSeeder.php` | 364, 382, 395, 408, 421 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 5 | 5 |
| generic-api-key | `var/www/html/tests/Feature/ApplePayDomainMerchantUrlTest.php` | 50 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/BaseApiTest.php` | 376 | fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 2 | 2 |
| generic-api-key | `var/www/html/tests/Feature/BaseApiTest.php` | 371 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/ClientGatewayTokenApiTest.php` | 85 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/ClientPaymentMethodsMultipleGatewaysTest.php` | 31, 33 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/tests/Feature/ClientPortal/LivewireInstantPaymentRaceTest.php` | 92 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/ClientPortal/PaymentMethodsTest.php` | 108 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/CompanyGatewayApiTest.php` | 69, 99, 266, 317, 371, 412, 445, 478, 512, 542, 575, 608, 643, 667, 730, 753 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 16 | 16 |
| generic-api-key | `var/www/html/tests/Feature/CompanyGatewayResolutionTest.php` | 95, 189, 241 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 3 | 3 |
| generic-api-key | `var/www/html/tests/Feature/CompanyGatewayTest.php` | 85, 176, 212, 250, 297 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 5 | 5 |
| generic-api-key | `var/www/html/tests/Feature/CrossCompanyAccessTest.php` | 145, 161, 988, 1010 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 4 | 4 |
| generic-api-key | `var/www/html/tests/Feature/GatewayFeeConcurrencyTest.php` | 69 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/GatewayFeeDiscountSignTest.php` | 65 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/GatewayFeeParallelConfirmTest.php` | 65 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/GoCardlessWebhookSignatureTest.php` | 56 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/InvoiceAmountPaymentTest.php` | 161 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/LawPayTest.php` | 48, 70 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/tests/Feature/PayPal/PayPalRestDriverTest.php` | 58 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/CheckoutCom/ResolveGatewayCustomerReferenceTest.php` | 39 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/Forte/ImportCustomersTest.php` | 32 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/GoCardless/GoCardlessWebhookJobTest.php` | 47 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/GoCardless/HostedPaymentPageTest.php` | 981 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/Helcim/HelcimAchLifecycleTest.php` | 56 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/PayFast/PayFastWebhookTest.php` | 39 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/Square/SquareCreditCardTest.php` | 265 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/Stripe/AsyncPaymentIntentWebhookTest.php` | 53 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/Stripe/StripeAchAuthorizationCustomerTest.php` | 26 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/Stripe/StripeAchBillingAddressTest.php` | 40 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/Stripe/StripeAchMandateReauthorizationTest.php` | 30 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentDrivers/Stripe/StripeAchStateTransitionMatrixTest.php` | 37 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/PaymentTest.php` | 379 | fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/RotessaAcssPaymentMethodVisibilityTest.php` | 43 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/RotessaAuthorizePaymentMethodTest.php` | 59 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/SquareOAuthTest.php` | 28 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Feature/StripeDisconnectTest.php` | 33, 34 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/tests/Fixtures/Import/minimal_backup.json` | 4 | fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/tests/Mock/Quickbooks/Http/Response/200-api-tokens-response.txt` | 9, 10 | fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 2 | 2 |
| generic-api-key | `var/www/html/tests/Mock/Quickbooks/Http/Response/200-refresh-token-response.txt` | 9, 10 | fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 2 | 2 |
| generic-api-key | `var/www/html/tests/MockAccountData.php` | 879, 892 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/tests/Unit/AutoBillInvoiceTest.php` | 33 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Unit/FranceEReporting/FranceEReportArtifactAssessmentTest.php` | 182 | fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/tests/Unit/Jobs/Cron/AutoBillCronTest.php` | 90 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Unit/LateFeeTest.php` | 293 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Unit/Migration/migration.json` | 8, 121, 300, 355, 410, 465, 520, 575, 630, 685, 740, 795, 850, 905, 960, 1015, 1070, 1125, 1180, 1235, 1290, 1345 | fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 22 | 22 |
| generic-api-key | `var/www/html/tests/Unit/PaymentDrivers/Stripe/StripePaymentDriverWebhookTest.php` | 301 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Unit/StripeConnect/AccountUpdateLookupTest.php` | 91 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/Unit/StripeConnect/PaymentMethodWebhookTest.php` | 445 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/artifacts/france_e_reporting/storecove_format/manifest.json` | 8 | fixture/teste upstream (valor opaco não demonstrado inócuo) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/client-portal-default-payment-method.spec.ts` | 44 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/client-portal-payments/paypal/invariants.spec.ts` | 50, 107 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 2 | 2 |
| generic-api-key | `var/www/html/tests/e2e/client-portal-payments/paypal/isolation.ts` | 28 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/gateways/authorize-payment-gateway.ts` | 10 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/gateways/braintree-payment-gateway.ts` | 10 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/gateways/checkout-payment-gateway.ts` | 10 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/gateways/forte-payment-gateway.ts` | 14 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/gateways/gocardless-payment-gateway.ts` | 17 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/gateways/stripe-ach-helpers.ts` | 29 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/tests/e2e/gateways/stripe-payment-gateway.ts` | 13 | identificador público de gateway (catálogo, sem autenticação) | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/authorizenet/authorizenet/tests/Controller_Test.php` | 159 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/authorizenet/authorizenet/tests/domain.crt` | 46 | certificado público X.509; coincidência em base64 | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/aws/aws-sdk-php/src/data/ebs/2019-11-02/api-2.json.php` | 3 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/aws/aws-sdk-php/src/data/mediastore-data/2017-09-01/api-2.json.php` | 3 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/aws/aws-sdk-php/src/data/omics/2022-11-28/api-2.json.php` | 3 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/aws/aws-sdk-php/src/data/payment-cryptography/2021-09-14/api-2.json.php` | 3 | schema/enum/UUID de validação/lista de domínios | inócuo | 7 | 7 |
| generic-api-key | `var/www/html/vendor/aws/aws-sdk-php/src/data/redshift/2012-12-01/paginators-1.json.php` | 3 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/aws/aws-sdk-php/src/data/runtime.lex.v2/2020-08-07/api-2.json.php` | 3 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/aws/aws-sdk-php/src/data/runtime.lex/2016-11-28/api-2.json.php` | 3 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/aws/aws-sdk-php/src/data/s3/2006-03-01/api-2.json.php` | 3 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/imdhemy/laravel-purchases/tests/Facades/ProductTest.php` | 34 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/imdhemy/laravel-purchases/tests/Facades/SubscriptionTest.php` | 34 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/imdhemy/laravel-purchases/tests/ServerNotifications/GoogleServerNotificationTest.php` | 25 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/imdhemy/laravel-purchases/tests/Subscriptions/GoogleSubscriptionTest.php` | 29 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/imdhemy/laravel-purchases/tests/TestCase.php` | 71 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/payfast/payfast-php-sdk/tests/Services/SubscriptionsTest.php` | 30, 31 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 2 | 2 |
| generic-api-key | `var/www/html/vendor/propaganistas/laravel-disposable-email/domains.json` | 1 | schema/enum/UUID de validação/lista de domínios | inócuo | 3 | 3 |
| generic-api-key | `var/www/html/vendor/quickbooks/v3-php-sdk/src/Core/Configuration/LocalConfigReader.php` | 30, 31, 32, 33 | exemplo/configuração OAuth de SDK (validade não demonstrada) | pendente | 4 | 4 |
| generic-api-key | `var/www/html/vendor/quickbooks/v3-php-sdk/src/sdk.config` | 6, 7, 8, 9, 12, 13, 14, 15 | exemplo/configuração OAuth de SDK (validade não demonstrada) | pendente | 8 | 8 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/documents/card.md` | 457 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/documents/emandate.md` | 299 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/documents/oAuthTokenClient.md` | 78, 110, 111, 122 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 4 | 4 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/documents/papernach.md` | 532 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/documents/registeremandate.md` | 340 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/documents/registernach.md` | 547 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/documents/token.md` | 79, 135, 208 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 3 | 3 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/documents/upi.md` | 372 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/razorpay/razorpay/tests/OAuthTokenClientTest.php` | 38, 45, 62, 73, 74, 81, 83, 100, 101, 114, 115, 122 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 12 | 12 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/accumulate-loyalty-points-request.md` | 27 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/adjust-loyalty-points-request.md` | 27 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/batch-change-inventory-request.md` | 63 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/batch-upsert-catalog-objects-request.md` | 245 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/booking-custom-attribute-upsert-request.md` | 44 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-create-team-members-request.md` | 39, 55 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 2 | 2 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-update-vendors-request.md` | 22, 38, 54 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 3 | 3 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-booking-custom-attributes-request.md` | 42, 65, 88 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 3 | 3 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-customer-custom-attributes-request-customer-custom-attribute-upsert-request.md` | 44 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-customer-custom-attributes-request.md` | 42, 65, 88 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 3 | 3 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-location-custom-attributes-request-location-custom-attribute-upsert-request.md` | 44 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-location-custom-attributes-request.md` | 42, 65, 88 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 3 | 3 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-merchant-custom-attributes-request-merchant-custom-attribute-upsert-request.md` | 44 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-merchant-custom-attributes-request.md` | 42, 65, 88 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 3 | 3 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-order-custom-attributes-request-upsert-custom-attribute.md` | 41 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/bulk-upsert-order-custom-attributes-request.md` | 41, 64, 87 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 3 | 3 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/calculate-order-request.md` | 19 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/cancel-booking-request.md` | 19 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/cancel-payment-by-idempotency-key-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/cancel-payment-response.md` | 80 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/charge-request.md` | 60 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/complete-payment-response.md` | 85 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-booking-custom-attribute-definition-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-booking-request.md` | 19 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-card-request.md` | 42 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-catalog-image-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-checkout-request.md` | 40, 43 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 2 | 2 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-customer-custom-attribute-definition-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-customer-group-request.md` | 28 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-customer-request.md` | 46 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-device-code-request.md` | 27 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-dispute-evidence-file-request.md` | 22 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-dispute-evidence-text-request.md` | 24 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-gift-card-activity-request.md` | 37 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-gift-card-request.md` | 33 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-invoice-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-location-custom-attribute-definition-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-loyalty-account-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-loyalty-promotion-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-loyalty-reward-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-merchant-custom-attribute-definition-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-payment-link-request.md` | 24 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-payment-request.md` | 53 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-payment-response.md` | 86 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-refund-request.md` | 30 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-shift-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-team-member-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-terminal-action-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-terminal-checkout-request.md` | 52 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-vendor-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-webhook-subscription-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/create-webhook-subscription-response.md` | 36 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/deprecated-create-dispute-evidence-file-request.md` | 22 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/deprecated-create-dispute-evidence-text-request.md` | 24 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/dismiss-terminal-action-response.md` | 35 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/get-payment-response.md` | 85 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/list-payments-response.md` | 87 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/pay-order-request.md` | 23 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/publish-invoice-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/refund-payment-request.md` | 38 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/retrieve-webhook-subscription-response.md` | 36 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/search-terminal-actions-response.md` | 26 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-booking-custom-attribute-definition-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-booking-request.md` | 19 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-catalog-image-request.md` | 18 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-customer-custom-attribute-definition-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-invoice-request.md` | 25 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-location-custom-attribute-definition-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-merchant-custom-attribute-definition-request.md` | 31 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-order-request.md` | 59 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-payment-request.md` | 22, 32 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 2 | 2 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-payment-response.md` | 87 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-vendor-request.md` | 21 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-webhook-subscription-signature-key-request.md` | 20 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/update-webhook-subscription-signature-key-response.md` | 25 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/upsert-booking-custom-attribute-request.md` | 40 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/upsert-catalog-object-request.md` | 19 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/upsert-customer-custom-attribute-request.md` | 40 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/upsert-location-custom-attribute-request.md` | 40 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/upsert-merchant-custom-attribute-request.md` | 40 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/doc/models/upsert-order-custom-attribute-request.md` | 40 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/square/square/tests/Flows/WebhooksHelperTest.php` | 11 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| generic-api-key | `var/www/html/vendor/symfony/mime/MimeTypes.php` | 2838 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| generic-api-key | `var/www/html/vendor/symfony/validator/Constraints/PasswordStrength.php` | 32 | schema/enum/UUID de validação/lista de domínios | inócuo | 1 | 1 |
| jwt | `var/www/html/vendor/imdhemy/appstore-iap/tests/fixtures/payloads/test-notification-signed-payload.json` | 2 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| jwt | `var/www/html/vendor/razorpay/razorpay/documents/oAuthTokenClient.md` | 77 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| pkcs12-file | `var/www/html/vendor/josemmo/facturae-php/tests/certs/facturae.p12` | 0 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| private-key | `usr/lib/file/magic.mgc` | 2, 23 | marcador de formato de chave em detector/parser | inócuo | 2 | 2 |
| private-key | `var/www/html/vendor/firebase/php-jwt/README.md` | 115 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| private-key | `var/www/html/vendor/josemmo/facturae-php/tests/certs/facturae-private.pem` | 1 | fixture de teste de vendor (validade externa não demonstrada) | pendente | 1 | 1 |
| private-key | `var/www/html/vendor/phpseclib/phpseclib/phpseclib/Crypt/Common/Formats/Keys/OpenSSH.php` | 219 | marcador de formato de chave em detector/parser | inócuo | 1 | 1 |
| private-key | `var/www/html/vendor/phpseclib/phpseclib/phpseclib/Crypt/Common/Formats/Keys/PKCS8.php` | 266 | marcador de formato de chave em detector/parser | inócuo | 1 | 1 |
| private-key | `var/www/html/vendor/twilio/sdk/src/Twilio/Rest/Chat/V1/CredentialOptions.php` | 107, 220 | documentação de argumento: delimitador PEM, sem chave | inócuo | 2 | 2 |
| private-key | `var/www/html/vendor/twilio/sdk/src/Twilio/Rest/Chat/V2/CredentialOptions.php` | 107, 220 | documentação de argumento: delimitador PEM, sem chave | inócuo | 2 | 2 |
| private-key | `var/www/html/vendor/twilio/sdk/src/Twilio/Rest/Conversations/V1/CredentialOptions.php` | 109, 237 | documentação de argumento: delimitador PEM, sem chave | inócuo | 2 | 2 |
| private-key | `var/www/html/vendor/twilio/sdk/src/Twilio/Rest/Notify/V1/CredentialOptions.php` | 103, 208 | documentação de argumento: delimitador PEM, sem chave | inócuo | 2 | 2 |
| slack-webhook-url | `var/www/html/openapi/api-docs.yaml` | 22899 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| slack-webhook-url | `var/www/html/openapi/components/schemas/company.yaml` | 19 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
| square-access-token | `var/www/html/vendor/lbuchs/webauthn/_test/rootCertificates/microsoftTpmCollection.pem` | 8175 | certificado público X.509; coincidência em base64 | inócuo | 1 | 1 |
| stripe-access-token | `var/www/html/vendor/stripe/stripe-php/README.md` | 55 | exemplo de documentação (valor opaco sem prova de revogação) | pendente | 1 | 1 |
