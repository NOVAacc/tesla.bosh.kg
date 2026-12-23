const container=document.getElementById('businessReviewCards');
const status=document.getElementById('businessReviewStatus');
const nextButton=document.getElementById('businessReviewNext');
const refreshButton=document.getElementById('businessReviewRefresh');
const apiUrl='/api/root-businesses.php';
let csrf='',next=null,loading=false;

function element(tag,text){
 const node=document.createElement(tag);
 node.textContent=text;
 return node;
}

const view=document.getElementById('businessView');
async function deleteCompany(button,id,name,token){
 if(!window.confirm('Удалить компанию «'+name+'» вместе со всеми заявками и изменениями? Восстановить её будет нельзя.'))return;
 button.disabled=true;
 try{
  const response=await fetch(apiUrl,{method:'POST',headers:{'Content-Type':'application/json'},
   body:JSON.stringify({decision:'business_delete',id:Number(id),name,csrf:token})});
  if(response.status===409){window.alert('Компания изменилась или уже удалена. Обновите страницу.');return;}
  if(!response.ok||!(await response.json()).ok)throw Error();
  const url=new URL(location.href);
  if(url.searchParams.get('edit')===String(id))url.searchParams.delete('edit');
  url.searchParams.delete('saved');
  location.replace(url);
 }catch{window.alert('Не удалось удалить компанию. Обновите страницу и повторите попытку.');}
 finally{button.disabled=false;}
}
for(const button of document.querySelectorAll('[data-delete-company]')){
 button.onclick=()=>deleteCompany(button,button.dataset.deleteCompany,button.dataset.name,button.dataset.csrf);
}

function renderApplication(item){
 const card=document.createElement('article');
 card.className='card';
 const revision=item.review_kind==='revision';
 card.append(element('h3',item.name),element('p',item.category),
  element('p',item.status==='draft'?'Черновик':item.status==='rejected'?'На доработке':revision?'Изменение опубликованной компании: '+item.published_name+' · текущая версия остаётся на карте':'Новая компания'));

 for(const value of [item.address,item.description,item.phone,item.whatsapp,item.instagram]){
  if(value)card.append(element('p',value));
 }
 const hasPoint=item.latitude!==null&&item.longitude!==null&&!!item.address;
 if(hasPoint){
  const map=element('a','Посмотреть точку на карте');
  const lat=encodeURIComponent(item.latitude),lng=encodeURIComponent(item.longitude);
  map.href='https://www.openstreetmap.org/?mlat='+lat+'&mlon='+lng+'#map=17/'+lat+'/'+lng;
  map.target='_blank';
  map.rel='noopener noreferrer';
  card.append(map);
 }else card.append(element('p','В заявке не указан адрес или точка на карте.'));
 const remove=element('button','Удалить компанию');
 remove.type='button';
 remove.onclick=()=>deleteCompany(remove,item.id,item.published_name,csrf);
 if(view.value==='inactive'){card.append(remove);return card;}
 const form=document.createElement('form');
 const label=element('label','Комментарий для доработки');
 const note=document.createElement('textarea');
 note.maxLength=500;
 note.rows=2;
 label.append(document.createElement('br'),note);
 const approve=element('button','Одобрить');
 approve.type='button';
 approve.disabled=!hasPoint;
 const returnButton=element('button','На доработку');
 returnButton.type='submit';
 const message=element('p','');
 message.setAttribute('role','status');
 let submitting=false;
 async function review(decision){
  if(submitting)return;
  if(decision==='rejected'&&!note.value.trim()){
   message.textContent='Напишите, что нужно исправить.';
   note.focus();
   return;
  }
  submitting=true;
  approve.disabled=returnButton.disabled=true;
  message.textContent='';
  try{
   const response=await fetch(apiUrl,{
    method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({id:Number(item.id),decision,note:note.value.trim(),review_kind:item.review_kind,review_token:item.review_token,csrf})
   });
   if(response.status===409){
    message.textContent='Заявка изменилась. Обновите список.';
    return;
   }
   if(!response.ok)throw Error('Review failed');
   card.remove();
   status.textContent=decision==='approved'?'Заявка одобрена.':'Заявка возвращена на доработку.';
  }catch{
   message.textContent='Не удалось сохранить решение. Попробуйте ещё раз.';
  }finally{
   submitting=false;
   approve.disabled=!hasPoint;
   returnButton.disabled=false;
  }
 }
 form.addEventListener('submit',event=>{event.preventDefault();void review('rejected');});
 approve.addEventListener('click',()=>void review('approved'));
 const actions=document.createElement('div');
 actions.append(approve,' ',returnButton,' ',remove);
 form.append(label,actions,message);
 card.append(form);
 return card;
}

async function loadApplications(append=false){
 if(loading)return;
 loading=true;
 view.disabled=refreshButton.disabled=nextButton.disabled=true;
 status.textContent='Загружаем заявки…';
 try{
  const params=new URLSearchParams({view:view.value});
  if(append&&next)params.set('before',next);
  const response=await fetch(apiUrl+'?'+params,{cache:'no-store'});
  if(!response.ok)throw Error('Request failed');
  const data=await response.json();
  csrf=data.csrf;
  next=data.next;
  if(!append)container.replaceChildren();
  container.append(...data.items.map(renderApplication));
  nextButton.hidden=!next;
  status.textContent=container.childElementCount?'':'Нет заявок с таким статусом.';
 }catch{
  status.textContent='Не удалось загрузить заявки. Попробуйте обновить список.';
 }finally{
  loading=false;
  view.disabled=refreshButton.disabled=nextButton.disabled=false;
 }
}
view.onchange=()=>{container.replaceChildren();nextButton.hidden=true;void loadApplications();};
refreshButton.addEventListener('click',()=>void loadApplications());
nextButton.addEventListener('click',()=>void loadApplications(true));
void loadApplications();
