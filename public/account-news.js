'use strict';
(() => {
  const feed = document.querySelector('body[data-section="account"] #accountNews');
  if (!feed) return;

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
    const copy = document.createElement('div');
    const date = document.createElement('time');
    date.dateTime = item.news_date;
    date.textContent = dateFormat.format(new Date(item.news_date + 'T00:00:00Z'));
    const title = document.createElement('h3');
    title.textContent = item.title;
    const body = document.createElement('p');
    body.textContent = item.body;
    copy.append(date, title, body);
    article.append(icon, copy);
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
      list.replaceChildren(...items.map(renderStory));
      page = target;
      hasMore = more;
      counter.textContent = 'Страница ' + page;
      status.textContent = items.length ? '' : 'Новостей пока нет.';
      pager.hidden = page === 1 && !hasMore;
      if (fromPager) heading.focus();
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

  previous.addEventListener('click', () => load(page - 1, true));
  next.addEventListener('click', () => load(page + 1, true));
  load(1);
})();
