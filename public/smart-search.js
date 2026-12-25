(() => {
  'use strict';
  const radar = '<svg viewBox="0 0 24 24" width="23" height="23" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><path d="m12 12 7-7"/></svg>';
  const sparkles = '<svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path class="smart-sparkle" fill="#429db5" d="M15 5l2.1 5.9L23 13l-5.9 2.1L15 21l-2.1-5.9L7 13l5.9-2.1z"/><path class="smart-sparkle smart-sparkle-small" fill="#9185cc" d="M6 1l1.3 3.7L11 6 7.3 7.3 6 11 4.7 7.3 1 6l3.7-1.3z"/></svg>';
  const endpoint = '/api/account.php?action=smart_search&op=';
  const label = type => type.replace(/^GB\/T \((AC|DC)\)$/, 'GB/T $1');
  const read = key => { try { return JSON.parse(localStorage.getItem(key)); } catch { return null; } };
  const save = (key, value) => { try { localStorage.setItem(key, JSON.stringify(value)); } catch {} };

  window.setupSmartSearch = function({map, platform, stationById, openStation, closeStation, marker, markers, distance, ready}) {
    const byId = id => document.getElementById(id);
    const dialog = byId('smartDialog');

    // An older page can load this script after the site files are updated.
    if (!byId('smartDescription')) {
      dialog.querySelector('header').insertAdjacentHTML('afterend',
        '<p id="smartDescription" class="smart-description-legacy">Ищет ближайшую станцию со свободным разъёмом. Выберите разъёмы, зарядные компании и радиус поиска.</p>');
      dialog.setAttribute('aria-describedby', 'smartDescription');
    }

    if (!byId('smartRadiusScale')) {
      const oldRadius = byId('smartRadius');
      const oldControl = oldRadius.closest('.smart-radius, label') || oldRadius;
      oldControl.insertAdjacentHTML('afterend', `
        <div class="smart-radius" id="smartRadiusSection" hidden>
          <div class="smart-radius-heading">
            <label for="smartRadius">Радиус поиска</label>
            <strong id="smartRadiusValue" aria-hidden="true"></strong>
          </div>
          <input type="range" id="smartRadius" min="0" max="0" step="1" disabled>
          <div id="smartRadiusScale" aria-hidden="true"></div>
        </div>`);
      oldControl.remove();
    }

    const status = byId('smartStatus');
    const start = byId('smartStart');
    const account = byId('smartAccount');
    const shareKey = 'bosh-share-v1';
    let share = read(shareKey) || {
      label:'Рассказать другу', title:'Bosh Charge', url:'https://tesla.bosh.kg/',
      message:'Bosh Charge — карта зарядных станций Кыргызстана. Найди свободный разъём или включи Радар, чтобы узнать, когда он освободится.',
      style:'auto', icon:'share', spacing:'normal'
    };
    let lastRequest = 0;
    let sending = false;
    async function refreshShare() {
      const id = ++lastRequest;
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 3000);
      try {
        const response = await platform.fetchData('/api/share.php', {cache:'no-store',signal:controller.signal});
        if (!response.ok) return;
        const data = await response.json();
        if (id !== lastRequest || !data?.label || !data.message || !data.url ||
            JSON.stringify(data) === JSON.stringify(share)) return;
        share = data;
        save(shareKey, data);
        for (const control of document.querySelectorAll('.smart-actions-row .app-share')) {
          window.BoshShare.paint(control, share);
        }
      } catch { /* Keep the last successful configuration while offline. */ }
      finally { clearTimeout(timer); }
    }

    async function shareApp(event) {
      const control = event.currentTarget;
      if (sending) return;
      sending = true;
      control.disabled = true;
      try {
        await refreshShare();
        const text = window.BoshShare.message(share);
        if (navigator.share) {
          try {
            await navigator.share({title:share.title, text});
            return;
          } catch (error) {
            if (error.name === 'AbortError') return;
          }
        }
        try {
          await navigator.clipboard.writeText(text);
        } catch {
          window.prompt('Скопируйте сообщение',text);
          return;
        }
        control.querySelector('span').textContent = 'Скопировано';
        clearTimeout(control.resetLabel);
        control.resetLabel = setTimeout(() => window.BoshShare.paint(control, share),2200);
      } finally { sending = false; control.disabled = false; }
    }

    const displays = [...document.querySelectorAll('.smart-search-display')];
    const preferencesKey = 'bosh-smart-criteria';
    const seenKey = 'bosh-smart-result';
    let settings, criteria, active, result, gps, circle, line, point, highlight, watch, busy, syncing;
    let skipped = read(seenKey);
    let latestTracked = read('bosh-smart-tracked');
    const form = byId('smartForm');
    const radiusInput = byId('smartRadius');
    const radiusValue = byId('smartRadiusValue');
    const radiusSection = byId('smartRadiusSection');
    const radiusScale = byId('smartRadiusScale');

    function updateRadius() {
      const step = Number(radiusInput.value);
      criteria.radius = settings.radii[step];
      const text = criteria.radius + ' км';
      radiusValue.textContent = text;
      radiusInput.setAttribute('aria-valuetext', text);
    }

    radiusInput.addEventListener('input', updateRadius);

    async function api(operation, body) {
      let response;
      try {
        response = await platform.fetchData(endpoint + operation, {
          cache:'no-store', method: body ? 'POST' : 'GET',
          ...(body && {headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})
        });
      } catch { throw new Error('Нет связи с Bosh Charge. Проверьте интернет и повторите попытку.'); }
      const data = await response.json().catch(() => { throw new Error('Сервис временно недоступен.'); });
      if (!response.ok) {
        const error = new Error(data.error || 'Сервис временно недоступен.');
        error.data = data;
        throw error;
      }
      return data;
    }

    function button(text, action, className = 'chip') {
      const control = document.createElement('button');
      control.type = 'button';
      control.className = className;
      control.textContent = text;
      control.onclick = action;
      return control;
    }

    function formatDistance(km) {
      return km < 1 ? Math.round(km * 1000) + ' м' : km.toLocaleString('ru-KG',{maximumFractionDigits:1}) + ' км';
    }

    function options(key, entries) {
      const container = byId(key === 'types' ? 'smartTypes' : 'smartOperators');
      const actions = container.querySelector('.smart-options-actions');
      const choices = container.querySelector('.smart-options');
      const controls = entries.map(([value, text]) => {
        const control = button(text, () => {
          criteria[key] = criteria[key].includes(value) ? criteria[key].filter(item => item !== value) : [...criteria[key],value];
          update();
        });
        if (key === 'operators') {
          control.classList.add('smart-operator');
          control.style.setProperty('--smart-operator', 'var(--network-' + value + ', currentColor)');
        }
        return control;
      });
      function update() {
        controls.forEach((control,index) => control.setAttribute('aria-pressed',String(criteria[key].includes(entries[index][0]))));
      }
      actions.replaceChildren(button('Все', () => { criteria[key] = entries.map(([value]) => value); update(); }),
        button('Сбросить', () => { criteria[key] = []; update(); }));
      choices.replaceChildren(...controls);
      update();
    }

    function loadForm(saved) {
      const stored = saved ?? read(preferencesKey);
      const prior = Array.isArray(stored?.types) && Array.isArray(stored?.operators) ? stored : null;
      const operators = Object.keys(settings.operators);
      const compatible = settings.vehicle.filter(type => settings.types.includes(type));
      criteria = {
        types: prior ? prior.types.filter(type => settings.types.includes(type)) : (compatible.length ? compatible : [...settings.types]),
        operators: prior ? prior.operators.filter(operator => operators.includes(operator)) : operators,
        radius: settings.radii.includes(prior?.radius) ? prior.radius : settings.radius
      };
      options('types', settings.types.map(type => [type,label(type)]));
      options('operators', Object.entries(settings.operators));
      const radii = settings.radii;
      radiusInput.max = radii.length - 1;
      radiusInput.value = radii.indexOf(criteria.radius);
      radiusInput.disabled = radii.length < 2;
      radiusScale.replaceChildren(...radii.map(km => {
        const tick = document.createElement('span');
        tick.textContent = km;
        return tick;
      }));
      updateRadius();
      radiusSection.hidden = false;
    }

    function setStatus(message, signIn = false) {
      status.textContent = message;
      account.hidden = !signIn;
    }

    async function openForm(prior, feedback = '', signIn = false) {
      if (!dialog.open) dialog.showModal();
      start.disabled = radiusInput.disabled = true;
      setStatus('Загружаем настройки…');
      try {
        settings = await api('state');
        active = settings.active;
        loadForm(prior);
        render();
        start.disabled = !settings.enabled;
        setStatus(settings.enabled ? feedback : 'Умный поиск временно отключён.',signIn);
      } catch (error) { setStatus(error.message); }
    }

    function locate() {
      return new Promise((resolve,reject) => {
        const error = new Error('Не удалось определить местоположение. Разрешите доступ к геолокации и повторите попытку.');
        if (!window.TeslaMapPlatform.geolocation) { reject(error); return; }
        window.TeslaMapPlatform.geolocation.getCurrentPosition(position => resolve({lat:position.coords.latitude,lng:position.coords.longitude}),
          () => reject(error),{timeout:12000,maximumAge:0,enableHighAccuracy:true});
      });
    }

    function clearLayers() {
      line?.unbindTooltip();
      for (const layer of [circle,line,point,highlight]) layer?.remove();
      circle = line = point = highlight = null;
      for (const item of markers().values()) item.setOpacity(1);
      watch?.();
      watch = undefined;
    }

    function drawResultLine() {
      if (!result || !gps) return;
      const coords = [[gps.lat,gps.lng],[result.station.lat,result.station.lng]];
      if (!line) line = L.polyline(coords,{color:'#159755',weight:4,dashArray:'9 7',interactive:false}).addTo(map);
      else line.setLatLngs(coords);
      const text = formatDistance(distance(gps,result.station)) + ' по прямой';
      if (!line.getTooltip()) line.bindTooltip(text,{permanent:true,direction:'center',className:'smart-distance'});
      else line.setTooltipContent(text);
      line.getTooltip().setLatLng(line.getCenter());
      const startPoint = coords[0];
      if (!point) point = L.circleMarker(startPoint,{radius:8,color:'#fff',fillColor:'#1686ed',fillOpacity:1,weight:3}).addTo(map);
      else point.setLatLng(startPoint);
    }

    function redraw() {
      if (!result) return;
      for (const item of markers().values()) item.setOpacity(0.30);
      if (!highlight) {
        const place = result.station;
        highlight = L.marker([place.lat,place.lng],{icon:marker(place),zIndexOffset:1000,title:place.name})
          .addTo(map).on('click',() => openStation(place));
        highlight.getElement()?.classList.add('smart-highlight');
      }
    }

    function updateMap() {
      clearLayers();
      if (result) {
        drawResultLine();
        redraw();
        watch = window.TeslaMapPlatform.watchLocation(position => {
          gps = {lat:position.coords.latitude,lng:position.coords.longitude};
          drawResultLine();
        },{maximumAge:10000});
      } else if (active) {
        const coords = [active.coords.lat,active.coords.lng];
        circle = L.circle(coords,{radius:active.criteria.radius*1000,color:'#159755',fillOpacity:0.11,weight:2,interactive:false}).addTo(map);
        point = L.circleMarker(coords,{radius:8,color:'#fff',fillColor:'#1686ed',fillOpacity:1,weight:3}).addTo(map);
      }
    }

    function render() {
      for (const display of displays) {
        if (settings?.enabled === false && !result && !active) { display.hidden = true; continue; }
        display.hidden = false;
        if (result) {
          const dismiss = button('Закрыть результат', dismissResult);
          const heading = document.createElement('strong');
          heading.textContent = result.available ? 'Свободная зарядка найдена' : 'Свободный разъём уже не подтверждён';
          const note = document.createElement('small');
          note.textContent = result.available ? 'Доступность может измениться по пути.' : 'Запустите поиск снова, чтобы проверить ближайшие станции.';
          if (!gps && !result.criteria.radarStations) note.textContent += ' Разрешите доступ к геолокации, чтобы увидеть расстояние.';
          display.replaceChildren(heading,note);
          if (!result.available) {
            if (result.criteria.radarStations) {
              const link = document.createElement('a');
              link.href = '/account.html#finikPilotService';
              link.textContent = 'Открыть радар';
              display.append(link);
            } else display.append(button('Возобновить поиск',() => openForm(result.criteria)));
          }
          display.append(dismiss);
        } else if (active) {
          const title = document.createElement('strong');
          title.className = 'smart-searching';
          title.innerHTML = radar + 'Ищем свободную зарядку';
          const summary = document.createElement('small');
          summary.textContent = active.criteria.types.map(label).join(', ') + ' · ' +
            active.criteria.operators.map(key => settings?.operators[key] ?? key).join(', ') + ' · ' + active.criteria.radius + ' км';
          const timer = document.createElement('span');
          timer.className = 'smart-timer';
          const progress = document.createElement('progress');
          const cancel = button('Отменить поиск',cancelSearch);
          display.replaceChildren(title,summary,timer,progress,cancel,button('Новый поиск',() => openForm()));
        } else {
          const open = button('',() => openForm(),'chip smart-launch');
          open.innerHTML = sparkles + 'Умный поиск';
          const invite = button('', shareApp, 'chip app-share');
          window.BoshShare.paint(invite, share);
          const row = document.createElement('div');
          row.className = 'smart-actions-row';
          row.append(open, invite);
          display.replaceChildren(row);
        }
      }
      tick();
    }

    function dismissResult() {
      if (!result) return;
      result = null;
      gps = null;
      closeStation();
      updateMap();
      render();
    }

    byId('closeStation').addEventListener('click',dismissResult);

    function tick() {
      if (!active || result) return;
      const remaining = Math.max(0,active.expires - Math.floor(Date.now()/1000));
      for (const display of displays) {
        display.querySelector('.smart-timer').textContent = Math.floor(remaining/60) + ':' + String(remaining%60).padStart(2,'0');
        const bar = display.querySelector('progress');
        bar.max = active.expires - active.started;
        bar.value = remaining;
        bar.setAttribute('aria-label','Оставшееся время поиска');
      }
      if (!remaining && !document.hidden) void sync();
    }

    async function cancelSearch() {
      if (!active || busy) return;
      busy = true;
      try {
        const state = settings ?? await api('state');
        const data = await api('cancel',{csrf:state.csrf,id:active.id});
        active = data.active;
        updateMap();
        render();
      } catch (error) { window.alert(error.message); }
      finally { busy = false; }
    }

    async function showResult(place, available, usedCriteria, coords) {
      result = {station:place,available,criteria:usedCriteria};
      gps = coords;
      if (dialog.open) dialog.close();
      openStation(place);
      updateMap();
      render();
      setTimeout(() => {
        if (result?.station !== place) return;
        map.invalidateSize();
        if (gps) map.fitBounds([[gps.lat,gps.lng],[place.lat,place.lng]],{padding:[75,100],maxZoom:16});
        else map.setView([place.lat,place.lng],15);
      },100);
    }

    async function openSaved(id) {
      const data = await api('result&id=' + encodeURIComponent(id));
      const place = data.station ?? stationById(data.result.stationId) ?? data.result.station;
      const coords = data.criteria.radarStations ? null : await locate().catch(() => null);
      skipped = id;
      save(seenKey,id);
      await showResult(place,data.available,data.criteria,coords);
    }

    async function sync() {
      if (busy || syncing) return;
      syncing = true;
      try {
        const url = new URL(location.href);
        const requested = url.searchParams.get('smart');
        if (settings?.signedIn === false && !requested) return;
        const data = await api('active');
        if (data.active?.id !== active?.id) {
          active = data.active;
          if (active) rememberActive();
          if (!result) updateMap();
          render();
        }
        if (requested && /^\d+$/.test(requested)) {
          url.searchParams.delete('smart');
          history.replaceState(null,'',url.pathname + url.search + url.hash);
          try { await openSaved(requested); }
          catch (error) { await openForm(null,error.message,true); }
        } else if (data.latest && data.latest !== skipped && !active && !result && !dialog.open) {
          if (latestTracked === data.latest) await openSaved(data.latest);
        }
      } catch { /* The status is refreshed when connectivity returns. */ }
      finally { syncing = false; }
    }

    function rememberActive() {
      latestTracked = active.id;
      save('bosh-smart-tracked',latestTracked);
    }

    form.addEventListener('submit',async event => {
      event.preventDefault();
      if (busy || !settings) return;
      if (!criteria.types.length || !criteria.operators.length) { setStatus('Выберите хотя бы один разъём и одну зарядную компанию.'); return; }
      busy = start.disabled = true;
      updateRadius();
      save(preferencesKey,criteria);
      setStatus('Определяем ваше местоположение…');
      try {
        const coords = await locate();
        if (active && !confirm('Заменить текущий умный поиск?')) { setStatus('Текущий поиск продолжается.'); return; }
        setStatus('Проверяем доступность станций…');
        const payload = {...criteria,...coords,csrf:settings.csrf,replace:active?.id};
        let found;
        try { found = await api('start',payload); }
        catch (error) {
          if (!error.data?.active) throw error;
          active = error.data.active;
          updateMap();
          render();
          if (!confirm('Уже идёт поиск на другом устройстве. Заменить его?')) { setStatus('Текущий поиск продолжается.'); return; }
          found = await api('start',{...payload,replace:active.id});
        }
        window.dispatchEvent(new Event('bosh:smart-search-started'));
        active = found.active;
        if (found.match) await showResult(found.match.station,true,criteria,coords);
        else if (active) {
          result = null;
          closeStation();
          rememberActive();
          dialog.close();
          updateMap();
          render();
        } else setStatus('Поблизости нет подтверждённых свободных разъёмов. Войдите, чтобы искать в фоне.',true);
      } catch (error) { setStatus(error.message); }
      finally { busy = start.disabled = false; }
    });

    render();
    void refreshShare();
    setInterval(() => { if (!document.hidden && !sending) void refreshShare(); },15000);
    document.addEventListener('visibilitychange',() => { if (!document.hidden && !sending) void refreshShare(); });
    ready.then(async () => {
      try {
        settings = await api('state');
        active = settings.active;
        if (active) rememberActive();
        updateMap();
        render();
      } catch {}
      void sync();
    });
    setInterval(tick,1000);
    setInterval(() => { if (!document.hidden) void sync(); },15000);
    document.addEventListener('visibilitychange',() => { if (!document.hidden) void sync(); });
    return {redraw,hasResult:id => result?.station.id === id};
  };
})();
