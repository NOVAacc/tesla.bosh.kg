(() => {
  'use strict';
  const platform=window.TeslaMapPlatform;
  if(!platform?.native) return;
  const os=window.Capacitor?.getPlatform?.();
  const apk=os==='android' && window.Capacitor.isPluginAvailable?.('BoshSiteApk');
  const ky=apk && /^ky(-|$)/i.test(navigator.language);
  const current=document.querySelector('meta[name="bosh-app-version"]')?.content;
  const valid=v=>typeof v==='string'&&/^\d{1,6}(\.\d{1,6}){0,2}$/.test(v);
  if(!['ios','android'].includes(os)||!valid(current))return;
  function newer(target){
    const a=target.split('.').map(Number),b=current.split('.').map(Number);
    for(let i=0;i<3;i++){const diff=(a[i]||0)-(b[i]||0);if(diff)return diff>0;}
    return false;
  }
  let checking=false,lastCheck=0;
  async function check(){
    if(checking||document.hidden||Date.now()-lastCheck<60000||document.getElementById('appUpdateDialog'))return;
    checking=true;lastCheck=Date.now();
    try{
      const plugin=apk && window.Capacitor.Plugins.BoshSiteApk;
      const installed=apk && await plugin.installed();
      const response=await platform.fetchData(apk?'/api/app-update.php?channel=apk':'/api/app-update.php',{cache:'no-store'});
      if(!response.ok)return;
      const channel=apk?'apk':os;
      const settings=(await response.json())[channel];
      if(settings?.enabled!==true||!valid(settings.version))return;
      const url=new URL(settings.url);
      if(apk){
        if(!Number.isSafeInteger(installed.versionCode)||installed.versionCode<1||
           !Number.isSafeInteger(settings.versionCode)||settings.versionCode>2100000000||
           settings.versionCode<=installed.versionCode||
           !/^https:\/\/charge\.bosh\.kg\/BoshCharge[-A-Za-z0-9_.()]*\.apk$/.test(settings.url))return;
      }else{
        if(!newer(settings.version)||url.protocol!=='https:'||url.username||url.password||url.port||
           url.hostname!==(os==='ios'?'apps.apple.com':'play.google.com'))return;
      }
      const required=!apk&&settings.mode==='required'&&valid(settings.minimum_version)&&newer(settings.minimum_version);
      const key='bosh-update-dismissed:'+channel+':'+(apk?settings.versionCode:settings.version);
      try{if(!required&&Date.now()-Number(localStorage.getItem(key)||0)<86400000)return;}catch{}
      if(document.querySelector('dialog[open]')){lastCheck=0;return;}
      const dialog=document.createElement('dialog');dialog.id='appUpdateDialog';dialog.setAttribute('aria-labelledby','appUpdateTitle');
      Object.assign(dialog.style,{width:'min(420px,calc(100% - 32px))',border:'0',borderRadius:'22px',padding:'24px',boxSizing:'border-box',background:'Canvas',color:'CanvasText'});
      const title=document.createElement('h2');title.id='appUpdateTitle';title.textContent=ky?'Жаңыртуу жеткиликтүү':settings.title;
      const message=document.createElement('p');message.textContent=(ky&&settings.message_ky)||settings.message;
      message.style.whiteSpace='pre-line';
      message.style.overflowWrap='anywhere';
      const version=document.createElement('p');version.textContent=(ky?'Жаңы версия ':'Версия ')+settings.version+(ky?' · Сизде ':' · У вас ')+(apk?installed.version:current);
      const update=document.createElement('button');update.type='button';update.textContent=ky?'Жаңыртуу':'Обновить';
      const later=document.createElement('button');later.type='button';later.textContent=ky?'Кийин':'Позже';
      for(const button of [update,later])Object.assign(button.style,{display:'block',width:'100%',minHeight:'48px',marginTop:'10px',borderRadius:'12px',border:'0',font:'600 16px system-ui',cursor:'pointer'});
      Object.assign(update.style,{background:'#2563eb',color:'#fff'});
      Object.assign(later.style,{background:'#e5e7eb',color:'#1f2937'});
      const dismiss=()=>{try{localStorage.setItem(key,String(Date.now()));}catch{}dialog.close();};
      later.addEventListener('click',dismiss);
      update.addEventListener('click',async()=>{
        if(!apk){if(!required)dismiss();platform.openSite(url.href);return;}
        update.disabled=true;
        try{await plugin.browse({url:settings.url});dialog.close();}
        catch{message.textContent=ky?'Браузер ачылган жок.':'Не удалось открыть браузер.';}
        finally{update.disabled=false;}
      });
      dialog.addEventListener('cancel',event=>{event.preventDefault();if(!required)dismiss();});
      dialog.addEventListener('close',()=>dialog.remove());
      dialog.append(title,message,version,update);if(!required)dialog.append(later);document.body.append(dialog);dialog.showModal();
    }catch{}finally{checking=false;}
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',check,{once:true});else void check();
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)void check();});
})();
