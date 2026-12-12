{
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const csrf = () => $('input[name="_csrf"]')?.value || '';
  const yen = (n) => '¥' + Number(n).toLocaleString('ja-JP');

  // 経費：月を変えたら同じ画面のまま（地域は持ち回る）
  $('#month')?.addEventListener('change', (e) => {
    const s = e.target;
    location.href = `${s.dataset.month}?m=${encodeURIComponent(s.value)}${s.dataset.area ? '&area=' + encodeURIComponent(s.dataset.area) : ''}`;
  });

  // 右から開く明細（経費の行・出力）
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
      const on = $$('.pick:checked');
      const n = new Set(on.map((c) => c.dataset.who)).size;
      $('#rbar').hidden = n === 0;
      $('#rcount').textContent = `${n}名を選択中`;
      for (const [id, k] of [['#okBtn', 'ok'], ['#remBtn', 'ask']]) {
        const c = on.filter((x) => x.dataset[k] !== undefined).length;
        $(id).disabled = c === 0;
        $('.cnt', $(id)).textContent = c || '';
      }
    };
    const render = () => {
      $('#lTravel').hidden = F.view !== 'travel';
      $('#lHotel').hidden = F.view !== 'hotel';
      for (const b of $$('button[data-view]', prep)) b.setAttribute('aria-selected', String(b.dataset.view === F.view));
      for (const b of $$('.chips button')) b.setAttribute('aria-pressed', String(b.dataset.st === F.st && !F.file));
      let n = 0;
      const k = { open: 0, unsub: 0, ok: 0, all: 0 };
      const pay = [0, 0, 0];
      for (const r of rows()) {
        const scope = inScope(r);
        const hit = scope && byOk(r) && (F.file ? fileOk(r) : match(r.dataset.st));
        r.hidden = !hit;
        if (hit) n++;
        if (scope && byOk(r)) {
          const st = r.dataset.st;
          k.all++;
          if (OPEN.includes(st)) k.open++;
          if (st === 'unsub') k.unsub++;
          if (st === 'ok' || st === 'done') k.ok++;
        }
        if (scope && r.dataset.pay) r.dataset.pay.split(',').forEach((v, i) => { pay[i] += Number(v); });
      }
      for (const g of $$('.gh', list())) g.hidden = !rows().some((r) => !r.hidden && r.dataset.week === g.dataset.week);
      for (const v of ['travel', 'hotel']) {
        const c = $$(`#${v === 'hotel' ? 'lHotel' : 'lTravel'} .row`).filter((r) => inScope(r) && want(r)).length;
        $(`[data-cnt="${v}"]`).textContent = c || '';
      }
      for (const x of $$('[data-n]', prep)) x.textContent = k[x.dataset.n] ? String(k[x.dataset.n]) : '';
      $('#fBy').value = F.by;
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
    // 出力（3つのファイル）の一覧と、ファイルごとの中身
    const openTpl = (id) => {
      const t = document.getElementById(id);
      if (!t) return false;
      showDr(t.content.cloneNode(true), id);
      return true;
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
      for (const c of $$('.pick:checked[data-ask]')) {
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
    $('#fBy').addEventListener('change', (e) => { F.by = e.target.value; if (F.by) { F.st = 'open'; F.file = ''; } render(); });
    $('#fWeek').addEventListener('change', (e) => { F.week = e.target.value; render(); });
    $('#fArea').addEventListener('change', (e) => {
      const u = new URL(location.href);
      if (e.target.value) u.searchParams.set('area', e.target.value); else u.searchParams.delete('area');
      location.href = u.pathname + u.search;
    });
    prep.addEventListener('change', (e) => { if (e.target.classList.contains('pick')) bar(); });
    $('#remBtn').addEventListener('click', openRemind);
    // まとめて確認済に（確認待ちの行だけ。画面の上の「元に戻す」で取り消せる）
    $('#okBtn').addEventListener('click', () => {
      const f = document.createElement('form');
      f.method = 'post'; f.action = '/prep/ok'; f.hidden = true;
      const add = (k, v) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; f.append(i); };
      add('_csrf', csrf()); add('view', F.view); add('farea', F.area);
      for (const c of $$('.pick:checked[data-ok]')) add('items[]', c.dataset.ok);
      document.body.append(f);
      $('#okBtn').disabled = true;
      f.submit();
    });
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
        closeDr();
        prep.scrollIntoView({ block: 'start', behavior: 'smooth' });
        return;
      }
      if ((b = t.closest('[data-tpl]'))) { opener = b.closest('#dr') ? opener : b; openTpl(b.dataset.tpl); return; }
      if ((b = t.closest('[data-sec]'))) { const d = document.getElementById(b.dataset.sec); if (d) { d.open = true; d.scrollIntoView({ block: 'start', behavior: 'smooth' }); } return; }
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
    const o = prep.dataset.out;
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

  // 上の帯の「取り込む」：画面にファイルを落としても入る。今日やることの「取り込む」も同じ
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
          $('.w', btn).textContent = `${st.word}・届いた（押すと画面を新しく）`;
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
