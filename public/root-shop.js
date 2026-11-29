(()=>{'use strict';
const form=document.getElementById('shop-editor');if(!form)return;
const stock=document.getElementById('shopStock'),delivery=document.getElementById('shopDeliveryTime'),deliveryField=document.getElementById('shopDeliveryField');
if(stock&&delivery&&deliveryField){
 const sync=()=>{const show=stock.value==='order';deliveryField.hidden=!show;delivery.required=show;delivery.disabled=!show;};
 stock.addEventListener('change',sync);sync();
}
const input=form.querySelector('input[name="photos[]"]'),status=document.getElementById('shopUploadStatus');
const remove=[...form.querySelectorAll('input[name="remove_photos[]"]')];
if(!input||!status)return;
function validate(){
 const remaining=5-remove.filter(el=>!el.checked).length,files=[...input.files];let error='';
 if(files.length>remaining)error='Можно добавить не более '+Math.max(0,remaining)+' фото.';
 else if(files.some(f=>!/\.jpg$/i.test(f.name)||f.size===0||f.size>1048576))error='Каждый файл должен иметь расширение .jpg и размер до 1 МБ.';
 input.setCustomValidity(error);status.textContent=error||(files.length?files.length+' фото выбрано. Всего после сохранения: '+(5-remaining+files.length)+' из 5.':'Можно добавить ещё '+remaining+' фото.');
 status.classList.toggle('is-error',Boolean(error));
}
input.addEventListener('change',validate);remove.forEach(el=>el.addEventListener('change',validate));validate();
})();