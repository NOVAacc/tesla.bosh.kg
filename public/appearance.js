// Parser-blocking in the head. Never wait for the map, auth or network data.
(() => {
  const system = matchMedia('(prefers-color-scheme: dark)');
  let preference;
  function apply() {
    const dark = preference === 'dark' || (preference !== 'light' && system.matches);
    const root = document.documentElement;
    root.dataset.theme = dark ? 'dark' : 'light';
    root.style.colorScheme = root.dataset.theme;
    const button = document.getElementById('themeToggle');
    if (button) button.textContent = dark ? '☀' : '☾';
    document.querySelectorAll('meta[name="theme-color"]').forEach(meta => {
      meta.content = dark ? '#171717' : '#fafafa';
    });
  }
  function restore() {
    try { preference = localStorage.getItem('tesla-theme'); } catch {}
    apply();
  }
  restore();
  system.addEventListener('change', apply);
  window.addEventListener('pageshow', event => { if (event.persisted) restore(); });
  window.addEventListener('storage', event => {
    if (!event.key || event.key === 'tesla-theme') restore();
  });
  document.addEventListener('DOMContentLoaded', () => {
    apply();
    document.getElementById('themeToggle')?.addEventListener('click', () => {
      preference = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
      try { localStorage.setItem('tesla-theme', preference); } catch {}
      apply();
    });
  });
})();
