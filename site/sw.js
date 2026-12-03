// site/sw.js — service worker da Finora (a app instalável no telemóvel).
//
// O que guarda: só ficheiros estáticos do próprio site (CSS, JS, imagens, tipos de letra, modelos 3D)
// e a página "Sem ligação". Assim a app abre depressa e mostra uma mensagem clara quando não há rede.
//
// O que NUNCA guarda:
//   - páginas .php: têm os dados da conta (saldos, transações). Se ficassem na cache do telemóvel,
//     podiam ser vistas sem sessão ou por outra pessoa que use o mesmo telemóvel;
//   - fotos de perfil (assets/avatars): são dados pessoais;
//   - pedidos que não sejam GET (formulários) e ficheiros de outros sites (CDN).
// As páginas vão sempre à rede; sem rede, aparece o offline.html.

const VERSION = 'finora-v1';           // mudar para apagar a cache antiga de todos os telemóveis
const OFFLINE = 'offline.html';
const PRECACHE = [OFFLINE];
const STATIC = /\.(css|js|mjs|svg|png|webp|jpg|jpeg|gif|ico|woff2?|ttf|glb)$/i;

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(VERSION).then((c) => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);

  // Páginas: sempre da rede. Sem rede, a página "Sem ligação" (nunca uma cópia antiga com dados).
  if (req.mode === 'navigate') {
    event.respondWith(fetch(req).catch(() => caches.match(OFFLINE)));
    return;
  }

  // Ficheiros estáticos deste site: mostra o que está guardado e atualiza por trás
  // (stale-while-revalidate), para uma versão nova chegar sem esperar.
  const scope = new URL(self.registration.scope);
  if (url.origin !== scope.origin || !url.pathname.startsWith(scope.pathname)) return;
  if (!STATIC.test(url.pathname) || url.pathname.includes('/avatars/')) return;
  event.respondWith(
    caches.open(VERSION).then(async (cache) => {
      const cached = await cache.match(req);
      const fresh = fetch(req).then((res) => {
        if (res.ok && res.type === 'basic') cache.put(req, res.clone());
        return res;
      }).catch(() => cached);
      return cached || fresh;
    })
  );
});
