(()=>{'use strict';
const $=id=>document.getElementById(id),grid=$('shopGrid'),cats=$('shopCategories'),search=$('shopSearch'),model=$('shopModel'),date=$('shopDate');
const fields={market:$('shopMarket'),trim:$('shopTrim'),connector:$('shopConnector'),steering:$('shopSteering')};
const PAGE_SIZE=12;let page=1;let catalog,category='all',csrf='',signedIn=false,requestId='',busy=false;
let cart={};try{const saved=JSON.parse(localStorage.getItem('tesla-shop-cart')||'{}');if(saved&&typeof saved==='object'&&!Array.isArray(saved))for(const [id,qty] of Object.entries(saved))if(/^[a-f0-9]{32}$/.test(id)&&Number.isInteger(qty)&&qty>0&&qty<=20&&Object.keys(cart).length<20)cart[id]=qty}catch{}
const labels={market:'Рынок',trim:'Комплектация',connector:'Разъём',steering:'Руль'};
function node(tag,text,cls){const n=document.createElement(tag);if(text)n.textContent=text;if(cls)n.className=cls;return n}
function option(select,value,label){const o=node('option',label);o.value=value;select.append(o)}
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
   const gallery=node('div','','shop-gallery'),img=node('img');img.alt=p.name;img.loading='lazy';img.src=photos[0];gallery.append(img);
   if(photos.length>1){const controls=node('div','','shop-gallery-controls');photos.forEach((src,i)=>{const b=node('button',String(i+1));b.type='button';b.setAttribute('aria-label','Фото '+(i+1));b.setAttribute('aria-pressed',String(i===0));b.addEventListener('click',()=>{img.src=src;for(const btn of controls.children)btn.setAttribute('aria-pressed',String(btn===b))});controls.append(b)});gallery.append(controls)}
   card.append(gallery);
  }
  card.append(node('h3',p.name),node('p',p.description),node('span',p.generations.map(g=>catalog.generations[g]).join(' / '),'shop-model'));
  if(p.from||p.to)card.append(node('p','Производство: '+(p.from||'без ограничения')+' — '+(p.to||'без ограничения')));
  for(const [k,title] of Object.entries(labels))if(p[k].length)card.append(node('p',title+': '+p[k].join(', ')));
  if(p.notes)card.append(node('p','Совместимость: '+p.notes));
  card.append(node('span',p.price!==''?new Intl.NumberFormat('ru-KG').format(Number(p.price))+' сом':'Цена уточняется','shop-price'),node('span',({available:'В наличии',order:'Под заказ',unavailable:'Нет в наличии'})[p.stock],'shop-status'));
  if(p.stock==='order')card.append(node('p','Срок доставки: '+(p.delivery_time||'уточняется'),'shop-delivery-time'));
  const buy=node('button',p.stock==='order'?'Заказать':'В корзину','shop-buy');buy.type='button';buy.disabled=p.stock==='unavailable';if(buy.disabled)buy.textContent='Нет в наличии';buy.addEventListener('click',()=>{if(busy)return;if(!cart[p.id]&&Object.keys(cart).length>=20){$('checkoutStatus').textContent='В корзине не более 20 позиций.';return}cart[p.id]=Math.min(20,(cart[p.id]||0)+1);changed();buy.textContent='В корзине ✓';setTimeout(()=>{buy.textContent=p.stock==='order'?'Заказать':'В корзину'},900)});card.append(buy);
  grid.append(card);
 }
 for(const b of cats.children)b.setAttribute('aria-pressed',String(b.dataset.category===category));
 $('shopTitle').textContent=category==='all'?'Каталог':catalog.categories[category];
 $('shopCount').textContent='Товаров: '+items.length;
 $('shopEmpty').hidden=items.length!==0;$('shopEmpty').textContent=catalog.items.length?'Ничего не найдено. Попробуйте изменить фильтры.':'Каталог пока наполняется. Товары появятся после публикации.';
}
const form=$('checkoutForm'),fieldsBox=$('checkoutFields'),loginBox=$('checkoutLogin'),status=$('checkoutStatus');
function token(){const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);return [...bytes].map(b=>b.toString(16).padStart(2,'0')).join('')}
function money(n){return new Intl.NumberFormat('ru-KG',{maximumFractionDigits:2}).format(n)+' сом'}
function changed(){requestId='';try{localStorage.setItem('tesla-shop-cart',JSON.stringify(cart))}catch{}renderCart()}
function renderCart(){
 const container=$('cartItems');container.replaceChildren();const entries=Object.entries(cart);let total=0,unknown=false,invalid=false;
 for(const [id,qty] of entries){
  const p=catalog.items.find(x=>x.id===id),row=node('div','','cart-row'),info=node('div','','cart-info');
  info.append(node('strong',p?p.name:'Товар недоступен'),node('small',p&&p.price!==''?money(Number(p.price))+' / шт.':'Цена уточняется'));
  if(!p||p.stock==='unavailable'){invalid=true;info.append(node('small','Удалите недоступный товар'))}
  if(!p||p.price==='')unknown=true;else total+=Math.round(Number(p.price)*100)*qty;
  const controls=node('div','','cart-qty');
  for(const [label,delta] of [['−',-1],['+',1]]){const b=node('button',label);b.type='button';b.setAttribute('aria-label',delta<0?'Уменьшить количество':'Увеличить количество');b.disabled=delta>0&&qty>=20;b.addEventListener('click',()=>{if(busy)return;const n=qty+delta;if(n<=0)delete cart[id];else cart[id]=n;changed()});if(delta>0)controls.append(node('span',String(qty)));controls.append(b)}
  const remove=node('button','Удалить','cart-remove');remove.type='button';remove.addEventListener('click',()=>{if(busy)return;delete cart[id];changed()});row.append(info,controls,remove);container.append(row);
 }
 if(!entries.length)container.append(node('p','Корзина пуста','shop-empty'));
 $('cartTotal').textContent=unknown?'Уточняется':money(total/100);$('cartCount').textContent=entries.length+' поз.';$('cartLink').textContent='Корзина · '+entries.reduce((n,[,qty])=>n+qty,0);
 form.hidden=!entries.length;fieldsBox.hidden=!signedIn;loginBox.hidden=signedIn;form.querySelector('button[type=submit]').disabled=invalid||busy;
}
function showOrderBadge(value){const count=Number.isInteger(value)&&value>0?value:0;const badge=$('shopOrdersBadge');badge.textContent=count>99?'99+':String(count);badge.hidden=!count;$('shopOrdersLink').setAttribute('aria-label',count?'Мои заказы, обновлено: '+count:'Мои заказы')}
let badgeBusy=false;
async function refreshOrderBadge(){
 if(document.hidden||badgeBusy)return;badgeBusy=true;
 try{const r=await fetch('/api/orders.php?action=unread',{cache:'no-store'});if(r.status===401||r.status===403){showOrderBadge(0);return}if(r.ok){const data=await r.json();showOrderBadge(data.unread)}}catch{}finally{badgeBusy=false}
}
document.addEventListener('visibilitychange',()=>{if(!document.hidden)refreshOrderBadge()});
window.addEventListener('pageshow',e=>{if(e.persisted)refreshOrderBadge()});
window.addEventListener('focus',refreshOrderBadge);
setInterval(()=>{if(signedIn)refreshOrderBadge()},60000);
async function session(){
 try{
  const r=await fetch('/api/orders.php?action=checkout',{cache:'no-store'});if(!r.ok)return;const d=await r.json();csrf=d.csrf;signedIn=true;showOrderBadge(d.unread);
  for(const car of d.tesla_vehicles||[])option($('checkoutVehicle'),'tesla:'+car.id,car.label);
  const v=await fetch('/api/account.php?action=vehicles',{cache:'no-store'});if(v.ok){const data=await v.json();for(const car of data.vehicles||[])option($('checkoutVehicle'),String(car.id),[car.make,car.model,car.model_year].filter(Boolean).join(' '))}
 }catch{}finally{if(catalog)renderCart()}
}
function checkoutSync(){const delivery=$('checkoutMethod').value==='delivery';$('checkoutAddress').hidden=!delivery;form.elements.address.required=delivery;form.elements.address.disabled=!delivery;const manual=!$('checkoutVehicle').value;$('manualVehicle').hidden=!manual;form.elements.vehicle.disabled=!manual}
$('checkoutMethod').addEventListener('change',checkoutSync);$('checkoutVehicle').addEventListener('change',checkoutSync);checkoutSync();
form.addEventListener('submit',async e=>{
 e.preventDefault();if(busy||!signedIn||!Object.keys(cart).length)return;busy=true;renderCart();status.textContent='Отправляем заказ…';
 if(!requestId)requestId=token();
 const f=form.elements;
 try{
  const r=await fetch('/api/orders.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,request_id:requestId,items:Object.entries(cart).map(([id,qty])=>({id,qty})),phone:f.phone.value,vehicle_id:f.vehicle_id.value&&!f.vehicle_id.value.startsWith('tesla:')?Number(f.vehicle_id.value):null,tesla_vehicle_id:f.vehicle_id.value.startsWith('tesla:')?f.vehicle_id.value.slice(6):null,vehicle:f.vehicle.value,method:f.method.value,address:f.address.value,comment:f.comment.value})});
  const d=await r.json();if(!r.ok)throw Error(d.message||'Не удалось отправить заказ. Проверьте вход в кабинет.');
  cart={};changed();form.reset();checkoutSync();status.replaceChildren(node('span','Заказ принят! '));const link=node('a','Перейти к моим заказам');link.href='/orders.html';status.append(link);
 }catch(e){status.textContent=e.message||'Не удалось отправить заказ.'}finally{busy=false;renderCart()}
});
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
  render();renderCart();
 }catch(e){$('shopCount').textContent='';$('shopEmpty').hidden=false;$('shopEmpty').textContent='Не удалось загрузить каталог. Обновите страницу.'}
}
init();session();
})();