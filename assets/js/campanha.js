/* ================= A CHAVE DA LUZ ACESA =================

   Uma chave só, num arquivo só, porque duas páginas dependem dela: a home
   (seção na aba Sistema e faixa do topo) e a /obrigado (bloco de quem acabou
   de assinar). Se o estado morasse dentro de cada página, virar a campanha
   seria lembrar de dois lugares, e um dia alguém esqueceria o segundo.

   OS TRÊS ESTADOS

   'off'               nada aparece. Foi o estado até 16/12/2026, e volta a ser
                       com o preço novo (aprovado pelo Fellipe em 26/12/2026).
   'aberta'            a seção e a faixa aparecem, com o texto da campanha.
                       Ligada em 16/12/2026, a pedido do Fellipe.
   'vagas_encerradas'  a seção vira o aviso de vagas preenchidas e a faixa some.

   PARA VIRAR: troque o valor da linha LUZ_ACESA abaixo E o número depois de
   campanha.js?v= nas quatro páginas que carregam este arquivo (index.html,
   luz/, obrigado/ e escala-5x2/), e suba o site. O servidor manda o navegador guardar
   este arquivo por 7 dias: sem número novo, quem já visitou continua vendo o
   estado antigo por até uma semana.

   O jurídico exigiu que 'vagas_encerradas' apareça assim que a meta fechar,
   então esta linha é do Fellipe, não do dev.

   O FIM É AUTOMÁTICO. Em 16/01/2027, às 00h00 de Brasília, a campanha some
   sozinha, seja qual for o valor abaixo. A conta é feita em UTC de propósito:
   o relógio do visitante não decide nada, senão quem está em Portugal veria
   a campanha fechar três horas antes.

   ESTE CORTE É COSMÉTICO. Quem entrou de verdade na campanha é quem tem a
   marcação na assinatura da Stripe, do lado do sistema. Esta chave decide o
   que a página mostra, não quem ganha o benefício.

   PARA VER SEM MOSTRAR A NINGUÉM: dextdigital.com.br/?luz=aberta
   Liga a campanha só para quem digitou esse endereço. Serve para a conferência
   de 09/12, antes de ela ficar pública. Quem souber do endereço também vê,
   então não é segredo, é espelho. */

window.LUZ_ACESA = 'off';

/* 16/01/2027, 00h00 em Brasília (UTC-3), em milissegundos desde a época. */
window.LUZ_ACESA_FIM = Date.UTC(2027, 0, 16, 3, 0, 0);

(function () {
  var estado = window.LUZ_ACESA;

  try {
    var espelho = new URLSearchParams(location.search).get('luz');
    if (espelho === 'aberta' || espelho === 'vagas_encerradas' || espelho === 'off') {
      estado = espelho;
    }
  } catch (_) {}

  /* O fim automático vence qualquer valor, inclusive o do espelho: passada a
     data, não há campanha para ver nem para testar. */
  if (Date.now() >= window.LUZ_ACESA_FIM) { estado = 'off'; }

  window.LUZ_ACESA_ESTADO = estado;
  if (estado === 'aberta') { document.documentElement.classList.add('luz-aberta'); }
  if (estado === 'vagas_encerradas') { document.documentElement.classList.add('luz-vagas'); }
})();
