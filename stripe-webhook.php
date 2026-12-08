<?php
/* ===== Dext · avisos de assinatura =====
   A Stripe chama este arquivo quando alguma coisa acontece com uma
   assinatura. Ele confere que a chamada é mesmo da Stripe e manda o aviso
   para quem cuida das contas.

   São quatro eventos, e os três últimos existem porque sem eles a Dext só
   sabe quando alguém entra, e nunca quando a receita quebra:

   | evento                              | o que significa                  |
   | checkout.session.completed          | vendeu: criar a conta à mão      |
   | invoice.payment_failed              | o cartão não passou              |
   | customer.subscription.deleted       | cancelou: fechar o acesso        |
   | customer.subscription.trial_will_end| o teste acaba em 3 dias          |

   Por que checkout.session.completed e não customer.subscription.created:
   o nome do restaurante é um campo nosso do checkout e o telefone é
   coletado lá também. Os dois vivem na sessão, não na assinatura.

   O segredo de assinatura fica em stripe-config.php, que está no .gitignore
   e é negado pelo .htaccess. */

declare(strict_types=1);

/* ---- teste ou produção ----
   O arquivo é um só nos dois modos. Quem decide é a porta por onde a Stripe
   entrou: este endereço é o de produção, e o stripe-webhook-teste.php define
   a constante antes de carregar este arquivo. O padrão é produção, então
   nada muda para quem já chamava aqui. */
defined('DEXT_STRIPE_TESTE') or define('DEXT_STRIPE_TESTE', false);

/* ---- o painel recebe evento de teste? ----
   Hoje SIM, e é de propósito: false aqui quer dizer que a chamada ao painel
   acontece nos dois modos, como acontecia antes de 06/12. O porquê está
   inteiro no fechaComPainel(), junto com as duas condições para virar true.

   Em resumo: o painel não lê o livemode e o "Assinar" das casas pode estar
   assinando com chave de teste. Enquanto for assim, barrar evento de teste
   barra casa de verdade. */
const PAINEL_RECUSA_TESTE = false;

require __DIR__ . '/smtp.php';
require __DIR__ . '/stripe.php';

const DESTINO    = 'adm@dextdigital.com.br';
const REMETENTE  = 'comercial@dextdigital.com.br';  // do domínio, por causa do SPF
const SITE       = 'https://dextdigital.com.br';
const PAINEL     = 'https://dashboard.stripe.com/subscriptions/';
const TOLERANCIA = 300;  // segundos de diferença aceitos no carimbo da Stripe

/* ---- o painel do Dext Sistema de Gestão ----
   Quem abre a conta do cliente, suspende por falta de pagamento e fecha no
   cancelamento é o painel. Até esta chamada existir, tudo isso era um e-mail
   para alguém fazer à mão.

   O segredo mora FORA do public_html, no mesmo servidor, e nunca passou por
   e-mail nem por este repositório: o Fellipe gerou nos dois lados. O arquivo
   só faz `return '...';`. */
/* Quem manda o e-mail de acesso ao cliente.

   Até 20/11 era sempre o site, porque a conta no sistema nascia à mão e o
   site era o único que tinha algo a dizer. Com a criação automática, quem
   manda passa a ser o SISTEMA: é ele que sabe o endereço do subdomínio que
   acabou de criar, e o site não tem como saber.

   Fica TRUE até a sessão do Sistema avisar que a criação automática está no
   ar. Enquanto as duas pontas não viram ao mesmo tempo, dois e-mails
   incomodam o cliente; nenhum e-mail perde o cliente. Erra-se para o lado
   que não deixa ninguém sem acesso. */
const EMAIL_DE_ACESSO_SAI_DAQUI = false;

const PAINEL_URL = 'https://app.dextdigital.com.br/dext/assinaturas';
const SEGREDO_ARQ = __DIR__ . '/../dext-assinaturas-segredo.php';

/* A Stripe repete a chamada até receber 200. Mesmo quando não há nada a fazer
   a resposta é 200, senão ela fica reenviando um evento que a gente ignora
   de propósito. O texto da resposta aparece em Entregas de eventos, no
   painel, e é lá que se descobre se o aviso saiu. */
