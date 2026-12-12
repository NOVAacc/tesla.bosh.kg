(() => {
  if (/^\/drive\/?$/.test(location.pathname) || new URLSearchParams(location.search).get('mode') === 'drive') return;

  const topics = {
    smart: ['Умный поиск', 'Автоматически находит ближайшую свободную зарядную станцию по выбранным операторам, типам разъёмов и радиусу поиска.'],
    filters: ['Фильтры', 'Настройте отображение зарядных станций по операторам и типам разъёмов.'],
    layers: ['Слои карты', 'Переключайте отображение зарядных станций, автосервисов и магазинов зарядных аксессуаров.'],
    online: ['Онлайн-статусы', 'Информация о доступности зарядных разъёмов поступает от операторов. Скорость обновления зависит от доступности их систем.'],
    percent: ['Процент зарядки', 'Показывает текущий уровень заряда подключённого электромобиля, если оператор предоставляет эти данные.'],
    alert: ['Сообщить, когда освободится', 'Получите уведомление, когда выбранный зарядный разъём освободится.', 'Для одновременного отслеживания нескольких станций подключите тариф «Радар зарядок».'],
    radar: ['Радар зарядок', 'Отслеживайте сразу несколько зарядных станций и получайте уведомления, как только освободится нужный разъём.',
      ['До 10 станций одновременно.', 'До 30 минут ожидания.', 'Автоматические push-уведомления.']],
    nav: ['Навигатор Tesla', 'Отправляет маршрут до выбранной зарядной станции непосредственно в штатную навигацию автомобиля Tesla.'],
    tariff: ['Тарифы', 'Стоимость зарядки предоставляется оператором. Итоговая сумма может зависеть от дополнительных условий зарядной сети.'],
    plug: ['Типы разъёмов', 'Проверьте совместимость разъёма с вашим автомобилем или используемым переходником.'],
    tesla: ['Подключение Tesla', 'Подключите аккаунт Tesla для просмотра доступных данных автомобиля и отправки маршрутов в штатную навигацию.'],
    cars: ['Только разъёмы моих автомобилей', 'Отображает зарядные станции с разъёмами, совместимыми с вашими автомобилями и указанными переходниками.'],
    history: ['Уведомления', 'Здесь сохраняются уведомления об освобождении зарядок, результатах умного поиска и важных событиях приложения.'],
    news: ['Новости', 'Актуальная информация об обновлениях Bosh Charge и развитии зарядной инфраструктуры Кыргызстана.'],
    ads: ['Показ рекламы', 'Общий выключатель скрывает все объявления на карте. При включении в показ возвращаются доступные активные объявления с действующим сроком.'],
    rotation: ['Ротация', 'Без ротации видно первое доступное объявление. При включённой ротации объявления сменяют друг друга по порядку.'],
    interval: ['Интервал ротации', 'Выберите в секундах время до смены объявления. Изменения настроек карта проверяет отдельно каждые 30 секунд.'],
    priority: ['Приоритет объявлений', 'Команда «На первое место» переносит объявление в начало очереди. При выключенной ротации первое доступное объявление занимает баннер целиком.'],
    days: ['Срок показа', 'Отсчёт начинается при включённых объявлении и общем показе. День длится 24 часа. Пауза и очередь входят в срок. Пустое поле снимает ограничение.'],
    stats: ['Аналитика рекламы', 'Сводка показывает, сколько объявлений сейчас участвует в показе из общего числа. Просмотры и клики здесь не подсчитываются.'],
    paid: ['Видимость платных услуг', 'При выключенном показе подключать услуги могут только назначенные аккаунты. Уже оплаченный доступ сохраняется до конца срока.'],
    subscriptions: ['Управление подписками', 'Здесь собраны подписки в пределах оплаченного срока. Найдите пользователя по email, чтобы проверить даты и изменить доступ.'],
    pause: ['Приостановка подписки', 'Приостановка отключает преимущества тарифа. Даты начала и окончания остаются прежними. Доступ можно вернуть до окончания срока.'],
    push: ['Push-рассылки', 'Отправка ставит уведомление в очередь для выбранных платформ. Доставка зависит от разрешений и доступности устройств.'],
    update: ['Обновления приложения', 'Рекомендованное обновление можно отложить на сутки. Обязательное нельзя закрыть, если установленная версия ниже минимальной поддерживаемой.'],
    finance: ['Финансы', 'Во вкладке платежей можно проверить операции Finik и настроить показ услуг. Во вкладке подписок можно управлять доступом к «Радару зарядок».'],
    audience: ['Аналитика аудитории', 'Посетители учитываются по уникальным браузерам за период. Активными считаются те, кто совершил действие помимо открытия карты.']
  };

  const dialog = document.createElement('dialog');
  dialog.id = 'contextHelp';
  dialog.setAttribute('aria-labelledby', 'helpTitle');
  dialog.setAttribute('aria-describedby', 'helpBody');
  dialog.innerHTML = '<section><header><h2 id="helpTitle"></h2><button type="button" autofocus aria-label="Закрыть подсказку">×</button></header><div id="helpBody"></div><a hidden href="/account.html#finikPilotService">Подключить тариф</a></section>';
  document.body.append(dialog);
  const panel = dialog.firstChild;
  const body = dialog.querySelector('#helpBody');
  const link = dialog.querySelector('a');
  const platform = window.TeslaMapPlatform;
  const compact = matchMedia('(max-width:850px), (pointer:coarse)');
  const reduced = matchMedia('(prefers-reduced-motion:reduce)');
  let trigger, closing, start, generation = 0;

  function position() {
    if (!dialog.open) return;
    dialog.classList.toggle('sheet', !!platform?.native || compact.matches);
    if (dialog.classList.contains('sheet')) return;
    const r = trigger.getBoundingClientRect();
    const clamp = (v, max) => Math.max(10, Math.min(v, max - 10));
    dialog.style.left = clamp(r.left - 24, innerWidth - dialog.offsetWidth) + 'px';
    const y = r.bottom + 8;
    dialog.style.top = clamp(y + dialog.offsetHeight > innerHeight ? r.top - dialog.offsetHeight - 8 : y,
      innerHeight - dialog.offsetHeight) + 'px';
  }

  async function offer(id) {
    if (!platform || platform.native) return;
    const section = document.getElementById('finikPilotService');
    if (section) {
      if (section.hidden || document.getElementById('finikPilotBuy').hidden) return;
    } else {
      // Only check eligibility after explicit interest. Never infer it from alert limits.
      try {
        const response = await platform.fetchData('/api/account.php?action=finik_pilot_service',
          {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}});
        if (!response.ok) return;
        const {service} = await response.json();
        if (id !== generation || !service?.available || service.active || service.paused || service.paymentId) return;
      } catch { return; }
    }
    if (trigger.dataset.help === 'alert') {
      const note = document.createElement('p');
      note.textContent = topics.alert[2];
      body.append(note);
    }
    link.hidden = false;
    position();
  }

  function open(button) {
    trigger = button;
    const key = button.dataset.help;
    const [title, copy, extra] = topics[key];
    dialog.querySelector('h2').textContent = title;
    body.textContent = copy;
    if (Array.isArray(extra)) {
      const list = document.createElement('ul');
      for (const line of extra) {
        const item = document.createElement('li');
        item.textContent = line;
        list.append(item);
      }
      body.append(list);
    }
    link.hidden = true;
    button.setAttribute('aria-expanded','true');
    dialog.showModal();
    position();
    if (key === 'radar' || key === 'alert') void offer(++generation);
  }

  function close() {
    if (closing || !dialog.open) return;
    generation++;
    closing = true;
    dialog.classList.add('leaving');
    const finish = () => {
      dialog.close();
      dialog.classList.remove('leaving');
      trigger.setAttribute('aria-expanded','false');
      const replacement = trigger.isConnected ? trigger :
        [...document.querySelectorAll('[data-help="' + trigger.dataset.help + '"]')].find(b => b.getClientRects().length);
      replacement?.focus({preventScroll:true});
      closing = false;
      start = null;
    };
    if (reduced.matches) finish();
    else setTimeout(finish, 160);
  }

  window.addEventListener('resize',position);
  window.addEventListener('click', event => {
    if (dialog.open) {
      event.stopPropagation();
      if (event.target === dialog || event.target.closest('button')) close();
      if (event.target === link && document.getElementById('finikPilotDetails')) {
        event.preventDefault();
        close();
        const details = document.getElementById('finikPilotDetails');
        details.open = true;
        details.scrollIntoView({block:'center'});
      }
      return;
    }
    const button = event.target.closest('button[data-help]');
    if (!button || !Object.hasOwn(topics, button.dataset.help)) return;
    event.preventDefault();
    event.stopPropagation();
    open(button);
  }, true);
  window.addEventListener('keydown', event => {
    if (!dialog.open) return;
    event.stopPropagation();
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
    }
  }, true);
  dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
  panel.addEventListener('touchstart', e => {
    start = dialog.classList.contains('sheet') && !panel.scrollTop && e.touches.length === 1 ? e.touches[0] : null;
  }, {passive:true});
  panel.addEventListener('touchend', e => {
    if (!start) return;
    const end = e.changedTouches[0];
    const dy = end.clientY - start.clientY;
    if (dy > 48 && dy > Math.abs(end.clientX - start.clientX)) close();
    start = null;
  });
})();
