const toggle = document.getElementById('bcToggle');
const menu = document.getElementById('bcMenu');
toggle.classList.add('bc-ready');
function setMenu(open) {
  toggle.setAttribute('aria-expanded', String(open));
  toggle.textContent = open ? 'Закрыть' : 'Меню';
}
toggle.addEventListener('click', () => setMenu(toggle.getAttribute('aria-expanded') !== 'true'));
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
    setMenu(false);
    toggle.focus();
  }
});
const active = menu.querySelector('[aria-current]');
if (active && active.offsetTop + active.offsetHeight > menu.clientHeight) {
  menu.scrollTop = active.offsetTop - menu.clientHeight / 2;
}
