(function(){
  var params=new URLSearchParams(location.search);
  var fragment=location.hash.slice(1);
  if(fragment){
    var iosPair=fragment.match(/^ios:(apple|google):([a-f0-9]{64})$/);
    sessionStorage.setItem('drive-pair-ios',iosPair?'1':'0');
    sessionStorage.setItem('drive-pair-provider',iosPair?iosPair[1]:fragment.startsWith('apple:')?'apple':'google');
    sessionStorage.setItem('drive-pair-token',iosPair?iosPair[2]:fragment.replace(/^apple:/,''));
    history.replaceState(null,'',location.pathname);
  }
  var token=sessionStorage.getItem('drive-pair-token')||'';
  var useApple=sessionStorage.getItem('drive-pair-provider')==='apple';
  var message=document.getElementById('message'), approve=document.getElementById('approve'), code=document.getElementById('code'), signin=document.getElementById('signin');
  var inApp=sessionStorage.getItem('drive-pair-ios')==='1';
  if(inApp)document.getElementById('pairingHint').textContent='Подтверждайте вход только если код совпадает с кодом в приложении Bosh Charge.';
  var csrf='', pairingCode='';
  if(useApple){signin.href='/api/apple-start.php?return=drive-confirm';signin.textContent='Войти с Apple';}
  function post(action,extra){return fetch('/api/drive.php?action='+action,{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify(Object.assign({csrf:csrf,token:token},extra||{}))}).then(function(r){if(!r.ok)throw Error('Запрос истёк или недоступен');return r.json();});}
  fetch('/api/drive.php?action=state',{cache:'no-store'}).then(function(r){return r.json();}).then(function(s){csrf=s.csrf;return post('inspect').then(function(p){
    if(p.approved)throw Error('Запрос уже подтверждён');
    pairingCode=p.code;code.textContent='Код: '+p.code;
    var ready=s.signedIn&&(!useApple||(s.appleSignIn===true&&params.get('apple_signed_in')==='1'));
    message.textContent=ready?'Сравните код и подтвердите вход.':params.has('auth_error')?'Вход не завершён. Попробуйте ещё раз.':'Войдите в свой аккаунт BOSH.';
    approve.hidden=!ready;signin.hidden=ready;
  });}).catch(function(e){message.textContent=e.message;});
  approve.onclick=function(){approve.disabled=true;post('approve',{code:pairingCode}).then(function(){sessionStorage.removeItem('drive-pair-token');sessionStorage.removeItem('drive-pair-provider');sessionStorage.removeItem('drive-pair-ios');approve.hidden=true;message.textContent='Готово! Вернитесь в Bosh Charge.';if(inApp)location.href='kg.bosh.tesla.auth://complete';}).catch(function(e){message.textContent=e.message;approve.disabled=false;});};
})();
