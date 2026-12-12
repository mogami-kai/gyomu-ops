{
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const csrf = () => $('input[name="_csrf"]')?.value || '';

  // 経費：月を変えたら同じ画面のまま
  document.addEventListener('change', (e) => {
    if (e.target.id !== 'month') return;
    location.href = `${e.target.dataset.month}?m=${encodeURIComponent(e.target.value)}`;
  });
  // ブラウザの戻るで前の画面に戻ったとき、月の選択を一覧の月に合わせる（選んだ月のまま残らない）
  addEventListener('pageshow', () => {
    const s = $('#month');
    if (s) for (const o of s.options) if (o.defaultSelected) s.value = o.value;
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
    const F = { tab: 'open', q: '', cf: new Map(), sort: null };
    const rows = () => $$('#list .row');
    const mob = window.matchMedia('(max-width: 760px)');
    const esc = (v) => String(v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

    // 列の見出し：表計算のように、押すと並べ替えと値の絞り込み（店舗は地域 → 店）
    const ST_ORD = ['未提出', '不備', '承認推奨', '承認済', '提出済'];
    const AREA_ORD = ['関信越', '首都圏'];
    const heads = () => $$('#lhw .lh > span');
    const kindOf = (i) => $('.fh', heads()[i] || document.createElement('i'))?.dataset.k;
    const val = (r, i) => {
      const k = kindOf(i);
      if (k === 'store') return r.dataset.store;
      if (k === 'week') return r.dataset.week;
      const c = r.children[i];
      return c ? (c.dataset.shown ?? c.textContent).trim() : '';
    };
    const weekLabel = (w) => $(`#list .gh[data-week="${CSS.escape(w)}"] b`)?.textContent || w;
    const numOf = (v) => (v === '' ? null : Number(v.replace(/[^0-9.-]/g, '')));
    const cmp = (i, a, b) => {
      const k = kindOf(i);
      if (k === 'num') { const x = numOf(a); const y = numOf(b); return x === null ? (y === null ? 0 : 1) : y === null ? -1 : x - y; }
      if (k === 'st') return ST_ORD.indexOf(a) - ST_ORD.indexOf(b);
      if (k === 'week') return a < b ? -1 : a > b ? 1 : 0;
      return a.localeCompare(b, 'ja');
    };
    const passCols = (r, skip) => { for (const [i, set] of F.cf) if (i !== skip && !set.has(val(r, i))) return false; return true; };
    const inScope = (r) => (!F.q || r.dataset.q.includes(F.q)) && passCols(r, -1);
    // 並べ替えは週の中で。外すと元の順に戻す
    const applySort = () => {
      const list = $('#list');
      if (!list) return;
      rows().forEach((r, n) => { if (r.dataset.o === undefined) r.dataset.o = n; });
      const dir = F.sort?.dir === 'desc' ? -1 : 1;
      for (const g of $$('.gh', list)) {
        const rs = rows().filter((r) => r.dataset.week === g.dataset.week);
        const by = (a, b) => {
          if (!F.sort) return 0;
          const x = val(a, F.sort.i); const y = val(b, F.sort.i);
          if ((x === '') !== (y === '')) return x === '' ? 1 : -1;
          return cmp(F.sort.i, x, y) * dir;
        };
        rs.sort((a, b) => by(a, b) || a.dataset.o - b.dataset.o);
        g.after(...rs);
      }
      const ed = $('#list .ed');
      if (ed) document.getElementById(ed.dataset.for)?.after(ed);
    };

    let pop = null;
    const closePop = (focus = false) => {
      if (!pop) return;
      const { el, bd, btn } = pop;
      pop = null;
      el.remove(); bd?.remove();
      btn.setAttribute('aria-expanded', 'false');
      if (focus && document.contains(btn)) btn.focus({ preventScroll: true });
    };
    const openPop = (btn) => {
      closePop();
      const i = heads().indexOf(btn.parentElement);
      const k = btn.dataset.k;
      const name = btn.textContent.trim();
      const base = rows().filter((r) => r.dataset.tab === F.tab && (!F.q || r.dataset.q.includes(F.q)) && passCols(r, i));
      const cnt = new Map();
      for (const r of base) { const v = val(r, i); cnt.set(v, (cnt.get(v) || 0) + 1); }
      const cur = F.cf.get(i);
      const vals = [...cnt.keys()].sort((a, b) => cmp(i, a, b));
      const label = (v) => (k === 'week' ? weekLabel(v) : v === '' ? '（空白）' : v);
      const item = (v) => `<label class="fp-it"><input type="checkbox" value="${esc(v)}"${!cur || cur.has(v) ? ' checked' : ''}><span class="fp-v">${esc(label(v))}</span><span class="fp-n">${cnt.get(v)}</span></label>`;
      let list = vals.map(item).join('');
      if (k === 'store') {
        const areaOf = new Map(base.map((r) => [r.dataset.store, r.dataset.area || '']));
        const grp = new Map();
        for (const v of vals) { const a = areaOf.get(v); if (!grp.has(a)) grp.set(a, []); grp.get(a).push(v); }
        const ord = [...grp.keys()].sort((a, b) => ((AREA_ORD.indexOf(a) + 1) || 9) - ((AREA_ORD.indexOf(b) + 1) || 9) || a.localeCompare(b, 'ja'));
        list = ord.map((a) => `<div class="fp-grp"><div class="fp-gh"><label><input type="checkbox" data-g><span class="fp-v">${esc(a || '地域不明')}</span><span class="fp-n">${grp.get(a).length}店舗</span></label><button type="button" class="fp-tg" aria-expanded="true" aria-label="${esc(a || '地域不明')}の店舗を閉じる"></button></div><div class="fp-gl">${grp.get(a).map(item).join('')}</div></div>`).join('');
      }
      const now = F.sort?.i === i ? F.sort.dir : '';
      const [sa, sd] = k === 'num' ? ['小さい順', '大きい順'] : k === 'week' ? ['古い順', '新しい順'] : ['昇順', '降順'];
      const el = document.createElement('div');
      el.className = 'fpop';
      el.setAttribute('role', 'dialog');
      el.setAttribute('aria-label', `${name}の並べ替えと絞り込み`);
      el.innerHTML = `<div class="fp-h"><b>${esc(name)}</b><button type="button" class="fp-x" data-fcancel aria-label="閉じる">×</button></div>`
        + `<div class="fp-sort"><button type="button" data-sort="asc" aria-pressed="${now === 'asc'}">${sa}</button><button type="button" data-sort="desc" aria-pressed="${now === 'desc'}">${sd}</button></div>`
        + `<div class="fp-sub">値で絞り込み</div>${vals.length > 8 ? '<input type="search" class="fp-q" placeholder="検索" aria-label="値を検索">' : ''}`
        + '<div class="fp-tools"><button type="button" class="lk" data-fall>すべて選択</button><button type="button" class="lk" data-fnone>クリア</button><span class="fp-c"></span></div>'
        + `<div class="fp-list">${list || '<p class="fp-0">表示する値がありません</p>'}</div>`
        + '<div class="fp-b"><button type="button" class="sbtn" data-fcancel>キャンセル</button><button type="button" class="sbtn pri" data-fok>OK</button></div>';
      const sync = () => {
        for (const g of $$('.fp-grp', el)) {
          const cs = $$('.fp-gl input', g);
          const n = cs.filter((c) => c.checked).length;
          const gc = $('[data-g]', g);
          gc.checked = n === cs.length; gc.indeterminate = n > 0 && n < cs.length;
        }
        const all = $$('.fp-it input', el);
        const n = all.filter((c) => c.checked).length;
        $('.fp-c', el).textContent = `${n} / ${all.length}`;
        $('[data-fok]', el).disabled = all.length > 0 && n === 0;
      };
      const shown = () => $$('.fp-it', el).filter((l) => !l.hidden).map((l) => $('input', l));
      el.addEventListener('change', (e) => {
        const g = e.target.closest('[data-g]');
        if (g) for (const c of $$('.fp-gl input', g.closest('.fp-grp'))) if (!c.closest('.fp-it').hidden) c.checked = g.checked;
        sync();
      });
      el.addEventListener('input', (e) => {
        if (!e.target.classList.contains('fp-q')) return;
        const w = e.target.value.trim().toLowerCase();
        for (const l of $$('.fp-it', el)) l.hidden = w !== '' && !$('.fp-v', l).textContent.toLowerCase().includes(w);
        for (const g of $$('.fp-grp', el)) g.hidden = $$('.fp-it', g).every((l) => l.hidden);
      });
      el.addEventListener('click', (e) => {
        const t = e.target;
        let b;
        if ((b = t.closest('[data-sort]'))) {
          F.sort = now === b.dataset.sort ? null : { i, dir: b.dataset.sort };
          closePop(true); applySort(); render();
          return;
        }
        if (t.closest('[data-fall]')) { for (const c of shown()) c.checked = true; sync(); return; }
        if (t.closest('[data-fnone]')) { for (const c of shown()) c.checked = false; sync(); return; }
        if ((b = t.closest('.fp-tg'))) {
          const g = b.closest('.fp-grp');
          const open = g.classList.toggle('shut') === false;
          b.setAttribute('aria-expanded', String(open));
          b.setAttribute('aria-label', `${$('.fp-gh .fp-v', g).textContent}の店舗を${open ? '閉じる' : '開く'}`);
          return;
        }
        if (t.closest('[data-fcancel]')) { closePop(true); return; }
        if (t.closest('[data-fok]')) {
          const every = new Set(rows().map((r) => val(r, i)));
          const set = new Set([...every].filter((v) => !cnt.has(v) && (!cur || cur.has(v))));
          for (const c of $$('.fp-it input', el)) if (c.checked) set.add(c.value);
          if ([...every].every((v) => set.has(v))) F.cf.delete(i); else F.cf.set(i, set);
          F.file = '';
          closeEdit(); closePop(true); render();
        }
      });
      let bd = null;
      if (mob.matches) { bd = Object.assign(document.createElement('div'), { className: 'fpbd' }); document.body.append(bd); }
      document.body.append(el);
      const place = () => {
        if (mob.matches) { el.style.left = ''; el.style.top = ''; return; }
        const r = btn.getBoundingClientRect();
        el.style.left = `${Math.max(8, Math.min(r.left, window.innerWidth - el.offsetWidth - 8))}px`;
        el.style.top = `${Math.max(8, Math.min(r.bottom + 4, window.innerHeight - el.offsetHeight - 8))}px`;
      };
      pop = { el, bd, btn, place };
      btn.setAttribute('aria-expanded', 'true');
      sync(); place();
      ($('.fp-q', el) || $('[data-sort]', el)).focus({ preventScroll: true });
    };
    // 見出しは画面の上に残る。横に動かすと見出しと表が一緒に動く
    document.addEventListener('scroll', (e) => {
      const t = e.target;
      if (t.id === 'sbody' || t.id === 'lhw') {
        const o = document.getElementById(t.id === 'sbody' ? 'lhw' : 'sbody');
        if (o && Math.abs(o.scrollLeft - t.scrollLeft) > 0.5) o.scrollLeft = t.scrollLeft;
      }
      if (pop && !mob.matches && !(t.closest && t.closest('.fpop'))) pop.place();
    }, true);
    window.addEventListener('resize', () => pop?.place());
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
      if (F.sort) applySort();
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
      $('#q').value = F.q;
      heads().forEach((h, i) => { const b = $('.fh', h); if (b) { b.classList.toggle('on', F.cf.has(i)); b.dataset.sort = F.sort?.i === i ? F.sort.dir : ''; } });
      $('#fclr').hidden = F.cf.size === 0 && !F.sort && !F.file;
      const empty = $('#empty');
      empty.hidden = n > 0;
      empty.textContent = rows().length === 0 ? '当月の申請はありません。' : F.file || F.cf.size || F.q ? '該当する行はありません。' : (F.tab === 'open' ? '承認前の行はありません。' : '承認済の行はありません。');
      $('#lhw').hidden = rows().length === 0;
      bar();
    };

    // 画面を移らずに一覧を新しくする（保存・承認のあと）
    const refresh = () => fetch(location.pathname + location.search, { credentials: 'same-origin' }).then((r) => r.text()).then((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const pg = doc.getElementById('pg');
      if (!pg) { location.reload(); return; }
      const y = window.scrollY;
      const x = $('#sbody')?.scrollLeft || 0;
      closePop();
      $('#pg').replaceWith(pg);
      render();
      window.scrollTo(0, y);
      if ($('#sbody')) $('#sbody').scrollLeft = x;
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
      if (t.classList.contains('pick')) bar();
      if (t.matches('.fpick input[type=file]')) { const l = t.closest('.fpick'); l.classList.toggle('on', t.files.length > 0); l.firstChild.textContent = t.files.length ? '画像 ✓' : '画像'; }
      // 出力の枠（ひな形から作る）の中の「様式を登録」：選んだら送る（app.js は読み込み時にある物にしか付かない）
      if (t.matches('#dr input[type=file][data-submit]') && t.files.length) t.form.requestSubmit();
      if (t.id === 'pickAll') { for (const c of $$('.pick')) if (!c.closest('.row').hidden) c.checked = t.checked; bar(); }
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && pop) { closePop(true); return; }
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
      if (pop && !t.closest('.fpop')) { const same = t.closest('.fh') === pop.btn; closePop(); if (same || t.closest('.fpbd')) return; }
      if ((b = t.closest('.fh'))) { openPop(b); return; }
      if (t.closest('#fclr')) { F.cf.clear(); F.sort = null; F.file = ''; applySort(); render(); return; }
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
