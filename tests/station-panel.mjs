import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync,writeFileSync,mkdtempSync,rmSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {tmpdir} from 'node:os';
import {join} from 'node:path';

const html=readFileSync('public/index.html','utf8');
function section(start,end){
 const a=html.indexOf(start),b=html.indexOf(end,a);
 assert.ok(a>=0&&b>a,start);
 return html.slice(a,b);
}
const logic=[
 'const meta={},driveMode=false,selectedConnectorTypes=new Set(),vehicleConnectorTypes=null;',
 'const esc=String;',
 section('const statuses={','};')+'};',
 section('const statusAliases=new Map','function searchText'),
 section('function tariffText','function stationCommentsButton'),
 section('function stationHelp','function popup('),
 section('let panelState;','function panelActions'),
 'const operatorAppLink=()=>null;',
].join('\n');
const site={id:'spark:1',operator:'SPARK KG',name:'Test',lat:42,lng:74,connectors:[
 {id:'a',type:'CCS2',available:true,status:'AVAILABLE'},
 {id:'b',type:'CCS2',status:'CHARGING',percentage:82},
 {id:'c',type:'CCS2',status:'CHARGING',percentage:null},
 {id:'d',type:'GB/T',status:'UNKNOWN'},
 {id:'e',type:'CCS2',status:'FAULTED'},
 {id:'f',type:'CCS2',status:'CHARGING',chargingFinished:true}
]};
test('Station cards separate busy, missing, completed and unavailable states',()=>{
 const view=new Function('site',logic+';panelState={expanded:new Set()}; const ports=panelPorts(site);return [stationPanelMarkup(site,ports,null),stationPanelMarkup(site,ports,ports[1]),ports]');
 const [grid,detail,ports]=view(site);
 assert.deepEqual(ports.map(p=>p.kind),['available','occupied','occupied','unknown','faulted','done']);
 assert.equal(ports[2].pct,null);
 for(const percentage of [0,32.5,100,null,101,-1]){
  const sample=structuredClone(site);
  sample.connectors[1].percentage=percentage;
  const [markup]=view(sample);
  const valid=percentage!==null&&percentage>=0&&percentage<=100;
  assert.equal(markup.includes('class="bc-level"'),valid);
  if(valid)assert.ok(markup.includes('width:'+percentage+'%'));
 }
 assert.match(grid,/Завершено/);
 assert.match(detail,/82<small>%/);
 assert.doesNotMatch(detail,/bc-grid/);
 assert.equal(ports[1].key,'@["spark:1","b"]');
});
test('Mobile sheet opens physical port history, returns and offers Radar', {skip:process.env.GITHUB_EVENT_NAME!=='pull_request'},()=>{
 const dir=mkdtempSync(join(tmpdir(),'station-panel-'));
 try{
  const script=[
   "const $=id=>document.getElementById(id),userCoords=null,activeWaits=[],platform={};",
   logic,section('function connectorAlertButton','document.addEventListener'),
   section('function validCoordinates','function distanceKm'),
   section('function route2gisLink','function operatorAppLink'),
   section('function panelActions','function enableSheetDrag'),
   section('function renderStationPanel','function closeStationPanel'),
   'selectedStation='+JSON.stringify(site)+';panelState={expanded:new Set(),version:1};',
   `platform.fetchData=async()=>({ok:true,json:async()=>[{key:'@["spark:1","b"]',percent:50,samples:20,hours:Array(24).fill(50)}]});
   setPanelSize('normal');renderStationPanel();
   let step=0;const check=ok=>{document.body.dataset.step=++step;if(!ok)throw Error('panel check '+step)};
   check(document.querySelectorAll('.bc-port').length===6);
   check($('usageSummary').textContent.includes('Загружаем'));
   check(stationAvailability(selectedStation).free===1);
   check($('stationPanelActions').firstElementChild.tagName==='A');
   const route=document.querySelector('#stationPanelActions .route-yandex');
   check(route.dataset.navigator==='yandexnavi://build_route_on_map?lat_to=42&lon_to=74');
   check(new URL(route.href).searchParams.get('rtext')==='~42,74');
   check(!routeYandexLink({lat:null,lng:74})&&!routeYandexLink({lat:91,lng:74}));
   check($('stationPanelActions').scrollWidth<=$('stationPanelActions').clientWidth);
   for(const theme of ['dark','light']){
    document.documentElement.dataset.theme=theme;
    const bar=document.querySelector('.bc-level');
    check(document.querySelectorAll('.bc-level').length===1);
    check(bar.offsetHeight===3 && bar.offsetWidth>0);
    check(getComputedStyle(bar.firstElementChild).backgroundColor===getComputedStyle(bar).color);
    check(Math.abs(bar.firstElementChild.getBoundingClientRect().width/bar.getBoundingClientRect().width-.82)<.01);
   }
   document.querySelectorAll('.bc-port')[1].click();
   setTimeout(()=>{
    check(document.querySelectorAll('.usage-bars button').length===24);
    check($('stationName').textContent==='Разъём № 2');
    check($('usageDetails').open && $('usageSummary').textContent.includes('50%'));
    document.querySelector('.usage-bars button').click();
    check(document.querySelector('#usageDetailsBody output').textContent.includes('00:00–01:00'));
    $('bcBack').click();
    check($('stationPanelBody').scrollWidth<=$('stationPanelBody').clientWidth);
    selectedStation.connectors.shift();renderStationPanel();
    check($('stationPanelActions').firstElementChild.hasAttribute('data-connector-alert'));
    check($('stationPanelActions').querySelectorAll('a').length===2);
    check($('stationPanelActions').scrollWidth<=$('stationPanelActions').clientWidth);
    document.body.dataset.passed='yes';
   },10);`
  ].join('\n');
  new Function(script);const page=join(dir,'test.html');
  const sheet=section('<section class="station-panel"','<div class="status" id="status"');
  writeFileSync(page,'<!doctype html><meta charset=utf-8><style>body{width:320px;position:relative;height:680px;--dock-clearance:0px}#stationPanel{width:320px;display:flex;flex-direction:column}'+section('#stationPanel{--bc-card','</style>')+'</style><body>'+sheet+'<script>selectedFixture();function selectedFixture(){'+script+'}</script>');
  const dom=execFileSync('google-chrome',['--headless','--window-size=390,844','--disable-gpu','--user-data-dir='+dir+'/profile','--virtual-time-budget=500','--dump-dom','file://'+page],{encoding:'utf8',timeout:25000});
  assert.ok(dom.includes('data-passed="yes"'),dom.match(/<body[^>]*>/)?.[0]);
 }finally{rmSync(dir,{recursive:true,force:true})}
});
