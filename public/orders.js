(()=>{'use strict';
const status=document.getElementById('ordersStatus'),list=document.getElementById('ordersList');
function n(tag,txt,cls){const el=document.createElement(tag);if(txt!==undefined)el.textContent=txt;if(cls)el.className=cls;return el}
function money(x){return x===null?'Уточняется':new Intl.NumberFormat('ru-KG',{maximumFractionDigits:2}).format(x/100)+' сом'}
const date=x=>new Intl.DateTimeFormat('ru-RU',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Bishkek'}).format(new Date(x*1000));
async function init(){try{
 const r=await fetch('/api/orders.php',{cache:'no-store'});
 if(r.status===401||r.status===403){status.textContent='Войдите в кабинет, чтобы увидеть заказы. ';const a=n('a','Войти');a.href='/account.html';status.append(a);return}
 if(!r.ok)throw Error();const data=await r.json();status.textContent=data.items.length?'Заказов: '+data.items.length:'Пока нет заказов. Перейдите в магазин, чтобы выбрать товары.';
 for(const o of data.items){const card=n('article',undefined,'orders-card'),top=n('div',undefined,'orders-top'),info=n('div');info.append(n('h2','Заказ #'+o.id.slice(0,8)),n('small',date(o.created_at)));if(o.unread)info.append(n('small','● Новое обновление','order-unread-marker'));top.append(info,n('span',data.statuses[o.status]||o.status,'orders-tag '+o.status));card.append(top);
 const lines=n('div',undefined,'orders-lines');for(const l of o.lines){const row=n('div',undefined,'orders-line');if(l.photo){const img=n('img');img.src=l.photo;img.alt='';img.loading='lazy';img.addEventListener('error',()=>img.remove());row.append(img)}row.append(n('span',l.name+' × '+l.qty+(l.delivery_time?' · '+l.delivery_time:'')),n('strong',money(l.subtotal)));lines.append(row)}card.append(lines);
 const total=n('div',undefined,'orders-total');total.append(n('span',o.quoted_total===null?'Предварительная сумма':'Подтверждённая сумма'),n('span',money(o.quoted_total??o.total)));card.append(total);
 card.append(n('p','Получение: '+(o.method==='pickup'?'Самовывоз':'Доставка · '+o.address)));
 if(o.vehicle)card.append(n('p','Автомобиль: '+o.vehicle));if(o.eta)card.append(n('p','Ожидаемый срок: '+o.eta));if(o.admin_note)card.append(n('p','Комментарий магазина: '+o.admin_note));
 if(o.status==='awaiting_payment'&&o.payment_note)card.append(n('p','Инструкции по оплате: '+o.payment_note,'orders-payment'));
 if(o.status==='awaiting_payment'&&o.has_payment_qr){const qr=n('div',undefined,'orders-qr');qr.append(n('strong','QR для оплаты'));const img=n('img');img.src='/api/order-qr.php?id='+encodeURIComponent(o.id);img.alt='QR продавца для оплаты';qr.append(img);const a=n('a','Открыть QR');a.href=img.src;a.target='_blank';a.rel='noopener';qr.append(a,n('small','Проверьте получателя и подтверждённую сумму перед оплатой.'));card.append(qr)}
 if(typeof data.seller_phone==='string'&&/^\+[1-9][0-9]{6,14}$/.test(data.seller_phone)){const contact=n('div',undefined,'orders-contact');const phone=n('a',data.seller_phone);phone.href='tel:'+data.seller_phone;const wa=n('a','Написать в WhatsApp','orders-whatsapp');wa.href='https://wa.me/'+data.seller_phone.slice(1)+'?text='+encodeURIComponent('Здравствуйте! Вопрос по заказу #'+o.id.slice(0,8)+' в TESLA.BOSH.');wa.target='_blank';wa.rel='noopener noreferrer';contact.append(phone,wa);card.append(contact)}
 if(o.status==='new'||o.status==='confirmed')card.append(n('small','Оплачивать заказ следует только после подтверждения.'));
 list.append(card)}
 const seen=data.items.filter(o=>o.unread).map(o=>({id:o.id,revision:o.revision}));
 if(seen.length)try{await fetch('/api/orders.php?action=seen',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf:data.csrf,items:seen})})}catch{}
 }catch{status.textContent='Не удалось загрузить заказы. Попробуйте обновить страницу.'}}
init();
})();