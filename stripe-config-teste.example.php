<?php
/* ===== Modelo do stripe-config-teste.php =====
   Copie este arquivo como stripe-config-teste.php NO SERVIDOR e preencha lá.
   O arquivo real nunca entra no repositório (.gitignore) e nunca é servido
   pela web (.htaccess nega qualquer *config*.php). Aqui não vai segredo.

   É o gêmeo do stripe-config.php, com os mesmos campos e os valores do MODO
   DE TESTE. Quem lê este e não o outro é o stripe-webhook-teste.php, pela
   constante DEXT_STRIPE_TESTE. Os dois arquivos convivem: nada no de
   produção muda por este existir.

   As chaves você digita direto no servidor. Não passe por e-mail, nem por
   mensagem, nem por captura de tela.

   Onde achar cada coisa, no painel da Stripe, com a chave "Modo de teste"
   LIGADA (com ela desligada você copia os valores de produção e o webhook de
   teste continua recusando tudo, que é justamente o que isto vem resolver):
   - secret ............ Desenvolvedores > Chaves de API > chave secreta,
                         que em teste começa com sk_test_
   - webhook_secret .... Desenvolvedores > Webhooks > o endpoint que aponta
                         para /stripe-webhook-teste.php > segredo
   - precos ............ Catálogo de produtos > o produto > o preço. Os
                         Price IDs de teste são outros, não os de produção.
   - portal_link ....... Configurações > Faturamento > Portal do cliente. Em
                         teste o endereço tem "test_" no meio. */

return [
  'secret'         => 'sk_test_...',
  'webhook_secret' => 'whsec_...',
  'portal_link'    => 'https://billing.stripe.com/p/login/test_...',

  'precos' => [
    'completo'    => 'price_...',   // Completo     R$ 690
    'clientes'    => 'price_...',   // Clientes     R$ 159
    'pessoas'     => 'price_...',   // Pessoas      R$ 189
    'financeiro'  => 'price_...',   // Financeiro   R$ 369
    'operacional' => 'price_...',   // Operacional  R$ 349
  ],
];
