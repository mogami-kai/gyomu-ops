const spNav = window.matchMedia('(max-width: 760px)');
if (spNav.matches) document.querySelectorAll('.grp.cur > .grp-h').forEach((h) => h.setAttribute('aria-expanded', 'true'));

document.addEventListener('click', (e) => {
  const navBtn = e.target.closest('.nav-btn');
  if (navBtn) {
    const nav = document.getElementById('site-nav');
    nav.classList.toggle('open');
    navBtn.setAttribute('aria-expanded', nav.classList.contains('open') ? 'true' : 'false');
    return;
  }
  const grp = e.target.closest('.grp-h');
  if (grp) {
    const g = grp.parentElement;
    if (spNav.matches) {
      const open = g.classList.contains('cur') ? !g.classList.toggle('shut') : g.classList.toggle('open');
      grp.setAttribute('aria-expanded', open ? 'true' : 'false');
      return;
    }
    document.querySelectorAll('.grp.open').forEach((x) => { if (x !== g) x.classList.remove('open'); });
    g.classList.toggle('open');
    return;
  }
  if (!e.target.closest('.grp')) document.querySelectorAll('.grp.open').forEach((x) => x.classList.remove('open'));

  const t = e.target.closest('[data-toggle]');
  if (t) {
    const row = document.getElementById(t.dataset.toggle);
    if (row) {
      row.hidden = !row.hidden;
      t.closest('tr')?.classList.toggle('open', !row.hidden);
      t.textContent = row.hidden ? '▼' : '▲';
      t.setAttribute('aria-expanded', row.hidden ? 'false' : 'true');
    }
    return;
  }
  const c = e.target.closest('[data-copy]');
  if (c) {
    const src = document.getElementById(c.dataset.copy);
    const text = src ? (src.value ?? src.textContent) : '';
    const done = () => {
      const old = c.textContent;
      c.textContent = 'コピーしました';
      setTimeout(() => { c.textContent = old; }, 1600);
    };
    (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject(new Error('no clipboard'))).then(done).catch(() => {
      if (src && src.select) { src.focus(); src.select(); }
      if (document.execCommand('copy')) done(); else c.textContent = '選んだ文を ⌘C でコピー';
    });
  }
});

document.addEventListener('submit', (e) => {
  const msg = e.submitter?.getAttribute('data-confirm') || e.target.getAttribute('data-confirm');
  if (msg && !window.confirm(msg)) { e.preventDefault(); return; }
  e.target.querySelectorAll('button').forEach((b) => { setTimeout(() => { b.disabled = true; }, 0); });
});

document.querySelectorAll('select[data-nav]').forEach((s) => {
  s.addEventListener('change', () => { location.href = s.dataset.nav + encodeURIComponent(s.value) + '#make'; });
});

const drop = document.querySelector('.drop');
if (drop) {
  const input = drop.querySelector('input[type=file]');
  ['dragenter', 'dragover'].forEach((t) => drop.addEventListener(t, (e) => { e.preventDefault(); drop.classList.add('over'); }));
  ['dragleave', 'drop'].forEach((t) => drop.addEventListener(t, (e) => { e.preventDefault(); drop.classList.remove('over'); }));
  drop.addEventListener('drop', (e) => {
    if (!input || !e.dataTransfer?.files?.length) return;
    input.files = e.dataTransfer.files;
    input.form.requestSubmit();
  });
  input?.addEventListener('change', () => { if (input.files.length) input.form.requestSubmit(); });
}

document.querySelectorAll('input[type=file][data-submit]').forEach((i) => {
  i.addEventListener('change', () => { if (i.files.length) i.form.requestSubmit(); });
});

document.querySelectorAll('.scroll').forEach((s) => {
  const t = s.querySelector('td.today, th.today') || s.querySelector('td .who')?.closest('td');
  const head = s.querySelector('tbody th');
  if (t && s.scrollWidth > s.clientWidth) s.scrollLeft = Math.max(0, t.offsetLeft - (head ? head.offsetWidth : 0));
});

{
  const tg = location.hash && document.getElementById(location.hash.slice(1))?.querySelector('[data-toggle]');
  if (tg && document.getElementById(tg.dataset.toggle)?.hidden) tg.click();
}
