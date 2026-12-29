const operators = Array.from(document.querySelectorAll('#mapVisibility .map-network'), form => ({
  key: form.elements.namedItem('map_network').value,
  name: form.querySelector('strong').textContent.trim(),
  visible: form.querySelector('[role=switch]').getAttribute('aria-checked') === 'true'
}));
const workingPorts = new Set(['AVAILABLE', 'FREE', 'OCCUPIED', 'CHARGING', 'PREPARING', 'FINISHING', 'RESERVED', 'SUSPENDEDEV', 'SUSPENDEDEVSE']);
const failedPorts = new Set(['FAULTED', 'UNAVAILABLE', 'OFFLINE', 'DISABLED', 'OUT_OF_SERVICE', 'INOPERATIVE']);

function stationStatus(station) {
  if (station.active === false || station.blocked) return 'inactive';
  const ports = (station.connectors ?? []).map(port => ({
    ...port, status: String(port.status ?? '').toUpperCase(),
  }));
  if (ports.some(port => !port.pending && (port.available === true || workingPorts.has(port.status)))) return 'working';
  if (ports.length && ports.every(port => failedPorts.has(port.status))) return 'inactive';
  return 'unknown';
}

function tariffLabel(tariff) {
  if (typeof tariff === 'string') return tariff.trim();
  if (!tariff || tariff.amount == null || tariff.amount === '' || !Number.isFinite(Number(tariff.amount))) return '';
  const currency = tariff.currency === 'KGS' ? 'сом' : tariff.currency ?? '';
  const unit = ({PER_E: '/кВт·ч', PER_T: '/мин'})[tariff.type] ?? '';
  return [Number(tariff.amount).toLocaleString('ru-RU'), currency + unit].filter(Boolean).join(' ');
}

function summarize(stations) {
  const counts = {working: 0, inactive: 0, unknown: 0};
  const tariffs = new Map();
  let priced = 0;
  for (const station of stations) {
    counts[stationStatus(station)]++;
    const prices = new Set((station.connectors ?? []).map(port => tariffLabel(port.tariff)).filter(Boolean));
    if (prices.size) priced++;
    for (const price of prices) tariffs.set(price, (tariffs.get(price) ?? 0) + 1);
  }
  return {counts, tariffs, priced};
}

function textElement(tag, text, className) {
  const element = document.createElement(tag);
  element.textContent = text;
  if (className) element.className = className;
  return element;
}

const status = document.getElementById('networkStatus');
const refresh = document.getElementById('refreshNetworks');
const cards = document.getElementById('networkCards');
const networkCacheKey = 'ev-root-networks-v2';
const format = value => value.toLocaleString('ru-RU');
const columns = ['Оператор', 'Всего', 'Работают', 'Не работают', 'Неизвестно', 'Данные'];

function networkRow(operator, data) {
  const row = document.createElement('details');
  const summary = document.createElement('summary');
  const title = textElement('span', operator.name);
  if (!operator.visible) title.append(textElement('small', 'Скрыт на карте'));
  summary.append(title);
  const values = [data.total, data.counts.working, data.counts.inactive, data.counts.unknown];
  values.forEach((value, i) => {
    const cell = textElement('span', data.unavailable ? '—' : format(value));
    cell.prepend(textElement('small', columns[i + 1]));
    summary.append(cell);
  });
  const label = data.disabled ? 'Отключено' : data.unavailable ? 'Нет данных'
    : data.stale ? 'Сбой обновления' : data.snapshot ? 'Снимок' : 'Получены';
  summary.append(textElement('span', label, data.unavailable || data.stale ? 'bc-warn' : 'bc-ok'));
  row.append(summary);
  const updated = Date.parse(data.updatedAt);
  row.append(textElement('p', 'Обновление источника · ' + (Number.isFinite(updated)
    ? new Date(updated).toLocaleString('ru-RU') : 'время неизвестно')));
  if (!data.unavailable) {
    row.append(textElement('p', data.priced ? 'Тарифы известны для ' + data.priced + ' из ' + data.total + ' станций' : 'Нет данных о тарифах'));
    if (data.priced) {
      const list = document.createElement('ul');
      for (const [price, count] of data.tariffs) list.append(textElement('li', price+' · станций: '+count));
      row.append(list);
    }
  }
  return row;
}

