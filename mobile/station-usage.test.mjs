import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {runInNewContext} from 'node:vm';
import {nativePage} from './build.mjs';

const source = file => readFile(new URL('../public/'+file,import.meta.url),'utf8');
const platformJS = await source('map-platform.js');
const html = nativePage(await source('index.html'));
const usage = html.slice(html.indexOf('async function loadStationUsage('),html.indexOf('function closeStationPanel('));
const station = {id:'spark:Бишкек & 1',connectors:[{id:'A'}]};
const key = '@'+JSON.stringify([station.id,'A']);
for(const os of ['ios','android','web']) test('Station history transport and chart: '+os, async()=>{
  let attempts=0;
  const elements={usageRetry:{},stationUsageInsight:{isConnected:true},usageSummary:{},usageDetails:{}};
  const nodes={};
  elements.usageDetailsBody={querySelector(selector){return nodes[selector]??={
    selectedIndex:0,add(){},replaceChildren(){this.count=0},append(){this.count++}
  }}};
  const request=async ({url})=>{
    attempts++;
    const parsed=new URL(url,'https://tesla.bosh.kg');
    assert.equal(parsed.origin,'https://tesla.bosh.kg');
    assert.equal(parsed.pathname,'/api/station-usage.php');
    assert.equal(parsed.searchParams.get('stationId'),station.id);
    const data=[{key:'CCS2',percent:50,hours:Array(24).fill(50),samples:100},
                {key,percent:25,hours:Array(24).fill(25),samples:100}];
    return {status:attempts===1?503:200,data:os==='ios'?JSON.stringify(data):data};
  };
  const window={Capacitor:{getPlatform:()=>os,isNativePlatform:()=>os!=='web',
    isPluginAvailable:()=>false,Plugins:{CapacitorHttp:{request}}}};
  const env={window,URL,URLSearchParams,navigator:{},location:{origin:'https://tesla.bosh.kg'},
    document:{documentElement:{classList:new Set()},addEventListener(){},
      createElement:()=>({style:{setProperty(){}},setAttribute(){}})},
    Option:function(){},displayType:()=>'CCS2',panelState:{},$:id=>elements[id],
    fetch:async url=>{
      if(os!=='web') throw Error('Local WebView fetch');
      const r=await request({url});return {ok:r.status===200,json:async()=>r.data};
    }};
  runInNewContext(platformJS,env);
  env.platform=window.TeslaMapPlatform;
  const load=runInNewContext(usage+'\nloadStationUsage',env);
  await load(station);
  assert.equal(attempts,1);
  assert.equal(elements.usageDetails.hidden,true);
  assert.equal(elements.usageRetry.hidden,false);
  elements.usageRetry.onclick();
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(elements.usageRetry.hidden,true);
  assert.match(elements.usageSummary.textContent,/50%/);
  assert.equal(elements.usageDetails.hidden,false);
  assert.equal(nodes['.usage-bars'].count,24);
  await load(station,{key,i:0});
  assert.match(elements.usageSummary.textContent,/25%/);
  assert.equal(attempts,2);
  await load({...station,restricted:true});
  assert.match(elements.usageSummary.textContent,/ограниченным доступом/);
  assert.equal(elements.usageDetails.hidden,true);
  assert.equal(attempts,2);
  if(os!=='web')await assert.rejects(env.platform.fetchData('/api/station-usage.php',{method:'POST'}),/Unsupported/);
});
