(() => {
  const panel = document.querySelector('#landing-apk');
  const field = panel.querySelector('fieldset');
  const input = panel.querySelector('input');
  const status = panel.querySelector('[role=status]');
  let busy = false;

  async function request(fields) {
    const body = new FormData();
    body.set('csrf', panel.dataset.token);
    for (const [key, value] of Object.entries(fields || {})) body.set(key, value);
    const response = await fetch('/api/landing-apk.php', fields ? {method:'POST', body} : {});
    const data = await response.json().catch(() => null);
    if (!response.ok || !data) throw Error(data?.error || 'Запрос не выполнен. Обновите страницу.');
    return data;
  }
  function render(state) {
    const live = panel.querySelector('#apk-live');
    const draft = panel.querySelector('#apk-draft');
    const history = panel.querySelector('#apk-history');
    live.textContent = 'До первой публикации доступен BoshCharge-2.apk';
    draft.replaceChildren();
    history.replaceChildren();
    function row(parent, item, label, action) {
      const p = document.createElement('p');
      const title = document.createElement('strong');
      title.textContent = label + ' ' + item.version + ' · сборка ' + item.code;
      p.append(title, document.createElement('br'), (item.bytes / 1048576).toFixed(2) + ' МБ');
      if (item.published) p.append(' · ' + new Date(item.published).toLocaleString('ru-RU') + ' · скачиваний ' + item.downloads);
      if (action) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = action === 'publish' ? 'Опубликовать' : 'Вернуть на сайт';
        button.onclick = () => {
          if (confirm('Сделать сборку ' + item.code + ' доступной на charge.bosh.kg?')) {
            run(() => request({action, id:item.id, current:state.active || ''}), 'Сборка опубликована.');
          }
        };
        p.append(document.createElement('br'), button);
      }
      parent.append(p);
    }
    if (state.active) {
      live.replaceChildren();
      row(live, state.history[state.active], 'На сайте');
    }
    if (state.draft) row(draft, state.draft, 'Проверено · версия', 'publish');
    for (const item of Object.values(state.history)) {
      if (item.id !== state.active) row(history, item, 'Версия', 'rollback');
    }
    if (!history.children.length) history.textContent = 'Предыдущих сборок пока нет.';
  }
  async function run(task, message) {
    if (busy) return;
    busy = true;
    field.disabled = true;
    panel.querySelectorAll('button').forEach(b => b.disabled = true);
    status.textContent = 'Подождите…';
    try {
      render(await task());
      status.textContent = message;
    } catch (error) {
      status.textContent = error.message;
    } finally {
      input.value = '';
      busy = field.disabled = false;
      panel.querySelectorAll('button').forEach(b => b.disabled = false);
    }
  }
  function upload(file) {
    if (!file || busy) return;
    run(async () => {
      if (!/\.apk$/i.test(file.name) || !file.size || file.size > 150*1048576) throw Error('Выберите APK до 150 МБ.');
      const id = crypto.randomUUID().replaceAll('-', '');
      const size = 524288;
      let result;
      for (let offset = 0; offset < file.size; offset += size) {
        const last = Number(offset + size >= file.size);
        status.textContent = last ? 'Проверяем подпись и версию…' : 'Загрузка ' + Math.floor(offset*100/file.size) + '%';
        result = await request({action:'chunk', id, offset, last, part:file.slice(offset, offset+size)});
      }
      return result;
    }, 'Подпись подтверждена. Проверьте версию перед публикацией.');
  }
  input.onchange = () => upload(input.files[0]);
  field.ondragover = e => e.preventDefault();
  field.ondrop = e => { e.preventDefault(); upload(e.dataTransfer.files[0]); };
  run(() => request(), '');
})();