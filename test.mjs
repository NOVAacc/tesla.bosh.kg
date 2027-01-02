import './map-performance.test.mjs';
import './tests/station-panel.mjs';
import './tests/business-map.mjs';
import './tests/public-payment-documents.mjs';
import test from 'node:test';import assert from 'node:assert/strict';import fs from 'node:fs';import {normalizeAll,groupSites,loadCcs2Ids,assignStationTypes} from './spark.mjs';import {normalizeCharge24,loadCharge24} from './charge24.mjs';
import {loadWeWay,normalizeWeWay} from './weway.mjs';
import {loadEvion,loadEvionActive,normalizeEvion,attachEvionPercentages} from './evion.mjs';
const data=JSON.parse(fs.readFileSync('data/spark-snapshot.json','utf8'));
test('SPARK: все 388 устройства',()=>assert.equal(normalizeAll(data).length,388));
test('SPARK: площадки',()=>assert.ok(groupSites(normalizeAll(data)).length>100));
test('Charge24 keeps legacy upstream disabled and displays only snapshot rows',async()=>{
 let calls=0;
 assert.deepEqual(await loadCharge24({fetcher:()=>{calls++;}}),[]);
 assert.equal(calls,0);
 assert.deepEqual(normalizeCharge24([{id:'1',lat:42.8,lng:74.6}]),[]);
 assert.ok(fs.readFileSync('public/index.html','utf8').includes("meta.charge24?.source==='snapshot'&&x.operator==='Charge24'"));
});

test('SPARK: распознаём CCS2 на уровне станции через подтверждённый GraphQL-фильтр',async()=>{
 const calls=[];const fetcher=async(_url,opts)=>{const body=JSON.parse(opts.body);calls.push(body);return {ok:true,json:async()=>({data:{ChargingStationsList:{count:1,rows:[{id:'spark-test'}]}}})}};
 const ids=await loadCcs2Ids({fetcher});assert.deepEqual([...ids],['spark-test']);assert.deepEqual(calls[0].variables.connectors,{type:{in:['C_CCS2']}});
 const rows=assignStationTypes({count:2,rows:[{id:'spark-test'},{id:'spark-other'}]},ids).rows;
 assert.deepEqual(rows[0].supportedConnectorTypes,['CCS2']);assert.deepEqual(rows[1].supportedConnectorTypes,[]);
});

test('SPARK: тип разъёма привязан к конкретному порту',()=>{
 const raw={rows:[{id:'mixed',name:'Mixed',active:true,coordinates:{latitude:42.8,longitude:74.6},evses:[{id:1,connectors:[{id:1,type:'GBT_DC',activeTransactionBrief:{percentage:62}},{id:2,type:'C_CCS2',activeTransactionBrief:{percentage:0}},{id:3}]}]}]};
 const [station]=normalizeAll(raw);
 assert.deepEqual(station.connectors.map(c=>c.type),['GBT_DC','C_CCS2',null]);
 assert.deepEqual(station.connectors.map(c=>c.percentage),[62,0,null]);
});