function encerra(int $status, string $msg = 'ok'): never {
  http_response_code($status);
  header('Content-Type: text/plain; charset=utf-8');
  echo $msg;
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { encerra(405, 'Método não permitido.'); }

$cfg     = stripeConfig();
$segredo = (string) ($cfg['webhook_secret'] ?? '');
$chave   = (string) ($cfg['secret'] ?? '');
if ($segredo === '') {
  error_log('[dext] webhook sem webhook_secret em '
          . (DEXT_STRIPE_TESTE ? 'stripe-config-teste.php' : 'stripe-config.php'));
  encerra(500, 'não configurado');
}

$corpo    = file_get_contents('php://input') ?: '';
$assinado = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');

/* =========================================================================
   1) é mesmo a Stripe?
   ========================================================================= */
/* Este endereço é público: qualquer um pode chamar. Sem conferir a assinatura,
   qualquer um conseguiria forjar uma venda e fazer o comercial criar conta de
   graça. O cabeçalho vem como "t=carimbo,v1=assinatura". */
function confere(string $corpo, string $cabecalho, string $segredo): bool {
  $carimbo = 0;
  $vistos  = [];
  foreach (explode(',', $cabecalho) as $parte) {
    $par = explode('=', trim($parte), 2);
    if (count($par) !== 2) { continue; }
    if ($par[0] === 't')  { $carimbo = (int) $par[1]; }
    if ($par[0] === 'v1') { $vistos[] = $par[1]; }
  }
  if ($carimbo === 0 || $vistos === []) { return false; }

  /* carimbo velho é chamada repetida fora de hora, ou gravada e reenviada */
  if (abs(time() - $carimbo) > TOLERANCIA) { return false; }

  $esperado = hash_hmac('sha256', $carimbo . '.' . $corpo, $segredo);
  foreach ($vistos as $v) {
    /* hash_equals compara em tempo constante: comparar com == deixaria medir
       o tempo da resposta e descobrir a assinatura byte a byte */
    if (hash_equals($esperado, $v)) { return true; }
  }
  return false;
}

if (!confere($corpo, $assinado, $segredo)) {
  error_log('[dext] webhook com assinatura inválida de ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
  encerra(400, 'assinatura inválida');
}

/* =========================================================================
   2) o evento
   ========================================================================= */
$evento = json_decode($corpo, true);
if (!is_array($evento)) { encerra(400, 'corpo inválido'); }

$tipo = (string) ($evento['type'] ?? '');
$id   = (string) ($evento['id'] ?? '');
$obj  = (array) ($evento['data']['object'] ?? []);

/* O modo de teste manda evento pela mesma porta e o e-mail chega na mesma
   caixa do de verdade. Em 06 e 10/11 um "Cartão recusado" de uma fatura de
   teste foi lido como cliente real. O assunto passa a avisar, e enquanto a
   conta não virar para produção isso vale para todo e-mail que sair daqui. */
$ehTeste = array_key_exists('livemode', $evento) && $evento['livemode'] === false;
$assuntoDe = static fn(string $a): string => $ehTeste ? '[TESTE] ' . $a : $a;

/* A mesma resposta, num lugar que as funções lá embaixo alcancem: a trava do
   painel precisa dela e função não vê variável de fora.

   Quem manda aqui é o livemode do PRÓPRIO EVENTO, não a porta. Então evento
   de teste que chegasse pelo endereço de produção fica barrado igual, e a
   trava não depende de ninguém ter configurado o endpoint certo no painel da
   Stripe. Sem o campo, trata como produção: é o que acontecia antes desta
   linha existir, e errar para esse lado não cria casa nenhuma à toa. */
define('EVENTO_DE_TESTE', $ehTeste);

if (!in_array($tipo, [
  'checkout.session.completed', 'invoice.payment_failed', 'invoice.paid',
  'customer.subscription.deleted', 'customer.subscription.updated',
  'customer.subscription.trial_will_end',
], true)) {
  encerra(200, 'ignorado: ' . $tipo);
}

/* A Stripe reenvia o mesmo evento quando a resposta demora ou dá erro. A marca
   impede que o mesmo aviso chegue três vezes ao adm@.

   Ela NÃO corta o resto: se o painel estiver fora do ar, esta resposta vai ser
   500 de propósito, para a Stripe tentar de novo, e na volta a chamada ao
   painel precisa acontecer outra vez. O painel ignora id_evento repetido, então
   repetir lá é seguro; repetir o e-mail é que não é. */
$marca    = sys_get_temp_dir() . '/dext-stripe-' . preg_replace('/[^a-zA-Z0-9_]/', '', $id);
$repetido = $id !== '' && is_file($marca) && filemtime($marca) > time() - 86400;
@touch($marca);

/* =========================================================================
   utilidades
   ========================================================================= */
date_default_timezone_set('America/Sao_Paulo');
$e     = static fn(string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$limpa = static fn(string $t): string => str_replace(["\r", "\n"], ' ', $t);

/* WhatsApp do cliente, para responder em um clique */
function zap(string $telefone): string {
  $d = preg_replace('/\D+/', '', $telefone) ?? '';
  if (strlen($d) >= 10 && strlen($d) <= 11) { $d = '55' . $d; }
  return (strlen($d) >= 12 && strlen($d) <= 13) ? 'https://wa.me/' . $d : '';
}

function reais(?int $centavos): string {
  return $centavos === null ? '' : 'R$ ' . number_format($centavos / 100, 2, ',', '.');
}

function quando(?int $ts): string {
  return ($ts === null || $ts <= 0) ? '' : date('d/m/Y', $ts);
}

/* Os eventos de assinatura trazem só o id do cliente, então o nome, o e-mail
   e o telefone vêm de uma busca. Falha em silêncio: aviso sem telefone ainda
   serve, e derrubar o webhook faria a Stripe repetir o evento. */
function buscaCliente(string $idCliente, string $chave): array {
  if ($idCliente === '' || $chave === '') { return []; }
  $c = stripeBusca('/v1/customers/' . rawurlencode($idCliente), $chave);
  return [
    'nome'     => trim((string) ($c['name']  ?? '')),
    'email'    => trim((string) ($c['email'] ?? '')),
    'telefone' => trim((string) ($c['phone'] ?? '')),
  ];
}

/* O nome do plano chega em minúscula, do jeito que o botão do site mandou.
   No e-mail do cliente ele aparece como nome próprio. */
const PLANOS = [
  'completo'    => 'Completo',
  'clientes'    => 'Clientes',
  'pessoas'     => 'Pessoas',
  'financeiro'  => 'Financeiro',
  'operacional' => 'Operacional',
];

/* O portal da Stripe pergunta o motivo ao cancelar, e a resposta vem em
   inglês, em código. Traduzido vale como pesquisa de perda. */
const MOTIVOS = [
  'too_expensive'    => 'Achou caro',
  'missing_features' => 'Faltou funcionalidade',
  'switched_service' => 'Foi para outro serviço',
  'unused'           => 'Não estava usando',
  'customer_service' => 'Atendimento',
  'too_complex'      => 'Achou complicado',
  'low_quality'      => 'Qualidade abaixo do esperado',
  'other'            => 'Outro',
];

/* =========================================================================
   3) o que dizer em cada caso
   ========================================================================= */
/* Cada evento devolve a mesma forma: o aviso é montado uma vez só, lá embaixo. */

$aviso  = null;   // o que vai para o adm@
$boas   = null;   // o que vai para o cliente, só na venda
$painel = null;   // o que vai para o Dext Sistema de Gestão, em todos

/* A data que o painel chama de fim_periodo. Nas versões novas da API ela
   mudou de lugar: saiu da assinatura e foi para cada item dela. Lemos os dois
   para a conta não quebrar no dia em que a Stripe virar a versão da conta. */
function fimDoPeriodo(array $assinatura): string {
  $ts = (int) ($assinatura['current_period_end']
            ?? $assinatura['items']['data'][0]['current_period_end'] ?? 0);
  return $ts > 0 ? date('Y-m-d', $ts) : '';
}

if ($tipo === 'checkout.session.completed') {
  $cli         = (array) ($obj['customer_details'] ?? []);
  $nome        = trim((string) ($cli['name']  ?? ''));
  $email       = trim((string) ($cli['email'] ?? ''));
  $telefone    = trim((string) ($cli['phone'] ?? ''));
  $plano       = trim((string) ($obj['metadata']['plano'] ?? ''));
  /* A campanha de onde a venda veio, quando veio de uma. Lista fechada dos
     dois lados, combinada com o dev do sistema em 05/12/2026: só 'luz-acesa'
     conta, e qualquer outra coisa é venda sem campanha. Lista fechada porque
     metadata é texto livre e a conta da Stripe é superfície compartilhada:
     sem a peneira, o que um Payment Link de fora escrevesse aqui chegaria ao
     aviso da equipe como campanha boa. */
  $campanha    = (($obj['metadata']['campanha'] ?? '') === 'luz-acesa') ? 'luz-acesa' : '';
  $assinatura  = trim((string) ($obj['subscription'] ?? ''));
  /* O nome da casa chega por dois caminhos, conforme quem abriu a sessão.
     O checkout do site pergunta num campo próprio da Stripe; o Gestor, que
     desde a 0.601.0 abre o checkout da tela /teste, já perguntou na tela dele
     e manda em metadata[restaurante]. Ler só o campo da Stripe deixaria o
     aviso da venda sem o nome da casa justamente nas vendas novas, e sem dar
     erro nenhum: o assunto sairia com o nome da pessoa e a linha some. */
  $restaurante = '';
  foreach ((array) ($obj['custom_fields'] ?? []) as $campo) {
    if (($campo['key'] ?? '') === 'restaurante') {
      $restaurante = trim((string) ($campo['text']['value'] ?? ''));
    }
  }
  if ($restaurante === '') {
    $restaurante = trim((string) ($obj['metadata']['restaurante'] ?? ''));
  }

  /* Grava o restaurante na assinatura e traz a assinatura de volta. Sem a
     gravação, o aviso de cancelamento e o de cartão recusado chegariam sabendo
     o nome da pessoa e não o da casa, que é como o comercial reconhece o
     cliente. O expand pede o cartão junto: a resposta deste POST já é tudo o
     que o e-mail de boas-vindas precisa, e evita uma segunda ida à Stripe. */
  $assin = [];
  if ($assinatura !== '' && $chave !== '') {
    $campos = ['expand[0]' => 'default_payment_method'];
    if ($restaurante !== '') { $campos['metadata[restaurante]'] = $restaurante; }
    if ($plano !== '')       { $campos['metadata[plano]']       = $plano; }
    /* 🚨 A marca da campanha vai DE NOVO, mesmo que o painel já a tenha
       gravado no subscription_data ao abrir o checkout. Motivo: a
       documentação da Stripe não diz se um POST com metadata[chave] funde as
       chaves ou substitui o objeto inteiro. Ela só diz como apagar uma chave
       e como apagar todas. Conferido em 05/12/2026, e é omissa mesmo.
       Reenviando, o resultado é o mesmo nas duas leituras possíveis, e a
       marca da campanha para de depender de uma suposição minha sobre o
       provedor. Se um dia alguém medir e provar que funde, esta linha fica:
       ela não custa nada e o custo de estar errado é a campanha inteira sem
       marca, descoberta em janeiro. */
    if ($campanha !== '')    { $campos['metadata[campanha]']    = $campanha; }

    [$st, $cru, $falha] = stripeChama('POST', '/v1/subscriptions/' . rawurlencode($assinatura), $campos, $chave);
    if ($falha !== '' || $st !== 200) {
      error_log('[dext] não li a assinatura ' . $assinatura . ' (' . $st . ') ' . $falha);
    } else {
      $assin = (array) (json_decode($cru, true) ?: []);
    }
  }

  /* As datas e o valor que o cliente precisa ver só existem na assinatura: a
     sessão do checkout não sabe quando o teste acaba nem quanto vai custar. */
  $fimTeste = isset($assin['trial_end']) ? (int) $assin['trial_end'] : 0;
  $preco    = (array) ($assin['items']['data'][0]['price'] ?? []);
  $mensal   = isset($preco['unit_amount']) ? (int) $preco['unit_amount'] : null;
  /* default_payment_method vem objeto com o expand e string sem ele. Ler
     ['card'] de uma string acende um warning, e warning impresso antes da
     resposta é o jeito conhecido de quebrar este projeto. */
  $pm     = $assin['default_payment_method'] ?? null;
  $cartao = is_array($pm) ? trim((string) ($pm['card']['last4'] ?? '')) : '';
  /* A impressão do cartão, pedida pelo sistema em 20/11. Não é o número nem
     os quatro dígitos: é um identificador estável que a Stripe dá para o
     MESMO cartão, sem permitir voltar ao número. É com ela que o sistema
     cumpre "um teste grátis por cartão". Sem ela, o mesmo cartão abria uma
     casa nova a cada compra, e trinta dias grátis viram infinitos.
     Filtrada contra o formato que o sistema aceita: o que não casar vai
     vazio, porque campo sujo lá dentro é pior do que campo ausente. */
  $impressao = is_array($pm) ? trim((string) ($pm['card']['fingerprint'] ?? '')) : '';
  if (!preg_match('/^[A-Za-z0-9]{8,40}$/', $impressao)) { $impressao = ''; }

  /* Quem abriu o checkout decide quem fala com o cliente.
     Venda que nasceu na tela /teste do Gestor traz client_reference_id: o
     Gestor manda UM e-mail só, com o acesso ao sistema, as datas, o valor e o
     link de cancelamento. Decisão dele, 15/11/2026: «Um só, com tudo». O
     e-mail tem de sair de lá porque o endereço do sistema do cliente só
     existe minutos depois do pagamento, e aqui não dá para saber qual é.
     Venda pelo checkout do próprio site não tem ref, e aí o e-mail continua
     saindo daqui: é ele que cumpre a cláusula 6 dos Termos e a exigência das
     bandeiras de mandar o link de cancelamento em teste grátis. */
  $refPedido = trim((string) ($obj['client_reference_id'] ?? ''));

  /* Peneira de formato, por causa de quem pode criar o ref amanhã. Hoje
     nenhum checkout deste site nasce com ref, e o único que nasce com ele é
     o do painel, que o monta sozinho. Mas a conta da Stripe é superfície
     compartilhada: um Payment Link criado lá aceita ?client_reference_id=
     de quem abrir o link, e sem esta linha a string de um estranho chegaria
     ao painel como referência boa de pedido. Limpo em vez de recusar, para
     a venda não se perder: sem ref, a venda é tratada como nascida aqui, que
     é o que ela é, e o painel procura a assinatura pelo customer da Stripe.
     Pelo e-mail ele não acha: isso fechou em 15/11/2026. Quando nenhuma
     assinatura tem aquele customer, ele abre um pedido novo e avisa a equipe.

     O formato é o do painel, confirmado pelo dev do sistema em 20/11/2026:
     pedido_ seguido de dígitos, e ele recusa o resto do lado dele também. É
     um contrato entre os dois lados, então ATENÇÃO: se o painel passar a
     mandar outro formato de referência, esta linha tem de mudar junto, senão
     ela apaga a referência nova em silêncio. A venda não quebra quando isso
     acontece, só volta a ser tratada como nascida aqui.

     A peneira não prova posse e não tenta: pedido_7 de outra casa é um
     formato válido. Quem prova é o painel, conferindo se o e-mail do
     checkout é o mesmo do pedido. */
  if (!preg_match('/^pedido_\d{1,32}$/', $refPedido)) { $refPedido = ''; }
  if (EMAIL_DE_ACESSO_SAI_DAQUI && $email !== '' && $refPedido === '') {
    $boas = ['nome' => $nome, 'restaurante' => $restaurante, 'email' => $email,
             'plano' => PLANOS[$plano] ?? $plano, 'fim_teste' => $fimTeste,
             'mensal' => $mensal, 'cartao' => $cartao];
  }

  /* O país decide idioma, fuso e documento fiscal do sistema do cliente. Vem
     do endereço que a Stripe coletou; sem ele o painel assume Brasil, que é
     onde está quase toda a base. */
  $painel = [
    'customer'     => trim((string) ($obj['customer'] ?? '')),
    'subscription' => $assinatura,
    /* A referência do pedido, quando a sessão nasceu na tela /teste do Gestor.
       Com ela o painel acha o pedido direto, mas só se o e-mail do pagamento
       bater com o do pedido: se não bater, ele recusa a referência. Sem ela,
       o painel vai pelo customer da Stripe, nunca pelo e-mail. Confirmado com
       o dev do sistema em 15/11/2026. */
    'ref'          => $refPedido,
    'plano'        => $plano,
    'restaurante'  => $restaurante,
    'nome'         => $nome,
    'email'        => $email,
    'telefone'     => $telefone,
    'pais'         => strtoupper(trim((string) ($cli['address']['country'] ?? ''))),
    'fim_periodo'  => fimDoPeriodo($assin),

    /* ---- o que a casa precisa para nascer sozinha (contrato de 20/11) ----
       Todos opcionais: o que faltar, o sistema completa. O painel continua
       sendo a única porta e o segredo continua sendo um só. */

    /* A lookup key manda mais do que o plano, e por um motivo: o nome do
       plano é texto que o comercial muda quando quiser, a lookup key é o que
       está preso ao preço que a pessoa pagou. Se vier vazia, o sistema cai no
       plano; se vier desconhecida, ele prefere avisar a equipe a abrir a casa
       errada. */
    'lookup_key'   => trim((string) ($preco['lookup_key'] ?? '')),

    /* O id do preço que a pessoa pagou, pedido pelo dev do sistema em
       05/12/2026 para a troca de preço pelo Gestor (0.634.0). Quando o
       Fellipe muda o valor de um plano, a Stripe ganha um preço novo, a
       lookup key muda de preço e o preço antigo é ARQUIVADO e fica SEM
       lookup key. Quem já assina continua no preço antigo, como manda a
       cláusula 7 dos Termos. Daí o id: é o que não muda. Com ele o sistema
       reconhece o plano de um assinante antigo, cujo preço não tem mais
       lookup key, e também de uma venda que por algum motivo não traga a
       metadata. A lookup key continua indo porque é ela que manda na venda
       nova; o id é a rede de baixo. */
    'preco'        => trim((string) ($preco['id'] ?? '')),

    /* CPF ou CNPJ e endereço completo: sem os dois não sai NFS-e, e os Termos
       prometem nota a cada cobrança. Agora o checkout os coleta. */
    'doc_fiscal'   => trim((string) ($cli['tax_ids'][0]['value'] ?? '')),
    'endereco'     => (static function (array $e): array {
        return [
          'linha1'        => trim((string) ($e['line1']       ?? '')),
          'linha2'        => trim((string) ($e['line2']       ?? '')),
          'cidade'        => trim((string) ($e['city']        ?? '')),
          'codigo_postal' => trim((string) ($e['postal_code'] ?? '')),
          'estado'        => trim((string) ($e['state']       ?? '')),
          'pais'          => strtoupper(trim((string) ($e['country'] ?? ''))),
        ];
      })((array) ($cli['address'] ?? [])),

    /* 🚨 Vai CRU, e isto é uma correção, não uma preferência. Eu mandava a
       data já formada em UTC, achando que poupava trabalho do outro lado. O
       sistema mediu: compra feita no Brasil entre as 21h e a meia-noite caía
       no dia seguinte em UTC, e o e-mail dizia ao cliente uma data a mais.
       Quem sabe o fuso da casa é o sistema, então quem forma a data é ele. */
    'fim_teste'    => $fimTeste > 0 ? $fimTeste : '',

    /* A impressão do cartão, para o sistema poder limitar um teste grátis por
       cartão. Nome do campo pedido por ele; não confundir com o 'cartao' do
       e-mail de boas-vindas, que são os quatro últimos dígitos. */
    'cartao'       => $impressao,

    /* O link do portal vive na config do site, não no evento. Vai junto para
       o e-mail de acesso poder dizer "cancele quando quiser", que é o que a
       cláusula 6 promete e o que as bandeiras exigem em teste grátis. */
    'portal'       => trim((string) ($cfg['portal_link'] ?? '')),

    /* O idioma em que a pessoa comprou, não o do país do cartão. */
    'idioma'       => (static function (string $i): string {
        return in_array($i, ['pt-BR','pt-PT','en','es'], true) ? $i : '';
      })(trim((string) ($obj['metadata']['idioma'] ?? ''))),
  ];

  $aviso = [
    'kicker'  => 'Nova assinatura',
    'titulo'  => $restaurante !== '' ? $restaurante : $nome,
    'sub'     => trim($plano . ' · ' . date('d/m/Y \à\s H:i'), ' ·'),
    'linhas'  => ['Nome' => $nome, 'Restaurante' => $restaurante, 'E-mail' => $email,
                  'WhatsApp' => $telefone, 'Plano' => $plano,
                  'Campanha' => $campanha === 'luz-acesa' ? 'Luz Acesa' : '',
                  'Assinatura' => $assinatura],
    /* Quem lê este aviso é quem vai entregar. Numa venda da Luz Acesa há
       trabalho combinado com data, e a pessoa precisa saber disso ao abrir
       o e-mail, não ao conferir uma planilha depois. Campo vazio não vira
       linha, então fora da campanha o aviso sai igual ao de sempre. */
    'recado'  => 'A casa já existe: a assinatura vem de quem já estava testando. Nada a criar à mão.'
                 . ($campanha === 'luz-acesa'
                    ? ' Esta veio da Luz Acesa: há configuração assistida nas duas primeiras semanas e 90 dias de acompanhamento para agendar.'
                    : ''),
    'assunto' => 'Nova assinatura · ' . ($restaurante !== '' ? $restaurante : $nome) . ' · ' . $plano,
    'email'   => $email,
    'telefone'=> $telefone,
    'link'    => $assinatura !== '' ? PAINEL . $assinatura : '',
  ];
}

elseif ($tipo === 'invoice.payment_failed') {
  /* A fatura já traz o cliente: não precisa buscar. */
  $nome       = trim((string) ($obj['customer_name']  ?? ''));
  $email      = trim((string) ($obj['customer_email'] ?? ''));
  $telefone   = trim((string) ($obj['customer_phone'] ?? ''));
  $assinatura = trim((string) ($obj['subscription'] ?? ''));
  $tentativa  = (int) ($obj['attempt_count'] ?? 0);
  $proxima    = quando(isset($obj['next_payment_attempt']) ? (int) $obj['next_payment_attempt'] : null);
  $valor      = reais(isset($obj['amount_due']) ? (int) $obj['amount_due'] : null);

  /* A fatura traz o nome só quando ele foi preenchido na venda. Sem ele o
     aviso saía como "Cliente", que não diz a quem ligar. O cadastro na
     Stripe sabe: uma ida a mais vale mais do que um aviso cego. */
  if ($nome === '' || $email === '' || $telefone === '') {
    $c        = buscaCliente((string) ($obj['customer'] ?? ''), $chave);
    $nome     = $nome     !== '' ? $nome     : trim((string) ($c['nome']     ?? ''));
    $email    = $email    !== '' ? $email    : trim((string) ($c['email']    ?? ''));
    $telefone = $telefone !== '' ? $telefone : trim((string) ($c['telefone'] ?? ''));
  }

  /* o restaurante foi gravado na assinatura na hora da venda */
  $restaurante = '';
  $a = [];
  if ($assinatura !== '' && $chave !== '') {
    $a = stripeBusca('/v1/subscriptions/' . rawurlencode($assinatura), $chave);
    $restaurante = trim((string) ($a['metadata']['restaurante'] ?? ''));
  }

  $painel = [
    'customer'     => trim((string) ($obj['customer'] ?? '')),
    'subscription' => $assinatura,
    'plano'        => trim((string) ($a['metadata']['plano'] ?? '')),
    'restaurante'  => $restaurante,
    'nome'         => $nome,
    'email'        => $email,
    'telefone'     => $telefone,
    'pais'         => strtoupper(trim((string) ($obj['customer_address']['country'] ?? ''))),
    'fim_periodo'  => fimDoPeriodo($a),
  ];

  $plano    = trim((string) ($a['metadata']['plano'] ?? ''));
  $cliente  = trim((string) ($obj['customer'] ?? ''));
  /* Sem nome, sem restaurante e sem e-mail, o aviso ainda precisa dizer de
     quem se trata: o ID do cliente é o que resta, e é o que abre o cadastro
     na Stripe. "Cliente" sozinho não leva a lugar nenhum. */
  $quem = $restaurante !== '' ? $restaurante
        : ($nome !== '' ? $nome
        : ($email !== '' ? $email
        : ($cliente !== '' ? $cliente : 'Cliente')));

  $aviso = [
    'kicker'  => 'Cartão recusado',
    'titulo'  => $quem,
    'sub'     => trim($valor . ' · tentativa ' . $tentativa, ' ·'),
    'linhas'  => ['Nome' => $nome, 'Restaurante' => $restaurante, 'E-mail' => $email,
                  'WhatsApp' => $telefone, 'Plano' => PLANOS[$plano] ?? $plano,
                  'Valor' => $valor,
                  'Tentativa' => $tentativa > 0 ? (string) $tentativa : '',
                  'Próxima tentativa' => $proxima, 'Assinatura' => $assinatura,
                  'Cliente' => $cliente],
    'recado'  => 'A Stripe tenta de novo sozinha. No 7.º dia sem pagar, o painel suspende o '
               . 'sistema do cliente, com os dados guardados. Vale ligar antes disso.',
    'assunto' => 'Cartão recusado · ' . $quem,
    'email'   => $email,
    'telefone'=> $telefone,
    'link'    => $assinatura !== '' ? PAINEL . $assinatura : '',
  ];
}

/* Os dois eventos abaixo só interessam ao painel: um reabre o acesso de quem
   pagou depois de uma falha, o outro troca as partes do sistema quando o
   cliente muda de plano. Nenhum dos dois vira e-mail, porque acontecem no
   funcionamento normal e encheriam a caixa do adm@ até ninguém mais ler. */
elseif ($tipo === 'invoice.paid' || $tipo === 'customer.subscription.updated') {
  $ehFatura   = $tipo === 'invoice.paid';
  $assinatura = trim((string) ($ehFatura ? ($obj['subscription'] ?? '') : ($obj['id'] ?? '')));

  $a = $ehFatura && $assinatura !== '' && $chave !== ''
     ? stripeBusca('/v1/subscriptions/' . rawurlencode($assinatura), $chave)
     : $obj;

  $painel = [
    'customer'     => trim((string) ($obj['customer'] ?? '')),
    'subscription' => $assinatura,
    'plano'        => trim((string) ($a['metadata']['plano'] ?? '')),
    'restaurante'  => trim((string) ($a['metadata']['restaurante'] ?? '')),
    'nome'         => '', 'email' => '', 'telefone' => '', 'pais' => '',
    'fim_periodo'  => fimDoPeriodo($a),
  ];
}

elseif ($tipo === 'customer.subscription.deleted') {
  $cli         = buscaCliente((string) ($obj['customer'] ?? ''), $chave);
  $plano       = trim((string) ($obj['metadata']['plano'] ?? ''));
  $restaurante = trim((string) ($obj['metadata']['restaurante'] ?? ''));
  $assinatura  = trim((string) ($obj['id'] ?? ''));
  $det         = (array) ($obj['cancellation_details'] ?? []);

  $painel = [
    'customer'     => trim((string) ($obj['customer'] ?? '')),
    'subscription' => $assinatura,
    'plano'        => $plano,
    'restaurante'  => $restaurante,
    'nome'         => $cli['nome'] ?? '',
    'email'        => $cli['email'] ?? '',
    'telefone'     => $cli['telefone'] ?? '',
    'pais'         => '',
    'fim_periodo'  => fimDoPeriodo($obj),
  ];
  $motivo      = MOTIVOS[(string) ($det['feedback'] ?? '')] ?? '';
  $comentario  = trim((string) ($det['comment'] ?? ''));

  $aviso = [
    'kicker'  => 'Cancelamento',
    'titulo'  => $restaurante !== '' ? $restaurante : ($cli['nome'] ?? 'Cliente'),
    'sub'     => trim($plano . ' · ' . date('d/m/Y'), ' ·'),
    'linhas'  => ['Nome' => $cli['nome'] ?? '', 'Restaurante' => $restaurante,
                  'E-mail' => $cli['email'] ?? '', 'WhatsApp' => $cli['telefone'] ?? '',
                  'Plano' => $plano, 'Motivo' => $motivo, 'Comentário' => $comentario,
                  'Assinatura' => $assinatura],
    /* Sem os prazos escritos aqui de propósito: eles mudam com o cancelamento
       feito pelo próprio dono (0.651 e 0.652 do painel, ainda não no ar) e com
       a revisão dos Termos que está com o Jurídico. Texto que repete número
       vira mentira no dia da subida, e este e-mail é o que a equipe lê. */
    'recado'  => 'O painel já fechou o acesso. Os prazos de exportação e de '
               . 'exclusão dos dados são os dos Termos de Uso em vigor.',
    'assunto' => 'Cancelamento · ' . ($restaurante !== '' ? $restaurante : ($cli['nome'] ?? 'cliente')),
    'email'   => $cli['email'] ?? '',
    'telefone'=> $cli['telefone'] ?? '',
    'link'    => $assinatura !== '' ? PAINEL . $assinatura : '',
  ];
}

elseif ($tipo === 'customer.subscription.trial_will_end') {
  $cli         = buscaCliente((string) ($obj['customer'] ?? ''), $chave);
  $plano       = trim((string) ($obj['metadata']['plano'] ?? ''));
  $restaurante = trim((string) ($obj['metadata']['restaurante'] ?? ''));
  $assinatura  = trim((string) ($obj['id'] ?? ''));
  $fim         = quando(isset($obj['trial_end']) ? (int) $obj['trial_end'] : null);

  $painel = [
    'customer'     => trim((string) ($obj['customer'] ?? '')),
    'subscription' => $assinatura,
    'plano'        => $plano,
    'restaurante'  => $restaurante,
    'nome'         => $cli['nome'] ?? '',
    'email'        => $cli['email'] ?? '',
    'telefone'     => $cli['telefone'] ?? '',
    'pais'         => '',
    'fim_periodo'  => fimDoPeriodo($obj),
  ];

  $aviso = [
    'kicker'  => 'O teste está acabando',
    'titulo'  => $restaurante !== '' ? $restaurante : ($cli['nome'] ?? 'Cliente'),
    'sub'     => trim($plano . ($fim !== '' ? ' · primeira cobrança em ' . $fim : ''), ' ·'),
    'linhas'  => ['Nome' => $cli['nome'] ?? '', 'Restaurante' => $restaurante,
                  'E-mail' => $cli['email'] ?? '', 'WhatsApp' => $cli['telefone'] ?? '',
                  'Plano' => $plano, 'Primeira cobrança' => $fim, 'Assinatura' => $assinatura],
    'recado'  => 'Boa hora para ligar e perguntar se está tudo certo, antes de a primeira '
               . 'mensalidade cair. Quem é ouvido antes da cobrança cancela menos.',
    'assunto' => 'Teste acabando · ' . ($restaurante !== '' ? $restaurante : ($cli['nome'] ?? 'cliente')),
    'email'   => $cli['email'] ?? '',
    'telefone'=> $cli['telefone'] ?? '',
    'link'    => $assinatura !== '' ? PAINEL . $assinatura : '',
  ];
}

/* =========================================================================
   4) o painel do sistema
   =========================================================================
   Vai primeiro, antes dos e-mails: é ele que abre, suspende e fecha a conta
   do cliente. Se falhar, esta resposta é 500 e a Stripe traz o evento de
   volta mais tarde. O e-mail não repete nessa volta, porque a marca lá em
   cima já foi posta; a chamada aqui repete, e o painel ignora id_evento
   repetido justamente para isso. */
function chamaPainel(array $dados, string $tipo, string $id, int $criado): array {
  if (!is_file(SEGREDO_ARQ)) { return [0, 'sem o arquivo do segredo (' . SEGREDO_ARQ . ')']; }
  $segredo = trim((string) require SEGREDO_ARQ);
  if (strlen($segredo) < 32) { return [0, 'segredo com menos de 32 caracteres']; }

  $corpo = json_encode(
    ['evento' => $tipo, 'id_evento' => $id, 'criado' => (string) $criado] + $dados,
    JSON_UNESCAPED_UNICODE);

  $ts    = (string) time();
  $nonce = bin2hex(random_bytes(16));   // 32 caracteres, letras e números

  $ch = curl_init(PAINEL_URL);
  curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $corpo,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 8,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER     => [
      'Content-Type: application/json',
      'X-Dext-Ts: ' . $ts,
      'X-Dext-Nonce: ' . $nonce,
      'X-Dext-Assinatura: ' . hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . $corpo, $segredo),
    ],
  ]);
  $resp = curl_exec($ch);
  $erro = curl_error($ch);
  $st   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
  /* sem curl_close() de propósito, pelo mesmo motivo do stripe.php */

  if ($resp === false) { return [0, 'cURL: ' . ($erro ?: 'falhou')]; }
  return [$st, mb_substr((string) $resp, 0, 200)];
}