function renderNetworkSnapshot({networks, savedAt}, cached = false) {
  const header = textElement('div', '', 'bc-columns');
  for (const label of columns) header.append(textElement('span', label));
  cards.replaceChildren(header, ...operators.map(op => networkRow(op, networks[op.key])));
  const visible = operators.filter(op => op.visible);
  const reported = visible.map(op => networks[op.key]).filter(data => !data.unavailable);
  const total = reported.reduce((n, data) => n + data.total, 0);
  const working = reported.reduce((n, data) => n + data.counts.working, 0);
  const missing = visible.length - reported.length;
  const issues = visible.filter(op => networks[op.key].stale || networks[op.key].unavailable);
  const notice = document.getElementById('bcNotice');
  notice.hidden = !issues.length;
  notice.textContent = (missing ? 'Неполная статистика. ' : '') + 'Проверьте данные сетей · ' + issues.map(op => op.name).join(', ');
  document.getElementById('bcTotal').textContent = missing && !reported.length ? '—' : format(total);
  document.getElementById('bcCoverage').textContent = 'Учтено сетей · ' + reported.length + ' из ' + visible.length;
  document.getElementById('bcWorking').textContent = missing && !reported.length ? '—' : format(working);
  document.getElementById('bcRate').textContent = total ? format(Math.round(working * 1000 / total) / 10) + '% от учтённых' : 'Нет станций для расчёта';
  status.textContent = (cached ? 'Сохранённая сводка · ' : 'Запрос выполнен · ') + new Date(savedAt).toLocaleString('ru-RU');
}

function loadCachedNetworks() {
  try {
    const cached = JSON.parse(localStorage.getItem(networkCacheKey) || 'null');
    if (Number.isFinite(cached?.savedAt) && operators.every(op => cached.networks?.[op.key])) {
      renderNetworkSnapshot(cached, true);
      return true;
    }
  } catch { /* Storage may be unavailable. */ }
  return false;
}

async function loadNetworks() {
  refresh.disabled = true;
  status.removeAttribute('data-error');
  status.textContent = 'Обновляем данные сетей…';
  try {
    const response = await fetch('/api/stations', {cache: 'no-store', signal: AbortSignal.timeout?.(45000)});
    if (!response.ok) throw Error('Stations unavailable');
    const {stations, meta} = await response.json();
    if (!Array.isArray(stations) || !meta) throw Error('Invalid stations response');
    const networks = {};
    for (const {key, name} of operators) {
      const entries = stations.filter(station => station.operator === name);
      const summary = summarize(entries);
      const info = meta[key];
      const disabled = info?.source === 'disabled';
      networks[key] = {
        total: entries.length, counts: summary.counts, priced: summary.priced,
        tariffs: [...summary.tariffs].sort((a,b)=>b[1]-a[1]||a[0].localeCompare(b[0],'ru',{numeric:true})),
        updatedAt: info?.updatedAt, snapshot: info?.source === 'snapshot',
        stale: !info || Boolean(info.error) || (info.source === 'snapshot' && key !== 'charge24'),
        disabled, unavailable: disabled || info?.source === 'none' || !entries.length
      };
    }
    const snapshot = {savedAt: Date.now(), networks};
    renderNetworkSnapshot(snapshot);
    try { localStorage.setItem(networkCacheKey, JSON.stringify(snapshot)); } catch {}
  } catch {
    status.setAttribute('data-error', '');
    if (!loadCachedNetworks()) status.textContent = cards.childElementCount ? 'Показана предыдущая сводка.' : 'Данных пока нет.';
    status.textContent = 'Ошибка запроса. ' + status.textContent;
  } finally {
    refresh.disabled = false;
  }
}
if (refresh) {
  refresh.addEventListener('click', loadNetworks);
  loadNetworks();
}

