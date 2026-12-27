<?php
// Admin-only snapshot viewer (PR #170).
declare(strict_types=1);
require_once dirname(__DIR__).'/api/root-access.php';
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'none'; connect-src 'self'; script-src https://unpkg.com 'nonce-".($nonce=bin2hex(random_bytes(16)))."'; style-src 'unsafe-inline' https://unpkg.com; img-src https://tile.openstreetmap.org https://unpkg.com data:; frame-ancestors 'none'; base-uri 'none'");
ev_session();
$user = ev_user();
if (!ev_root_access($user)) {
    http_response_code($user ? 403 : 401);
    exit('Требуется вход в аккаунт администратора Bosh Charge.');
}
session_write_close();
if (isset($_GET['snapshot'])) {
    header('Content-Type: application/json; charset=utf-8');
    $raw = @file_get_contents('/home/g143326/charge24/soc.json');
    $data = json_decode($raw ?: '', true);
    if (($data['schema_version'] ?? null) !== 2 || !is_array($data['stations'] ?? null)
        || !$data['stations'] || count($data['stations']) !== ($data['stations_in_response'] ?? null)
        || !is_string($data['received_at'] ?? null) || !strtotime($data['received_at'])) {
        http_response_code(503);
        exit('{"error":"snapshot_unavailable"}');
    }
    echo json_encode(['received_at'=>$data['received_at'], 'now'=>time(), 'stations'=>$data['stations']]);
    exit;
}
?>
<!doctype html>
<html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Charge24 · Bosh Charge</title>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="anonymous">
<style>
*{box-sizing:border-box}body{margin:0;font:14px/1.5 system-ui;color:#182232;background:#fff;height:100dvh;display:flex;flex-direction:column}
header{padding:14px 18px;border-bottom:1px solid #ddd}strong{font-size:20px;letter-spacing:-.6px}
a{color:inherit}header a{float:right}small{background:#fb0;padding:3px 7px;border-radius:6px;font-weight:650}
#info,#age{font-size:13px;color:#526070;margin-top:4px}main{display:flex;min-height:0;flex:1}
aside{width:345px;display:flex;flex-direction:column}nav{padding:10px;display:flex;gap:6px}
input,select{min-width:0;padding:9px;border:1px solid #ddd;border-radius:9px;background:white;font:inherit;color:inherit}input{flex:1}
#list{overflow:auto}details{border-top:1px solid #eee;padding:10px 14px}summary{cursor:pointer;font-weight:600}
p{margin:5px 0}#map{flex:1}.leaflet-tile-pane{filter:grayscale(.85)}.dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px}
@media(max-width:680px){main{flex-direction:column-reverse}aside{width:100%;height:47%}header{padding:9px 12px}strong{font-size:17px}}
</style>
<header><a href="/root">Админка</a><strong>Charge24</strong> <small>Тест</small>
<div id="info">Загрузка снимка…</div><div id="age" role="status"></div></header>
<main><aside><nav><input id="q" type="search" placeholder="Название, адрес, №" aria-label="Поиск станции">
<select id="filter" aria-label="Статус рукава"><option value="">Все рукава</option></select></nav>
<div id="list"></div></aside><div id="map"></div></main>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="anonymous"></script>
<script nonce="<?= $nonce ?>">
const el=id=>document.getElementById(id)
const labels=new Map([['Available','Свободен'],['Charging','Заряжается'],['Preparing','Подготовка'],['Unavailable','Недоступен'],['Faulted','Ошибка']])
const colors=['#09864f','#d13738','#e18d00','#242932','#8893a0']
const ports=s=>Array.isArray(s.connectors)?s.connectors:[]
const title=s=>s.name||s.data?.name||String(s.number||s.id)
const address=s=>s.data?.address||s.locationGroup?.address||''
function coords(s){
 for(const [a,b] of [[s.lat,s.lng],...[s.data,s.locationGroup?.data].map(d=>[d?.latitude,d?.longitude])]){
  if(+a>=39 && +a<=44 && +b>=69 && +b<=81)return [+a,+b]
 }
}
function state(s,old){
 if(old)return 4
 if(s.status!=='active'||s.isOpen===false)return 3
 const codes=ports(s).map(p=>p.status)
 const i=['Available','Charging','Preparing','Unavailable','Faulted'].findIndex(k=>codes.includes(k))
 return i<0?4:Math.min(i,3)
}
function card(s){
 const box=document.createElement('div')
 function line(t){const p=document.createElement('p');p.textContent=t;box.append(p)}
 line(title(s)+' · № '+(s.number??s.id))
 line(address(s)||'Адрес не указан')
 line([s.status,s.isOpen===false?'Закрыта':'',coords(s)?'':'Нет координат'].filter(Boolean).join(' · '))
 line('Мощность: '+(s.data?.tariffPower??'—')+' · Тариф: '+(s.data?.tariffPrice??'—'))
 if(old)line('Архивные показания')
 for(const p of ports(s)){
  const v=p.data?.percentage
  const soc=p.status==='Charging'&&Number.isFinite(v)&&v>=0&&v<=100?' · '+v+'%':''
  line('#'+p.connectorId+' · '+(p.data?.name||'—')+' · '+(labels.get(p.status)||p.status||'Нет данных')+soc)
 }
 if(!ports(s).length)line('Нет данных о рукавах')
 return box
}
let map,layer,rows=[],old=true,stamp='',base=0,clock=0,warning=''
if(window.L){
 map=L.map('map').setView([42.87,74.6],11)
 L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{attribution:'© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'}).addTo(map)
 layer=L.featureGroup().addTo(map)
}else el('map').textContent='Карта недоступна. Используйте список.'
function render(fit=false){
 const opened=new Set([...el('list').querySelectorAll('details[open]')].map(d=>d.dataset.id))
 layer?.clearLayers()
 const list=el('list');list.replaceChildren()
 const term=el('q').value.trim().toLowerCase(), filter=el('filter').value
 for(const s of rows){
  if(![title(s),address(s),s.number,s.id].join(' ').toLowerCase().includes(term))continue
  if(filter&&!ports(s).some(p=>p.status===filter))continue
  const xy=coords(s),color=colors[state(s,old)]
  const d=document.createElement('details'),h=document.createElement('summary'),dot=document.createElement('span')
  dot.className='dot';dot.style.background=color;h.append(dot,title(s));d.append(h,card(s))
  d.dataset.id=s.id;d.open=opened.has(String(s.id));list.append(d)
  if(map&&xy){
   const m=L.circleMarker(xy,{radius:8,color:'white',weight:2,fillColor:color,fillOpacity:1}).bindPopup(()=>card(s)).addTo(layer)
   h.onclick=()=>{if(!d.open){map.setView(xy,16);m.openPopup()}}
  }
 }
 if(!list.childElementCount)list.textContent='Станций не найдено'
 if(fit&&layer?.getBounds().isValid())map.fitBounds(layer.getBounds(),{padding:[25,25],maxZoom:15})
}
function tick(){
 if(!stamp)return
 const age=base+(performance.now()-clock)/1000
 const stale=age>900||age< -60
 if(stale!==old){old=stale;render()}
 el('age').textContent=warning+(old?'Данные устарели или время некорректно · ':'')+'Снимок '+new Date(stamp).toLocaleString('ru-RU',{timeZone:'Asia/Bishkek'})+' (Бишкек) · WebSocket отключён'
 el('age').style.color=old||warning?'#a33b13':''
}
async function refresh(){
 try{
  const r=await fetch('?snapshot=1',{cache:'no-store'})
  if([401,403].includes(r.status)){location.reload();return}
  if(!r.ok)throw Error()
  const data=await r.json()
  const first=!stamp,changed=stamp!==data.received_at
  stamp=data.received_at;clock=performance.now();base=data.now-Date.parse(stamp)/1000;warning=''
  if(changed){
   rows=data.stations
   const all=rows.flatMap(ports),count=k=>all.filter(p=>p.status===k).length
   el('info').textContent='Станций '+rows.length+' · На карте '+(map?rows.filter(coords).length:0)+' · Рукавов '+all.length+' · Заряжаются '+count('Charging')+' · Свободны '+count('Available')
   const f=el('filter'),prev=f.value;f.length=1
   for(const k of new Set(all.map(p=>p.status).filter(Boolean)))f.add(new Option((labels.get(k)||k)+' ('+count(k)+')',k))
   f.value=prev
   old=base>900||base< -60;render(first)
  }
 }catch{
  warning='Не удалось обновить. '
  if(!stamp)el('info').textContent='Проверьте доступ PHP к soc.json и наличие полного снимка версии 2.'
 }finally{tick();setTimeout(refresh,60000)}
}
el('q').oninput=el('filter').onchange=()=>render(true)
setInterval(tick,10000);refresh()
</script></html>
