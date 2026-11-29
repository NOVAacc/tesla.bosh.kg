(()=>{'use strict';
const $=id=>document.getElementById(id),grid=$('shopGrid'),cats=$('shopCategories'),search=$('shopSearch'),model=$('shopModel'),date=$('shopDate');
const fields={market:$('shopMarket'),trim:$('shopTrim'),connector:$('shopConnector'),steering:$('shopSteering')};
const PAGE_SIZE=12;let page=1;let catalog,category='all';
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
  const phone=typeof catalog.seller_phone==='string'&&/^\+[1-9][0-9]{6,14}$/.test(catalog.seller_phone)?catalog.seller_phone.slice(1):'';
  if(p.stock==='unavailable'||!phone){
   const buy=node('button',p.stock==='unavailable'?'Нет в наличии':'Контакт не указан','shop-buy');buy.type='button';buy.disabled=true;card.append(buy);
  }else{
   const price=p.price!==''?new Intl.NumberFormat('ru-KG').format(Number(p.price))+' сом':'уточняется';
   const message='Здравствуйте! Хочу заказать «'+p.name+'» в TESLA.BOSH. Цена: '+price+'.'+(model.value?' Автомобиль: '+catalog.generations[model.value]+'.':'')+' Код товара: '+p.id.slice(0,8)+'.';
   const buy=node('a','Заказать','shop-buy shop-buy-whatsapp');buy.href='https://wa.me/'+phone+'?text='+encodeURIComponent(message);buy.target='_blank';buy.rel='noopener noreferrer';buy.setAttribute('aria-label','Заказать '+p.name+' в WhatsApp');card.append(buy);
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