const feedbackTypes = {broken:'Не работает',incorrect_info:'Неверные данные',access:'Проблема доступа',other:'Другое'};
const feedbackStatuses = {new:'Новое',reviewing:'В работе',resolved:'Решено',dismissed:'Отклонено'};
let feedbackPageIndex = 1;
let feedbackRequest = 0;
function feedbackCard(item) {
  const card = textElement('article','','card feedback-card');
  const top = textElement('div','','feedback-top');
  top.append(textElement('strong', 'Обращение №'+item.id), textElement('span',feedbackStatuses[item.status] || item.status,'feedback-state'),
    textElement('span',Number(item.is_public) && item.status!=='dismissed'?'На карте':'Скрыто с карты','feedback-state feedback-visibility'));
  card.append(top);
  const station = textElement('p', 'Адрес: '+(item.station_address||'не указан'),'feedback-station');
  const info = textElement('p', (feedbackTypes[item.feedback_type] || item.feedback_type) + ' · ' + (item.created_at || ''),'muted');
  station.title = item.station_id;
  const person = textElement('p', 'Отправитель: '+(item.display_name || item.email || 'Пользователь')+(item.display_name && item.email?' · '+item.email:''),'muted');
  const message = textElement('p',item.message,'feedback-message');
  card.append(station,info,person,message);
  return card;
}
async function loadFeedback(page=1) {
  const request=++feedbackRequest;
  const status=document.getElementById('feedbackStatus');
  const cards=document.getElementById('feedbackCards');
  const prev=document.getElementById('feedbackPrev');
  const next=document.getElementById('feedbackNext');
  const refresh=document.getElementById('refreshFeedback');
  prev.disabled=next.disabled=refresh.disabled=true;
  status.textContent='Загрузка сообщений…';
  try {
    const response=await fetch('/api/root-feedback.php?page='+page,{cache:'no-store'});
    if(!response.ok){
      if(response.status===403)throw Error('Доступ запрещён. Войдите под аккаунтом владельца.');
      if(response.status===503){
        const failure=await response.json().catch(()=>null);
        if(failure?.error==='feedback_storage_unavailable')throw Error('Хранилище обращений ещё не подключено.');
        throw Error('Ошибка чтения базы данных (503).');
      }
      throw Error('Сервер вернул HTTP '+response.status+'.');
    }
    const data=await response.json();
    if(request!==feedbackRequest)return;
    feedbackPageIndex=data.page;
    cards.replaceChildren(...data.items.map(feedbackCard));
    status.textContent=data.total===0?'В базе нет сохранённых обращений.':'Всего сообщений: '+data.total.toLocaleString('ru-RU');
    document.getElementById('feedbackPage').textContent=data.total?'Страница '+data.page+' из '+Math.ceil(data.total/data.perPage):'';
    prev.disabled=page<=1;
    next.disabled=page*data.perPage>=data.total;
  } catch (error) {
    if(request!==feedbackRequest)return;
    status.textContent='Не удалось загрузить сообщения. '+(error?.message || 'Ошибка сети.');
    cards.replaceChildren();
    document.getElementById('feedbackPage').textContent='';
  } finally {
    if(request===feedbackRequest)refresh.disabled=false;
  }
}
if (document.getElementById('refreshFeedback')) {
document.getElementById('refreshFeedback').addEventListener('click',()=>loadFeedback(feedbackPageIndex));
document.getElementById('feedbackPrev').addEventListener('click',()=>loadFeedback(Math.max(1,feedbackPageIndex-1)));
document.getElementById('feedbackNext').addEventListener('click',()=>loadFeedback(feedbackPageIndex+1));
loadFeedback();
}
