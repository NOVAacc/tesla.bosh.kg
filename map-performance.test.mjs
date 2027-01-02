import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const html=fs.readFileSync('public/index.html','utf8');
test('Map polls reuse only static fields and reset after a mismatched response',()=>{
 const ctx=vm.createContext({});
 vm.runInContext('let stationBase=null;'+html.slice(html.indexOf('function expandMapResponse'),html.indexOf('</script>',html.indexOf('function expandMapResponse'))),ctx);
 const decode=ctx.expandMapResponse;
 const full={baseVersion:'a',sites:[{id:1,name:'A',lat:42,lng:74,operator:'B',address:'C',active:true,devices:[1]}],stations:[]};
 decode(full);
 const delta={baseVersion:'a',delta:true,sites:[{active:false,devices:[]}],stations:[]};
 assert.deepEqual(JSON.parse(JSON.stringify(decode(structuredClone(delta)).sites)),[{...full.sites[0],active:false,devices:[]}]);
 assert.throws(()=>decode({...delta,sites:[]}));
 assert.throws(()=>decode(delta));
 decode({...full,baseVersion:'b'});
 assert.throws(()=>decode(delta));
 assert.equal(decode({sites:[]}).sites.length,0);
});
test('Filter, rapid pan, pin reuse and fresh click target',()=>{
 const mounted=new Set(),frames=new Map();
 let left=0,n=0,clicked,icons=0;
 const bounds=(a,b)=>({a,b,contains:p=>p.a!==undefined?p.a>=a&&p.b<=b:p.x>=a&&p.x<=b,pad:()=>bounds(a-1,b+1)});
 const ctx=vm.createContext({
  map:{on(){},getBounds:()=>bounds(left,left+1)},
  layer:{addLayer:p=>mounted.add(p),removeLayer:p=>mounted.delete(p),hasLayer:p=>mounted.has(p)},
  L:{Util:{throttle:f=>f},marker:([x],options)=>({options,getLatLng:()=>({x,equals:([y])=>x===y}),on(_,fn){this.click=fn},setIcon(){icons++},getElement(){}})},
  marker(){},availabilityText:a=>a.kind,openStationPanel:s=>clicked=s,
  requestAnimationFrame:f=>{frames.set(++n,f);return n},cancelAnimationFrame:id=>frames.delete(id),performance
 });
 vm.runInContext(html.slice(html.indexOf('const visibleMarkers='),html.indexOf('function draw(){occupancy')),ctx);
 function render(rows){
  vm.runInContext('visibleMarkers.clear()',ctx);
  for(const row of rows)ctx.updateViewportPin(row,{kind:row.state});
  ctx.finishViewportPins();
 }
 function flush(){while(frames.size){const [id,cb]=frames.entries().next().value;frames.delete(id);cb()}}
 const rows=Array.from({length:1000},(_,id)=>({id,lat:id,lng:0,name:String(id),state:'free'}));
 render(rows);flush();assert.equal(mounted.size,3);
 const pin=[...mounted][0];
 render([{...rows[0],state:'busy'}]);flush();assert.ok(mounted.has(pin));assert.equal(icons,1);
 pin.click();assert.equal(clicked.state,'busy');
 render(rows);left=200;ctx.syncViewportPins();left=700;ctx.syncViewportPins();flush();
 assert.equal(mounted.size,4);assert.ok([...mounted].every(p=>p.getLatLng().x>=699));
 render([]);flush();assert.equal(mounted.size,0);
});