/* A chamada ao painel é a ÚLTIMA coisa que acontece, depois dos e-mails, e
   esta função é quem encerra a resposta nos dois caminhos.

   A ordem importa e eu errei nela antes de testar: com o painel na frente,
   enquanto o segredo não existisse a resposta seria 500 e nenhum e-mail
   sairia. Ou seja, no dia da primeira venda de verdade, ninguém ficaria
   sabendo dela. Agora o aviso humano sai sempre, e a Stripe traz o evento de
   volta até o painel aceitar. */
function fechaComPainel(?array $painel, string $tipo, string $id, int $criado, string $resto): never {
  /* ---- a trava do painel, DESLIGADA, e o motivo de ficar desligada ----
     Ela existe pronta, mas vale false, e ligar é trocar uma palavra na
     constante lá em cima. Mesmo arranjo do EMAIL_DE_ACESSO_SAI_DAQUI: as duas
     pontas não viram no mesmo minuto, então o padrão é o lado que não quebra
     ninguém.

     Eu escrevi esta trava em 06/12 achando que ela impedia uma assinatura de
     brincadeira de abrir restaurante de verdade. O dev do sistema mostrou que
     ela faria mal, não bem, por duas razões que eu não tinha:

     1. O painel do Dext NÃO lê o livemode. O DextAssinaturas trata os seis
        eventos igual, venham do modo que vierem, e não há sandbox, flag nem
        slug reservado para onde desviar. Não existe um painel de teste.

     2. O "Assinar" das casas em teste grátis sai do próprio painel, com a
        chave que está no config/stripe.php DELE. Se essa chave ainda for de
        teste, todo evento desse caminho chega com livemode false, e com a
        trava ligada nenhuma casa passaria a paga: nem as de teste, nem as
        de verdade. Qual chave o painel tem, ninguém confirmou ainda.

     E o risco que eu queria evitar é menor do que eu desenhei: desde 20/11 a
     casa só nasce no "Aprovar e criar" do Gestor, nunca sozinha a partir de um
     checkout, e é por isso que o aviso de venda deste arquivo já diz "a casa
     já existe". Um evento de teste no painel suja o estado de uma casa; não
     cria cliente nenhum.

     Então, para ligar, as duas coisas juntas: o Fellipe confirma que o painel
     do Dext está com a chave de produção, e aí esta trava passa a valer a
     frase que ela promete. Antes disso, ligar quebra a venda direta. */
  if (PAINEL_RECUSA_TESTE && EVENTO_DE_TESTE) { encerra(200, 'teste: painel não chamado, ' . $resto); }

  if ($painel === null) { encerra(200, $resto); }

  [$st, $diz] = chamaPainel($painel, $tipo, $id, $criado);

  if ($st === 200) { encerra(200, 'painel ok, ' . $resto); }

  if ($st === 400) {
    /* 400 é dado mal montado deste lado: insistir não conserta e só faria a
       Stripe repetir por três dias. Responde 200, mas grita no log, porque
       quer dizer que uma venda não virou conta e alguém precisa olhar. */
    error_log('[dext] PAINEL RECUSOU 400 em ' . $tipo . ' (' . $id . '): ' . $diz);
    encerra(200, 'painel 400, dado errado deste lado (' . $diz . '), ' . $resto);
  }

  error_log('[dext] painel falhou (' . $st . ') em ' . $tipo . ' (' . $id . '): ' . $diz);
  encerra(500, 'painel falhou (' . $st . '): ' . $diz . ' | ' . $resto . ' | tente de novo');
}

