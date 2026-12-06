<?php
/* ===== Dext · o mesmo webhook, pela porta do modo de teste =====

   Por que existe uma porta só para o teste:

   A Stripe assina cada modo com um segredo próprio. O stripe-webhook.php
   confere a assinatura contra o segredo do stripe-config.php, que é o de
   produção, então todo evento de teste que chegasse lá era recusado com 400.
   Foi o que aconteceu em 03 e 05/12/2026: doze entregas recusadas, e a Stripe
   avisou que ia desativar o endpoint de teste em 12/12.

   A recusa estava certa. O errado era pedir a um endereço com um segredo só
   que conferisse os dois modos.

   Este arquivo não repete nenhuma regra do webhook. Ele só diz em que modo o
   arquivo grande vai rodar, e tudo o que muda a partir daqui é consequência
   dessa única linha:

   - o stripeConfig() passa a ler o stripe-config-teste.php, com a chave
     sk_test_, o segredo whsec_ de teste e os Price IDs de teste;
   - o painel de assinaturas NÃO é chamado, para pagamento de brincadeira não
     abrir restaurante de verdade (a trava mora no fechaComPainel(), porque
     por lá passam os dois caminhos de saída);
   - o assunto dos e-mails sai com [TESTE], como já saía antes: isso vem do
     livemode do próprio evento e não depende da porta.

   No painel da Stripe, em modo de teste, o endpoint aponta para
   https://dextdigital.com.br/stripe-webhook-teste.php e usa o segredo de
   teste. O de produção continua no stripe-webhook.php, sem uma linha de
   diferença no que faz. */

declare(strict_types=1);

define('DEXT_STRIPE_TESTE', true);

require __DIR__ . '/stripe-webhook.php';
