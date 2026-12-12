{
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const csrf = () => $('input[name="_csrf"]')?.value || '';

  // 経費：月を変えたら同じ画面のまま
  document.addEventListener('change', (e) => {
    if (e.target.id !== 'month') return;
    location.href = `${e.target.dataset.month}?m=${encodeURIComponent(e.target.value)}`;
  });

  // 右から開く枠（出力）
  let cur = null;
  let opener = null;
  const dr = () => $('#dr');
  const showDr = (frag, id) => {
    const d = dr();
    d.replaceChildren(frag);
    d.hidden = false; $('#bd').hidden = false;
    requestAnimationFrame(() => { d.classList.add('in'); $('#bd').classList.add('in'); });
    document.body.style.overflow = 'hidden';
    $('.x', d)?.focus();
    cur = id;
  };
  const closeDr = () => {
    const d = dr();
    if (!d) return;
    d.classList.remove('in'); $('#bd').classList.remove('in');
    d.hidden = true; $('#bd').hidden = true; cur = null;
    document.body.style.overflow = '';
    if (opener && document.contains(opener)) opener.focus();
  };
  const openTpl = (id) => {
    const t = document.getElementById(id);
    if (!t) return false;
    showDr(t.content.cloneNode(true), id);
    return true;
  };

  // 画面の下の知らせ（元に戻すつき）
  const toast = (msg, ok = true, undo = null) => {
    let t = $('#toast');
    if (!t) { t = document.createElement('div'); t.id = 'toast'; t.className = 'toast'; t.setAttribute('role', 'status'); document.body.append(t); }
    t.className = `toast ${ok ? 'ok' : 'error'}`;
    t.replaceChildren(Object.assign(document.createElement('span'), { textContent: msg }));
    if (undo) {
      const b = Object.assign(document.createElement('button'), { type: 'button', textContent: '元に戻す' });
      b.addEventListener('click', () => { b.disabled = true; undo(); });
      t.append(b);
    }
    t.hidden = false;
    clearTimeout(t._h);
    t._h = setTimeout(() => { t.hidden = true; }, undo ? 10000 : 6000);
  };
  const post = (url, fd) => {
    fd.set('_csrf', csrf());
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then((r) => r.json())
      .catch(() => ({ ok: false, msg: '処理できませんでした。画面を更新して再度お試しください' }));
  };

  if ($('#prep')) {
    const F = { tab: 'open', q: '', week: '', store: '' };
    const rows = () => $$('#list .row');
    const inScope = (r) => (!F.week || r.dataset.week === F.week) && (!F.store || r.dataset.store === F.store) && (!F.q || r.dataset.q.includes(F.q));
    const fileHit = (r) => F.file && ['ng', 'unsub'].includes(r.dataset.st) && r.dataset.files.split(' ').includes(F.file);

    const bar = () => {
      const on = $$('.pick:checked').filter((c) => !c.closest('.row').hidden);
      $('#rbar').hidden = on.length === 0;
      $('#rcount').textContent = `${on.length}件を選択中`;
      $('.cnt', $('#okBtn')).textContent = on.length || '';
      const all = $$('.pick').filter((c) => !c.closest('.row').hidden);
      const pa = $('#pickAll');
      if (pa) { pa.checked = all.length > 0 && all.every((c) => c.checked); pa.disabled = all.length === 0; }
    };
    const render = () => {
      for (const b of $$('button[data-tab]')) b.setAttribute('aria-selected', String(b.dataset.tab === F.tab));
      $('#prep').dataset.tab = F.tab;
      const k = { open: 0, done: 0 };
      let n = 0;
      for (const r of rows()) {
        const scope = inScope(r);
        if (scope) k[r.dataset.tab]++;
        const hit = F.file ? fileHit(r) : scope && r.dataset.tab === F.tab;
        r.hidden = !hit;
        if (!hit) { const c = $('.pick', r); if (c) c.checked = false; }
        if (hit) n++;
      }
      for (const g of $$('#list .gh')) g.hidden = !rows().some((r) => !r.hidden && r.dataset.week === g.dataset.week);
      for (const x of $$('[data-cnt]')) x.textContent = k[x.dataset.cnt] || '';
      $('#q').value = F.q; $('#fWeek').value = F.week; $('#fStore').value = F.store;
      const empty = $('#empty');
      empty.hidden = n > 0;
      empty.textContent = rows().length === 0 ? '当月の申請はありません。' : F.file ? '該当する行はありません。' : (F.tab === 'open' ? '承認前の行はありません。' : '承認済の行はありません。');
      $('.lh.l').hidden = n === 0;
      bar();
    };

    // 画面を移らずに一覧を新しくする（保存・承認のあと）
    const refresh = () => fetch(location.pathname + location.search, { credentials: 'same-origin' }).then((r) => r.text()).then((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const pg = doc.getElementById('pg');
      if (!pg) { location.reload(); return; }
      const y = window.scrollY;
      const x = $('.sheet')?.scrollLeft || 0;
      $('#pg').replaceWith(pg);
      render();
      window.scrollTo(0, y);
      if ($('.sheet')) $('.sheet').scrollLeft = x;
    });
    const done = (res) => {
      if (!res.ok) { toast(res.msg, false); return Promise.resolve(false); }
      const u = res.undo;
      toast(res.msg, true, u ? () => {
        const fd = new FormData();
        let url = '/prep/undo';
        if (u.list) { url = '/prep/ok'; fd.set('undo', '1'); fd.set('list', u.list); } else { fd.set('p', u.p); fd.set('id', u.id); }
        post(url, fd).then((r) => { toast(r.msg, r.ok); refresh(); });
      } : null);
      return refresh().then(() => true);
    };

    // 行の編集：数のセルがその場で入力欄になり、下に確認事項と追加の欄が出る
    let editing = null;
    const closeEdit = () => {
      if (!editing) return;
      const r = document.getElementById(editing);
      if (r) {
        r.classList.remove('editing');
        for (const c of $$('[data-f]', r)) c.textContent = c.dataset.shown ?? c.textContent;
        r.nextElementSibling?.classList.contains('ed') && r.nextElementSibling.remove();
      }
      editing = null;
    };
    const openEdit = (id) => {
      closeEdit();
      const r = document.getElementById(id);
      const t = document.getElementById(`e-${id}`);
      if (!r || !t) return;
      editing = id;
      r.classList.add('editing');
      if (!r.dataset.nopid) {
        for (const c of $$('[data-f]', r)) {
          c.dataset.shown = c.textContent;
          const i = Object.assign(document.createElement('input'), { name: c.dataset.f, value: c.dataset.v, inputMode: 'numeric', autocomplete: 'off' });
          i.setAttribute('aria-label', $$('.lh.l > span')[[...r.children].indexOf(c)]?.textContent || c.dataset.f);
          c.replaceChildren(i);
        }
      }
      const ed = t.content.firstElementChild.cloneNode(true);
      r.after(ed);
      ($('[data-f] input', r) || $('input:not([type=hidden]),select', ed))?.focus();
      ed.scrollIntoView({ block: 'nearest' });
    };
    const saveEdit = (btn) => {
      const r = document.getElementById(editing);
      const ed = r.nextElementSibling;
      const fd = new FormData($('.ed-in', ed));
      for (const i of $$('[data-f] input', r)) fd.set(i.name, i.value);
      fd.set('approve', '1');
      btn.disabled = true;
      post('/prep/save', fd).then((res) => {
        if (!res.ok || !res.approved) {
          btn.disabled = false;
          $('.ed-msg', ed).textContent = res.msg;
          $('.ed-msg', ed).className = `ed-msg ${res.ok ? 'warn' : 'error'}`;
          if (res.ok) { editing = null; refresh().then(() => openEdit(r.id)).then(() => { const m = $(`.ed[data-for="${r.id}"] .ed-msg`); if (m) { m.textContent = res.msg; m.className = 'ed-msg warn'; } }); }
          return;
        }
        editing = null;
        done(res);
      });
    };
    // 領収書の追加・削除のあとは一覧を取り直すので、入力中の値を戻す
    const keep = () => {
      const r = document.getElementById(editing);
      const ed = r?.nextElementSibling;
      const v = [];
      if (ed) for (const i of $$('.ed-in [name]', ed)) if (i.type !== 'hidden') v.push([i.name, i.type === 'radio' ? (i.checked ? i.value : null) : i.value]);
      const n = r ? $$('[data-f] input', r).map((i) => [i.name, i.value]) : [];
      return (id) => {
        const r2 = document.getElementById(id);
        const ed2 = r2?.nextElementSibling;
        if (!ed2) return;
        for (const [k, x] of v) {
          if (x === null) continue;
          for (const i of $$(`.ed-in [name="${k}"]`, ed2)) { if (i.type === 'radio') i.checked = i.value === x; else i.value = x; }
        }
        for (const [k, x] of n) { const i = $(`[data-f] input[name="${k}"]`, r2); if (i) i.value = x; }
      };
    };
    const receipt = (fd, btn) => {
      fd.set('js', '1');
      btn.disabled = true;
      const id = editing;
      const back = keep();
      post('/expenses/receipt', fd).then((res) => {
        btn.disabled = false;
        toast(res.msg, res.ok);
        if (res.ok) { editing = null; refresh().then(() => { openEdit(id); back(id); }); }
      });
    };

    document.addEventListener('input', (e) => {
      if (e.target.id === 'q') { F.q = e.target.value.trim().toLowerCase(); F.file = ''; render(); }
      if (e.target.closest('.row.editing [data-f]')) e.target.closest('.row').classList.add('dirty');
      if (e.target.closest('.c-due')) e.target.closest('.c-due').classList.add('dirty');
    });
    document.addEventListener('change', (e) => {
      const t = e.target;
      if (t.id === 'fWeek') { F.week = t.value; F.file = ''; render(); }
      if (t.id === 'fStore') { F.store = t.value; F.file = ''; render(); }
      if (t.classList.contains('pick')) bar();
      if (t.matches('.fpick input[type=file]')) { const l = t.closest('.fpick'); l.classList.toggle('on', t.files.length > 0); l.firstChild.textContent = t.files.length ? '画像 ✓' : '画像'; }
      if (t.id === 'pickAll') { for (const c of $$('.pick')) if (!c.closest('.row').hidden) c.checked = t.checked; bar(); }
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && cur) { closeDr(); return; }
      if (e.key === 'Escape' && editing) { closeEdit(); return; }
      if (e.key === 'Enter' && editing && e.target.matches('.row.editing input, .ed input:not([type=file])')) {
        e.preventDefault();
        const b = $(`.ed[data-for="${editing}"] [data-done]`);
        if (b && !b.disabled) saveEdit(b);
      }
    });
    document.addEventListener('click', (e) => {
      const t = e.target;
      let b;
      if ((b = t.closest('button[data-tab]'))) { F.tab = b.dataset.tab; F.file = ''; closeEdit(); render(); return; }
      if ((b = t.closest('[data-edit]'))) { if (editing === b.dataset.edit) closeEdit(); else openEdit(b.dataset.edit); return; }
      if (t.closest('[data-cancel]')) { closeEdit(); return; }
      if ((b = t.closest('[data-done]'))) { saveEdit(b); return; }
      if ((b = t.closest('[data-undo]'))) {
        const [p, id] = b.dataset.undo.split('|');
        const fd = new FormData(); fd.set('p', p); fd.set('id', id);
        b.disabled = true;
        post('/prep/undo', fd).then((res) => { toast(res.msg, res.ok); refresh(); });
        return;
      }
      if ((b = t.closest('[data-radd-open]'))) { const f = b.nextElementSibling; f.hidden = !f.hidden; if (!f.hidden) $('select', f)?.focus(); return; }
      if ((b = t.closest('[data-radd]'))) { receipt(new FormData(b.closest('form')), b); return; }
      if ((b = t.closest('[data-rdel]'))) {
        if (!confirm('この領収書（LINE 受領分）を削除しますか')) return;
        const ed = b.closest('.ed');
        const fd = new FormData($('.ed-add', ed));
        fd.set('delete', b.dataset.rdel);
        receipt(fd, b);
        return;
      }
      if ((b = t.closest('#okBtn'))) {
        const fd = new FormData();
        for (const c of $$('.pick:checked')) if (!c.closest('.row').hidden) fd.append('items[]', c.dataset.ok);
        b.disabled = true;
        post('/prep/ok', fd).then((res) => { b.disabled = false; done(res); });
        return;
      }
      if (t.closest('#selClr')) { $$('.pick:checked').forEach((c) => { c.checked = false; }); bar(); return; }
      if ((b = t.closest('.ostop'))) {
        F.file = F.file === b.dataset.file ? '' : b.dataset.file;
        closeDr(); render();
        $('#prep').scrollIntoView({ block: 'start', behavior: 'smooth' });
        return;
      }
      if ((b = t.closest('[data-tpl]'))) { opener = b.closest('#dr') ? opener : b; openTpl(b.dataset.tpl); return; }
      if ((b = t.closest('[data-sec]'))) { const d = document.getElementById(b.dataset.sec); if (d) { d.open = true; d.scrollIntoView({ block: 'start', behavior: 'smooth' }); } return; }
      if (t.closest('[data-close]') || t.closest('#bd')) closeDr();
    });

    render();
    const o = new URLSearchParams(location.search).get('out');
    if (o) {
      if (!(/^[a-z]{2}-[0-9a-f]{8}$/.test(o) && openTpl(`c-${o}`))) {
        openTpl('t-out');
        const d = o.length > 1 && document.getElementById(`o-${o}`);
        if (d) { d.open = true; d.scrollIntoView({ block: 'start' }); }
      }
      const u = new URL(location.href);
      u.searchParams.delete('out');
      history.replaceState(null, '', u.pathname + u.search);
    }
  }

  // 上の帯の「取込」：画面にファイルを落としても入る
  const imp = $('#imp');
  if (imp) {
    const fi = $('input[type=file]', imp);
    document.addEventListener('dragover', (e) => { if (e.dataTransfer?.types?.includes('Files')) { e.preventDefault(); document.body.classList.add('dropping'); } });
    document.addEventListener('dragleave', (e) => { if (!e.relatedTarget) document.body.classList.remove('dropping'); });
    document.addEventListener('drop', (e) => {
      document.body.classList.remove('dropping');
      if (!e.dataTransfer?.files?.length) return;
      e.preventDefault();
      fi.files = e.dataTransfer.files;
      imp.requestSubmit();
    });
    for (const a of $$('a[href="#imp"]')) a.addEventListener('click', (e) => { e.preventDefault(); fi.click(); });
  }

  // 上の帯の「LINE」：押すと Mac に取り込みを頼む。届くまで20秒おきに様子を見る
  const lask = $('#lask');
  if (lask) {
    const btn = $('button', lask);
    const show = (st) => {
      btn.className = `hbtn line ${st.st}`;
      btn.title = st.title || '';
      $('.w', btn).textContent = st.word;
      btn.disabled = st.st === 'wait';
    };
    let was = btn.classList.contains('wait');
    const watch = () => {
      fetch('/line/state', { credentials: 'same-origin' }).then((r) => r.json()).then((st) => {
        show(st);
        if (st.st === 'wait') { was = true; setTimeout(watch, 20000); return; }
        if (was && st.st === 'ok') {
          $('.w', btn).textContent = `${st.word}・受信済（押すと更新）`;
          btn.disabled = false;
          btn.dataset.reload = '1';
        }
      }).catch(() => setTimeout(watch, 60000));
    };
    lask.addEventListener('submit', (e) => {
      e.preventDefault();
      if (btn.dataset.reload) { location.reload(); return; }
      const fd = new FormData(lask);
      fd.append('js', '1');
      btn.disabled = true;
      fetch('/line/ask', { method: 'POST', body: fd, credentials: 'same-origin' }).then((r) => r.json()).then((st) => { show(st); was = true; setTimeout(watch, 20000); })
        .catch(() => { lask.submit(); });
    });
    for (const a of $$('a[href="#line"]')) a.addEventListener('click', (e) => { e.preventDefault(); lask.requestSubmit(); });
    if (was) setTimeout(watch, 20000);
  }
}
