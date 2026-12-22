/* Lightweight, opt-out respecting, first-party usage metrics. No IP, coordinates or search queries. */
(()=>{
  const choiceKey='ev-analytics-choice';
  const visitorKey='ev-analytics-visitor';
  const settings=document.querySelector('[data-analytics-settings]');
  const browserOptOut=navigator.globalPrivacyControl===true || navigator.doNotTrack==='1';
  function choice(){
    try{return localStorage.getItem(choiceKey)}catch{return null}
  }
  function enabled(){return !browserOptOut && choice()!=='off'}
  function visitorId(){
    try{
      let visitor=localStorage.getItem(visitorKey);
      if(!/^[a-f0-9]{32}$/.test(visitor||'')){
        visitor=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
        localStorage.setItem(visitorKey,visitor);
      }
      return visitor;
    }catch{return null}
  }
  function saveChoice(value){
    try{
      localStorage.setItem(choiceKey,value);
      if(value==='off')localStorage.removeItem(visitorKey);
      return true;
    }catch{return false}
  }
  if(settings){
    const status=settings.querySelector('[data-analytics-status]');
    const buttons=settings.querySelectorAll('[data-analytics-choice]');
    function renderSettings(){
      status.textContent=browserOptOut?'Аналитика отключена настройкой приватности браузера.':enabled()?'Аналитика включена.':'Аналитика выключена.';
      buttons.forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.analyticsChoice===(enabled()?'on':'off'))));
    }
    buttons.forEach(button=>{
      if(browserOptOut && button.dataset.analyticsChoice==='on')button.disabled=true;
      button.addEventListener('click',()=>{
        if(saveChoice(button.dataset.analyticsChoice))renderSettings();
        else status.textContent='Браузер не смог сохранить настройку.';
      });
    });
    window.addEventListener('storage',event=>{if(event.key===choiceKey || event.key===null)renderSettings()});
    renderSettings();
    settings.hidden=false;
    return;
  }
  if(browserOptOut)return;
  let queue=[],scheduled=false;
  function flush(){
    scheduled=false;
    if(!enabled()){queue=[];return}
    if(!queue.length)return;
    const visitor=visitorId();
    if(!visitor){queue=[];return}
    const events=queue.splice(0,12);
    const payload=JSON.stringify({visitor,events});
    if(navigator.sendBeacon){
      const ok=navigator.sendBeacon('/api/analytics.php',new Blob([payload],{type:'application/json'}));
      if(ok)return;
    }
    fetch('/api/analytics.php',{method:'POST',headers:{'Content-Type':'application/json'},body:payload,keepalive:true,credentials:'omit'}).catch(()=>{});
  }
  function track(name,label='',immediate=false){
    if(!enabled() || !/^(map_open|station_open|filter_apply|favorite_add|favorite_remove|list_open|faq_open|services_open|shops_open|business_instagram|route_open)$/.test(name))return;
    queue.push({name,label:String(label).slice(0,80)});
    if(immediate||queue.length>=12)flush();
    else if(!scheduled){scheduled=true;setTimeout(flush,1800)}
  }
  window.addEventListener('storage',event=>{
    if((event.key===choiceKey || event.key===null) && !enabled())queue=[];
  });
  window.evTrack=track;
  document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='hidden')flush()});
  window.addEventListener('pagehide',flush);
  document.addEventListener('click',event=>{
    const button=event.target.closest('button');
    if(!button)return;
    if(['spark','charge24','weway','evion','tazatok','redpay','reset','applyFilters'].includes(button.id))track('filter_apply',button.id);
    else if(button.closest('#connectorPickerOptions,#connectorCards'))track('filter_apply','connector');
  },true);
  document.addEventListener('change',event=>{
    const el=event.target;
    if(['favoritesOnly','availability','current','power','station','portstatus','extras'].includes(el.id))track('filter_apply',el.id);
  },true);
  track('map_open');
})();
