'use strict';
(() => {
  const feed = document.querySelector('body[data-section="account"] #accountNews');
  if (!feed) return;

  const dialog = document.getElementById('accountNewsDialog');
  const dialogTitle = document.getElementById('accountNewsDialogTitle');
  const dialogStatus = dialog.querySelector('.news-dialog-status');
  const dialogCopy = dialog.querySelector('.news-dialog-copy');
  const list = feed.querySelector('.news-list');
  const heading = feed.querySelector('h2');
  const status = feed.querySelector('.news-status');
  const pager = feed.querySelector('.news-pages');
  const previous = pager.querySelector('[data-step="-1"]');
  const next = pager.querySelector('[data-step="1"]');
  const retry = feed.querySelector('.news-retry');
  const counter = pager.querySelector('.news-counter');
  const symbols = {
    app: ['Bosh Charge', '<path d="m13 2-9 12h7l-1 8 10-12h-7z"/>'],
    tesla: ['Tesla', '<path d="M3 5c5-3 13-3 18 0M6 8c4-2 8-2 12 0l-2 2-3-1v12h-2V9l-3 1z"/>'],
    ev: ['Электромобили', '<path d="m5 10 2-5h10l2 5M4 17v2m16-2v2M4 10h16l1 3v4H3v-4zM7 14h1m8 0h1"/>']
  };
  const dateFormat = new Intl.DateTimeFormat('ru-RU', {
    day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC'
  });
  let page = 1;
  let hasMore = false;
  let pending = false;
  let loaded = false;
  const readKey = 'bosh-account-news-read';
  const readIds = new Set();
  try {
    const saved = JSON.parse(localStorage.getItem(readKey));
    if (Array.isArray(saved)) saved.forEach(id => readIds.add(String(id)));
  } catch {}

  function rememberRead(id) {
    readIds.add(String(id));
    try { localStorage.setItem(readKey, JSON.stringify([...readIds].slice(-300))); } catch {}
  }

  const seenObserver = new IntersectionObserver(entries => {
    for (const entry of entries) {
      if (!feed.open || entry.intersectionRatio < 0.5) continue;
      const article = entry.target.closest('.news-story');
      if (!readIds.has(article.dataset.newsId)) rememberRead(article.dataset.newsId);
      seenObserver.unobserve(entry.target);
    }
  }, { root: feed.querySelector('.news-sheet-content'), threshold: 0.5 });

  let storyRequest = 0;
  dialog.addEventListener('close', () => { storyRequest++; });
  window.TeslaAccountNews = {
    async open(id) {
      const request = ++storyRequest;
      dialogTitle.textContent = 'Новости Bosh Charge';
      dialogCopy.textContent = '';
      dialogStatus.textContent = 'Загружаем новость…';
      if (!dialog.open) dialog.showModal();
      try {
        const response = await window.TeslaMapPlatform.fetchData('/api/news.php?' + new URLSearchParams({id}), {credentials:'omit'});
        if (!response.ok) throw new Error('news_unavailable');
        const {item} = await response.json();
        if (request !== storyRequest) return;
        dialogTitle.textContent = item.title;
        dialogCopy.textContent = item.body;
        dialogStatus.textContent = dateFormat.format(new Date(item.news_date + 'T00:00:00Z'));
        rememberRead(item.id);
        const dot = [...list.querySelectorAll('.news-story')].find(story => story.dataset.newsId === String(item.id))?.querySelector('.news-unread');
        if (dot) dot.hidden = true;
      } catch {
        if (request === storyRequest) dialogStatus.textContent = 'Не удалось открыть новость.';
      }
    }
  };

  function renderStory(item) {
    const article = document.createElement('article');
    article.className = 'news-story';
    const icon = document.createElement('span');
    icon.className = 'news-icon';
    const [label, shape] = Object.hasOwn(symbols, item.category) ? symbols[item.category] : symbols.app;
    icon.setAttribute('role', 'img');
    icon.setAttribute('aria-label', label);
    icon.title = label;
    icon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + shape + '</svg>';
    const header = document.createElement('div');
    header.className = 'news-story-heading';
    const copy = document.createElement('div');
    const dot = document.createElement('span');
    dot.className = 'news-unread';
    dot.setAttribute('role', 'img');
    dot.setAttribute('aria-label', 'Непрочитанная новость');
    const id = String(item.id);
    article.dataset.newsId = id;
    dot.hidden = readIds.has(id);
    const date = document.createElement('time');
    date.dateTime = item.news_date;
    date.textContent = dateFormat.format(new Date(item.news_date + 'T00:00:00Z'));
    const title = document.createElement('h3');
    title.textContent = item.title;
    const body = document.createElement('p');
    body.textContent = item.body;
    copy.append(title, date);
    header.append(icon, copy, dot);
    article.append(header, body);
    if (!dot.hidden) seenObserver.observe(header);
    return article;
  }

  async function load(target, fromPager = false) {
    if (pending) return;
    pending = true;
    previous.disabled = next.disabled = retry.disabled = true;
    list.setAttribute('aria-busy', 'true');
    status.textContent = 'Загружаем новости…';
    retry.hidden = true;
    try {
      let items;
      let more;
      // A deletion can leave an old page empty while it is being opened.
      do {
        const response = await window.TeslaMapPlatform.fetchData('/api/news.php?page=' + target, { credentials: 'omit' });
        if (!response.ok) throw new Error('news_unavailable');
        ({ items, has_more: more } = await response.json());
        if (items.length || target === 1) break;
        target--;
      } while (true);
      loaded = true;
      seenObserver.disconnect();
      list.replaceChildren(...items.map(renderStory));
      page = target;
      hasMore = more;
      counter.textContent = 'Страница ' + page;
      status.textContent = items.length ? '' : 'Новостей пока нет.';
      pager.hidden = page === 1 && !hasMore;
      if (fromPager) {
        feed.querySelector('.news-sheet-content').scrollTop = 0;
        heading.focus();
      }
    } catch {
      status.textContent = 'Не удалось загрузить новости.';
      retry.hidden = false;
      retry.onclick = () => load(target, fromPager);
    } finally {
      pending = false;
      list.removeAttribute('aria-busy');
      previous.disabled = page === 1;
      next.disabled = !hasMore;
      retry.disabled = false;
    }
  }

  function openFeed() {
    if (feed.open) return;
    feed.showModal();
    heading.focus({preventScroll:true});
    if (!loaded) void load(1);
  }

  for (const button of document.querySelectorAll('[data-open-account-news]')) {
    button.addEventListener('click', openFeed);
  }
  feed.addEventListener('close', () => {
    for (const story of list.children) {
      if (readIds.has(story.dataset.newsId)) story.querySelector('.news-unread').hidden = true;
    }
  });
  feed.addEventListener('click', event => {
    if (event.target === feed) feed.close();
  });
  const openFromHash = () => {
    if (location.hash === '#accountNews') openFeed();
  };
  window.addEventListener('hashchange', openFromHash);
  openFromHash();

  previous.addEventListener('click', () => load(page - 1, true));
  next.addEventListener('click', () => load(page + 1, true));
})();
