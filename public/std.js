{
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const csrf = () => $('input[name="_csrf"]')?.value || '';
  const yen = (n) => '¥' + Number(n).toLocaleString('ja-JP');

  // 提出管理：月を変えたら同じタブのまま（地域は持ち回る）
  $('#month')?.addEventListener('change', (e) => {
    const s = e.target;
    location.href = `${s.dataset.month}?m=${encodeURIComponent(s.value)}${s.dataset.area ? '&area=' + encodeURIComponent(s.dataset.area) : ''}`;
  });

  // 右から開く明細（提出前整理・提出ファイル）
  let cur = null;
  let opener = null;
  const dr = $('#dr');
  const showDr = (frag, id) => {
    dr.replaceChildren(frag);
    for (const v of $$('input[name="view"]', dr)) v.value = $('#prep')?.dataset.view || '';
    for (const v of $$('input[name="farea"]', dr)) v.value = $('#prep')?.dataset.area || '';
    dr.hidden = false; $('#bd').hidden = false;
    requestAnimationFrame(() => { dr.classList.add('in'); $('#bd').classList.add('in'); });
    document.body.style.overflow = 'hidden';
    $('.x', dr)?.focus();
    cur = id;
  };
  const closeDr = () => {
    if (!dr) return;
    dr.classList.remove('in'); $('#bd').classList.remove('in');
    dr.hidden = true; $('#bd').hidden = true; cur = null;
    document.body.style.overflow = '';
    if (/^#d[0-9a-f]{10}$/.test(location.hash)) history.replaceState(null, '', location.pathname + location.search);
    if (opener && document.contains(opener)) opener.focus();
  };

  // クリップボードが使えない画面では、選んでコピーする方法に切り替える
  const copyText = (ta) => (navigator.clipboard ? navigator.clipboard.writeText(ta.value) : Promise.reject(new Error('no clipboard'))).catch(() => {
    ta.focus(); ta.select();
    if (!document.execCommand('copy')) throw new Error('copy');
  });
  const remember = (items) => {
    if (!items.length) return Promise.resolve(null);
    const fd = new FormData();
    fd.append('_csrf', csrf());
    for (const it of items) fd.append('items[]', it);
    return fetch('/prep/remind', { method: 'POST', body: fd, credentials: 'same-origin' }).then((r) => r.json()).catch(() => null);
  };

  const prep = $('#prep');
  if (prep) {
    const st0 = new URLSearchParams(location.search).get('st');
    const F = { q: '', week: 'all', st: ['open', 'unsub', 'ok', 'all'].includes(st0) ? st0 : 'open', by: '', file: '', view: prep.dataset.view, area: prep.dataset.area || '' };
    const OPEN = ['ng', 'chk', 'unsub'];
    const list = () => $(F.view === 'hotel' ? '#lHotel' : '#lTravel');
    const rows = () => $$('.row', list());
    const inScope = (r) => (!F.area || r.dataset.area === F.area) && (F.week === 'all' || r.dataset.week === F.week) && (!F.q || r.dataset.q.includes(F.q));
    const match = (st) => F.st === 'all' || (F.st === 'open' ? OPEN.includes(st) : F.st === 'ok' ? st === 'ok' || st === 'done' : st === F.st);
    const byOk = (r) => !F.by || r.dataset.by === F.by || r.dataset.by === 'both';
    const fileOk = (r) => r.dataset.block === '1' && r.dataset.files.split(' ').includes(F.file);
    const want = (r) => byOk(r) && (F.file ? fileOk(r) : OPEN.includes(r.dataset.st));

    // 催促：選んだ行から、自社あて1つ・パートナー会社ごとに1つの文
    const bar = () => {
      const n = new Set($$('.pick:checked').map((c) => c.dataset.who)).size;
      $('#rbar').hidden = n === 0;
      $('#rcount').textContent = `${n}名を選択中`;
    };
    const render = () => {
      $('#lTravel').hidden = F.view !== 'travel';
      $('#lHotel').hidden = F.view !== 'hotel';
      for (const b of $$('button[data-view]', prep)) b.setAttribute('aria-selected', String(b.dataset.view === F.view));
      for (const b of $$('.chips button')) b.setAttribute('aria-pressed', String(b.dataset.st === F.st && !F.file));
      for (const b of $$('.ostop')) b.setAttribute('aria-pressed', String(b.dataset.file === F.file));
      let n = 0;
      const people = new Set(); const open = new Set(); const by = { self: new Set(), office: new Set() };
      const pay = [0, 0, 0];
      for (const r of rows()) {
        const scope = inScope(r);
        const hit = scope && byOk(r) && (F.file ? fileOk(r) : match(r.dataset.st));
        r.hidden = !hit;
        if (hit) n++;
        if (scope) {
          people.add(r.dataset.who);
          if (OPEN.includes(r.dataset.st)) open.add(r.dataset.who);
          for (const k of ['self', 'office']) if (r.dataset.by === k || r.dataset.by === 'both') by[k].add(r.dataset.who);
          if (r.dataset.pay) r.dataset.pay.split(',').forEach((v, i) => { pay[i] += Number(v); });
        }
      }
      for (const g of $$('.gh', list())) g.hidden = !rows().some((r) => !r.hidden && r.dataset.week === g.dataset.week);
      for (const v of ['travel', 'hotel']) {
        const c = $$(`#${v === 'hotel' ? 'lHotel' : 'lTravel'} .row`).filter((r) => inScope(r) && want(r)).length;
        $(`[data-cnt="${v}"]`).textContent = c || '';
      }
      const w = $('#wstat');
      w.replaceChildren(`対象者 ${people.size}名・要対応 ${open.size}名（`);
      [['self', '本人に聞く'], ['office', '事務が入れる']].forEach(([k, t], i) => {
        const b = document.createElement('button');
        b.type = 'button'; b.className = 'byf'; b.dataset.by = k; b.setAttribute('aria-pressed', String(F.by === k));
        b.textContent = `${t} ${by[k].size}名`;
        w.append(...(i ? ['・', b] : [b]));
      });
      w.append(`）・確認済 ${people.size - open.size}名`);
      const p = $('#payer');
      p.hidden = F.view !== 'hotel';
      $('[data-pay="all"]', p).textContent = yen(pay[0] + pay[1] + pay[2]);
      pay.forEach((v, i) => { $(`[data-pay="${i}"]`, p).textContent = yen(v); });
      const empty = $('#empty');
      empty.hidden = n > 0;
      empty.textContent = rows().length === 0 ? (F.view === 'hotel' ? 'この月に泊まった申請はありません。' : 'この月の申請はまだありません。') : F.file ? 'このファイルを止めている行は、もう一方のタブにあります。' : (F.st === 'open' && !F.by ? '要対応はありません。' : '該当する行はありません。');
      $('.lh.l').hidden = n === 0;
      bar();
    };
    const setView = (v) => {
      F.view = v; prep.dataset.view = v;
      const u = new URL(location.href);
      if (v === 'hotel') u.searchParams.set('v', 'hotel'); else u.searchParams.delete('v');
      history.replaceState(null, '', u.pathname + u.search + (cur ? `#${cur}` : ''));
      render();
    };

    // 次の要対応：いま見ている一覧の順で、開いた行の次
    const nextOpen = (from) => {
      const ids = rows().filter(inScope).filter((r) => OPEN.includes(r.dataset.st)).map((r) => r.dataset.id);
      const all = rows().map((r) => r.dataset.id);
      const at = all.indexOf(from);
      return ids.find((id) => all.indexOf(id) > at && id !== from) || ids.find((id) => id !== from) || null;
    };
    const fill = (id) => {
      const t = document.getElementById(`t-${id}`);
      if (!t) return false;
      showDr(t.content.cloneNode(true), id);
      const nx = $('[data-next]', dr);
      if (nx && !nextOpen(id)) { nx.disabled = true; nx.textContent = '要対応はありません'; }
      if (location.hash !== `#${id}`) history.replaceState(null, '', `${location.pathname}${location.search}#${id}`);
      return true;
    };

    const markReminded = (items, at) => {
      for (const it of items) {
        const [who, period, kind] = it.split('|');
        const r = $$(`${kind === 'hotel' ? '#lHotel' : '#lTravel'} .row`).find((x) => x.dataset.who === who && x.dataset.week === period);
        const s = r && $('.rem', r);
        if (s) s.textContent = at;
      }
    };
    // 催促の記録は「送った」を押したときだけ残す（コピーしただけでは送ったか分からない）
    const sentBtn = (after, items) => {
      if (after.nextElementSibling && after.nextElementSibling.dataset.sent !== undefined) return;
      const s = document.createElement('button');
      s.type = 'button'; s.className = 'sbtn sm pri'; s.dataset.sent = ''; s.textContent = 'LINE に送った';
      s.addEventListener('click', () => {
        s.disabled = true;
        remember(items).then((res) => {
          if (res && res.at) { markReminded(items, res.at); s.textContent = `催促の記録を残した（${res.at}）`; } else { s.disabled = false; s.textContent = '記録できなかった。もう一度押す'; }
        });
      });
      after.after(s);
    };
    const compose = () => {
      const groups = new Map();
      for (const c of $$('.pick:checked')) {
        const key = c.dataset.co || '';
        if (!groups.has(key)) groups.set(key, { travel: [], hotel: [], items: [], labels: new Set() });
        const g = groups.get(key);
        g[c.dataset.kind].push(`・${c.dataset.name.replace(/[ 　]+/g, '　')}さん　${c.dataset.ask}`);
        g.items.push(`${c.dataset.who}|${c.dataset.period}|${c.dataset.kind}|${c.dataset.pid}`);
        g.labels.add(c.dataset.plabel);
      }
      const out = [];
      for (const [co, g] of groups) {
        const head = `${[...g.labels].join('・')}の交通費・宿泊費について、下記の提出・訂正が必要です。`;
        const body = [g.travel.length ? `【交通費】\n${g.travel.join('\n')}` : '', g.hotel.length ? `【宿泊費】\n${g.hotel.join('\n')}` : ''].filter(Boolean).join('\n');
        const text = co
          ? `お世話になっております。TRENDLINKS です。\n${head}\n\n${body}\n\nご本人へお伝えいただけますでしょうか。よろしくお願いいたします。`
          : `お疲れ様です。\n${head}\n\n${body}\n\nフォームから送ってください。よろしくお願いします。`;
        out.push({ to: co ? `${co} あて` : '自社スタッフあて', text, items: g.items });
      }
      return out;
    };
    const openRemind = () => {
      const frag = $('#t-remind').content.cloneNode(true);
      const body = $('#remBody', frag);
      compose().forEach((g, i) => {
        const sec = document.createElement('section');
        sec.className = 'sec';
        const h = document.createElement('h3'); h.textContent = g.to;
        const ta = document.createElement('textarea'); ta.id = `rem-${i}`; ta.rows = Math.min(14, g.text.split('\n').length + 1); ta.value = g.text;
        const b = document.createElement('button'); b.type = 'button'; b.className = 'sbtn pri'; b.textContent = 'コピー';
        b.addEventListener('click', () => {
          copyText(ta).then(() => { b.textContent = 'コピーしました'; sentBtn(b, g.items); })
            .catch(() => { ta.select(); b.textContent = '選んだ文を ⌘C でコピー'; sentBtn(b, g.items); });
        });
        const btns = document.createElement('div'); btns.className = 'btns'; btns.append(b);
        sec.append(h, ta, btns);
        body.append(sec);
      });
      opener = $('#remBtn');
      showDr(frag, 'remind');
    };

    $('#q').addEventListener('input', (e) => { F.q = e.target.value.trim().toLowerCase(); render(); });
    $('#fWeek').addEventListener('change', (e) => { F.week = e.target.value; render(); });
    $('#fArea').addEventListener('change', (e) => {
      const u = new URL(location.href);
      if (e.target.value) u.searchParams.set('area', e.target.value); else u.searchParams.delete('area');
      location.href = u.pathname + u.search;
    });
    prep.addEventListener('change', (e) => { if (e.target.classList.contains('pick')) bar(); });
    $('#remBtn').addEventListener('click', openRemind);
    $('#remClr').addEventListener('click', () => { $$('.pick:checked').forEach((c) => { c.checked = false; }); bar(); });

    document.addEventListener('click', (e) => {
      const t = e.target;
      let b;
      if ((b = t.closest('button[data-view]'))) { setView(b.dataset.view); return; }
      if ((b = t.closest('.chips button'))) { F.st = b.dataset.st; F.by = ''; F.file = ''; render(); return; }
      if ((b = t.closest('.ostop'))) {
        F.file = F.file === b.dataset.file ? '' : b.dataset.file;
        F.st = 'open'; F.by = '';
        const hits = (v) => $$(`#${v === 'hotel' ? 'lHotel' : 'lTravel'} .row`).filter((r) => fileOk(r)).length;
        if (F.file && !hits(F.view) && hits(F.view === 'hotel' ? 'travel' : 'hotel')) { setView(F.view === 'hotel' ? 'travel' : 'hotel'); } else { render(); }
        prep.scrollIntoView({ block: 'start', behavior: 'smooth' });
        return;
      }
      if ((b = t.closest('.byf'))) { F.by = F.by === b.dataset.by ? '' : b.dataset.by; if (F.by) F.st = 'open'; render(); return; }
      if ((b = t.closest('[data-open]'))) { opener = b; fill(b.dataset.open); return; }
      if (t.closest('[data-next]')) { const x = nextOpen(cur); if (x) fill(x); return; }
      if (t.closest('[data-close]') || t.closest('#bd')) { closeDr(); return; }
      if ((b = t.closest('[data-remind]'))) sentBtn(b, [b.dataset.remind]);
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && cur) closeDr(); });

    const route = () => {
      const h = location.hash.slice(1);
      if (/^next-d[0-9a-f]{10}$/.test(h)) {
        const x = nextOpen(h.slice(5));
        history.replaceState(null, '', location.pathname + location.search);
        if (x) fill(x);
        return;
      }
      if (/^d[0-9a-f]{10}$/.test(h)) fill(h);
    };
    window.addEventListener('hashchange', route);
    render();
    route();
  }

  // 提出ファイル：作る前の確認を右に開く
  if ($('#filesPage')) {
    document.addEventListener('click', (e) => {
      const t = e.target;
      let b;
      if ((b = t.closest('[data-confirm-open]'))) {
        const tp = document.getElementById(`c-${b.dataset.confirmOpen}`);
        if (tp) { opener = b; showDr(tp.content.cloneNode(true), b.dataset.confirmOpen); }
        return;
      }
      if (t.closest('[data-close]') || t.closest('#bd')) closeDr();
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && cur) closeDr(); });
  }
}
