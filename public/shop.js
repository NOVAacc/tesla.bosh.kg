(()=>{'use strict';
const $=id=>document.getElementById(id),grid=$('shopGrid'),cats=$('shopCategories'),search=$('shopSearch'),model=$('shopModel'),date=$('shopDate');
const fields={market:$('shopMarket'),trim:$('shopTrim'),connector:$('shopConnector'),steering:$('shopSteering')};
const PAGE_SIZE=12;let page=1;let catalog,category='all';
const labels={market:'Рынок',trim:'Комплектация',connector:'Разъём',steering:'Руль'};
function node(tag,text,cls){const n=document.createElement(tag);if(text)n.textContent=text;if(cls)n.className=cls;return n}
function option(select,value,label){const o=node('option',label);o.value=value;select.append(o)}
const zoom=$('shopZoom'),zoomImage=$('shopZoomImage'),zoomCount=$('shopZoomCount');let zoomPhotos=[],zoomIndex=0;
function updateZoom(){zoomImage.src=zoomPhotos[zoomIndex];zoomCount.textContent=(zoomIndex+1)+' / '+zoomPhotos.length;$('shopZoomPrev').disabled=zoomIndex===0;$('shopZoomNext').disabled=zoomIndex===zoomPhotos.length-1;}
function openZoom(photos,index,name){zoomPhotos=photos;zoomIndex=index;zoomImage.alt=name;updateZoom();if(typeof zoom.showModal==='function')zoom.showModal();else zoom.setAttribute('open','');}
function closeZoom(){if(typeof zoom.close==='function')zoom.close();else zoom.removeAttribute('open');}
$('shopZoomClose').addEventListener('click',closeZoom);
$('shopZoomPrev').addEventListener('click',()=>{if(zoomIndex>0){zoomIndex--;updateZoom()}});
$('shopZoomNext').addEventListener('click',()=>{if(zoomIndex<zoomPhotos.length-1){zoomIndex++;updateZoom()}});
zoom.addEventListener('click',e=>{if(e.target===zoom)closeZoom()});
zoom.addEventListener('keydown',e=>{if(e.key==='ArrowLeft'&&zoomIndex>0){zoomIndex--;updateZoom()}if(e.key==='ArrowRight'&&zoomIndex<zoomPhotos.length-1){zoomIndex++;updateZoom()}});
let leadCsrf='';let preparing=false;const leadKeys=new Map();
function randomId(){const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);return Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('')}
function whatsappIcon(){const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg');svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');svg.setAttribute('focusable','false');svg.classList.add('shop-wa-icon');const path=document.createElementNS(ns,'path');path.setAttribute('fill','currentColor');path.setAttribute('d','M12.04 2a9.84 9.84 0 0 0-8.51 14.79L2 22l5.33-1.4A9.85 9.85 0 1 0 12.04 2Zm0 1.67a8.18 8.18 0 1 1-4.17 15.21l-.3-.18-3.16.83.84-3.08-.2-.32a8.18 8.18 0 0 1 6.99-12.46Zm-2.7 3.7c-.18-.4-.35-.41-.52-.42h-.45c-.16 0-.42.06-.64.3-.22.24-.84.82-.84 2s.86 2.32.98 2.48c.12.16 1.69 2.58 4.11 3.62 2.03.88 2.44.7 2.88.66.44-.04 1.42-.58 1.62-1.14.2-.56.2-1.04.14-1.14-.06-.1-.22-.16-.46-.28l-1.73-.82c-.22-.08-.38-.12-.54.12-.16.24-.62.78-.76.94-.14.16-.28.18-.52.06-.24-.12-1.01-.37-1.92-1.19-.71-.63-1.19-1.42-1.33-1.66-.14-.24-.02-.37.1-.49.11-.11.24-.28.36-.42.12-.14.16-.24.24-.4.08-.16.04-.3-.02-.42l-.7-1.68Z');svg.append(path);return svg}
function setWhatsAppLabel(button,label){button.replaceChildren(whatsappIcon(),node('span',label))}
const confirmation=$('shopOrderConfirm'),confirmYes=$('shopConfirmYes'),confirmNo=$('shopConfirmNo'),confirmError=$('shopConfirmError');let pendingOrder=null;
function askOrder(product,button){
 if(preparing||confirmation.open)return;
 if(typeof confirmation.showModal!=='function'){if(window.confirm('Заказать «'+product.name+'» и перейти в WhatsApp?'))requestLead(product,button);return}
 pendingOrder={product,button};$('shopConfirmProduct').textContent=product.name;
 $('shopConfirmPrice').textContent=product.price!==''?new Intl.NumberFormat('ru-KG').format(Number(product.price))+' сом':'Цена уточняется';
 confirmError.textContent='';confirmation.showModal();
}
function dismissConfirmation(){if(preparing)return;confirmation.close();pendingOrder=null}
confirmNo.addEventListener('click',dismissConfirmation);
confirmation.addEventListener('cancel',e=>{if(preparing)e.preventDefault();else pendingOrder=null});
confirmation.addEventListener('click',e=>{if(e.target===confirmation)dismissConfirmation()});
confirmYes.addEventListener('click',()=>{if(pendingOrder&&!preparing)requestLead(pendingOrder.product,pendingOrder.button)});
setWhatsAppLabel(confirmYes,'Перейти в WhatsApp');
async function requestLead(product,button){
 if(preparing)return;preparing=true;button.disabled=true;confirmYes.disabled=true;confirmNo.disabled=true;confirmError.textContent='';$('shopLeadStatus').textContent='';setWhatsAppLabel(button,'Открываем WhatsApp…');setWhatsAppLabel(confirmYes,'Открываем…');
 const generation=model.value;const key=product.id+':'+generation;
 try{
  if(!leadCsrf){const r=await fetch('/api/shop-lead.php',{cache:'no-store'});if(!r.ok)throw Error('Не удалось подготовить заявку.');leadCsrf=(await r.json()).csrf}
  if(!leadKeys.has(key))leadKeys.set(key,randomId());
  const r=await fetch('/api/shop-lead.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf:leadCsrf,product_id:product.id,generation,request_id:leadKeys.get(key)})});
  const d=await r.json();if(!r.ok)throw Error(d.message||'Не удалось зарегистрировать заявку.');
  const url=new URL(d.url);if(url.origin!=='https://wa.me')throw Error('Не удалось открыть WhatsApp.');
  if(confirmation.open)confirmation.close();pendingOrder=null;location.assign(url.href);
 }catch(e){const message=e.message||'Не удалось зарегистрировать заявку.';if(confirmation.open)confirmError.textContent=message;else $('shopLeadStatus').textContent=message;leadCsrf='';}
 finally{preparing=false;button.disabled=false;confirmYes.disabled=false;confirmNo.disabled=false;setWhatsAppLabel(button,'Заказать');setWhatsAppLabel(confirmYes,'Перейти в WhatsApp')}
}
function render(){
 const count=[model,date,...Object.values(fields)].filter(f=>f.value).length;
 $('categoryFilterLabel').textContent=category==='all'?'Все':catalog.categories[category];
 $('modelFilterLabel').textContent=count?'Выбрано: '+count:'Все';
 $('categoryFilter').classList.toggle('is-active',category!=='all');
 $('modelFilter').classList.toggle('is-active',count>0);
 $('resetFilters').hidden=category==='all'&&!count;
 const q=search.value.trim().toLocaleLowerCase('ru'),month=date.value;
 const items=catalog.items.filter(p=>(category==='all'||p.category===category)&&(!model.value||p.generations.includes(model.value))&&(!month||(!p.from||month>=p.from)&&(!p.to||month<=p.to))&&Object.entries(fields).every(([k,select])=>!select.value||!p[k].length||p[k].includes(select.value))&&(!q||[p.name,p.description,p.notes,catalog.categories[p.category],...p.generations.map(g=>catalog.generations[g])].join(' ').toLocaleLowerCase('ru').includes(q)));
 const pages=Math.max(1,Math.ceil(items.length/PAGE_SIZE));page=Math.min(page,pages);
 $('shopPagination').hidden=pages===1;$('shopPage').textContent=page+' / '+pages;$('shopPrev').disabled=page<=1;$('shopNext').disabled=page>=pages;
 grid.replaceChildren();
 for(const p of items.slice((page-1)*PAGE_SIZE,page*PAGE_SIZE)){
  const card=node('article','','shop-card');
  const photos=Array.isArray(p.photos)?p.photos:[];
  if(photos.length){
   const gallery=node('div','','shop-gallery'),img=node('img'),zoomButton=node('button','','shop-photo-open');let selected=0;img.alt=p.name;img.loading='lazy';img.src=photos[0];zoomButton.type='button';zoomButton.setAttribute('aria-label','Увеличить фото '+p.name);zoomButton.append(img,node('span','↗','shop-photo-expand'));zoomButton.addEventListener('click',()=>openZoom(photos,selected,p.name));gallery.append(zoomButton);
   if(photos.length>1){const controls=node('div','','shop-gallery-controls');photos.forEach((src,i)=>{const b=node('button',String(i+1));b.type='button';b.setAttribute('aria-label','Фото '+(i+1));b.setAttribute('aria-pressed',String(i===0));b.addEventListener('click',()=>{selected=i;img.src=src;for(const btn of controls.children)btn.setAttribute('aria-pressed',String(btn===b))});controls.append(b)});gallery.append(controls)}
   card.append(gallery);
  }
  card.append(node('h3',p.name),node('p',p.description),node('span',p.generations.map(g=>catalog.generations[g]).join(' / '),'shop-model'));
  if(p.from||p.to)card.append(node('p','Производство: '+(p.from||'без ограничения')+' — '+(p.to||'без ограничения')));
  for(const [k,title] of Object.entries(labels))if(p[k].length)card.append(node('p',title+': '+p[k].join(', ')));
  if(p.notes)card.append(node('p','Совместимость: '+p.notes));
  card.append(node('span',p.price!==''?new Intl.NumberFormat('ru-KG').format(Number(p.price))+' сом':'Цена уточняется','shop-price'),node('span',({available:'В наличии',order:'Под заказ',unavailable:'Нет в наличии'})[p.stock],'shop-status'));
  if(p.stock==='order')card.append(node('p','Срок доставки: '+(p.delivery_time||'уточняется'),'shop-delivery-time'));
  const phone=typeof catalog.seller_phone==='string'&&/^\+[1-9][0-9]{6,14}$/.test(catalog.seller_phone)?catalog.seller_phone.slice(1):'';
  if(p.stock==='unavailable'||!phone){
   const buy=node('button',p.stock==='unavailable'?'Нет в наличии':'Контакт не указан','shop-buy');buy.type='button';buy.disabled=true;card.append(buy);
  }else{
   const buy=node('button','Заказать','shop-buy shop-buy-whatsapp');buy.type='button';buy.setAttribute('aria-label','Заказать '+p.name+' в WhatsApp');setWhatsAppLabel(buy,'Заказать');buy.addEventListener('click',()=>askOrder(p,buy));card.append(buy);
  }
  grid.append(card);
 }
 for(const b of cats.children)b.setAttribute('aria-pressed',String(b.dataset.category===category));
 $('shopTitle').textContent=category==='all'?'Каталог':catalog.categories[category];
 $('shopCount').textContent='Товаров: '+items.length;
 $('shopEmpty').hidden=items.length!==0;$('shopEmpty').textContent=catalog.items.length?'Ничего не найдено. Попробуйте изменить фильтры.':'Каталог пока наполняется. Товары появятся после публикации.';
}
async function init(){
 $('shopCount').textContent='Загрузка…';
 try{
  const response=await fetch('/api/shop.php',{cache:'no-store'});if(!response.ok)throw Error();
  catalog=await response.json();
  const contact=$('shopSellerWhatsapp');if(typeof catalog.seller_phone==='string'&&/^\+[1-9][0-9]{6,14}$/.test(catalog.seller_phone)){contact.href='https://wa.me/'+catalog.seller_phone.slice(1)+'?text='+encodeURIComponent('Здравствуйте! У меня вопрос по магазину TESLA.BOSH.');contact.title=catalog.seller_phone;contact.hidden=false}
  for(const [k,v] of Object.entries(catalog.generations))option(model,k,v);
  for(const [k,select] of Object.entries(fields))for(const v of catalog.options[k])option(select,v,v);
  for(const [k,v] of Object.entries({all:'Все',...catalog.categories})){const b=node('button',v,'shop-chip');b.type='button';b.dataset.category=k;b.addEventListener('click',()=>{category=k;page=1;render();$('categoryFilter').open=false});cats.append(b)}
  const categoryPanel=$('categoryFilter'),modelPanel=$('modelFilter');
  categoryPanel.addEventListener('toggle',()=>{if(categoryPanel.open)modelPanel.open=false});
  modelPanel.addEventListener('toggle',()=>{if(modelPanel.open)categoryPanel.open=false});
  $('resetFilters').addEventListener('click',()=>{category='all';page=1;for(const f of [model,date,...Object.values(fields)])f.value='';categoryPanel.open=false;modelPanel.open=false;render()});
  const filterChanged=()=>{page=1;render()};
  search.addEventListener('input',filterChanged);for(const f of [model,date,...Object.values(fields)])f.addEventListener('change',filterChanged);
  const step=delta=>{page=Math.max(1,page+delta);render();$('shopTitle').scrollIntoView({block:'start',behavior:'auto'})};
  $('shopPrev').addEventListener('click',()=>step(-1));$('shopNext').addEventListener('click',()=>step(1));
  render();
 }catch(e){$('shopCount').textContent='';$('shopEmpty').hidden=false;$('shopEmpty').textContent='Не удалось загрузить каталог. Обновите страницу.'}
}
init();
})();