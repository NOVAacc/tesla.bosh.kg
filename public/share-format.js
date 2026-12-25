(() => {
  'use strict';
  const icons = {
    share: '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3m-5 5 5-5 5 5M6 11H4v10h16V11h-2"/></svg>',
    send: '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="M22 2 2 10l8 4 4 8zM10 14 22 2"/></svg>',
    none: ''
  };

  function message(data) {
    const links = [data.url];
    if (data.ios) links.push('App Store — ' + data.ios);
    if (data.android) links.push('Android — ' + data.android);
    return data.message + (data.spacing === 'compact' ? '\n' : '\n\n') + links.join('\n');
  }

  function paint(control, data) {
    control.dataset.tone = data.style;
    control.innerHTML = icons[data.icon] || '';
    const label = document.createElement('span');
    label.setAttribute('aria-live','polite');
    label.textContent = data.label;
    control.append(label);
  }

  window.BoshShare = {message, paint};
  const editor = document.getElementById('shareEditor');
  if (!editor) return;
  function preview() {
    const data = Object.fromEntries(new FormData(editor));
    for (const key of Object.keys(data)) data[key] = data[key].trim();
    editor.querySelector('h4').textContent = data.title;
    editor.querySelector('pre').textContent = message(data);
    paint(editor.querySelector('.app-share'),data);
  }
  editor.addEventListener('input', preview);
  editor.addEventListener('reset', () => setTimeout(preview,0));
  preview();
})();
