(() => {
  const form = document.getElementById('promoForm');
  if (!form) return;
  const fields = form.elements;
  const preview = document.getElementById('promoPreview');
  const widget = preview.querySelector('.pr-widget');
  const tap = preview.querySelector('#prTap');
  const detail = widget.querySelector('p');
  const hint = preview.querySelector('#prHint');
  const theme = preview.querySelector('#prTheme');
  const restore = preview.querySelector('#prRestore');
  const picture = tap.querySelector('img');
  const upload = fields.namedItem('banner');
  const format = fields.namedItem('format');
  let file, localUrl;
  function updateImage() {
    const imageMode = format.value === 'image';
    document.getElementById('prUpload').hidden = !imageMode;
    document.getElementById('prTitleLabel').textContent = imageMode ? 'Название для админки и озвучивания' : 'Заголовок';
    upload.disabled = !imageMode;
    upload.required = imageMode && !picture.dataset.saved;
    if (file !== upload.files[0]) {
      file = upload.files[0];
      if (localUrl) URL.revokeObjectURL(localUrl);
      localUrl = null;
      upload.setCustomValidity('');
      if (file && (file.size > 2097152 || !['image/jpeg','image/png','image/webp'].includes(file.type))) {
        upload.setCustomValidity('Выберите JPG, PNG или WebP до 2 МБ.');
        upload.reportValidity();
      } else if (file) localUrl = URL.createObjectURL(file);
    }
    const source = localUrl || picture.dataset.saved;
    widget.classList.toggle('with-picture',imageMode);
    picture.hidden = !imageMode || !source;
    if (source && picture.getAttribute('src') !== source) picture.src = source;
    picture.alt = fields.namedItem('title').value.trim();
    if (imageMode && !source) tap.querySelector('strong').textContent = 'Выберите картинку';
    tap.querySelector('strong').hidden = imageMode && !!source;
  }
  const modes = {expand:'⌄',link:'↗',company:'⌖'};
  function destination() {
    if (fields.mode.value === 'link') {
      let url = fields.url.value.trim();
      if (/^\+?[0-9][0-9\s().-]*$/.test(url)) url = 'https://wa.me/' + url;
      url = url.replace(/^whatsapp:\/\/send\/?\?/i,'https://api.whatsapp.com/send?')
        .replace(/^(?:(?:https?:)?\/\/)?(wa\.me|(?:api\.|chat\.|www\.|web\.)?whatsapp\.com|wa\.link)(?=[/?#]|$)/i,'https://$1')
        .replace(/^(https:\/\/wa\.me\/)([+0-9][0-9\s().-]*)(?=\/|[?#]|$)/i,(_,prefix,number)=>prefix+number.replace(/\D/g,''));
      try {
        const target = new URL(url);
        if (target.protocol === 'https:' && !target.username && !target.password) {
          if (target.hostname === 'wa.me' && /^\/\d+\/?$/.test(target.pathname) && !/^\/[1-9]\d{6,14}\/?$/.test(target.pathname)) {
            return 'Проверьте номер WhatsApp и код страны.';
          }
          return 'Переход на ' + decodeURI(target.href);
        }
      } catch {}
      return 'Укажите ссылку HTTPS или номер WhatsApp с кодом страны.';
    }
    return fields.business.value ? 'Карточка компании · ' + fields.business.selectedOptions[0].textContent :
      'Выберите компанию для перехода на карте.';
  }
  function update(event) {
    const mode = fields.mode.value;
    if (event?.target === fields.mode) detail.hidden = true;
    for (const row of form.querySelectorAll('[data-mode]')) {
      const control = row.querySelector('input, textarea, select');
      row.hidden = row.dataset.mode !== mode;
      control.disabled = row.hidden;
      control.required = !row.hidden;
    }
    for (const count of form.querySelectorAll('[data-count]')) {
      const field = fields.namedItem(count.dataset.count);
      count.textContent = field.value.length + ' / ' + field.maxLength;
    }
    tap.querySelector('strong').textContent = fields.namedItem('title').value.trim() || 'Заголовок объявления';
    updateImage();
    const expandable = mode === 'expand';
    if (!expandable) detail.hidden = true;
    detail.textContent = fields.body.value.trim() || 'Здесь появится описание предложения.';
    tap.querySelector('b').textContent = detail.hidden ? modes[mode] : '⌃';
    if (expandable) tap.setAttribute('aria-expanded',String(!detail.hidden));
    else tap.removeAttribute('aria-expanded');
    hint.textContent = expandable ? 'Нажмите на объявление, чтобы раскрыть или свернуть текст.' : destination();
    widget.hidden = false;
    restore.hidden = true;
  }
  tap.onclick = () => {
    if (fields.mode.value === 'expand') {
      detail.hidden = !detail.hidden;
      update();
    } else {
      hint.textContent = destination() + ' · В превью переход отключён.';
    }
  };
  theme.onclick = () => {
    const dark = preview.classList.toggle('pr-dark');
    theme.setAttribute('aria-pressed',String(dark));
  };
  preview.querySelector('#prClose').onclick = () => {
    widget.hidden = true;
    restore.hidden = false;
    detail.hidden = true;
  };
  restore.onclick = () => update();
  form.addEventListener('input',update);
  form.addEventListener('change',update);
  update();
})();
