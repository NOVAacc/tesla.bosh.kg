/* Shared, dependency-free business-map geometry for Web and Capacitor. */
(function(root){
 'use strict';
 const icons=Object.freeze({
  'ev-service':'M14.7 6.3a5 5 0 0 0-6.5 6.5l-5.1 5.1a2 2 0 0 0 2.8 2.8l5.1-5.1a5 5 0 0 0 6.5-6.5l-3 3-2.8-2.8 3-3Z',
  'parts':'M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2 2m10 10 2 2M19 5l-2 2M7 17l-2 2M12 5a7 7 0 1 0 0 14 7 7 0 0 0 0-14Zm0 4a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z',
  'tire-service':'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm0 6a4 4 0 1 0 0 8 4 4 0 0 0 0-8Zm0-6v6m0 8v6M2 12h6m8 0h6',
  'software':'M5 4h14v12H5ZM2 20l3-4m17 4-3-4M2 20h20M9 9l-2 2 2 2m6-4 2 2-2 2',
  'charging-accessories':'M9 3v5m6-5v5M7 8h10v3a5 5 0 0 1-10 0V8Zm5 8v5',
  'dealership':'M3 17v-6l3-6h12l3 6v6H3Zm0-6h18M5 17v3m14-3v3M7 14h1m8 0h1'
 });
 const layerOf=category=>['charging-accessories','dealership'].includes(category)?'shops':'services';
 // Assign neighboring projected points to a stable, fixed representative.
 // Spatial hashing avoids pairwise scans for dense cities.
 function cluster(points,radius){
  const cells=new Map(),groups=[];
  const key=(x,y)=>x+':'+y;
  for(const point of points){
   const x=Math.floor(point.x/radius),y=Math.floor(point.y/radius);
   let best=null,distance=radius*radius;
   for(let dx=-1;dx<=1;dx++)for(let dy=-1;dy<=1;dy++){
    const candidates=cells.get(key(x+dx,y+dy))||[];
    for(const group of candidates){
     const d=(point.x-group.x)**2+(point.y-group.y)**2;
     if(d<distance){distance=d;best=group;}
    }
   }
   if(best)best.items.push(point.item);
   else{
    const group={x:point.x,y:point.y,items:[point.item]};
    groups.push(group);
    const cell=key(x,y);
    if(!cells.has(cell))cells.set(cell,[]);
    cells.get(cell).push(group);
   }
  }
  return groups;
 }
 function visibleLabels(rects,obstacles=[]){
  // Grid of occupied rectangles, including every business icon.
  const cells=new Map(),size=96;
  function bins(rect){
   const keys=[];
   for(let x=Math.floor(rect.left/size);x<=Math.floor(rect.right/size);x++)
    for(let y=Math.floor(rect.top/size);y<=Math.floor(rect.bottom/size);y++)keys.push(x+':'+y);
   return keys;
  }
  function insert(rect){for(const key of bins(rect)){if(!cells.has(key))cells.set(key,[]);cells.get(key).push(rect)}}
  const intersects=(a,b)=>a.left<b.right&&a.right>b.left&&a.top<b.bottom&&a.bottom>b.top;
  for(const rect of obstacles)insert(rect);
  const accepted=new Set();
  for(const rect of rects){
   if(bins(rect).some(key=>(cells.get(key)||[]).some(other=>intersects(rect,other))))continue;
   accepted.add(rect.id);insert(rect);
  }
  return accepted;
 }
 // Share the exact map-card markup with the owner preview; preview actions are inert.
 function instagramUrl(value){
  if(typeof value!=='string')return null;
  const handle=value.trim().match(/^(?:(?:https?:\/\/)?(?:www\.)?instagram\.com\/)?@?([a-z0-9_][a-z0-9_.]{0,29})\/?(?:\?[^#]*)?$/i)?.[1];
  if(!handle||handle.endsWith('.')||handle.includes('..')||['p','reel','reels','stories','explore','accounts','direct','about','developer'].includes(handle.toLowerCase()))return null;
  return 'https://www.instagram.com/'+handle.toLowerCase()+'/';
 }
 const contactIcons={
  'Позвонить':'M7 3H4a1 1 0 0 0-1 1c0 9.4 7.6 17 17 17a1 1 0 0 0 1-1v-3l-5-2-2 2a16 16 0 0 1-7-7l2-2-2-5Z',
  WhatsApp:'M4.3 17A9.5 9.5 0 1 1 8 20.6L2.5 22l1.8-5ZM8 7.5l1.4-.1 1.2 2.8-1 1.1a8 8 0 0 0 3.4 3.2l1.2-1.3 2.8 1.3c-.1 2.5-2 2.9-4.6 1.6-3-1.5-6.9-6.2-4.4-8.6Z',
  Instagram:'M8 3h8a5 5 0 0 1 5 5v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8a5 5 0 0 1 5-5ZM16 12a4 4 0 1 1-8 0 4 4 0 1 1 8 0ZM17 7h.1'
 };
 function renderPopup(item,{preview=false,onInstagram}={}){
  const details=document.createElement('div');details.className='business-popup';
  const line=(tag,text,cls)=>{const node=document.createElement(tag);node.textContent=text;if(cls)node.className=cls;details.append(node);return node};
  line('strong',item.name||(preview?'Название компании':''));
  line('div',item.category_name||'','business-popup-category');
  for(const value of [item.address,item.description])if(value)line('div',value);
  const actions=document.createElement('div');actions.className='business-popup-actions';
  const action=(label,href,external=false)=>{
   const link=document.createElement('a');if(label){
    const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg'),path=document.createElementNS(ns,'path');
    svg.setAttribute('aria-hidden','true');svg.setAttribute('viewBox','0 0 24 24');
    path.setAttribute('d',contactIcons[label]);svg.append(path);link.append(svg,label);
   }
   if(preview)link.setAttribute('aria-disabled','true');
   else{link.href=href;if(external){link.target='_blank';link.rel='noopener noreferrer'}}
   return link;
  };
  for(const [number,whatsapp] of [[item.phone,false],[item.whatsapp,true]]){
   if(!number)continue;
   const digits=String(number).replace(/[^0-9]/g,'');
   if(digits.length<7||digits.length>15)continue;
   actions.append(action(whatsapp?'WhatsApp':'Позвонить',whatsapp?'https://wa.me/'+digits:'tel:'+(String(number).startsWith('+')?'+':'')+digits,whatsapp));
  }
  const instagram=instagramUrl(item.instagram);
  // Published cards retain the canonical HTTPS-only contract.
  if(instagram&&(preview||instagram===item.instagram)){
   const link=action('Instagram',instagram,true);
   if(!preview&&onInstagram)link.addEventListener('click',()=>onInstagram(item.id));
   actions.append(link);
  }
  if(actions.childElementCount)details.append(actions);
  const lat=item.lat??item.latitude,lng=item.lng??item.longitude;
  if([lat,lng].every(v=>v!=null&&String(v).trim()!==''&&Number.isFinite(Number(v)))&&Math.abs(Number(lat))<=90&&Math.abs(Number(lng))<=180){
   const route=action('','https://2gis.kg/directions/tab/car/points/%7C'+Number(lng)+','+Number(lat),true);
   route.className='business-route';
   const icon=document.createElement('img');icon.src='/icons/2gis.png';icon.alt='';icon.width=icon.height=22;
   route.append(icon,'Проложить маршрут в 2ГИС');details.append(route);
  }
  return details;
 }
 root.BoshBusinessMap=Object.freeze({icons,layerOf,cluster,visibleLabels,renderPopup,instagramUrl});
})(globalThis);