$criado = (int) ($evento['created'] ?? time());

/* Eventos que só interessam ao painel acabam aqui, e o repetido também: o
   e-mail dele já saiu na primeira passagem. */
if ($aviso === null || $repetido) {
  fechaComPainel($painel, $tipo, $id, $criado, ($repetido ? 'repetido' : $tipo));
}

/* =========================================================================
   5) o aviso para o adm@
   ========================================================================= */
const R_ROTULO = 'font:600 11px/1.4 Helvetica,Arial,sans-serif;letter-spacing:.12em;text-transform:uppercase;color:#9a9a9a';
const R_TEXTO  = 'font:400 16px/1.6 Helvetica,Arial,sans-serif;color:#111111';

$wa = zap((string) $aviso['telefone']);

$linhas = '';
foreach ($aviso['linhas'] as $rotulo => $valor) {
  $valor = trim((string) $valor);
  if ($valor === '') { continue; }          // campo vazio não vira linha em branco
  $mostra = $e($valor);
  if ($rotulo === 'E-mail')   { $mostra = '<a href="mailto:' . $e($valor) . '" style="color:#e81840;text-decoration:none">' . $mostra . '</a>'; }
  if ($rotulo === 'WhatsApp' && $wa !== '') { $mostra = '<a href="' . $e($wa) . '" style="color:#e81840;text-decoration:none">' . $mostra . '</a>'; }
  if ($rotulo === 'Assinatura' || $rotulo === 'Cliente') { $mostra = '<span style="font-family:ui-monospace,Menlo,monospace;font-size:13px;color:#9a9a9a">' . $mostra . '</span>'; }
  $linhas .= '<tr>'
    . '<td valign="top" style="padding:14px 0;border-bottom:1px solid #ececeb;' . R_ROTULO . ';white-space:nowrap">' . $e((string) $rotulo) . '</td>'
    . '<td valign="top" style="padding:14px 0 14px 24px;border-bottom:1px solid #ececeb;' . R_TEXTO . '">' . $mostra . '</td>'
    . '</tr>';
}

