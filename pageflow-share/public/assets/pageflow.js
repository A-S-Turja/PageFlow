(() => {
  const themeButton = document.querySelector('.pf-theme-toggle');
  const setTheme = theme => {
    document.documentElement.dataset.theme = theme;
    document.documentElement.style.colorScheme = theme;
    const dark = theme === 'dark';
    themeButton?.setAttribute('aria-pressed', dark ? 'true' : 'false');
    themeButton?.setAttribute('aria-label', dark ? 'Switch to light mode' : 'Switch to dark mode');
  };

  setTheme(document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light');

  themeButton?.addEventListener('click', () => {
    const theme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    setTheme(theme);
    try {
      localStorage.setItem('pageflow-theme', theme);
    } catch (_) {}
  });

  const header = document.querySelector('[data-pageflow-header]');
  const button = header?.querySelector('.pf-menu-button');
  const panel = header?.querySelector('.pf-header-panel');

  const closeMenu = () => {
    if (!header || !button) return;
    header.classList.remove('is-menu-open');
    button.setAttribute('aria-expanded', 'false');
  };

  button?.addEventListener('click', () => {
    const open = header.classList.toggle('is-menu-open');
    button.setAttribute('aria-expanded', open ? 'true' : 'false');
  });

  panel?.addEventListener('click', event => {
    if (event.target.closest('a')) closeMenu();
  });

  document.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
      closeMenu();
      button?.focus();
    }
  });

  const media = window.matchMedia('(min-width: 821px)');
  media.addEventListener?.('change', event => {
    if (event.matches) closeMenu();
  });

  document.querySelectorAll('table').forEach(table => {
    if (table.parentElement?.classList.contains('table-wrap')) return;
    const wrapper = document.createElement('div');
    wrapper.className = 'table-wrap';
    wrapper.tabIndex = 0;
    wrapper.setAttribute('role', 'region');
    wrapper.setAttribute('aria-label', table.getAttribute('aria-label') || 'Scrollable data table');
    table.parentNode?.insertBefore(wrapper, table);
    wrapper.appendChild(table);
  });

  document.querySelectorAll('a[target="_blank"]').forEach(link => {
    const rel = new Set((link.getAttribute('rel') || '').split(/\s+/).filter(Boolean));
    rel.add('noopener');
    rel.add('noreferrer');
    link.setAttribute('rel', [...rel].join(' '));
  });
})();
