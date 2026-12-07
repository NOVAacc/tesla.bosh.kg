const form = document.getElementById('pushCompose');
const title = form.elements.namedItem('title');
const body = form.elements.namedItem('body');
const platforms = [...form.querySelectorAll('input[name="platforms[]"]:enabled')];
const error = document.getElementById('pushFormError');

function updatePreview() {
  document.getElementById('pushPreviewTitle').textContent = title.value.trim() || 'Заголовок уведомления';
  document.getElementById('pushPreviewBody').textContent = body.value.trim() || 'Здесь появится текст уведомления.';

  for (const [field, id] of [[title, 'pushTitleCount'], [body, 'pushBodyCount']]) {
    const count = document.getElementById(id);
    count.textContent = `${field.value.length} / ${field.maxLength}`;
    count.hidden = false;
  }
}

form.addEventListener('input', () => {
  updatePreview();
  error.hidden = true;
});

form.addEventListener('submit', event => {
  const recipients = platforms.filter(platform => platform.checked);
  const emptyField = [title, body].find(field => !field.value.trim());

  if (emptyField || !recipients.length) {
    event.preventDefault();
    error.textContent = emptyField ? 'Заполните заголовок и текст уведомления.' : 'Выберите хотя бы одну платформу.';
    error.hidden = false;
    (emptyField || platforms[0])?.focus();
    return;
  }

  const labels = recipients.map(platform => platform.closest('label').querySelector('strong').textContent);
  if (!window.confirm(`Поставить рассылку «${title.value.trim()}» в очередь?\n\nПлатформы: ${labels.join(', ')}`)) {
    event.preventDefault();
  }
});

updatePreview();
document.getElementById('pushPreview').hidden = false;
