const fmt=value=>Number(value||0).toLocaleString('ru-RU');
const names={map_open:'Открытия карты',station_open:'Просмотры карточек зарядок',filter_apply:'Работа с фильтрами',favorite_add:'Добавления в избранное',favorite_remove:'Удаления из избранного',list_open:'Открытия списка зарядок',faq_open:'Просмотры FAQ',services_open:'Просмотры EV-сервисов',shops_open:'Просмотры магазинов',business_instagram:'Переходы в Instagram компаний',route_open:'Открытия маршрутов'};
const filterNames={spark:'SPARK KG',charge24:'Charge24',weway:'WeWay',evion:'EVION',tazatok:'TazaTok',redpay:'RedPay',reset:'Сброс фильтров',applyFilters:'Подтверждение фильтров',connector:'Тип разъёма',favoritesOnly:'Только избранные',availability:'Доступность',current:'Тип тока (AC / DC)',power:'Мощность',station:'Состояние станции',portstatus:'Статус разъёма',extras:'Дополнительные параметры'};
const container=document.getElementById('analyticsContent'),message=document.getElementById('analyticsStatus'),period=document.getElementById('analyticsDays'),refresh=document.getElementById('analyticsRefresh');
let revision=0;
function node(tag,content='',cls){const el=document.createElement(tag);if(cls)el.className=cls;el.textContent=content;return el}
function section(title,description,contents){const area=node('section','','card analytics-panel');area.append(node('h3',title),node('p',description,'analytics-description'),contents);return area}
function metric(label,value,description){const card=node('div','','analytics-metric');card.append(node('span',label),node('strong',fmt(value)),node('small',description,'analytics-description'));return card}
function empty(text){return node('p',text,'analytics-empty')}
function table(rows,headers){if(!rows.length)return empty('За выбранный период данных пока нет.');const tbl=node('table','','analytics-table');const head=document.createElement('thead');const tr=document.createElement('tr');headers.forEach(x=>tr.append(node('th',x)));head.append(tr);tbl.append(head);const body=document.createElement('tbody');rows.forEach(row=>{const tr=document.createElement('tr');row.forEach(v=>tr.append(node('td',String(v))));body.append(tr)});tbl.append(body);const wrap=node('div','','analytics-table-wrap');wrap.append(tbl);return wrap}
function dailyTable(rows){if(!rows.length)return empty('Посещения пока не зафиксированы.');const max=Math.max(1,...rows.map(x=>Number(x.visitors)||0));const tbl=node('table','','analytics-table analytics-daily');const h=node('thead');const hr=node('tr');['Дата','Посетители','Активные'].forEach(x=>hr.append(node('th',x)));h.append(hr);tbl.append(h);const body=node('tbody');for(const row of rows.slice().sort((a,b)=>String(b.day).localeCompare(String(a.day)))){const tr=node('tr');const date=String(row.day||'');tr.append(node('td',/^\d{4}-\d{2}-\d{2}$/.test(date)?date.split('-').reverse().join('.'):date));const visits=node('td');const visual=node('div','','analytics-daily-value');visual.append(node('span',fmt(row.visitors)));const track=node('span','','analytics-track');track.setAttribute('aria-hidden','true');const bar=node('span','','analytics-bar');bar.style.width=Math.max(0,Math.min(100,Number(row.visitors)/max*100))+'%';track.append(bar);visual.append(track);visits.append(visual);tr.append(visits,node('td',fmt(row.engaged)));body.append(tr)}tbl.append(body);const wrap=node('div','','analytics-table-wrap analytics-daily-wrap');wrap.append(tbl);return wrap}
function render(data){
 const c=data.counts||{},events=Array.isArray(data.events)?data.events:[],filters=Array.isArray(data.filters)?data.filters:[],daily=Array.isArray(data.daily)?data.daily:[],favorites=Array.isArray(data.topFavorites)?data.topFavorites:[];
 const audience=node('div','','analytics-summary');
 const rate=Number(c.visitors)>0?Math.round(100*Number(c.engaged)/Number(c.visitors))+'% от посетителей':'Пока нет посещений';
 audience.append(metric('Посетители',c.visitors,'Уникальные браузеры за период'),metric('Активные посетители',c.engaged,rate),metric('Действия на сайте',c.events,'Все зафиксированные события'));
 container.append(section('1. Аудитория за период','Только данные за выбранный период.',audience));
 container.append(section('2. Посещаемость по дням','Ежедневные уникальные посетители; один человек может посещать сайт в разные дни.',dailyTable(daily)));
 const activity=node('div','','analytics-activity');
 activity.append(table(events.map(x=>[names[x.event_name]||x.event_name,fmt(x.total),fmt(x.users)]),['Действие','Количество','Посетители']));
 const details=node('details','','analytics-details');details.append(node('summary','Какими фильтрами пользуются чаще всего'));
 details.append(node('p','Разбивка событий «Работа с фильтрами» по параметрам (до 12 самых частых).','analytics-description'),table(filters.map(x=>[filterNames[x.event_label]||x.event_label||'Без категории',fmt(x.total)]),['Фильтр','Использований']));
 activity.append(details);
 container.append(section('3. Использование функций','Количество действий и уникальных посетителей по каждой функции. Один посетитель может пользоваться несколькими функциями.',activity));
 const snapshot=node('div','','analytics-summary analytics-snapshot');
 snapshot.append(metric('Зарегистрированные пользователи',c.registered,'За всё время'),metric('Пользователи с избранным',c.favorite_users,'Имеют хотя бы одну сохранённую станцию'),metric('Разных станций в избранном',c.favorite_stations,'Уникальные станции'),metric('Сохранений в избранном',c.favorite_links,'Все текущие связи пользователь — станция'));
 const account=node('div');account.append(snapshot);
 const ranking=node('details','','analytics-details');ranking.append(node('summary','Топ-10 станций в избранном'),node('p','Рейтинг по текущему числу сохранений. Код станции используется, если название не хранится в отчёте.','analytics-description'),favorites.length?table(favorites.map(x=>[x.station_id,fmt(x.total)]),['Код станции','Сохранений']):empty('Сохранённых станций пока нет.'));
 account.append(ranking);
 container.append(section('4. Пользователи и избранное','Текущее состояние базы — не зависит от выбранного периода.',account));
 const manualVehicles=Array.isArray(data.manualVehicles)?data.manualVehicles:[];
 const vehicles=manualVehicles.length
  ? table(manualVehicles.map(vehicle=>[vehicle.make,vehicle.model,fmt(vehicle.total)]),['Марка','Модель','Автомобилей'])
  : empty('Пользователи пока не добавили автомобили вручную.');
 container.append(section('5. Автомобили, добавленные вручную','Текущий список по всем пользователям, включая добавленные вручную Tesla.',vehicles));
}
async function load(){
 const request=++revision,days=Number(period.value);
 message.textContent='Загружаем аналитику…';refresh.disabled=true;container.setAttribute('aria-busy','true');
 try{
  const response=await fetch('/api/root-analytics.php?days='+days,{cache:'no-store'});
  if(!response.ok)throw Error('HTTP '+response.status);
  const data=await response.json();if(request!==revision)return;
  container.replaceChildren();render(data);
  message.textContent='Период: '+period.options[period.selectedIndex].text+'. Активный посетитель — совершил действие кроме открытия карты. Уникальность по браузеру приблизительная.';
 }catch(e){if(request===revision){container.replaceChildren();message.textContent='Аналитика пока недоступна: '+e.message}}
 finally{if(request===revision){refresh.disabled=false;container.setAttribute('aria-busy','false')}}
}
period.addEventListener('change',load);refresh.addEventListener('click',load);load();
