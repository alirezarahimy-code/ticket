(() => {
  'use strict';
  const panel = document.getElementById('qs-panel');
  if (!panel) return;
  const search = panel.querySelector('input[type="search"]');
  const scroll = panel.querySelector('.qs-scroll');
  const toggle = panel.querySelector('.qs-toggle');
  const links = [...scroll.querySelectorAll('a[href]')];
  const norm = value => value.toLowerCase().replace(/[يى]/g,'ی').replace(/ك/g,'ک').replace(/[\u200c\u200f]/g,'').replace(/\s+/g,' ').trim();
  const url = new URL(location.href);
  const path = x => x.pathname.replace(/\/$/,'/index.php');
  const routingKeys = ['page','view','workspace','agent_view','calendar'];
  const score = link => {
    const dst = new URL(link.href, location.href);
    if (dst.origin !== url.origin || path(dst) !== path(url) || (dst.hash && dst.hash !== url.hash)) return -1;
    if ([...dst.searchParams].some(([key,value]) => url.searchParams.get(key) !== value)) return -1;
    if (!dst.search && url.searchParams.has('page')) return -1;
    if (dst.search && routingKeys.some(key => url.searchParams.has(key) && !dst.searchParams.has(key))) return -1;
    return 1 + [...dst.searchParams].length;
  };
  const match = links.reduce((best,link) => score(link)>score(best) ? link : best, {href:'about:blank'});
  const groups = [...scroll.querySelectorAll('details')];
  if (score(match) >= 0) {
    match.setAttribute('aria-current','page');
    const group = match.closest('details');
    if (group) group.open = true;
  }
  let openBeforeSearch;
  const filter = () => {
    const q = norm(search.value);
    if (q && !openBeforeSearch) openBeforeSearch = groups.map(group => group.open);
    for (const link of links) {
      const summary = link.closest('details')?.querySelector('summary');
      link.closest('li').hidden = !norm(link.textContent).includes(q)
        && !norm(summary?.textContent ?? '').includes(q);
    }
    groups.forEach((group, i) => {
      const visible = [...group.querySelectorAll('a')].some(link => !link.closest('li').hidden);
      group.closest('li').hidden = !visible;
      if (q) group.open = visible;
      else if (openBeforeSearch) group.open = openBeforeSearch[i];
    });
    if (!q) openBeforeSearch = null;
    scroll.querySelector('.qs-empty').hidden = links.some(link => !link.closest('li').hidden);
  };
  const tooltip = document.getElementById('qs-tooltip');
  let tooltipOwner = null;
  const hideTooltip = () => { tooltip.hidden = true; tooltipOwner = null; };
  const showTooltip = item => {
    if (!document.body.classList.contains('qs-collapsed')) return;
    tooltip.textContent = item.textContent.trim();
    tooltip.hidden = false;
    const anchor = item.getBoundingClientRect();
    const edge = panel.getBoundingClientRect().left;
    const box = tooltip.getBoundingClientRect();
    tooltip.style.left = `${Math.max(4, edge - box.width - 6)}px`;
    tooltip.style.top = `${Math.max(4, Math.min(anchor.top + (anchor.height - box.height) / 2, innerHeight - box.height - 4))}px`;
    tooltipOwner = item;
  };
  for (const item of [...links.filter(link => !link.closest('details')), ...groups.map(group => group.querySelector('summary')), panel.querySelector('.qs-logout-link')].filter(Boolean)) {
    item.addEventListener('pointerenter', event => { if (event.pointerType !== 'touch') showTooltip(item); });
    item.addEventListener('pointerleave', () => { if (tooltipOwner === item && !item.matches(':focus-visible')) hideTooltip(); });
    item.addEventListener('focus', () => showTooltip(item));
    item.addEventListener('blur', () => { if (tooltipOwner === item) hideTooltip(); });
  }
  scroll.addEventListener('scroll', hideTooltip);
  window.addEventListener('resize', hideTooltip);
  const narrow = matchMedia('(max-width: 580px)');
  let saved;
  try { saved = sessionStorage.getItem('ticket-quick-sidebar-collapsed'); } catch (_) {}
  const setCollapsed = collapsed => {
    hideTooltip();
    document.body.classList.toggle('qs-collapsed', collapsed);
    toggle.setAttribute('aria-expanded', String(!collapsed));
    toggle.setAttribute('aria-label', collapsed ? 'باز کردن دسترسی سریع' : 'جمع کردن دسترسی سریع');
    toggle.firstElementChild.textContent = collapsed ? '<' : '>';
    if (collapsed) { search.value = ''; filter(); }
  };
  setCollapsed(saved == null ? narrow.matches : saved === 'true');
  const changeState = collapsed => {
    panel.classList.add('qs-motion');
    if (collapsed && panel.contains(document.activeElement)
        && document.activeElement.matches('input, .qs-submenu a')) toggle.focus({preventScroll:true});
    setCollapsed(collapsed);
    try { sessionStorage.setItem('ticket-quick-sidebar-collapsed', String(collapsed)); } catch (_) {}
  };
  toggle.addEventListener('click', () => changeState(toggle.getAttribute('aria-expanded') === 'true'));
  for (const group of groups) {
    group.querySelector('summary').addEventListener('click', event => {
      if (!document.body.classList.contains('qs-collapsed')) return;
      event.preventDefault();
      changeState(false);
      group.open = true;
    });
  }
  window.addEventListener('scroll', event => {
    if (!panel.contains(event.target) && toggle.getAttribute('aria-expanded') === 'true') changeState(true);
  }, {capture:true, passive:true});
  search.addEventListener('input', filter);
})();
