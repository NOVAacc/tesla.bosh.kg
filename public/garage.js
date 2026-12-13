'use strict';
window.GarageHome = (() => {
  const get = id => document.getElementById(id);
  const select = get('garageSelect'), settings = get('garageSettings');
  let saved = null, linked = [], plugs = [], draw, selected, pending = true;
  const modelName = car => /^[3syx]$/i.test(car.model)
    ? 'Tesla Model ' + String(car.model).toUpperCase() : car.display_name || 'Tesla';

  function render() {
    const cars = [
      ...linked.map((car, i) => ({car, key:'tesla-' + i, name:modelName(car), live:true})),
      ...(saved || []).map((car, i) => ({car, key:'saved-' + car.id, name:car.make + ' ' + car.model, i}))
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
    get('garageConnectors').textContent = values.join(', ') || 'Выбрать разъёмы';
    if (live) {
      const charge = get('garageCharge');
      charge.textContent = get('teslaBattery').textContent;
      charge.hidden = charge.textContent === '—';
      charge.style.setProperty('--level', charge.hidden ? '0%' : charge.textContent);
      const range = get('garageRange');
      range.textContent = get('teslaRange').textContent;
      range.hidden = range.textContent.startsWith('—');
      state.textContent = get('teslaVehicleState').textContent + ' · ' + get('teslaFreshness').textContent;
    } else {
      state.textContent = [car.model_year, 'Добавлено вручную'].filter(Boolean).join(' · ');
    }
    get('garagePlugs').onclick = () => {
      settings.open = true;
      if (live) {
        get('teslaConnectorsForm').querySelector('input').focus();
        get('teslaConnectorsForm').scrollIntoView({block:'center'});
      } else {
        get('vehicleList').querySelectorAll('.vehicle-edit')[current.i].click();
      }
    };
  }
  select.onchange = () => {
    selected = select.value;
    if (select.selectedIndex < linked.length) draw(linked[select.selectedIndex]);
    render();
  };
  get('garageAdd').onclick = () => {
    settings.open = true;
    get('vehicleAdd').click();
    get('vehicleList').closest('.garage').scrollIntoView({block:'start'});
  };
  return {
    setVehicles(cars) { saved = cars; render(); },
    setTesla(cars, paint) {
      linked = cars;
      draw = paint;
      if (cars.length) draw(cars.find((_, i) => selected === 'tesla-' + i) || cars[0]);
      else plugs = [];
      render();
    },
    setConnectors(values) { plugs = values; render(); },
    ready() { pending = false; render(); }
  };
})();
