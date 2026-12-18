/* A ORIGEM DA VISITA SEGUE A PESSOA PELO SITE (18/12/2026).

   Quem chega por um anúncio traz utm_source, utm_medium, utm_campaign e
   utm_content no endereço. Os botões de teste leem essas UTMs do endereço e
   as levam ao /teste, onde elas ficam no pedido (index.html e luz/index.html).
   As abas do site mudam só o #, então ali o endereço já as mantém. Este
   arquivo cobre o resto: os links de uma página do site para outra (Termos,
   Privacidade, a volta ao início) ganham as mesmas UTMs, para a origem não se
   perder no caminho até o /teste. Pedido do Fellipe pelo Arquiteto, com a
   /luz/ ligada ao site.

   Nada é guardado no navegador: sem cookie e sem localStorage, então não
   depende do aviso de cookies. Só estas quatro chaves passam, cada valor com
   no máximo 100 caracteres. Links de outros endereços, de arquivos e de
   âncoras na mesma página ficam como estão. Sem UTM no endereço, nada muda. */
(function () {
  var CHAVES = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'];
  var levar = [];
  try {
    var q = new URLSearchParams(location.search);
    CHAVES.forEach(function (k) {
      var v = (q.get(k) || '').trim().slice(0, 100);
      if (v) levar.push([k, v]);
    });
  } catch (_) { return; }
  if (!levar.length) return;

  function aplicar() {
    document.querySelectorAll('a[href]').forEach(function (a) {
      var bruto = a.getAttribute('href');
      if (!bruto || bruto.charAt(0) === '#') return;
      var u;
      try { u = new URL(bruto, location.href); } catch (_) { return; }
      if (u.origin !== location.origin) return;
      if (/\.[a-z0-9]{2,5}$/i.test(u.pathname) && !/\.(html|php)$/i.test(u.pathname)) return;
      var mudou = false;
      levar.forEach(function (par) {
        if (!u.searchParams.has(par[0])) { u.searchParams.set(par[0], par[1]); mudou = true; }
      });
      if (mudou) a.setAttribute('href', u.pathname + u.search + u.hash);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', aplicar);
  else aplicar();
})();