$botoes = '';
if (($aviso['email'] ?? '') !== '') {
  $botoes .= '<td><a href="mailto:' . $e((string) $aviso['email']) . '" style="display:inline-block;background:#e81840;color:#ffffff;font:600 14px/1 Helvetica,Arial,sans-serif;padding:15px 24px;border-radius:4px;text-decoration:none">Responder por e-mail</a></td>';
}
if ($wa !== '') {
  $botoes .= '<td style="padding-left:10px"><a href="' . $e($wa) . '" style="display:inline-block;background:#ffffff;border:1px solid #262626;color:#111111;font:600 14px/1 Helvetica,Arial,sans-serif;padding:14px 22px;border-radius:4px;text-decoration:none">Chamar no WhatsApp</a></td>';
}
if (($aviso['link'] ?? '') !== '') {
  $botoes .= '<td style="padding-left:10px"><a href="' . $e((string) $aviso['link']) . '" style="display:inline-block;background:#ffffff;border:1px solid #262626;color:#111111;font:600 14px/1 Helvetica,Arial,sans-serif;padding:14px 22px;border-radius:4px;text-decoration:none">Ver na Stripe</a></td>';
}

$miolo = '<tr><td style="padding:36px 36px 0">'
. '<div style="font:700 11px/1.4 Helvetica,Arial,sans-serif;letter-spacing:.18em;text-transform:uppercase;color:#e81840;margin-bottom:12px">' . $e((string) $aviso['kicker']) . '</div>'
. '<div style="font:700 26px/1.2 Helvetica,Arial,sans-serif;color:#111111;letter-spacing:-.02em">' . $e((string) $aviso['titulo']) . '</div>'
. '<div style="font:400 15px/1.5 Helvetica,Arial,sans-serif;color:#9a9a9a;margin-top:6px">' . $e((string) $aviso['sub']) . '</div></td></tr>'
. '<tr><td style="padding:26px 36px 0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $linhas . '</table></td></tr>'
. '<tr><td style="padding:26px 36px 0">'
. '<div style="border-left:3px solid #e81840;padding:4px 0 4px 18px;' . R_TEXTO . '">' . $e((string) $aviso['recado']) . '</div></td></tr>'
. ($botoes === '' ? '' : '<tr><td style="padding:26px 36px 36px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>' . $botoes . '</tr></table></td></tr>');

