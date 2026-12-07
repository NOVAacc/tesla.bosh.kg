(() => {
  'use strict';

  const placeholder = document.currentScript;
  // Feedback inside the station dialog inherits the parent navigation.
  if (placeholder.dataset.page === 'feedback' && (window.self !== window.top || new URLSearchParams(location.search).get('embed') === '1')) return;
  const route = typeof location === 'undefined' ? '' : location.pathname.replace(/\/$/, '');
  const iosCompany = typeof window !== 'undefined' && window.TeslaMapPlatform?.ios &&
    route === '/account.html' && new URLSearchParams(location.search).get('section') === 'company';
  const currentPage = iosCompany ? 'company' : ({'/studio':'studio','/company':'company','/shop':'shop','/about':'about'})[route] || placeholder.dataset.page;
  const items = [
    {
      "id": "map",
      "href": "/",
      "label": "Карта",
      "icon": "<svg viewBox=\"0 0 24 24\" aria-hidden=\"true\"><path d=\"M19 10c0 5-7 10-7 10s-7-5-7-10a7 7 0 1 1 14 0Z\"/><circle cx=\"12\" cy=\"10\" r=\"2\"/></svg>"
    },
    {
      "id": "list",
      "href": "/?panel=list",
      "label": "Списком",
      "icon": "<svg viewBox=\"0 0 24 24\" aria-hidden=\"true\"><path d=\"M5 6h14M5 12h14M5 18h14\"/></svg>"
    },
    {
      "id": "filters",
      "href": "/?panel=filters",
      "label": "Фильтры",
      "icon": "<svg viewBox=\"0 0 24 24\" aria-hidden=\"true\"><path d=\"M4 8h4m4 0h8M4 16h10m4 0h2\"/><circle cx=\"10\" cy=\"8\" r=\"2\"/><circle cx=\"16\" cy=\"16\" r=\"2\"/></svg>"
    },
    {
      "id": "faq",
      "href": "/faq",
      "label": "FAQ",
      "icon": "<svg viewBox=\"0 0 24 24\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"9\"/><path d=\"M9.1 9a3 3 0 0 1 5.9.6c0 2-3 2.5-3 4.4m0 3h.01\"/></svg>"
    },
    {
      "id": "account",
      "href": "/account.html",
      "label": "Кабинет",
      "icon": "<svg viewBox=\"0 0 24 24\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"8\" r=\"4\"/><path d=\"M4.5 21a7.5 7.5 0 0 1 15 0\"/></svg>"
    }
  ];

  function renderItem({ id, href, label, icon }) {
    const content = `${icon}<span>${label}</span>`;
    if (currentPage === 'map' && ['map', 'list', 'filters'].includes(id)) {
      const state = id === 'filters'
        ? 'aria-expanded="false" aria-controls="filterSheet"'
        : `aria-pressed="${id === 'map'}"`;
      return `<button class="mobile-tab" type="button" data-mobile-tab="${id}" ${state}>${content}</button>`;
    }

    const state = id === currentPage ? ' aria-current="page"' : '';
    return `<a class="mobile-tab" href="${href}"${state}>${content}</a>`;
  }

  const [map, list, filters, faq, account] = items.map(renderItem);
  const commerceEnabled = typeof window === 'undefined' || window.TeslaMapPlatform?.commerceEnabled !== false;
  const moreItems = [
    ['faq','/faq','FAQ','<circle cx="12" cy="12" r="9"/><path d="M9 9a3 3 0 1 1 3 3v2m0 3h.01"/>'],
    ['shop','/shop','Магазин','<path d="M5 7h14l1 14H4L5 7Z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/>'],
    ['company','/company','Моя компания','<path d="M3 21h18M5 21V7l7-4v18m0-12h7v12M8 9h1m-1 4h1m-1 4h1m6-4h1m-1 4h1"/>'],
    ['terms','/terms/','Условия использования','<path d="M6 3h9l3 3v15H6zM9 10h6m-6 4h6"/>'],
    ['privacy','/privacy/','Конфиденциальность','<path d="m12 3 7 3v5c0 4-3 7-7 10-4-3-7-6-7-10V6z"/>'],
    ['cookies','/cookies/','Файлы cookie и настройки','<path d="M4 7h16M4 17h16M8 4v6m8 4v6"/>'],
    ['support','/support/','Поддержка','<path d="M3 12a9 9 0 0 1 18 0v5a2 2 0 0 1-2 2h-3M3 12v4a2 2 0 0 0 2 2h2v-6H3m18 0h-4v6h2"/>'],
    ['app','/app','Скачать в App Store','<path d="M12 3v12m-5-5 5 5 5-5M5 16v5h14v-5"/>'],
    ['about','/about','О проекте','<circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10h.01"/>']
  ].filter(([id]) => (commerceEnabled || id !== 'shop') && (id !== 'app' || !(window.TeslaMapPlatform?.native || window.Capacitor?.isNativePlatform?.())));
  const panelStyle = 'position:absolute;right:0;bottom:calc(100% + 12px);width:min(280px,calc(100vw - 32px));box-sizing:border-box;max-height:calc(100dvh - 110px);overflow:auto;padding:10px;border:1px solid #fff;border-radius:24px;background:#f7f9fcee;box-shadow:0 8px 36px #14213b35;color:#1b2430;font:600 15px/1.3 -apple-system,BlinkMacSystemFont,Arial,sans-serif';
  const rowStyle = 'display:grid;grid-template-columns:22px minmax(0,1fr) 16px;align-items:center;gap:12px;min-height:48px;box-sizing:border-box;padding:9px 12px;border-radius:14px;color:inherit;text-decoration:none';
  const more = '<details class="mobile-more" style="position:relative;flex:1;min-width:44px"><summary class="mobile-tab" aria-label="Ещё"'+(moreItems.some(([id])=>id===currentPage)?' aria-current="page"':'')+'><svg width="19" height="19" viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></svg><span>Ещё</span></summary><div class="mobile-more-panel" style="'+panelStyle+'"><strong style="display:block;padding:8px 12px">Ещё</strong>'+moreItems.map(([id,href,label,icon])=>'<a style="'+rowStyle+'" href="'+href+'"'+(id===currentPage?' aria-current="page"':'')+'><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="display:block;width:22px;height:22px;max-width:22px;max-height:22px" aria-hidden="true">'+icon+'</svg><span>'+label+'</span><span aria-hidden="true">›</span></a>').join('')+'</div></details>';
  const nav = document.createElement('nav');
  nav.className = 'mobile-nav';
  nav.setAttribute('aria-label', 'Основная навигация');
  nav.innerHTML = `
    <div class="mobile-view-switch" role="group" aria-label="Вид зарядных станций">
      ${map}
      ${list}
    </div>
    ${filters}\n    ${account}\n    ${more}
  `;
  placeholder.replaceWith(nav);
  if (typeof nav.querySelector === 'function') {
    const details = nav.querySelector('.mobile-more');
    document.addEventListener('click', event => { if (details.open && !details.contains(event.target)) details.open = false; });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && details.open) { details.open = false; details.querySelector('summary').focus(); } });
    window.addEventListener('pageshow', () => { details.open = false; });
  }
})();
