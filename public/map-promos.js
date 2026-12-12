(() => {
  const box = document.getElementById('mapPromo');
  const action = box.querySelector('a');
  const detail = box.querySelector('p');
  const title = box.querySelector('strong');
  const picture = box.querySelector('img');
  function showImage(visible) {
    picture.hidden = !visible;
    title.hidden = visible;
    box.classList.toggle('with-picture',visible);
  }
  picture.onerror = () => showImage(false);
  let items = [], current, rotation, poll, closed = false, busy = false;
  let expiryTimer, offset = 0;
  const remaining = item => item.expiresAt ? item.expiresAt * 1000 - (Date.now() + offset) : Infinity;
  function expire() {
    clearTimeout(expiryTimer);
    if (closed) return;
    items = items.filter(item => remaining(item) > 0);
    if (current && !items.includes(current)) render(items[0]);
    if (items.length < 2) clearInterval(rotation);
    const wait = items.reduce((min,item) => Math.min(min,remaining(item)),Infinity);
    if (Number.isFinite(wait)) expiryTimer = setTimeout(expire,Math.min(2147483647,Math.max(1,wait)));
  }
  function render(item) {
    current = item;
    box.hidden = !item;
    detail.hidden = true;
    if (!item) return;
    title.textContent = item.title;
    const hasImage = item.format === 'image' && /^[a-f0-9]{32}$/.test(item.image);
    showImage(hasImage);
    if (hasImage) {
      picture.alt = item.title;
      picture.src = window.TeslaMapPlatform.siteUrl('/api/map-promos.php?image=' + item.image);
    } else picture.removeAttribute('src');
    detail.textContent = item.body;
    action.href = item.mode === 'link' ? item.url : '#';
    action.removeAttribute('aria-expanded');
    if (item.mode === 'expand') action.setAttribute('aria-expanded','false');
    box.querySelector('b').textContent = {link:'↗',company:'⌖',expand:'⌄'}[item.mode];
  }
  box.querySelector('button').onclick = () => {
    closed = true;
    clearTimeout(expiryTimer);
    clearInterval(rotation);
    clearTimeout(poll);
    render(null);
  };
  const report = document.createElement('button');
  report.type = 'button';
  report.textContent = 'Пожаловаться';
  report.setAttribute('aria-label','Пожаловаться на рекламу');
  report.style.cssText = 'left:74px;right:auto;top:0;width:auto;height:32px;line-height:normal;font-size:12px;padding:0 7px;text-decoration:underline';
  box.append(report);
  const dialog = document.createElement('dialog');
  dialog.style.cssText = 'width:min(320px,85vw);box-sizing:border-box;border:none;border-radius:20px;padding:20px;color-scheme:light dark';
  dialog.setAttribute('aria-labelledby','reportHeading');
  dialog.innerHTML = `<strong id="reportHeading">Пожаловаться на рекламу</strong>
    <p style="overflow-wrap:anywhere"></p>
    <form><label>Причина<select style="display:block;width:100%;font-size:16px;margin:8px 0;height:44px">
      <option value="content">Неуместная реклама</option>
      <option value="age">Не подходит по возрасту</option>
      <option value="fraud">Обман или мошенничество</option>
      <option value="other">Другое</option>
    </select></label>
    <button style="width:100%;background:#087554;color:white;border:0;border-radius:12px;height:44px">Отправить жалобу</button></form>
    <div role="status"></div><button type="button" style="width:100%;height:44px;border:0;color:inherit;background:transparent">Отмена</button>`;
  document.body.append(dialog);
  const form = dialog.querySelector('form');
  const cancel = dialog.lastElementChild;
  const status = dialog.querySelector('[role=status]');
  const submit = form.querySelector('button');
  cancel.onclick = () => dialog.close();
  dialog.oncancel = e => { if (submit.disabled) e.preventDefault(); };
  let selected;
  report.onclick = () => {
    if (!current) return;
    selected = current;
    dialog.querySelector('p').textContent = selected.title;
    form.reset();
    form.hidden = false;
    status.textContent = '';
    cancel.textContent = 'Отмена';
    dialog.showModal();
  };
  form.onsubmit = async e => {
    e.preventDefault();
    if (submit.disabled) return;
    submit.disabled = cancel.disabled = true;
    status.textContent = 'Отправляем…';
    try {
      const response = await window.TeslaMapPlatform.fetchData('/api/map-promos.php?action=report',{
        method:'POST', headers:{'Content-Type':'application/json'},
        body:JSON.stringify({id:selected.id, revision:selected.revision, reason:form.querySelector('select').value}),
        signal:AbortSignal.timeout(10000)
      });
      if (response.status === 409) {
        status.textContent = 'Объявление изменилось или снято с показа.';
      } else {
        if (!response.ok || !(await response.json()).ok) throw Error();
        status.textContent = 'Спасибо! Жалоба отправлена на проверку.';
        if (selected === current) box.querySelector('button').click();
      }
      form.hidden = true;
      cancel.textContent = 'Закрыть';
    } catch {
      status.textContent = 'Не удалось отправить жалобу. Попробуйте позже.';
    } finally { submit.disabled = cancel.disabled = false; }
  };
  action.onclick = async event => {
    if (!current || remaining(current) <= 0) {
      event.preventDefault();
      expire();
      return;
    }
    if (current.mode === 'link') return;
    event.preventDefault();
    if (current.mode === 'expand') {
      detail.hidden = !detail.hidden;
      action.setAttribute('aria-expanded',String(!detail.hidden));
      box.querySelector('b').textContent = detail.hidden ? '⌄' : '⌃';
      return;
    }
    if (busy) return;
    const item = current;
    busy = true;
    try {
      if (!await window.openPromotedCompany(item) && current === item) {
        detail.textContent = 'Компания сейчас недоступна. Попробуйте позже.';
        detail.hidden = false;
      }
    } finally { busy = false; }
  };
  function next() {
    if (dialog.open || document.hidden || busy || !detail.hidden || !box.getClientRects().length ||
        box.querySelector(':focus-visible') || (matchMedia('(hover:hover)').matches && box.matches(':hover'))) return;
    expire();
    if (items.length > 1) render(items[(items.indexOf(current)+1)%items.length]);
  }
  let loading = false;
  async function refresh() {
    if (loading || closed || document.hidden) return;
    loading = true;
    clearTimeout(poll);
    try {
      const response = await window.TeslaMapPlatform.fetchData('/api/map-promos.php',
        {credentials:'omit',cache:'no-store',signal:AbortSignal.timeout(8000)});
      if (!response.ok) throw Error();
      const data = await response.json();
      if (closed) return;
      offset = data.serverTime ? data.serverTime * 1000 - Date.now() : 0;
      const updated = data.items.filter(item => item.mode !== 'link' || /^https:\/\//i.test(item.url));
      const changed = JSON.stringify(updated) !== JSON.stringify(items) || refresh.seconds !== data.seconds;
      if (changed) {
        clearInterval(rotation);
        items = updated;
        refresh.seconds = data.seconds;
        render(items[0]);
        if (items.length > 1 && data.seconds >= 10) rotation = setInterval(next,data.seconds*1000);
      }
      expire();
    } catch {
      clearTimeout(expiryTimer);
      clearInterval(rotation);
      items = [];
      render(null);
    } finally {
      loading = false;
      if (!closed) poll = setTimeout(refresh,30000);
    }
  }
  document.addEventListener('visibilitychange',() => { expire(); refresh(); });
  refresh();
})();