$html = smtpMolde($aviso['kicker'] . ' · Dext', $miolo,
  'Disparado pela Stripe · evento ' . $e($tipo)
  . '<br>Dext Estratégias Digitais LTDA · Tecnologia e gestão para restaurantes', SITE);

$texto = mb_strtoupper((string) $aviso['kicker']) . "\n\n" . $aviso['titulo'] . "\n" . $aviso['sub'] . "\n\n";
foreach ($aviso['linhas'] as $rotulo => $valor) {
  $valor = trim((string) $valor);
  if ($valor !== '') { $texto .= $rotulo . ': ' . $valor . "\n"; }
}
$texto .= "\n" . $aviso['recado'] . "\n\n" . SITE;

$cfgSmtp = smtpConfig(__DIR__ . '/contato-config.php');

$erro = '';
$saiuAviso = smtpEnvia($cfgSmtp, REMETENTE, DESTINO,
  $assuntoDe($limpa((string) $aviso['assunto'])), $html, $texto,
  ($aviso['email'] ?? '') !== '' ? $limpa((string) $aviso['email']) : '', $erro);

/* O aviso falhou, mas o evento aconteceu. Responder erro faria a Stripe
   repetir, e o comercial receberia o mesmo aviso várias vezes. Então a
   resposta segue 200 e o motivo vai junto: no painel da Stripe, em
   Entregas de eventos, dá para ler o que houve sem o log do servidor.
   A senha nunca entra aqui: o smtpFala mascara o AUTH. */
