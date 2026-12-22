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
test('account and map share the card renderer; preview actions are inert and profiles normalized',()=>{
 const page=fs.readFileSync('public/index.html','utf8');
 const account=fs.readFileSync('public/account.html','utf8');
 assert.match(page,/businessGeometry\.renderPopup/);
 assert.match(account,/businessGeometry\.renderPopup\([\s\S]*?preview:true/);
 assert.match(account,/href="\/company" id="myCompanies"/);
 assert.match(account,/id="businessForm" hidden/);
 assert.match(account,/Предложенные изменения/);
 assert.match(account,/item\.revision\?\.status!=='pending'/);
 const {instagramUrl}=globalThis.BoshBusinessMap;
 assert.equal(instagramUrl('@ev.shop'),'https://www.instagram.com/ev.shop/');
 assert.equal(instagramUrl('https://evil.example/name'),null);
 assert.equal(instagramUrl('javascript:alert(1)'),null);
 // A small DOM fixture exercises the same renderer without browser dependencies.
 class El {
  constructor(tag){this.tag=tag;this.children=[];this.attributes={};this.textContent='';}
  append(...nodes){this.children.push(...nodes)}
  get childElementCount(){return this.children.length}
  setAttribute(key,value){this.attributes[key]=value}
  addEventListener(){}
 }
 const prior=globalThis.document;globalThis.document={createElement:tag=>new El(tag),createElementNS:(_,tag)=>new El(tag)};
 try{
  const item={name:'Shop',category_name:'Магазин',address:'Bishkek',description:'Accessories',phone:'+996555123456',instagram:'https://www.instagram.com/shop/',lat:42.87,lng:74.59};
  const mapCard=globalThis.BoshBusinessMap.renderPopup(item),preview=globalThis.BoshBusinessMap.renderPopup(item,{preview:true});
  const flatten=el=>[el,...el.children.filter(n=>typeof n==='object').flatMap(flatten)];
  const mapLinks=flatten(mapCard).filter(el=>el.tag==='a'),previewLinks=flatten(preview).filter(el=>el.tag==='a');
  assert.equal(mapLinks.length,3);
  for(const card of [mapCard,preview]){
   const icons=flatten(card).filter(el=>el.tag==='svg');
   assert.equal(icons.length,2);
   assert.ok(icons.every(icon=>icon.attributes['aria-hidden']==='true'&&icon.children[0].attributes.d));
  }assert.equal(previewLinks.length,3);
  assert.ok(mapLinks.every(el=>el.href));assert.ok(previewLinks.every(el=>!el.href&&el.attributes['aria-disabled']==='true'));
 }finally{if(prior===undefined)delete globalThis.document;else globalThis.document=prior;}
});
test('owner edits only enter the private revision queue and map endpoints read published businesses',()=>{
 const account=fs.readFileSync('public/api/account.php','utf8');
 const api=fs.readFileSync('public/api/map-services.php','utf8');
 assert.match(account,/ev_business_edit\(ev_db\(\),\(int\)\$u\['id'\],\$id,\['instagram'=>\$instagram\],true\)/);
 assert.match(account,/WHERE b.owner_user_id=\? AND b.status='approved'/);
 assert.doesNotMatch(api,/business_revisions/);
 assert.match(api,/b.status = 'approved'/);
 const review=fs.readFileSync('public/api/root-businesses.php','utf8');
 assert.match(review,/ev_business_review\(\$db,\$id,\$kind,\$token,\$decision,\$note\)/);
 assert.match(review,/review_token/);
});
