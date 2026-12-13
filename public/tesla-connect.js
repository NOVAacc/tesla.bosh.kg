'use strict';
(() => {
  const platform=window.TeslaMapPlatform;
  const el=id=>document.getElementById(id);
  const box=el('teslaConnectCard'),status=el('teslaConnectStatus'),link=el('teslaConnectLink');
  if(!box||!status||!link)return;
  const feedback=el('teslaFeedback'),details=el('teslaVehicleDetails');
  const disconnect=el('teslaDisconnect');
  let csrf='';
  const result=new URLSearchParams(location.search).get('tesla_result');
  if(result){
    el('garageSettings').open=true;
    feedback.textContent=({
      connected:'Tesla-аккаунт подключён.',cancelled:'Подключение отменено.',
      expired:'Сессия подключения истекла.',invalid_code:'Неверный ответ Tesla.',
      token_failed:'Tesla отклонила авторизацию.'
    })[result]||'Не удалось подключить Tesla.';
    history.replaceState(null,'',location.pathname);
  }
  const number=v=>v!==null&&v!==undefined&&v!==''&&Number.isFinite(Number(v))?Number(v):null;
  const validModel=model=>['3','Y','S','X'].includes(String(model).toUpperCase())?String(model).toUpperCase():null;
  const stateLabel=state=>({online:'В сети',asleep:'Спит',offline:'Не в сети',waking:'Пробуждается'})[state]||'Статус неизвестен';
  function draw(car){
    if(!car)return;
    const model=validModel(car.model);
    const name=String(car.display_name||'Tesla').trim();
    const nameMatch=name.match(/(?:model\s*|tesla\s*)([3ysx])\b/i);
    const chosen=model||(nameMatch?validModel(nameMatch[1]):null);
    const art=el('teslaVehicleArt');
    art.hidden=!chosen;
    const credit=el('teslaArtCredit');
    credit.hidden=true;
    art.onload=null;
    art.onerror=null;
    if(chosen){
      const fallback='/tesla-model'+chosen.toLowerCase()+'-threequarter.svg';
      const params=new URLSearchParams({model:'m'+chosen.toLowerCase(),view:'STUD_3QTR',size:'800',bkba_opt:'1',context:'design_studio_2'});
      if(chosen==='3')params.set('options','$MT310,$PPSW,$W38B');
      art.referrerPolicy='no-referrer';
      art.onload=()=>{credit.hidden=false;};
      art.onerror=()=>{art.onload=null;art.onerror=null;credit.hidden=true;art.src=fallback;};
      art.src='https://static-assets.tesla.com/v1/compositor/?'+params.toString();
    }else art.removeAttribute('src');
    el('teslaVehicleName').textContent=chosen?'Tesla Model '+chosen:name;
    el('teslaVehicleState').textContent=stateLabel(car.state);
    el('teslaOnlineDot').classList.toggle('is-online',car.state==='online');
    el('teslaVin').textContent=car.vin_suffix?'· ••••'+String(car.vin_suffix).slice(-4):'';
    const battery=number(car.battery_level);
    const rangeMiles=number(car.battery_range);
    const inside=number(car.inside_temp),outside=number(car.outside_temp),miles=number(car.odometer);
    el('garageCharge').textContent=battery===null?'—':Math.round(Math.min(100,Math.max(0,battery)))+'%';
    el('garageRange').textContent=rangeMiles===null?'— км':'≈ '+Math.round(rangeMiles*1.609344)+' км';
    el('teslaInsideTemp').textContent=inside===null?'В салоне —':'В салоне '+Math.round(inside)+' °C';
    el('teslaOutsideTemp').textContent=outside===null?'На улице —':'На улице '+Math.round(outside)+' °C';
    el('teslaOdometer').textContent=miles===null?'Пробег —':'Пробег '+Math.round(miles*1.609344).toLocaleString('ru-RU')+' км';
    let freshness;
    const t=number(car.data_timestamp);
    if(t!==null) {
      const date=new Date(t<1e12?t*1000:t);
      freshness=Number.isNaN(date.getTime())
        ?'Последние доступные данные Tesla'
        :'Данные Tesla на '+date.toLocaleString('ru-RU',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'});
    } else {
      freshness='Сохранённые данные Tesla · время обновления неизвестно';
    }

    status.classList.add('hidden');
    details.classList.remove('hidden');
    el('teslaPrivacyNotice').classList.add('hidden');
    link.classList.add('hidden');
    disconnect.classList.remove('hidden');
    return stateLabel(car.state)+' · '+freshness;
  }
  async function teslaPlugs(connectors){
    const options={credentials:'same-origin',cache:'no-store'};
    if(connectors){
      options.method='POST';
      options.headers={'Accept':'application/json','Content-Type':'application/json'};
      options.body=JSON.stringify({csrf,connectors});
    }
    const response=await platform.fetchData('/api/tesla.php?action=connectors',options);
    if(!response.ok)throw new Error('connectors');
    const data=await response.json();
    if(!Array.isArray(data.connectors))throw new Error('connectors');
    return data.connectors;
  }
  async function load(){
    try{
      const auth=await platform.fetchData('/api/account.php?action=me',{credentials:'same-origin',cache:'no-store'});
      if(!auth.ok)return;
      const user=await auth.json();
      if(!user.user)return;
      csrf=user.csrf||'';
      const response=await platform.fetchData('/api/tesla.php?action=status',{credentials:'same-origin',cache:'no-store'});
      const data=await response.json();
      if(!response.ok){
        status.textContent=data.error==='tesla_not_configured'?'Подключение Tesla не настроено.':'Не удалось прочитать данные Tesla.';
        return;
      }
      if(!data.connected){
        status.textContent='Подключите свой аккаунт Tesla.';
        link.classList.remove('hidden');
        return;
      }
      const car=Array.isArray(data.vehicles)?data.vehicles[0]:null;
      if(!car){
        status.textContent='Tesla подключена, но список автомобилей временно недоступен.';
        link.classList.remove('hidden');
        link.textContent='Подключить Tesla';
        return;
      }
      GarageHome.setTesla(data.vehicles,draw,teslaPlugs);
      if(data.cache_source==='server_stale')feedback.textContent='Показана последняя сохранённая сводка.';
    }catch{
      status.textContent='Данные Tesla временно недоступны.';
    }finally{
      GarageHome.ready();
    }
  }
  disconnect.addEventListener('click',async()=>{
    if(!csrf || disconnect.disabled)return;
    const confirmed=window.confirm('Отвязать Tesla от Bosh.kg? Сохранённый токен и данные автомобиля на нашем сервере будут удалены. Для полного отзыва разрешения потребуется также удалить Bosh.kg в аккаунте Tesla.');
    if(!confirmed)return;
    disconnect.disabled=true;
    feedback.textContent='Удаляем подключение…';
    try{
      const response=await platform.fetchData('/api/tesla.php?action=disconnect',{
        method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'Accept':'application/json','Content-Type':'application/json'},
        body:JSON.stringify({csrf})
      });
      const data=await response.json();
      if(!response.ok || !data.disconnected)throw new Error('disconnect_failed');
      details.classList.add('hidden');
      GarageHome.setTesla([],draw);
      status.classList.remove('hidden');
      status.textContent='Tesla не подключена.';
      el('teslaVehicleName').textContent='Tesla';
      el('teslaVehicleState').textContent='Не подключена';
      el('teslaVin').textContent='';
      el('teslaOnlineDot').classList.remove('is-online');
      el('teslaPrivacyNotice').classList.remove('hidden');
      link.classList.remove('hidden');
      link.textContent='Подключить Tesla';
      disconnect.classList.add('hidden');
      el('teslaDisconnectHint').classList.remove('hidden');
      feedback.textContent='Автомобиль отвязан от сайта. Для полного отзыва доступа откройте настройки Tesla.';
    }catch{
      feedback.textContent='Не удалось отвязать Tesla. Повторите попытку.';
    }finally{
      disconnect.disabled=false;
    }
  });
  if(platform.native){
    window.addEventListener('tesla-account-return',()=>void load());
    void accountReady.then(()=>{if(!el('authenticated').classList.contains('hidden'))return load()});
  }else void load();
})();
