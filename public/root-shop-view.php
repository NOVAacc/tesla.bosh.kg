<?php
declare(strict_types=1);
if (!isset($allowed,$page)||!$allowed||$page!=='shop') {http_response_code(403);exit;}
function sh($v):string{return htmlspecialchars(is_scalar($v)?(string)$v:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function shop_selected($key,$value,$item):string{return ($item[$key]??'')===$value?' selected':'';}
$item=$shopItem;$rows=$shopRows;
$published=count(array_filter($rows,static fn($r)=>!empty($r['published'])));
$stockLabels=['available'=>'В наличии','order'=>'Под заказ','unavailable'=>'Нет в наличии'];
$optionLabels=['US'=>'США','EU'=>'Европа','CN'=>'Китай','Other'=>'Другой','LHD'=>'Левый','RHD'=>'Правый'];
$groups=['3'=>'Model 3','y'=>'Model Y','s'=>'Model S','x'=>'Model X','cybertruck'=>'Cybertruck'];
?>
<div class="shop-admin">
  <header class="shop-admin-head">
    <div><span class="shop-eyebrow">Bosh Charge</span><h2>Магазин</h2><p>Управление каталогом и совместимостью товаров.</p></div>
    <a class="shop-secondary" href="/shop">Открыть магазин ↗</a>
  </header>
  <div class="shop-summary">
    <div><span>Всего товаров</span><strong><?=count($rows)?></strong></div>
    <div><span>Опубликовано</span><strong><?=$published?></strong></div>
    <div><span>Черновики</span><strong><?=count($rows)-$published?></strong></div>
  </div>
  <?php if($shopError):?><p class="shop-notice shop-error" role="alert"><?=sh($shopError)?></p><?php elseif(isset($_GET['saved'])):?><p class="shop-notice" role="status">Изменения сохранены.</p><?php endif;?>
  <section class="card shop-contact-admin"><div class="shop-section-head"><div><h2>Связь с продавцом</h2><p>Номер будет виден покупателям в магазине и в заказах.</p></div></div><form class="shop-admin-form" method="post" action="/root?page=shop"><input type="hidden" name="csrf" value="<?=sh($csrf)?>"><input type="hidden" name="action" value="contact"><label>Телефон / WhatsApp<input type="tel" name="seller_phone" maxlength="40" placeholder="+996 555 123 456" value="<?=sh($shopPhone)?>"><small>Укажите международный номер. Пустое поле скрывает кнопки связи.</small></label><button type="submit" class="shop-primary">Сохранить контакт</button></form></section>
  <section class="card shop-list">
    <div class="shop-section-head"><div><h2>Каталог товаров</h2><p>Управляйте опубликованными и скрытыми позициями.</p></div><a class="shop-primary" href="/root?page=shop#shop-editor">＋ Новый товар</a></div>
    <?php if(!$rows):?><div class="shop-empty-state"><span aria-hidden="true" class="shop-empty-icon">＋</span><strong>Каталог пока пуст</strong><p>Создайте первую карточку товара ниже.</p></div><?php endif;?>
    <?php foreach(array_reverse($rows,true) as $id=>$row):?>
      <article class="shop-admin-row">
        <div class="shop-row-info"><span class="shop-row-category"><?=sh(SHOP_CATEGORIES[$row['category']]??'')?></span><strong><?=sh($row['name'])?></strong><span class="shop-row-meta"><?=sh(count($row['generations']??[]))?> покол. · <?=sh($stockLabels[$row['stock']]??'')?></span></div>
        <div class="shop-row-price"><?=($row['price']??'')!==''?sh($row['price']).' сом':'Цена уточняется'?></div>
        <span class="shop-badge <?=!empty($row['published'])?'is-live':''?>"><?=!empty($row['published'])?'Опубликован':'Черновик'?></span>
        <div class="shop-row-actions"><a class="shop-secondary" href="/root?page=shop&amp;edit=<?=sh($id)?>#shop-editor">Изменить</a><?php if(!empty($row['published'])):?><form method="post" action="/root?page=shop"><input type="hidden" name="csrf" value="<?=sh($csrf)?>"><input type="hidden" name="id" value="<?=sh($id)?>"><button class="shop-secondary" name="action" value="archive">Скрыть</button></form><?php endif;?></div>
      </article>
    <?php endforeach;?>
  </section>
  <form method="post" action="/root?page=shop" enctype="multipart/form-data" class="shop-admin-form" id="shop-editor">
    <input type="hidden" name="csrf" value="<?=sh($csrf)?>"><input type="hidden" name="id" value="<?=sh($item['id']??'')?>">
    <div class="shop-section-head shop-editor-head"><div><span class="shop-eyebrow">КАРТОЧКА ТОВАРА</span><h2><?=empty($item['id'])?'Новый товар':'Редактирование товара'?></h2></div><?php if(!empty($item['id'])):?><a class="shop-secondary" href="/root?page=shop#shop-editor">Новый товар</a><?php endif;?></div>
    <section class="card shop-form-card">
      <div class="shop-step"><span>01</span><div><h3>Основная информация</h3><p>Название, описание и изображение товара.</p></div></div>
      <div class="shop-fields">
        <label><span>Название товара <span class="shop-required">*</span></span><input name="name" maxlength="150" placeholder="Например, коврики Model 3 Highland" required value="<?=sh($item['name']??'')?>"></label>
        <label><span>Категория <span class="shop-required">*</span></span><select name="category"><?php foreach(SHOP_CATEGORIES as $k=>$v):?><option value="<?=sh($k)?>"<?=shop_selected('category',$k,$item)?>><?=sh($v)?></option><?php endforeach;?></select></label>
        <label class="shop-full">Описание<textarea name="description" maxlength="2000" rows="4" placeholder="Материал, особенности, комплектация…"><?=sh($item['description']??'')?></textarea></label>
        <div class="shop-full shop-photo-field">
          <h4>Фотографии товара</h4><p class="shop-help">До 5 изображений, каждое строго .jpg и не более 1 МБ. Первое фото — обложка.</p>
          <?php $photos=shop_photo_ids($item); if($photos):?><div class="shop-photo-preview"><?php foreach($photos as $index=>$photo):?><div class="shop-photo-tile"><img src="<?=sh(shop_photo_url((string)$item['id'],$photo,true))?>" alt="Фото <?=($index+1)?>" loading="lazy"><span><?=$index===0?'Обложка':'Фото '.($index+1)?></span><label class="shop-choice"><input type="checkbox" name="remove_photos[]" value="<?=sh($photo)?>">Удалить</label></div><?php endforeach;?></div><?php endif;?>
          <?php if(!empty($item['image'])&&!$photos):?><p class="shop-help">Ранее использовалась ссылка на фото. Загрузите JPG, чтобы заменить её.</p><?php endif;?>
          <label class="shop-upload"><span class="shop-upload-icon" aria-hidden="true">＋</span><strong>Выбрать JPG-фотографии</strong><small>Можно выбрать несколько файлов одновременно</small><input type="file" name="photos[]" accept=".jpg,image/jpeg" multiple></label>
          <p id="shopUploadStatus" class="shop-help" aria-live="polite"></p><p class="shop-help">Чтобы заменить снимки, отметьте ненужные для удаления и выберите новые. Сохранение применит изменения.</p>
        </div>
      </div>
    </section>
    <section class="card shop-form-card">
      <div class="shop-step"><span>02</span><div><h3>Цена и наличие</h3><p>Информация, которую увидит покупатель.</p></div></div>
      <div class="shop-fields">
        <label>Цена в сомах<span class="shop-price-field"><input name="price" type="number" min="0" max="99999999.99" step=".01" placeholder="0,00" value="<?=sh($item['price']??'')?>"><span>сом</span></span><small>Оставьте пустым, если цену нужно уточнить.</small></label>
        <label>Наличие<select name="stock" id="shopStock"><?php foreach($stockLabels as $k=>$v):?><option value="<?=sh($k)?>"<?=shop_selected('stock',$k,$item)?>><?=sh($v)?></option><?php endforeach;?></select></label>
        <label class="shop-full shop-delivery" id="shopDeliveryField">Ориентировочный срок доставки<input type="text" name="delivery_time" id="shopDeliveryTime" maxlength="120" placeholder="Например, 10–15 рабочих дней" value="<?=sh($item['delivery_time']??'')?>"><small>Можно указать диапазон дней, недель или конкретную дату. Срок увидят покупатели.</small></label>
      </div>
    </section>
    <section class="card shop-form-card">
      <div class="shop-step"><span>03</span><div><h3>Совместимость</h3><p>Выберите поколения, для которых предназначен товар.</p></div></div>
      <fieldset class="shop-generation-field"><legend>Поколения Tesla <span class="shop-required">*</span></legend><p class="shop-help">Можно выбрать несколько вариантов. Годы ориентировочные и зависят от рынка.</p>
      <?php foreach($groups as $prefix=>$title):?><div class="shop-generation-group"><h4><?=sh($title)?></h4><div class="shop-generation-grid"><?php foreach(SHOP_GENERATIONS as $k=>$v):if($k!==$prefix&&!str_starts_with($k,$prefix.'-'))continue;$subtitle=explode(' · ',$v,2)[1]??$v;?><label class="shop-choice shop-generation"><input type="checkbox" name="generations[]" value="<?=sh($k)?>"<?=in_array($k,(array)($item['generations']??[]),true)?' checked':''?>><span><?=sh($subtitle)?></span></label><?php endforeach;?></div></div><?php endforeach;?>
      </fieldset>
      <details class="shop-advanced" <?=!empty($item['from'])||!empty($item['to'])||!empty($item['market'])||!empty($item['trim'])||!empty($item['connector'])||!empty($item['steering'])||!empty($item['notes'])?'open':''?>>
        <summary><span><strong>Точная совместимость</strong><small>Месяц выпуска, рынок, комплектация, разъём и руль</small></span></summary>
        <div class="shop-advanced-body"><div class="shop-fields"><label>Производство с<input type="month" name="from" value="<?=sh($item['from']??'')?>"></label><label>Производство по<input type="month" name="to" value="<?=sh($item['to']??'')?>"></label></div>
          <p class="shop-help">Если ограничений нет, оставьте параметры пустыми.</p>
          <?php foreach(['market'=>'Рынок','trim'=>'Комплектация','connector'=>'Разъём','steering'=>'Расположение руля'] as $key=>$title):?><fieldset class="shop-options"><legend><?=sh($title)?></legend><div class="shop-chips"><?php foreach(SHOP_OPTIONS[$key] as $v):?><label class="shop-choice"><input type="checkbox" name="<?=sh($key)?>[]" value="<?=sh($v)?>"<?=in_array($v,(array)($item[$key]??[]),true)?' checked':''?>><span><?=sh($key==='market'||$key==='steering'?($optionLabels[$v]??$v):$v)?></span></label><?php endforeach;?></div></fieldset><?php endforeach;?>
          <label>Исключения и пояснения<textarea name="notes" maxlength="1000" rows="3" placeholder="Например, не подходит для 7-местной версии…"><?=sh($item['notes']??'')?></textarea></label>
        </div>
      </details>
    </section>
    <section class="card shop-form-card shop-publish-card">
      <div class="shop-step"><span>04</span><div><h3>Публикация</h3><p>Черновики скрыты от посетителей магазина.</p></div></div>
      <label class="shop-switch"><span><strong>Опубликовать товар</strong><small>Показывать в публичном каталоге</small></span><input type="checkbox" name="published" <?=!empty($item['published'])?'checked':''?>><span class="shop-toggle" aria-hidden="true"></span></label>
      <div class="shop-save-row"><a class="shop-secondary" href="/root?page=shop#shop-editor">Очистить форму</a><button class="shop-primary" type="submit">Сохранить товар</button></div>
    </section>
  </form>
</div>
<script src="/root-shop.js?v=2" defer></script>