test('SPARK card: API uses station UUID instead of numeric seqNo',()=>{
 const php=fs.readFileSync('public/api/stations.php','utf8');
 assert.match(php,/query ChargingStationCard\(\$id: String\)/);
 assert.match(php,/ChargingStationCard\(id: \$id\)/);
 assert.match(php,/\['id' => \$stationId\]/);
 assert.doesNotMatch(php,/ChargingStationCard\(seqNo:/);
});
test('SPARK popup requests UUID and refreshes active charging data',()=>{
 const html=fs.readFileSync('public/index.html','utf8');
 assert.match(html,/sparkCard='\+encodeURIComponent\(device.sourceId\)/);
 assert.match(html,/setInterval\(update,60000\)/);
});

test('SPARK card includes prices and keeps credential status private',()=>{
 const php=fs.readFileSync('public/api/stations.php','utf8');
 const html=fs.readFileSync('public/index.html','utf8');
 assert.match(php,/tariff \{ type amount currency \}/);
 assert.match(php,/function sparkCardDetails\(string \$stationId\)/);
 assert.doesNotMatch(php,/credential_not_configured/);
 assert.match(html,/data\.connectors\?/);
 assert.match(html,/tariffText\(c\.tariff\)/);
});

function renderMobileNav(page, commerceEnabled=true){
 const source=fs.readFileSync('public/mobile-nav.js','utf8');
 const nav={setAttribute(){}};
 const document={
  currentScript:{dataset:{page},replaceWith(element){assert.equal(element,nav)}},
  createElement(tag){assert.equal(tag,'nav');return nav},
 };
 new Function('document','window',source)(document,{TeslaMapPlatform:{commerceEnabled}});
 return nav.innerHTML;
}

test('Mobile navigation: persistent tabs and bottom sheets are wired',()=>{
 const html=fs.readFileSync('public/index.html','utf8');
 assert.match(html,/<script src="\/mobile-nav\.js(?:\?v=\d+)?" data-page="map"><\/script>/);
 const dock=renderMobileNav('map');
 for(const tab of ['map','list','filters'])assert.match(dock,new RegExp('data-mobile-tab="'+tab+'"'));
 assert.doesNotMatch(dock,/data-mobile-tab="search"/);
 for(const id of ['searchSheet','filterSheet','mobileShade','mobileRefresh','mobileReset','applyFilters'])assert.ok(html.includes('id="'+id+'"'));
 assert.match(html,/function syncMobileLayout\(\)/);
 assert.match(html,/function openSheet\(name\)/);
 assert.match(html,/map\.invalidateSize\(\)/);
 assert.match(html,/visibleMarkers\.set\(s\.id,pin\.ref\)/);
});

test('Subtle Grayscale basemap: configured CARTO key with OSM fallback',()=>{
 const html=fs.readFileSync('public/index.html','utf8');
 const workflow=fs.readFileSync('.github/workflows/deploy.yml','utf8');
 assert.match(html,/rastertiles\/light_all/);
 assert.match(html,/map-config\.js/);
 assert.match(html,/tileerror/);
 assert.match(html,/positronTiles/);
 assert.match(html,/\.leaflet-tile-pane\{filter:grayscale\(1\)/);
 assert.match(html,/osmTiles\.addTo\(map\)/);
 assert.match(workflow,/CARTO_BASEMAP_KEY/);
});

test('Mobile stations use bottom details panel and visual charging indicators',()=>{
 const html=fs.readFileSync('public/index.html','utf8');
 for(const id of ['stationPanel','stationPanelBody','closeStation','stationName','stationOperator','stationAddress'])assert.ok(html.includes('id="'+id+'"'));
 assert.match(html,/function openStationPanel\(site\)/);
 assert.match(html,/function closeStationPanel\(\)/);
 assert.match(html,/class="bc-charge"/);
 assert.match(html,/class="bc-port"/);
 assert.match(html,/class="bc-grid"/);
 assert.match(html,/ref\.on\('click',\(\)=>openStationPanel\(pin\.station\)\)/);
 assert.match(html,/if\(mobileMQ\.matches\)\{setListMode\(false\);openStationPanel\(station\)\}/);
 assert.match(html,/startSparkDetails\(site,/);
});

test('Mobile station panel closes on map tab, background tap and viewport switch',()=>{
 const html=fs.readFileSync('public/index.html','utf8');
 assert.match(html,/if\(name==='map'\)\{closeSheet\(\);setListMode\(false\);closeStationPanel\(\);return\}/);
 assert.match(html,/map\.on\('click',\(\)=>\{if\(mobileMQ\.matches&&selectedStation\)closeStationPanel\(\)\}\)/);
 assert.match(html,/function syncMobileLayout\(\)\{\s*closeStationPanel\(\)/);
});

test('Nearest list: tabs, geolocation, distance and filtering are wired',()=>{
 const html=fs.readFileSync('public/index.html','utf8');
 for(const id of ['stationListView','nearbyLocation','nearbyContent','desktopList'])assert.ok(html.includes('id="'+id+'"'));
 assert.match(renderMobileNav('map'),/data-mobile-tab="list"/);
 assert.match(html,/function distanceKm\(a,b\)/);
 assert.match(html,/function nearbySortedStations\(\)/);
 assert.match(html,/function setListMode\(enabled\)/);
 assert.match(html,/platform\.geolocation\.getCurrentPosition/);
 assert.match(html,/stations\.filter\(s=>validCoordinates\(s\)&&matches\(s\)\)/);
 assert.match(html,/distanceKm\(userCoords,a\)-distanceKm\(userCoords,b\)/);
 assert.match(html,/if\(name==='list'\)\{closeSheet\(\);closeStationPanel\(\);setListMode\(true\);return\}/);
});

test('WeWay: public catalog requires no credentials and all rows',async()=>{
 let opts,url;const data={page:1,size:100,pages:1,total:1,items:[{id:30,identity:'Ww330',name:'Киркомстром',latitude:'42.868758',longitude:'74.509578',state:1,online:true,promotions:[],connectors:[{connector_type:'GB/T (DC)',items:[{ocpp_16_id:1,status:'Available',power:80},{ocpp_16_id:2,status:'Charging',power:80}]}]}]};
 const rows=await loadWeWay({fetcher:async(u,o)=>{url=u;opts=o;return {ok:true,json:async()=>data}}});
 assert.match(url,/size=100/);assert.deepEqual(opts.headers,{accept:'application/json'});
 const [station]=normalizeWeWay(rows);
 assert.equal(station.id,'weway:Ww330');
 assert.equal(station.availableConnectors,1);
 assert.equal(station.connectors[0].type,'GB/T (DC)');
 assert.equal(station.connectors[1].status,'CHARGING');
 assert.equal(station.connectors[1].percentage,null);
 assert.equal(station.powerKw,80);
});
test('WeWay: offline and restricted stations are not presented as free',()=>{
 const [station]=normalizeWeWay([{id:1,identity:'ww1',name:'Private',latitude:'42.8',longitude:'74.6',online:false,state:1,promotions:['Станция доступна только для сотрудников'],connectors:[{connector_type:'Tesla NACS',items:[{ocpp_16_id:1,status:'Available',power:120}]}]}]);
 assert.equal(station.active,false);assert.equal(station.restricted,true);
 assert.equal(station.connectors[0].available,false);
 assert.equal(station.availableConnectors,0);
});
test('WeWay: incomplete catalog must fail instead of appearing complete',async()=>{
 await assert.rejects(loadWeWay({fetcher:async()=>({ok:true,json:async()=>({pages:2,total:41,items:[{}]})})}),/неполный каталог/);
});
test('WeWay: production PHP and frontend include operator',()=>{
 const php=fs.readFileSync('public/api/stations.php','utf8');
 const html=fs.readFileSync('public/index.html','utf8');
 assert.match(php,/function wewayStations\(\)/);
 assert.match(php,/size=100/);
 assert.match(php,/'weway' => \$weway/);
 assert.match(html,/id="weway"/);
 assert.match(html,/filter\.weway/);
 assert.match(html,/x\.operator==='WeWay'\|\|x\.operator==='EVION'/);
});

test('EVION: public location list, live availability, tariffs and emergency flag',async()=>{
 let url,headers;
 const rows=await loadEvion({fetcher:async(u,o)=>{url=u;headers=o.headers;return {ok:true,json:async()=>[{_id:'loc1',name:'EVION Test',address:'Бишкек',coordinates:{latitude:42.86,longitude:74.61},evses:[{_id:'evse1',emergency:false,connectors:[{_id:'a',standard:'GBT_DC',status:'AVAILABLE',ocppStatus:'Available',power:80,tariffs:[{text:'14 сом/кВт⋅ч'}]},{_id:'b',standard:'GBT_DC',status:'CHARGING',ocppStatus:'Charging',power:80}]}]}]}}});
 assert.match(url,/electrifly.ru\/api\/location\/list/);
 assert.match(headers.protocol,/kg.evion.app/);
 const [station]=normalizeEvion(rows);
 assert.equal(station.operator,'EVION');assert.equal(station.availableConnectors,1);
 assert.equal(station.connectors[0].tariff,'14 сом/кВт⋅ч');
 assert.equal(station.connectors[0].type,'GBT_DC');
 assert.equal(station.connectors[1].percentage,null);
 const emergency=normalizeEvion([{_id:'loc2',coordinates:{latitude:42.8,longitude:74.6},evses:[{emergency:true,connectors:[{status:'AVAILABLE',ocppStatus:'Available'}]}]}]);
 assert.equal(emergency[0].connectors[0].available,false);
 assert.equal(emergency[0].connectors[0].status,'UNAVAILABLE');
});
test('EVION: production PHP and client include network and filters',()=>{
 const php=fs.readFileSync('public/api/stations.php','utf8');
 const html=fs.readFileSync('public/index.html','utf8');
 assert.match(php,/function evionStations\(\)/);assert.match(php,/electrifly.ru\/api\/location\/list/);
 assert.match(php,/'evion' => \$evion/);
 assert.match(html,/id="evion"/);assert.match(html,/filter\.evion/);
 assert.match(html,/x\.operator==='EVION'/);
});

test('EVION active session matches exact connector and correct location, no customer information',async()=>{
 let url;
 const sessions=await loadEvionActive({fetcher:async(u)=>{url=u;return {ok:true,json:async()=>[
  {completed:false,startTime:100,soc:63,location:{_id:'loc1'},connector:{_id:'portA'},owner:{name:'private phone'}},
  {completed:false,startTime:200,soc:79,location:{_id:'loc1'},connector:{_id:'portA'}},
  {completed:false,startTime:300,soc:99,location:{_id:'loc2'},connector:{_id:'portA'}},
  {completed:true,startTime:400,soc:100,location:{_id:'loc1'},connector:{_id:'portA'}},
  {completed:false,startTime:350,soc:150,location:{_id:'loc1'},connector:{_id:'portA'}}]}}});
 assert.match(url,/transaction\/active\/list/);
 const rows=[{_id:'loc1',coordinates:{latitude:42.8,longitude:74.6},evses:[{connectors:[{_id:'portA',status:'CHARGING',ocppStatus:'Charging'},{_id:'portB',status:'AVAILABLE',ocppStatus:'Available'}]}]},
  {_id:'loc2',coordinates:{latitude:42.8,longitude:74.7},evses:[{connectors:[{_id:'portA',status:'AVAILABLE',ocppStatus:'Available'}]}]}];
 const result=attachEvionPercentages(normalizeEvion(rows),sessions);
 assert.equal(result[0].connectors[0].percentage,79);
 assert.equal(result[0].connectors[1].percentage,null);
 assert.equal(result[1].connectors[0].percentage,null);
 assert.doesNotMatch(JSON.stringify(result),/private phone|owner|account/);
});
test('EVION production backend matches charging sessions without exposing personal data',()=>{
 const php=fs.readFileSync('public/api/stations.php','utf8');
 assert.match(php,/function evionActivePercentages\(array \$rows\)/);
 assert.match(php,/evionMatchPercentages\(\$rows, \$sessions, \$confirmation\)/);
 assert.match(php,/function evionVerifiedDualGroups\(/);
 assert.match(php,/const EVION_CACHE_TTL = 45;/);
 assert.match(php,/if \(\$network === 'evion'\) \$ttl = min\(\$ttl, EVION_CACHE_TTL\);/);
 const html=fs.readFileSync('public/index.html','utf8');
 assert.match(html,/mapRefreshTick%2===0\|\|selectedStation\?\.operator==='EVION'/);
 assert.match(html,/\/api\/stations\?view=map&compact=1/);
 assert.match(html,/fetchData\(url,\{signal,cache:'no-store'\}\)/);
 assert.match(php,/electrifly.ru\/api\/transaction\/active\/list/);
 assert.match(php,/\$activePercentages/);
 assert.doesNotMatch(php,/'owner' => |'account' => /);
});

test('More navigation exposes dedicated sections on every page',()=>{for(const page of ['map','account','faq','studio','company','about']){const html=renderMobileNav(page);for(const route of ['/faq','/company','/about','/support/'])assert.ok(html.includes('href="'+route+'"'));assert.ok(html.includes('class="mobile-more"'));}const routes=fs.readFileSync('public/.htaccess','utf8');assert.match(routes,/\^studio/);assert.match(routes,/\^company/);assert.ok(!renderMobileNav('map').includes('href="/studio"'));});

test('BOSH Drive: QR generator supports local pairing URL', async () => {
  const vm=await import('node:vm');
  const fs=await import('node:fs/promises');
  const sandbox={window:{}};
  vm.runInNewContext(await fs.readFile('public/drive/qr.js','utf8'),sandbox);
  const q=new sandbox.window.DriveQR(-1,1);
  q.addData('https://tesla.bosh.kg/drive-confirm#'+'a'.repeat(64));q.make();
  if(q.getModuleCount()<21||!q.isDark(0,0))throw Error('QR generation failed');
});

test('BOSH Drive: stale or blocked provider never appears available; filter and GPS distance', async () => {
  const vm=await import('node:vm');
  const fs=await import('node:fs/promises');
  const source=await fs.readFile('public/drive/drive.js','utf8');
  const prefix=source.split("if(!window.L)")[0];
  const context={};
  vm.runInNewContext(prefix+`
    meta.spark={source:'live',updatedAt:new Date().toISOString()};
    var device={operator:'SPARK KG',active:true,connectors:[{type:'C_CCS2',status:'AVAILABLE',available:true},{type:'GBT',status:'CHARGING'}]};
    if(summarize(device).free!==1)throw Error('free status');
    types=['GB/T'];if(summarize(device).state!=='busy')throw Error('connector filter');
    types=[];device.blocked=true;if(summarize(device).state!=='unavailable')throw Error('blocked');
    device.blocked=false;meta.spark.error='offline';if(summarize(device).state!=='unknown')throw Error('stale');
    coords={lat:42.87,lng:74.56};if(distance({lat:42.87,lng:74.56})!==0||distance({lat:43,lng:75})<10)throw Error('distance');
  })();`,context);
});

 test('navigation omits the paused shop and keeps support',()=>{for(const page of ['map','account']){const html=renderMobileNav(page,false);assert.ok(!html.includes('href="/shop"'));assert.ok(html.includes('href="/support/"'));assert.ok(!renderMobileNav(page,true).includes('href="/shop"'));}});

test('Leaflet branding is removed while map data attribution remains',()=>{for(const file of ['public/index.html','public/account.html','public/drive/drive.js']){const source=fs.readFileSync(file,'utf8');assert.match(source,/attributionControl\.setPrefix\(false\)/);assert.match(source,/© OpenStreetMap contributors/);}});

test('Account startup renders only the loading state until the session is known', () => {
 const html = fs.readFileSync('public/account.html', 'utf8');
 assert.match(html, /<body data-section="account" class="account-pending">/);
 assert.match(html, /<div id="accountIntro" class="account-intro" hidden>/);
 assert.match(html, /<div id="guest" class="grid hidden">/);
 assert.match(html, /<div id="authenticated" class="grid hidden">/);
 assert.match(html, /<p id="accountLoading" role="status">/);
 const startup = html.slice(html.indexOf('async function boot(){'), html.indexOf("$('login').addEventListener"));
 assert.ok(startup.indexOf("await api('me'") < startup.indexOf('showUser(session.user)'));
 assert.match(html, /\$\('accountIntro'\)\.hidden=signedIn/);
 assert.match(startup, /\$\('accountRetry'\)\.hidden=false/);
});


test('map promotion editor and controls use isolated private settings', async t => {
  const {spawnSync,execFileSync} = await import('node:child_process');
  if (spawnSync('php',['-v']).error?.code === 'ENOENT') return t.skip('PHP CLI unavailable');
  execFileSync('php',['-l','public/root.php']);
  execFileSync('php',['test-promos.php'],{stdio:'inherit'});
});

test('context help topics match map, account and admin triggers', () => {
  const source = fs.readFileSync('public/context-help.js', 'utf8');
  const topics = new Set([...source.matchAll(/^    (\w+): \['/gm)].map(m => m[1]));
  const used = new Set();
  for (const file of fs.readdirSync('public').filter(name => /^(index\.html|account\.html|root.*\.php)$/.test(name))) {
    const page = fs.readFileSync('public/' + file, 'utf8');
    for (const [button, key] of page.matchAll(/<button [^>]*data-help="(\w+)"[^>]*>/g)) {
      assert.match(button, /type="button"/);
      assert.match(button, /aria-label="[^"]+"/);
      assert.ok(topics.has(key), file + ': ' + key);
      used.add(key);
    }
  }
  assert.deepEqual(used, topics);
  assert.ok(used.has('radar'));
  assert.doesNotMatch(source, /\d+\s*сом/iu);
});

test('Station actions, smart search focus and More menu theme', () => {
  const html = fs.readFileSync('public/index.html','utf8');
  const actions = html.slice(html.indexOf('function route2gisLink'), html.indexOf('(function(){', html.indexOf('function stationNavigationActions')));
  assert.match(actions, /connectorAlertButton\(s\)/);
  assert.match(actions, /2gis\.kg\/directions/);
  assert.match(actions, /icons\/2gis\.png/);
  assert.doesNotMatch(html, /data-drive-nav|data-help="nav"|В навигатор Tesla/);
  assert.match(html, /id="smartTitle" tabindex="-1" autofocus/);
  assert.doesNotMatch(renderMobileNav('map'), /class="mobile-more-panel" style=/);
});

test('Active waits use server deadlines, count active alerts and format two-hour timers',()=>{
 const html=fs.readFileSync('public/index.html','utf8');
 const extract=(from,to)=>html.slice(html.indexOf(from),html.indexOf(to));
 const script=extract('function activeWaitsRemaining(', 'function renderActiveWaits(')+extract('function syncActiveWaits(', 'function tickActiveWaits(');
 let now=200000,activeWaits=[],activeWaitsRevision=0,activeWaitsSignedIn=null,renders=0;
 const renderActiveWaits=()=>renders++;
 const clock={now:()=>now};
 const run=new Function('Date','renderActiveWaits', 'let activeWaits=[],activeWaitsRevision=0,activeWaitsSignedIn=null;'+script+';return {sync:syncActiveWaits,remaining:activeWaitsRemaining,time:activeWaitsTime,state:()=>({activeWaits,activeWaitsSignedIn,activeWaitsRevision})}');
 const model=run(clock,renderActiveWaits);
 model.sync({serverTime:1000,active:[{id:'1',stationId:'spark:a',expiresAt:8200,type:'CCS2'},{id:'2',stationId:'evion:b',expiresAt:2800,type:'GB/T'},{id:'3',stationId:'evion:c',expiresAt:999,type:'GB/T'}]});
 assert.deepEqual(model.state().activeWaits.map(a=>a.id),['2','1']);
 assert.equal(model.time(model.remaining(model.state().activeWaits[1].deadline)),'2:00:00');
 now+=1000;
 assert.equal(model.time(model.remaining(model.state().activeWaits[0].deadline)),'29:59');
 model.sync({});
 assert.equal(model.state().activeWaits.length,0);
 assert.equal(model.state().activeWaitsSignedIn,false);
 assert.equal(renders,2);
 assert.match(html,/id="activeWaitsButton"[^>]+hidden/);
 assert.match(html,/id="activeWaitsCount"/);
 assert.match(html,/setInterval\(tickActiveWaits,1000\)/);
 assert.match(html,/if\(!document.hidden&&activeWaitsSignedIn!==false\)/);
});

test('Operator app links use official storefront IDs and Android launcher',async()=>{
 const vm=await import('node:vm');
 const src=fs.readFileSync('public/map-platform.js','utf8');
 const cases=[['SPARK KG','1616519803','kg.spark.main'],['WeWay','6502956216','tech.weway.app.kg'],['EVION','6477153670','kg.evion.app'],['TazaTok','6769729889','com.aits.tazatok'],['RedPay','1645905176','kg.redpay']];
 function setup(os,opened){
  const nav=[],launch=[];
  const native=os!=='web'&&os!=='safari';
  const location={href:'https://tesla.bosh.kg/',origin:'https://tesla.bosh.kg',assign:url=>nav.push(url)};
  const window={Capacitor:{isNativePlatform:()=>native,getPlatform:()=>os,isPluginAvailable:name=>['BoshOperatorLauncher','BoshIOSOperatorLauncher'].includes(name),Plugins:{BoshOperatorLauncher:{open:async ({packageName})=>{launch.push(packageName);return {opened};}},BoshIOSOperatorLauncher:{open:async ({scheme})=>{launch.push(scheme);return {opened};}}}}};
  const document={documentElement:{classList:{add(){}}},addEventListener(){}};
  vm.runInNewContext(src,{window,document,location,navigator:os==='safari'?{userAgent:'iPhone'}:{},URL,console});
  return {api:window.TeslaMapPlatform,nav,launch};
 }
 for(const [name,id,pkg] of cases){
  const scheme={'SPARK KG':'spark://',EVION:'evion://',TazaTok:'tazatok://'}[name];
  const universal={WeWay:'https://users.weway.tech/',RedPay:'https://pay.namba.kg/'}[name];
  const store='https://apps.apple.com/kg/app/id'+id;
  for(const os of ['web','ios','safari']){
   const {api,nav,launch}=setup(os,true);
   const direct=scheme&&os!=='web';
   assert.equal(api.operatorApp(name).href,direct?scheme:store);
   await api.openOperatorApp(name);
   if(os==='ios'&&(scheme||universal)){
    assert.deepEqual(launch,[scheme||universal]);assert.deepEqual(nav,[]);
   } else assert.deepEqual(nav,[direct?scheme:store]);
  }
  const missing=setup('ios',false);
  await missing.api.openOperatorApp(name);
  assert.deepEqual(missing.launch,[scheme||universal]);
  assert.deepEqual(missing.nav,[store]);
  assert.equal(setup('safari',false).api.operatorApp(name).showStoreLink,!!scheme);
  const installed=setup('android',true);
  assert.equal(installed.api.operatorApp(name).href,'https://play.google.com/store/apps/details?id='+pkg);
  await installed.api.openOperatorApp(name);
  assert.deepEqual(installed.launch,[pkg]);assert.deepEqual(installed.nav,[]);
  const fallback=setup('android',false);
  await fallback.api.openOperatorApp(name);
  assert.deepEqual(fallback.nav,['https://play.google.com/store/apps/details?id='+pkg]);
 }
 assert.equal(setup('web',false).api.operatorApp('Charge24'),null);
 const html=fs.readFileSync('public/index.html','utf8');
 assert.match(html,/operatorAppLink\(s.operator\)/);
 assert.match(html,/route\+app/);
 const java=fs.readFileSync('mobile/android-operator-apps/BoshOperatorLauncherPlugin.java','utf8');
 for(const [, ,pkg] of cases)assert.ok(java.includes('"'+pkg+'"'));
 assert.match(java,/getLaunchIntentForPackage/);
});

 test('EVION and RedPay use the same updated brand colors across map and drive',()=>{
 const map=fs.readFileSync('public/index.html','utf8');
 const drive=fs.readFileSync('public/drive/drive.js','utf8');
 assert.ok(map.includes('--network-evion:#000000'));
 assert.ok(map.includes('--network-redpay:#650F25'));
 assert.ok(drive.includes("'EVION':['E','#000000']"));
 assert.ok(drive.includes("'RedPay':['R','#650F25']"));
});
