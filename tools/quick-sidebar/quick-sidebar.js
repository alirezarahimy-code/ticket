(() => {
  'use strict';
  const panel = document.getElementById('qs-panel');
  const launch = document.getElementById('qs-launch');
  if (!panel || !launch || typeof panel.showModal !== 'function') return;
  const search = panel.querySelector('input[type="search"]');
  const scroll = panel.querySelector('.qs-scroll');
  const close = panel.querySelector('.qs-close');
  const links = [...scroll.querySelectorAll('a[href]')];
  const groups = [...scroll.querySelectorAll('details')];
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
  if (score(match) >= 0) { match.setAttribute('aria-current','page'); const parent=match.closest('details'); if(parent) parent.open=true; }
  let savedGroups = null;
  function filter() {
    const q=norm(search.value);
    if (q && !savedGroups) savedGroups = groups.map(group=>group.open);
    for (const link of links) {
      const group=link.closest('details');
      const labels=link.textContent + (group ? ' '+group.querySelector('summary').textContent : '');
      link.closest('li').hidden=!!q && !norm(labels).includes(q);
    }
    groups.forEach((group,i)=>{
      const visible=[...group.querySelectorAll('a')].some(link=>!link.closest('li').hidden);
      group.closest('li').hidden=!visible;
      if (q) group.open=visible;
      else if(savedGroups) group.open=savedGroups[i];
    });
    if(!q) savedGroups=null;
    scroll.querySelector('.qs-empty').hidden=links.some(link=>!link.closest('li').hidden);
  }
  launch.hidden=false;
  launch.addEventListener('click',()=>{panel.hidden=false; panel.showModal(); close.focus();});
  close.addEventListener('click',()=>panel.close());
  panel.addEventListener('keydown',event=>{
    if(event.key==='Escape' && !event.isComposing) { event.preventDefault(); panel.close(); }
  });
  panel.addEventListener('close',()=>{panel.hidden=true; search.value=''; filter(); launch.focus();});
  panel.addEventListener('click',event=>{
    if(event.target!==panel) return;
    const box=panel.getBoundingClientRect();
    if(event.clientX<box.left || event.clientX>box.right || event.clientY<box.top || event.clientY>box.bottom) panel.close();
  });
  search.addEventListener('input',filter);
})();
