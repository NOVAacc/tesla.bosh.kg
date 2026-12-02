const endpoint='https://tesla.bosh.kg/api/stations?view=map';
const button=document.querySelector('#check');
const status=document.querySelector('#status');
button.addEventListener('click',async()=>{
 button.disabled=true;status.textContent='Подключение…';
 try {
  const native=window.Capacitor?.isNativePlatform?.();
  let data;
  if(native){
   const result=await window.Capacitor.Plugins.CapacitorHttp.get({url:endpoint,connectTimeout:15000,readTimeout:45000});
   if(result.status!==200)throw Error('HTTP '+result.status);
   data=typeof result.data==='string'?JSON.parse(result.data):result.data;
  }else{
   const url=location.origin==='https://tesla.bosh.kg'?'/api/stations?view=map':endpoint;
   const response=await fetch(url,{signal:AbortSignal.timeout(45000),credentials:'omit'});
   if(!response.ok)throw Error('HTTP '+response.status);
   data=await response.json();
  }
  if(!Array.isArray(data.sites)&&!Array.isArray(data.stations))throw Error('Неверный формат данных');
  status.textContent='Сервер ответил. Объекты: '+(data.sites?.length??0)+', записи станций: '+(data.stations?.length??0)+'.';
 }catch(e){status.textContent='Не удалось получить данные: '+e.message;}
 finally{button.disabled=false;}
});