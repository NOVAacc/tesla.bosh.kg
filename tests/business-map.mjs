import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import '../public/business-map.js';
const {icons,layerOf,cluster,visibleLabels}=globalThis.BoshBusinessMap;
test('all six existing specializations retain distinct icons and belong to exactly one of two layers',()=>{
 const services=['ev-service','parts','tire-service','software'],shops=['charging-accessories','dealership'];
 for(const slug of services)assert.equal(layerOf(slug),'services');
 for(const slug of shops)assert.equal(layerOf(slug),'shops');
 assert.equal(new Set([...services,...shops].map(slug=>icons[slug])).size,6);
 const php=fs.readFileSync('public/api/map-services.php','utf8');
 assert.ok(php.includes("'ev-service','parts','tire-service','software'"));
 assert.ok(php.includes("'charging-accessories','dealership'"));
 assert.match(php,/b.status = 'approved'/);
});
test('business clusters merge nearby businesses across category boundaries and preserve every item',()=>{
 const points=[{x:31,y:31,item:{id:1,category:'ev-service'}},{x:33,y:33,item:{id:2,category:'dealership'}},{x:100,y:100,item:{id:3}}];
 assert.deepEqual(cluster(points,32).map(group=>group.items.map(x=>x.id)),[[1,2],[3]]);
 const many=Array.from({length:10000},(_,i)=>({x:i%100*100,y:Math.floor(i/100)*100,item:{id:i}}));
 assert.equal(cluster(many,32).flatMap(x=>x.items).length,many.length);
});
test('company names do not overlap other company labels or business icons',()=>{
 const rects=[{id:'a',left:0,right:100,top:20,bottom:38},{id:'b',left:50,right:150,top:22,bottom:39},{id:'c',left:200,right:290,top:20,bottom:38},{id:'d',left:350,right:420,top:20,bottom:38}];
 assert.deepEqual([...visibleLabels(rects,[{left:220,right:230,top:25,bottom:45}])],['a','d']);
});
test('map includes the new layers, category-specific pins, safe profile links and mobile bundle asset',()=>{
 const page=fs.readFileSync('public/index.html','utf8');
 assert.match(page,/name:'Сервисы'/);assert.match(page,/name:'Магазины'/);
 assert.doesNotMatch(page,/mapLayerAccessories|data-help="layers"/);
 assert.match(page,/label\.textContent=item\.name/);
 assert.match(page,/businessGeometry\.cluster/);
 assert.match(page,/businessGeometry\.visibleLabels/);
 assert.match(page,/business_instagram/);
 assert.match(fs.readFileSync('mobile/build.mjs','utf8'),/'business-map\.js'/);
});
