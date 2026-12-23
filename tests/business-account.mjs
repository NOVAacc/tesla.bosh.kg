import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync,writeFileSync,mkdtempSync,rmSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {tmpdir} from 'node:os';
import {join} from 'node:path';

test('Company editor: first and additional company, prefilled edit, preview and moderation status',()=>{
 const account=readFileSync('public/account.html','utf8');
 const markup=account.slice(account.indexOf('<section class="card hidden" id="companyPanel"'),account.indexOf('<section class="card hidden" id="wrapsPanel"'));
 const code=account.slice(account.indexOf('let businessMap=null'),account.indexOf('const deleteDialog='));
 const shared=readFileSync('public/business-map.js','utf8');
 const css=account.match(/<style>([\s\S]*?)<\/style>/)[1]+readFileSync('public/account.css','utf8')+readFileSync('public/appearance.css','utf8')+readFileSync('public/business-card.css','utf8');
 const dir=mkdtempSync(join(tmpdir(),'company-account-'));
 try{
  const page=join(dir,'test.html');
  const setup=`
   const $=id=>document.getElementById(id),businessLeaflet=Promise.resolve();
   const check=(ok,label)=>{if(!ok)throw Error(label)};
   const categories=[{id:1,slug:'ev-service',name_ru:'EV-автосервисы'},{id:2,slug:'dealership',name_ru:'Автосалоны'}];
   const published={id:1,category_id:1,category:'EV-автосервисы',category_slug:'ev-service',status:'approved',name:'EV Master',description:'Ремонт',phone:'+996555123456',whatsapp:'',instagram:'https://www.instagram.com/master/',address:'Бишкек',latitude:'42.8700000',longitude:'74.5900000',revision:null};
   let items=[],posted=[];
   async function api(action,data){
    if(action==='business_delete'){items=items.filter(item=>item.id!==data.id||item.name!==data.name);return {ok:true};}
    if(action==='categories')return {categories};
    if(action==='my_businesses')return {items};
    if(action==='business_apply'){
     posted.push(data);
     if(data.id===1)items[0]={...published,revision:{...data,category_slug:'ev-service',category:'EV-автосервисы',status:'pending'}};
     else items.push({...data,id:2,category_slug:'dealership',category:'Автосалоны',status:'pending'});
     return {id:data.id||2,status:'pending'};
    }
   }
  `;
  const checks=`
   async function runChecks(){
    $('companyPanel').classList.remove('hidden');
    await loadBusinessPanel();
    check($('businessAdd').textContent.includes('первую'),'first CTA');
    check($('businessForm').hidden,'editor initially hidden');
    items=[published];await loadBusinessPanel();
    check($('businessApplications').textContent.includes('EV Master'),'owner list');
    $('businessApplications').querySelector('summary').click();
    check($('businessApplications').querySelector('.business-popup strong').textContent==='EV Master','published preview');
    $('businessApplications').querySelector('button').click();
    check($('businessName').value==='EV Master','prefilled edit');
    $('businessName').value='EV Master New';
    $('businessName').dispatchEvent(new Event('input',{bubbles:true}));
    check($('businessPreview').querySelector('strong').textContent==='EV Master New','live preview');
    $('businessWhatsapp').value='+996555123456';updateBusinessPreview();
    const contacts=$('businessPreview').querySelector('.business-popup-actions');
    check(contacts.querySelectorAll('a svg').length===3,'contact icons');
    for(const width of [205,245,290]){
     contacts.style.width=width+'px';
     check(new Set([...contacts.children].map(a=>a.offsetTop)).size===1,'one row '+width);
     check([...contacts.children].every(a=>a.scrollWidth<=a.clientWidth),'labels fit '+width);
    }
    contacts.style.width='';
    check(!$('businessPreview').querySelector('a[href]'),'preview does not navigate');
    $('businessForm').dispatchEvent(new Event('submit',{cancelable:true,bubbles:true}));
    await new Promise(resolve=>setTimeout(resolve,10));
    check(posted[0].id===1&&posted[0].name==='EV Master New','edit sent');
    check($('businessApplications').textContent.includes('Изменения на модерации'),'pending revision');
    check(!$('businessApplications').querySelector('button:not(.business-delete)'),'pending revision immutable');
    check($('businessApplications').textContent.includes('Предложенные изменения'),'proposal preview');
    $('businessAdd').click();
    $('businessName').value='EV Shop';$('businessCategory').value='2';
    $('businessDescription').value='Аксессуары';$('businessPhone').value='+996555222333';
    $('businessAddress').value='Бишкек';showBusinessPoint(42.9,74.5);
    check($('businessPreview').querySelector('.business-preview-marker.shops'),'shop marker');
    check($('businessPreview').querySelector('strong').textContent==='EV Shop','new company preview');
    check($('companyPanel').scrollWidth<=$('companyPanel').clientWidth,'mobile width');
    document.documentElement.dataset.theme='dark';
    $('businessForm').dispatchEvent(new Event('submit',{cancelable:true,bubbles:true}));
    await new Promise(resolve=>setTimeout(resolve,10));
    check(posted[1].id===null&&$('businessApplications').children.length===2,'second company added');
    const remove=$('businessApplications').querySelector('.business-delete');
    window.confirm=()=>false;remove.click();
    await new Promise(resolve=>setTimeout(resolve,10));
    check(items.length===2,'cancel deletion');
    window.confirm=message=>message.includes('EV Master');remove.click();
    await new Promise(resolve=>setTimeout(resolve,10));
    check(items.length===1&&items[0].id===2&&$('businessApplications').children.length===1,'delete only selected company');
    document.body.dataset.passed='yes';
   }
   runChecks().catch(error=>document.body.dataset.error=String(error));
  `;
  writeFileSync(page,'<!doctype html><html data-theme="light"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'+css+'</style><body data-section="company" style="width:360px"><main><div id="authenticated">'+markup+'</div></main><script>'+shared+'\n'+setup+'\n'+code+'\n'+checks+'</script></body></html>');
  const dom=execFileSync('google-chrome',['--headless','--disable-gpu','--no-sandbox','--window-size=390,844','--user-data-dir='+dir+'/profile','--virtual-time-budget=1500','--dump-dom','file://'+page],{encoding:'utf8',timeout:25000});
  assert.ok(dom.includes('data-passed="yes"'),dom.match(/<body[^>]+>/)?.[0]||dom.slice(-500));
 }finally{rmSync(dir,{recursive:true,force:true})}
});
