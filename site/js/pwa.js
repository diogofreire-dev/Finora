// site/js/pwa.js — liga a app instalável (manifest.webmanifest + sw.js).
// Carregado no <head> de todas as páginas. O endereço do service worker é calculado a partir
// deste ficheiro, por isso funciona igual em localhost/Finora/site/ e em produção (/site/).
(() => {
  const me = document.currentScript;
  if (me && 'serviceWorker' in navigator && window.isSecureContext) {
    const swUrl = new URL('../sw.js', me.src);
    const scope = new URL('../', me.src);
    window.addEventListener('load', () => {
      navigator.serviceWorker.register(swUrl, { scope: scope.pathname }).catch(() => {});
    });
  }

  // Cor da barra do telemóvel igual à do cabeçalho da app (claro ou escuro, conforme o tema da conta)
  document.addEventListener('DOMContentLoaded', () => {
    const header = document.querySelector('.app-header');
    if (!header) return;
    const bg = getComputedStyle(header).backgroundColor;
    if (!bg || bg === 'rgba(0, 0, 0, 0)') return;
    let meta = document.querySelector('meta[name="theme-color"]');
    if (!meta) { meta = document.createElement('meta'); meta.name = 'theme-color'; document.head.appendChild(meta); }
    meta.content = bg;
  });
})();
