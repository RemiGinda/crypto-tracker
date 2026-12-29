(function () {
  'use strict';
  const $ = s => document.querySelector(s), body = document.body;
  const sign = (s, c) => c === 'pln' ? s + '\u00a0zł' : (c === 'usd' ? '$' : '£') + s;
  const money = (n, c) => (n < 0 ? '−' : '') + sign(Math.abs(n).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 }), c);
  const toastBox = $('#toast'); let timer;
  const hideSoon = () => { clearTimeout(timer); timer = setTimeout(() => toastBox.classList.remove('on'), 8000); };
  const toast = m => { toastBox.textContent = m; toastBox.classList.add('on'); hideSoon(); };
  if (toastBox.classList.contains('on')) hideSoon();

  // ---- price updates: ask the server for one slice of work at a time until it's finished
  let busy = false, ticked = false; const button = $('#prices');
  const show = t => { if (button) { button.textContent = t; button.disabled = busy; } document.querySelectorAll('[data-sync]').forEach(b => { b.disabled = busy; }); };
  async function sync(kinds, quiet) {
    if (busy) return;
    busy = true; let error = '', left = 0;
    for (const kind of kinds) {
      show('Updating prices…');
      for (let i = 0, waits = 0; i < 400; i++) {
        let j;
        try {
          const r = await fetch('index.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ do: 'sync', kind, first: i ? '0' : '1', csrf: body.dataset.csrf }) });
          j = await r.json();
        } catch { error = 'Lost contact with the server. Is Apache still running?'; break; }
        if (j.error) error = j.error;
        if (j.left) left = j.left;
        if (j.done) break;
        show(j.msg);
        if (j.wait) {
          if (++waits > 40) { error = 'The price service is limiting requests. Try again in a few minutes.'; break; }
          show(j.msg + ' (waiting, free limit)'); await new Promise(f => setTimeout(f, j.wait * 1000));
        }
      }
      if (error) break;
    }
    busy = false; show('Update prices');
    if (error) { toast(error); return; }
    if (left && !quiet) sessionStorage.setItem('say', `${left} ${left === 1 ? 'value still needs' : 'values still need'} a price. You can type ${left === 1 ? 'it' : 'them'} in.`);
    // Don't throw away something being typed.
    if (quiet && document.activeElement && /INPUT|SELECT/.test(document.activeElement.tagName)) toast('Prices updated. Reload to see them.'); else { if (ticked || kinds.includes('live')) sessionStorage.setItem('fresh', '1'); location.reload(); }
  }
  const say = sessionStorage.getItem('say'); if (say) { sessionStorage.removeItem('say'); toast(say); }
  document.addEventListener('click', e => {
    const s = e.target.closest('[data-sync]'); if (s) { e.preventDefault(); sync(s.dataset.sync.split(',')); return; }
    if (e.target.id === 'print') window.print();
    const c = e.target.closest('[data-confirm]'); if (c && !c.dataset.sure) { e.preventDefault(); c.dataset.sure = 1; c.textContent = c.dataset.confirm; }
  });
  document.addEventListener('change', e => { if ('submit' in e.target.dataset) e.target.form.submit(); });

  // ---- private mode: the eye hides figures at once, then the choice is saved
  let redraw = () => {};
  const root = document.documentElement, isPrivate = () => root.hasAttribute('data-private');
  const setPrivate = on => {
    root.toggleAttribute('data-private', on);
    document.querySelectorAll('.eye').forEach(b => { b.setAttribute('aria-pressed', on); b.title = on ? 'Show amounts' : 'Hide amounts'; b.form.elements.on.value = on ? '0' : '1'; });
    redraw();
  };
  // Other open tabs follow, and so does a page the browser kept for the Back button.
  const tell = () => { if ($('.eye')) try { localStorage.setItem('private', isPrivate() ? '1' : '0'); } catch { /* storage is off */ } };
  let keeping = Promise.resolve();
  document.addEventListener('submit', e => {
    if (!e.target.querySelector('.eye')) return;
    e.preventDefault(); const on = !isPrivate(); setPrivate(on); tell();
    const mine = keeping = keeping.then(() => fetch('index.php', { method: 'POST', credentials: 'same-origin', keepalive: true, body: new URLSearchParams({ do: 'private', on: on ? '1' : '0', js: '1', csrf: body.dataset.csrf }) })).then(r => r.status === 204, () => false);
    mine.then(ok => { if (!ok && mine === keeping) toast(`Private mode is ${on ? 'on' : 'off'} here, but that couldn't be saved. Reload the page and try again.`); });
  });
  addEventListener('storage', e => { if (e.key === 'private' && e.newValue) setPrivate(e.newValue === '1'); });
  addEventListener('pageshow', e => { if (!e.persisted) return; try { const s = localStorage.getItem('private'); if (s) setPrivate(s === '1'); } catch { /* storage is off */ } });

  // ---- live prices: fetched each time a page opens, then put in place without a reload
  const setCcy = c => { $('.ticker').dataset.ccy = c; document.querySelectorAll('.ccy button').forEach(b => b.setAttribute('aria-pressed', b.dataset.ccy === c)); };
  // New prices keep the keyboard focus if it was on the switch, and the currency picked on this page if keep is given.
  const putTicker = (html, keep) => {
    const c = $('.ticker').dataset.ccy, had = document.activeElement.closest('.ccy button');
    $('.ticker').outerHTML = html; if (keep && $(`.ccy [data-ccy=${c}]:enabled`)) setCcy(c); if (had) $(`.ccy [data-ccy=${had.dataset.ccy}]`).focus();
  };
  document.addEventListener('click', e => {
    const b = e.target.closest('.ccy button'); if (!b) return;
    const c = b.dataset.ccy, was = $('.ticker').dataset.ccy; if (c === was) return;
    setCcy(c);
    // One at a time, so quick clicks are saved in the order they were made.
    const mine = saving = saving.then(() => fetch('index.php', { method: 'POST', credentials: 'same-origin', keepalive: true, body: new URLSearchParams({ do: 'ccy', ccy: c, csrf: body.dataset.csrf }) })).then(r => r.status === 204, () => false);
    mine.then(async ok => {
      if (mine !== saving) return; // a later click takes over
      if (ok && body.dataset.live !== 'page') return;
      if (ok && await refresh()) return;
      if (mine === saving) { setCcy($('#chart') ? $('#chart').dataset.ccy : was); toast('Couldn\'t switch the currency. Reload the page and try again.'); }
    });
  });
  // The overview is worked out on the server, so its header and amounts are always replaced together. Only the newest answer counts.
  let saving = Promise.resolve(), asked = 0;
  async function refresh() {
    const n = ++asked;
    try {
      await saving;
      const r = await fetch(location.href, { credentials: 'same-origin' }); if (!r.ok) return false;
      const d = new DOMParser().parseFromString(await r.text(), 'text/html'), t = d.querySelector('.ticker'), m = d.querySelector('main');
      if (n !== asked) return true;
      if (!t || !m) return false;
      const eye = document.activeElement.closest('main .eye');
      putTicker(t.outerHTML); $('main').replaceWith(m); chart(); setPrivate(isPrivate()); if (eye && $('main .eye')) $('main .eye').focus(); return true;
    } catch { return false; }
  }
  async function tick(tries) {
    let j;
    try {
      // first: 0, because only the history check may clear yesterday's unfinished prices
      const r = await fetch('index.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ do: 'sync', kind: 'live', first: '0', csrf: body.dataset.csrf }) });
      j = await r.json();
    } catch { return; }
    if (j.wait && tries) { setTimeout(() => tick(tries - 1), j.wait * 1000); return; }
    ticked = !!j.ticker;
    if (!j.ticker || busy) return; // the header keeps its last prices, with their time
    if (body.dataset.live !== 'page') { putTicker(j.ticker, true); return; }
    // The overview is built from the same prices, so replace both together.
    await refresh();
  }
  (async () => {
    const fresh = sessionStorage.getItem('fresh'); sessionStorage.removeItem('fresh');
    if ('live' in body.dataset && !fresh) await tick(2);
    if (body.dataset.auto) sync(body.dataset.auto.split(','), true);
  })();

  // ---- what if I sell
  const wf = $('#whatif');
  if (wf) {
    let t, seq = 0;
    const ask = () => { clearTimeout(t); t = setTimeout(async () => {
      const n = ++seq, q = new URLSearchParams(new FormData(wf)); q.set('page', 'whatif');
      const r = await fetch('index.php?' + q, { credentials: 'same-origin' }).catch(() => null);
      if (r && r.ok && n === seq) $('#answer').innerHTML = await r.text();
    }, 200); };
    wf.addEventListener('input', ask); wf.addEventListener('submit', e => { e.preventDefault(); ask(); });
  }

  // ---- import button on Transactions
  document.querySelectorAll('[data-upload]').forEach(i => i.addEventListener('change', () => { if (i.files[0]) i.form.submit(); }));

  // ---- file drop
  const drop = $('#drop');
  if (drop) {
    const input = drop.querySelector('input[type=file]');
    input.addEventListener('change', () => { if (input.files[0]) drop.submit(); });
    document.addEventListener('dragover', e => { e.preventDefault(); drop.classList.add('over'); });
    document.addEventListener('dragleave', () => drop.classList.remove('over'));
    document.addEventListener('drop', e => { e.preventDefault(); if (e.dataTransfer.files[0]) { input.files = e.dataTransfer.files; drop.submit(); } });
  }

  // ---- chart
  let rz; addEventListener('resize', () => { clearTimeout(rz); rz = setTimeout(() => redraw(), 150); });
  function chart() {
    const el = $('#chart'); redraw = () => {}; if (!el) return;
    const pts = JSON.parse(el.dataset.points).map(p => ({ d: p[0], v: p[1], c: p[2] })), n = pts.length, H = 260, T = 12, B = 26, X0 = 60, R = 8, ccy = el.dataset.ccy;
    let W, x, y;
    const draw = () => {
      W = Math.max(290, el.clientWidth);
      const max = Math.max(...pts.map(p => Math.max(p.v, p.c))) || 1, mag = 10 ** Math.floor(Math.log10(max / 4)), step = [1, 2, 2.5, 5, 10].map(k => k * mag).find(k => max / k <= 4.5), top = Math.ceil(max / step) * step, ticks = W < 600 ? 3 : 5;
      x = i => X0 + (W - R - X0) * i / (n - 1); y = v => T + (H - T - B) * (1 - v / top);
      const path = k => pts.map((p, i) => (i ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(p[k]).toFixed(1)).join('');
      let g = '';
      for (let v = 0; v <= top * 1.0001; v += step) g += `<line x1="${X0}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}" stroke="var(--line)"/><text x="${X0 - 8}" y="${y(v) + 4}" text-anchor="end">${isPrivate() ? '•••' : sign(v >= 1e6 ? +(v / 1e6).toFixed(2) + 'M' : v >= 1000 ? +(v / 1000).toFixed(1) + 'k' : +v.toFixed(2), ccy)}</text>`;
      for (let k = 0; k < ticks; k++) { const i = Math.round((n - 1) * k / (ticks - 1)); g += `<text x="${x(i)}" y="${H - 5}" text-anchor="${k === 0 ? 'start' : k === ticks - 1 ? 'end' : 'middle'}">${new Date(pts[i].d).toLocaleDateString('en-GB', { month: 'short', year: 'numeric' })}</text>`; }
      el.innerHTML = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Portfolio value over time against cost">${g}<path d="${path('v')}L${x(n - 1)} ${y(0)}L${x(0)} ${y(0)}Z" fill="var(--fill)"/><path d="${path('c')}" fill="none" stroke="var(--ink3)" stroke-width="2" stroke-dasharray="5 5"/><path d="${path('v')}" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linejoin="round"/><line id="cross" y1="${T}" y2="${H - B}" stroke="var(--ink3)" visibility="hidden"/><circle id="dot" r="4.5" fill="var(--accent)" stroke="var(--surface)" stroke-width="2" visibility="hidden"/></svg><div class="tip"></div>`;
    };
    draw(); redraw = draw;
    const hover = on => { $('#cross').setAttribute('visibility', on ? 'visible' : 'hidden'); $('#dot').setAttribute('visibility', on ? 'visible' : 'hidden'); el.querySelector('.tip').style.display = on ? 'block' : 'none'; };
    el.addEventListener('pointerleave', () => hover(false));
    el.addEventListener('pointermove', e => {
      hover(true);
      const b = el.getBoundingClientRect(), k = W / b.width, i = Math.max(0, Math.min(n - 1, Math.round(((e.clientX - b.left) * k - X0) / (W - R - X0) * (n - 1)))), p = pts[i], tip = el.querySelector('.tip'), px = x(i) / k;
      $('#cross').setAttribute('x1', x(i)); $('#cross').setAttribute('x2', x(i)); $('#dot').setAttribute('cx', x(i)); $('#dot').setAttribute('cy', y(p.v));
      tip.innerHTML = `<b>${new Date(p.d).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })}</b>` + (isPrivate() ? '' : `<br>Value ${money(p.v, ccy)}<br>Paid ${money(p.c, ccy)}`);
      tip.style.left = (px > b.width / 2 ? px - tip.offsetWidth - 12 : px + 12) + 'px'; tip.style.top = '10px';
    });
  }
  chart(); tell();
})();
