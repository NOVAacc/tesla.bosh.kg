'use strict';
window.GarageHome = (() => {
  const get = id => document.getElementById(id);
  const select = get('garageSelect'), settings = get('garageSettings');
  let saved = null, linked = [], plugs = [], draw, selected, pending = true;
  const dialog = get('plugDialog'), form = get('plugForm'), save = get('plugSave');
  const fields = form.querySelector('fieldset'), message = get('plugMessage');
  let edit, saveManual, requestTesla, telemetry, reading, loadFailed;
  const label = value => value === 'Type2' ? 'Type 2' : value;
  function fill(values) {
    for (const input of form.elements.plug) input.checked = values.includes(input.value);
  }
  async function loadPlugs() {
    if (reading) return;
    reading = true;
    loadFailed = false;
    try {
      plugs = await requestTesla();
    } catch {
      loadFailed = true;
    } finally {
      reading = false;
      if (dialog.open && edit.live) prepareTesla();
      render();
    }
  }
  function prepareTesla() {
    fields.disabled = reading || loadFailed;
    save.disabled = reading;
    save.textContent = loadFailed ? 'Повторить' : 'Сохранить';
    message.textContent = reading ? 'Загружаем…' : loadFailed ? 'Не удалось загрузить разъёмы.' : '';
    fill(plugs);
  }
  get('plugBack').onclick = () => dialog.close();
  form.onsubmit = async event => {
    event.preventDefault();
    if (save.disabled) return;
    if (edit.live && loadFailed) {
      void loadPlugs();
      prepareTesla();
      return;
    }
    const values = new FormData(form).getAll('plug');
    fields.disabled = save.disabled = get('plugBack').disabled = true;
    message.textContent = 'Сохраняем…';
    try {
      if (edit.live) plugs = await requestTesla(values);
      else await saveManual(edit.car, values);
      render();
      dialog.close();
    } catch {
      message.textContent = 'Ошибка сохранения. Попробуйте ещё раз.';
    } finally {
      fields.disabled = save.disabled = get('plugBack').disabled = false;
    }
  };
  dialog.oncancel = event => { if (get('plugBack').disabled) event.preventDefault(); };
  const modelName = car => /^[3syx]$/i.test(car.model)
    ? 'Tesla Model ' + String(car.model).toUpperCase() : car.display_name || 'Tesla';

  function render() {
    const cars = [
      ...linked.map((car, i) => ({car, key:'tesla-' + i, name:modelName(car), live:true})),
      ...(saved || []).map(car => ({car, key:'saved-' + car.id, name:car.make + ' ' + car.model}))
    ];
    const current = cars.find(item => item.key === selected) || cars[0];
    const loading = !current && (pending || saved === null);
    select.replaceChildren(...cars.map(item => {
      const suffix = item.live ? item.car.vin_suffix : item.car.model_year;
      return new Option(item.name + (suffix ? ' · ' + suffix : ''), item.key);
    }));
    select.hidden = cars.length < 2;
    get('garageName').textContent = current?.name || (loading ? 'Загружаем автомобили…' : 'Мои автомобили');
    get('garageAdd').hidden = !!current || loading || !saved;
    get('garagePlugs').hidden = !current;
    get('garageStudio').hidden = !current?.live || get('teslaVehicleArt').hidden;
    get('garageEnergy').hidden = !current?.live;
    const state = get('garageState');
    if (!current) {
      state.textContent = loading ? '' : !saved ? 'Не удалось загрузить автомобили. Обновите страницу.' : 'Добавьте машину или подключите Tesla в настройках.';
      return;
    }
    select.value = current.key;
    const {live, car} = current;
    const values = live ? plugs : car.connectors ?? (car.connector ? [car.connector] : []);
    get('garageConnectors').textContent = values.map(label).join(', ') || 'Выбрать разъёмы';
    if (live) {
      const charge = get('garageCharge');
      charge.hidden = charge.textContent === '—';
      charge.style.setProperty('--level', charge.hidden ? '0%' : charge.textContent);
      const range = get('garageRange');
      range.hidden = range.textContent.startsWith('—');
      state.textContent = telemetry;
    } else {
      state.textContent = [car.model_year, 'Добавлено вручную'].filter(Boolean).join(' · ');
    }
    get('garagePlugs').onclick = () => {
      edit = current;
      message.textContent = '';
      save.textContent = 'Сохранить';
      fields.disabled = save.disabled = false;
      if (live) prepareTesla();
      else fill(values);
      dialog.showModal();
      get('plugTitle').focus({preventScroll:true});
      dialog.scrollTop = 0;
    };
  }
  select.onchange = () => {
    selected = select.value;
    if (select.selectedIndex < linked.length) telemetry = draw(linked[select.selectedIndex]);
    render();
  };
  get('garageAdd').onclick = () => {
    settings.open = true;
    get('vehicleAdd').click();
    get('vehicleList').closest('.garage').scrollIntoView({block:'start'});
  };
  return {
    setVehicles(cars, update) { saveManual = update; saved = cars; render(); },
    setTesla(cars, paint, request) {
      linked = cars;
      draw = paint;
      if (cars.length) telemetry = draw(cars.find((_, i) => selected === 'tesla-' + i) || cars[0]);
      else plugs = [];
      requestTesla = request;
      if (cars.length) void loadPlugs();
      render();
    },
    ready() { pending = false; render(); }
  };
})();