if (!$saiuAviso) { error_log('[dext] aviso "' . $tipo . '" não saiu: ' . $erro); }

/* =========================================================================
   5) e o cliente
   =========================================================================
   As regras da Visa e da Mastercard para teste grátis que vira assinatura
   pedem confirmação por e-mail com os termos e um jeito de cancelar, e o
   Decreto 7.962/2013 pede confirmação imediata com o contrato à mão. A
   Stripe manda o recibo dela; este é o nosso, e é o que cumpre a cláusula 6
   dos Termos, que promete o link de cancelamento por e-mail. */

$saiuBoas  = null;    // null = não havia o que mandar
$erroBoas  = '';

if ($boas !== null) {
  $portal = trim((string) ($cfg['portal_link'] ?? ''));
  if ($portal === '') {
    /* sem o link, o e-mail ainda vale a pena: ele confirma a venda e as datas.
       Mas a promessa de cancelar sozinho fica sem endereço, e isso precisa
       gritar em algum lugar. */
    error_log('[dext] ATENCAO: falta portal_link em stripe-config.php, '
      . 'o e-mail de boas-vindas saiu sem o link de cancelamento');
  }

  $dIni  = date('d/m/Y');
  $dFim  = quando($boas['fim_teste'] > 0 ? $boas['fim_teste'] : null);
  $vMes  = reais($boas['mensal']);
  $casa  = $boas['restaurante'] !== '' ? $boas['restaurante'] : 'o seu restaurante';
  $prim  = $boas['nome'] !== '' ? explode(' ', $boas['nome'])[0] : '';

  /* Cada frase só é dita quando o dado existe. Melhor uma linha a menos do que
     uma linha com buraco no meio, que é o que mais parece golpe num e-mail de
     cobrança. */
  $qualCartao = $boas['cartao'] !== '' ? 'o cartão final ' . $boas['cartao'] : 'o cartão cadastrado';
  $itens = [];
  $itens[] = 'Os 30 dias de teste começam hoje, ' . $dIni
           . ($dFim !== '' ? ', e vão até ' . $dFim : '') . '. Nesse período nada é cobrado.';
  if ($dFim !== '' && $vMes !== '') {
    $itens[] = 'No dia ' . $dFim . ', ' . $qualCartao . ' é cobrado em ' . $vMes
             . ' por mês, e assim todo mês, até você cancelar.';
  } elseif ($vMes !== '') {
    $itens[] = 'Terminado o teste, ' . $qualCartao . ' é cobrado em ' . $vMes
             . ' por mês, e assim todo mês, até você cancelar.';
  } else {
    $itens[] = 'Terminado o teste, ' . $qualCartao . ' passa a ser cobrado todo mês, até você cancelar.';
  }
  $itens[] = 'Sete dias antes do fim do teste, mandamos um lembrete.';
  $itens[] = $portal !== ''
    /* "link" e não "botão": na versão em texto puro, que é o que alguns
       programas de e-mail mostram, botão nenhum aparece */
    ? 'Sem fidelidade: você cancela quando quiser, sozinho, pelo link abaixo.'
    : 'Sem fidelidade: você cancela quando quiser. É só responder este e-mail ou chamar no WhatsApp.';

  $lista = '';
  foreach ($itens as $i) {
    $lista .= '<tr><td valign="top" style="padding:0 12px 12px 0;' . R_TEXTO . ';color:#e81840">&bull;</td>'
            . '<td valign="top" style="padding:0 0 12px 0;' . R_TEXTO . '">' . $e($i) . '</td></tr>';
  }

  $mioloB = '<tr><td style="padding:36px 36px 0">'
  . '<div style="font:700 11px/1.4 Helvetica,Arial,sans-serif;letter-spacing:.18em;text-transform:uppercase;color:#e81840;margin-bottom:12px">Assinatura confirmada</div>'
  . '<div style="font:700 26px/1.2 Helvetica,Arial,sans-serif;color:#111111;letter-spacing:-.02em">'
  . ($prim !== '' ? 'Oi, ' . $e($prim) . '.' : 'Boas-vindas à Dext.') . '</div>'
  . '<div style="' . R_TEXTO . ';margin-top:14px">Que bom ter ' . $e($casa)
  . ' com a gente. A sua assinatura do <strong>Dext Sistema de Gestão · ' . $e((string) $boas['plano'])
  . '</strong> está confirmada.</div></td></tr>'

  . '<tr><td style="padding:30px 36px 0">'
  . '<div style="' . R_ROTULO . ';margin-bottom:16px">Como funciona daqui pra frente</div>'
  . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $lista . '</table></td></tr>'

  . ($portal === '' ? '' : '<tr><td style="padding:14px 36px 0">'
      . '<a href="' . $e($portal) . '" style="display:inline-block;background:#ffffff;border:1px solid #262626;color:#111111;font:600 14px/1 Helvetica,Arial,sans-serif;padding:14px 22px;border-radius:4px;text-decoration:none">Gerenciar ou cancelar a assinatura</a></td></tr>')

  . '<tr><td style="padding:30px 36px 0">'
  . '<div style="border-left:3px solid #e81840;padding:4px 0 4px 18px;' . R_TEXTO . '">'
  . '<strong>Próximo passo:</strong> você recebe aqui o acesso ao sistema, já com a cara do seu restaurante.</div></td></tr>'

  . '<tr><td style="padding:30px 36px 36px">'
  . '<div style="font:400 14px/1.6 Helvetica,Arial,sans-serif;color:#9a9a9a">'
  . 'Os <a href="' . SITE . '/termos" style="color:#e81840;text-decoration:none">Termos de Uso</a>, o '
  . '<a href="' . SITE . '/termos#anexo" style="color:#e81840;text-decoration:none">Anexo de Tratamento de Dados</a> e a '
  . '<a href="' . SITE . '/privacidade" style="color:#e81840;text-decoration:none">Política de Privacidade</a> que você aceitou estão no nosso site.'
  . '<br><br>Qualquer dúvida, é só responder este e-mail ou chamar no WhatsApp '
  . '<a href="https://wa.me/5511940852805" style="color:#e81840;text-decoration:none">+55 11 94085-2805</a>.'
  . '<br><br>Abraço,<br>Equipe Dext</div></td></tr>';

  $htmlB = smtpMolde('Bem-vindo à Dext', $mioloB,
    'Dext Estratégias Digitais LTDA · CNPJ 60.477.038/0001-81'
    . '<br>Rua Bom Pastor, 529, sala 03, Ipiranga, São Paulo/SP, CEP 04203-050', SITE);

  $textoB = ($prim !== '' ? 'Oi, ' . $prim . ',' : 'Boas-vindas à Dext,') . "\n\n"
    . 'Que bom ter ' . $casa . ' com a gente. A sua assinatura do Dext Sistema de Gestão · '
    . $boas['plano'] . " está confirmada.\n\n"
    . "COMO FUNCIONA DAQUI PRA FRENTE\n";
  foreach ($itens as $i) { $textoB .= '- ' . $i . "\n"; }
  if ($portal !== '') { $textoB .= "\nGerenciar ou cancelar: " . $portal . "\n"; }
  $textoB .= "\nPróximo passo: você recebe aqui o acesso ao sistema, "
    . "já com a cara do seu restaurante.\n\n"
    . 'Os Termos de Uso, o Anexo de Tratamento de Dados e a Política de Privacidade que você '
    . 'aceitou estão em ' . SITE . '/termos e ' . SITE . "/privacidade.\n\n"
    . "Qualquer dúvida, é só responder este e-mail ou chamar no WhatsApp +55 11 94085-2805.\n\n"
    . "Abraço,\nEquipe Dext\n"
    . "Dext Estratégias Digitais LTDA · CNPJ 60.477.038/0001-81";

  $saiuBoas = smtpEnvia($cfgSmtp, REMETENTE, $limpa((string) $boas['email']),
    $assuntoDe('Bem-vindo à Dext · seus 30 dias grátis começaram'), $htmlB, $textoB, '', $erroBoas);

  if (!$saiuBoas) { error_log('[dext] boas-vindas não saiu para ' . $boas['email'] . ': ' . $erroBoas); }
}

/* =========================================================================
   6) o que dizer à Stripe
   =========================================================================
   Sempre 200: o evento foi recebido e processado, e pedir reenvio por causa
   de e-mail faria o aviso chegar repetido. O texto conta o que saiu e o que
   não saiu, e é ele que aparece em Entregas de eventos. */
$placar = 'aviso ' . ($saiuAviso ? 'ok' : 'FALHOU');
if ($saiuBoas !== null) { $placar .= ', boas-vindas ' . ($saiuBoas ? 'ok' : 'FALHOU'); }
if (!$saiuAviso || $saiuBoas === false) {
  $placar .= ' (' . mb_substr($erro !== '' ? $erro : $erroBoas, 0, 160) . ')';
}

fechaComPainel($painel, $tipo, $id, $criado, $tipo . ': ' . $placar);
