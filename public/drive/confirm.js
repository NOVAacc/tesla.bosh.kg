(function(){
  var token=location.hash.slice(1)||sessionStorage.getItem('drive-pair-token')||'';
  if(location.hash){sessionStorage.setItem('drive-pair-token',token);history.replaceState(null,'',location.pathname);}
  var message=document.getElementById('message'), approve=document.getElementById('approve'), code=document.getElementById('code'), signin=document.getElementById('signin');
  var csrf='', pairingCode='';
  function post(action,extra){return fetch('/api/drive.php?action='+action,{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify(Object.assign({csrf:csrf,token:token},extra||{}))}).then(function(r){if(!r.ok)throw Error('Запрос истёк или недоступен');return r.json();});}
  fetch('/api/drive.php?action=state',{cache:'no-store'}).then(function(r){return r.json();}).then(function(s){csrf=s.csrf;return post('inspect').then(function(p){
    if(p.approved)throw Error('Запрос уже подтверждён');
    pairingCode=p.code;code.textContent='Код: '+p.code;message.textContent=s.signedIn?'Сравните код и подтвердите вход.':'Войдите в свой аккаунт BOSH.';
    approve.hidden=!s.signedIn;signin.hidden=s.signedIn;
  });}).catch(function(e){message.textContent=e.message;});
  approve.onclick=function(){approve.disabled=true;post('approve',{code:pairingCode}).then(function(){sessionStorage.removeItem('drive-pair-token');approve.hidden=true;message.textContent='Готово! Вернитесь к экрану автомобиля.';}).catch(function(e){message.textContent=e.message;approve.disabled=false;});};
})();
