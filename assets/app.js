(function () {
  'use strict';
  const $ = s => document.querySelector(s), body = document.body;
  const sign = (s, c) => c === 'pln' ? s + '\u00a0zł' : (c === 'usd' ? '$' : '£') + s;
  const money = (n, c) => (n < 0 ? '−' : '') + sign(Math.abs(n).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 }), c);
  const toastBox = $('#toast'); let timer;
  const hideSoon = () => { clearTimeout(timer); timer = setTimeout(() => toastBox.classList.remove('on'), 8000); };
  const toast = (m, stay) => { toastBox.textContent = m; toastBox.classList.add('on'); hideSoon(); if (stay) clearTimeout(timer); };
  if (toastBox.classList.contains('on')) hideSoon();

  // ---- price updates: ask the server for one slice of work at a time until it's finished
  let busy = false, ticked = false; const button = $('#prices');
  // The button is only an icon: it spins while busy, shows a tick when done, and turns red with a dot after a failure. Its tooltip has the words.
  // It stays enabled while busy, so it keeps the keyboard focus. sync() ignores a second press.
  const show = (t, state = '') => {
    if (button) { button.title = t; button.dataset.state = state; button.setAttribute('aria-busy', busy); button.setAttribute('aria-label', state === 'bad' ? 'Update prices. The last try failed' : 'Update prices'); }
    document.querySelectorAll('[data-sync]').forEach(b => { if (b !== button) b.disabled = busy; });
  };
  async function sync(kinds, quiet) {
    if (busy) { if (!quiet && button) toast(button.title); return; }
    busy = true; let error = '', left = 0;
    // Someone who pressed the button also gets the progress in words. Updates that start by themselves stay quiet.
    const step = t => { show(t, 'busy'); if (!quiet) toast(t, true); };
    for (const kind of kinds) {
      step('Updating prices…');
      for (let i = 0, waits = 0; i < 400; i++) {
        let j;
        try {
          const r = await fetch('index.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ do: 'sync', kind, first: i ? '0' : '1', csrf: body.dataset.csrf }) });
          j = await r.json();
        } catch { error = 'Lost contact with the server. Is Apache still running?'; break; }
        if (j.error) error = j.error;
        if (j.left) left = j.left;
        if (j.done) break;
        step(j.msg);
        if (j.wait) {
          if (++waits > 40) { error = 'The price service is limiting requests. Try again in a few minutes.'; break; }
          step(j.msg + ' (waiting, free limit)'); await new Promise(f => setTimeout(f, j.wait * 1000));
        }
      }
      if (error) break;
    }
    busy = false;
    if (error) { show('Prices not updated. Press to try again', 'bad'); toast(error); return; }
    show('Update prices');
    while (dragging) await new Promise(f => setTimeout(f, 150)); // a reload would cut off a drag on the chart
    if (left && !quiet) sessionStorage.setItem('say', `${left} ${left === 1 ? 'value still needs' : 'values still need'} a price. You can type ${left === 1 ? 'it' : 'them'} in.`);
    if (!quiet) sessionStorage.setItem('updated', '1');
    // Don't throw away something being typed.
    if (quiet && document.activeElement && /INPUT|SELECT/.test(document.activeElement.tagName)) toast('Prices updated. Reload to see them.'); else { if (ticked || kinds.includes('live')) sessionStorage.setItem('fresh', '1'); location.reload(); }
  }
  const say = sessionStorage.getItem('say'), updated = sessionStorage.getItem('updated'); sessionStorage.removeItem('say'); sessionStorage.removeItem('updated');
  if (updated) { show('Prices updated', 'ok'); setTimeout(() => { if (button && button.dataset.state === 'ok') show('Update prices'); }, 4000); }
  if (say || updated) toast(say || 'Prices updated.');
  document.addEventListener('click', e => {
    const s = e.target.closest('[data-sync]'); if (s) { e.preventDefault(); sync(s.dataset.sync.split(',')); return; }
    if (e.target.id === 'print') window.print();
    // The Self Assessment report: all of it, or only the workings to attach. The title becomes the PDF's file name.
    const p = e.target.closest('[data-print]');
    if (p) {
      if (isPrivate()) { toast('Private mode is hiding the amounts. Press the eye to show them, then print.'); return; }
      const was = document.title; document.title = p.dataset.title; body.classList.toggle('only-workings', p.dataset.print === 'workings');
      addEventListener('afterprint', () => { document.title = was; body.classList.remove('only-workings'); }, { once: true });
      window.print();
    }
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
  const tell = first => { if ($('.eye') && !(first && root.hasAttribute('data-reveal'))) try { localStorage.setItem('private', isPrivate() ? '1' : '0'); } catch { /* storage is off */ } };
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
      if (!t || !m) return false;
      while (dragging) await new Promise(f => setTimeout(f, 150)); // don't swap the chart under a finger
      if (n !== asked) return true;
      const eye = document.activeElement.closest('main .eye'), on = document.activeElement.closest('[data-grip],[data-span]'), again = on && (on.dataset.grip ? `[data-grip=${on.dataset.grip}]` : `[data-span="${on.dataset.span}"]`);
      putTicker(t.outerHTML); $('main').replaceWith(m); chart(); setPrivate(isPrivate()); if (eye && $('main .eye')) $('main .eye').focus(); if (again && $(again)) $(again).focus({ preventScroll: true }); return true;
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
  // The period is kept as days, so it survives new prices and reloads: [first day, last day], with null for an end that isn't fixed, or one of the buttons.
  let period = 'All', dragging = false;
  try { const p = JSON.parse(sessionStorage.getItem('period')); if (typeof p === 'string' || (Array.isArray(p) && p.length === 2)) period = p; } catch { /* start with everything */ }
  function chart() {
    const el = $('#chart'); redraw = () => {}; if (!el) return;
    const data = JSON.parse(el.dataset.days), V = data.v, C = data.c, last = V.length - 1, H = 260, T = 12, B = 26, X0 = 60, R = 8, MIN = Math.min(7, last), ccy = el.dataset.ccy;
    const t0 = Date.parse(data.from), day = i => new Date(t0 + i * 864e5), iso = i => day(i).toISOString().slice(0, 10), idx = s => Math.round((Date.parse(s) - t0) / 864e5);
    const date = (i, o) => day(i).toLocaleDateString('en-GB', { timeZone: 'UTC', ...o }), full = i => date(i, { day: 'numeric', month: 'short', year: 'numeric' });
    // For performance, coins with no price that day count at what they cost.
    const flow = new Map(data.f), W0 = V.slice(); data.u.forEach(([i, u]) => { W0[i] += u; });
    const strip = $('#strip'), win = strip.querySelector('.win'), grip = { a: strip.querySelector('.grip.a'), b: strip.querySelector('.grip.b') };
    const back = months => { const d = day(last), n = d.getUTCDate(); d.setUTCDate(1); d.setUTCMonth(d.getUTCMonth() - months); d.setUTCDate(Math.min(n, new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0)).getUTCDate())); return Math.max(0, Math.round((d - t0) / 864e5)); };
    const spans = { '1M': () => back(1), '3M': () => back(3), '1Y': () => back(12), All: () => 0 };
    let a = 0, b = last, W, x, y, pts;
    const read = () => {
      if (typeof period === 'string') { a = (spans[period] || spans.All)(); b = last; }
      else { a = period[0] === null ? 0 : idx(period[0]); b = period[1] === null ? last : idx(period[1]); }
      if (!(a >= 0)) a = 0; if (!(b <= last)) b = last; if (b - a < MIN) { a = Math.max(0, Math.min(a, last - MIN)); b = a + MIN; }
    };
    const pick = p => { period = p; try { sessionStorage.setItem('period', JSON.stringify(p)); } catch { /* storage is off */ } read(); draw(); };
    const pickDays = (i, j) => pick(i <= 0 && j >= last ? 'All' : [i <= 0 ? null : iso(i), j >= last ? null : iso(j)]);

    const perf = () => {
      let net = 0, base = W0[a];
      flow.forEach((f, i) => { if (i > a && i <= b) { net += f; base += f * (b - i) / (b - a); } });
      const gain = W0[b] - W0[a] - net, pc = base > 1 ? gain / base * 100 : null, tone = gain > 0.004 ? 'good' : gain < -0.004 ? 'bad' : '';
      const pv = s => `<span class="pv"><span>${s}</span></span>`, plus = n => (n > 0.004 ? '+' : '') + money(Math.abs(n) < 0.005 ? 0 : n, ccy);
      // Which way money went is a figure too, so private mode gets a neutral label.
      const label = isPrivate() ? 'Money in or out' : net < -0.004 ? 'Money taken out' : 'Money added';
      $('#dates').textContent = `${full(a)} to ${full(b)}`;
      $('#perf').innerHTML = `<div><dt>At the start</dt><dd>${pv(money(V[a], ccy))}</dd></div><div><dt>${label}</dt><dd>${pv(money(Math.abs(net) < 0.005 ? 0 : Math.abs(net), ccy))}</dd></div>`
        + `<div><dt>Performance</dt><dd class="${isPrivate() ? '' : tone}">${pv(plus(gain) + (pc === null ? '' : ` <small title="Compared with the average amount invested over the period">${(pc > 0 ? '+' : pc < 0 ? '−' : '') + Math.abs(pc).toLocaleString('en-GB', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%</small>`))}</dd></div>`
        + `<div><dt>${b === last ? 'Now' : 'At the end'}</dt><dd>${pv(money(V[b], ccy))}</dd></div>`;
    };
    const draw = () => {
      W = Math.max(290, el.clientWidth);
      // Every day for up to about a year. Longer periods skip days evenly, always the same ones, so the line doesn't wobble while dragging.
      const n = b - a, gap = Math.max(1, Math.ceil(n / 400)); pts = [a];
      for (let i = b - Math.floor((b - a - 1) / gap) * gap; i <= b; i++) if (i > a && ((last - i) % gap === 0 || i === b)) pts.push(i);
      const hi = Math.max(...pts.map(i => V[i])), lo = Math.min(...pts.map(i => V[i])), cHi = Math.max(...pts.map(i => C[i])), cLo = Math.min(...pts.map(i => C[i])), room = (hi - lo) * 0.8;
      let min = lo, max = hi;
      // Zoomed in, the scale fits the value. The cost line stays in view when it's close enough not to flatten it.
      if (n === last || lo < hi * 0.4) { min = 0; max = Math.max(hi, cHi); } else { if (cLo >= lo - room) min = Math.min(lo, cLo); if (cHi <= hi + room) max = Math.max(hi, cHi); }
      if (!(max > min)) { min = 0; max = max || 1; }
      const mag = 10 ** Math.floor(Math.log10((max - min) / 4)), step = [1, 2, 2.5, 5, 10].map(k => k * mag).find(k => (max - min) / k <= 4.5), bottom = Math.floor(min / step + 1e-9) * step, top = Math.ceil(max / step - 1e-9) * step, ticks = W < 600 ? 3 : 5;
      $('#off').textContent = cHi < bottom ? ' (below this view)' : cLo > top ? ' (above this view)' : '';
      x = i => X0 + (W - R - X0) * (i - a) / n; y = v => T + (H - T - B) * (1 - (v - bottom) / (top - bottom));
      const path = k => pts.map((i, j) => (j ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(k[i]).toFixed(1)).join('');
      const short = v => { const [d, s] = v >= 1e6 ? [1e6, 'M'] : v >= 1000 ? [1000, 'k'] : [1, '']; return sign((v / d).toLocaleString('en-GB', { maximumFractionDigits: Math.max(0, Math.min(4, Math.ceil(-Math.log10(step / d) + 0.99))) }) + s, ccy); };
      const when = n < 200 ? { day: 'numeric', month: 'short' } : { month: 'short', year: 'numeric' };
      let g = '';
      for (let k = 0, v = bottom; v <= top + step / 2; v = bottom + ++k * step) g += `<line x1="${X0}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}" stroke="var(--line)"/><text x="${X0 - 8}" y="${y(v) + 4}" text-anchor="end">${isPrivate() ? '•••' : short(v)}</text>`;
      for (let k = 0; k < ticks; k++) { const i = a + Math.round(n * k / (ticks - 1)); g += `<text x="${x(i)}" y="${H - 5}" text-anchor="${k === 0 ? 'start' : k === ticks - 1 ? 'end' : 'middle'}">${date(i, when)}</text>`; }
      // The shading means "from nothing up", so it's only there when the scale starts at 0.
      el.innerHTML = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Portfolio value against cost, ${full(a)} to ${full(b)}"><defs><clipPath id="plot"><rect x="${X0}" y="${T - 2}" width="${W - R - X0 + 2}" height="${H - T - B + 4}"/></clipPath></defs>${g}<g clip-path="url(#plot)">${bottom === 0 ? `<path d="${path(V)}L${x(b)} ${y(0)}L${x(a)} ${y(0)}Z" fill="var(--fill)"/>` : ''}<path d="${path(C)}" fill="none" stroke="var(--ink3)" stroke-width="2" stroke-dasharray="5 5"/><path d="${path(V)}" fill="none" stroke="var(--accent)" stroke-width="2" stroke-linejoin="round"/></g><line id="cross" y1="${T}" y2="${H - B}" stroke="var(--ink3)" visibility="hidden"/><circle id="dot" r="4.5" fill="var(--accent)" stroke="var(--surface)" stroke-width="2" visibility="hidden"/></svg><div class="tip"></div>`;
      const pcx = i => i / last * 100;
      win.style.left = pcx(a) + '%'; win.style.width = pcx(b) - pcx(a) + '%'; win.classList.toggle('all', n === last);
      // The handles sit outside the period, with room between them to grab a narrow one.
      const w = strip.clientWidth * n / last, spare = Math.max(0, (14 - w) / 2); strip.style.setProperty('--spare', spare + 'px');
      Object.entries(grip).forEach(([k, h]) => {
        const i = k === 'a' ? a : b; h.style.left = pcx(i) + '%';
        h.setAttribute('aria-valuemin', k === 'a' ? 0 : a + MIN); h.setAttribute('aria-valuemax', k === 'a' ? b - MIN : last); h.setAttribute('aria-valuenow', i); h.setAttribute('aria-valuetext', full(i));
      });
      document.querySelectorAll('[data-span]').forEach(q => q.setAttribute('aria-pressed', q.dataset.span === period));
      perf();
    };

    // The strip: the whole history, always from 0.
    const S = 300, sMax = Math.max(...V) || 1, line = Array.from({ length: S + 1 }, (_, k) => { const i = Math.round(last * k / S); return `${k ? 'L' : 'M'}${i} ${(40 - 36 * V[i] / sMax).toFixed(2)}`; }).join('');
    const sv = strip.querySelector('svg'); sv.setAttribute('viewBox', `0 0 ${last} 40`);
    sv.innerHTML = `<path d="${line}L${last} 40L0 40Z" fill="var(--fill)"/><path d="${line}" fill="none" stroke="var(--accent)" stroke-width="1.5" vector-effect="non-scaling-stroke"/>`;
    read(); draw(); redraw = draw;

    const dayAt = e => { const r = strip.getBoundingClientRect(); return (e.clientX - r.left) / r.width * last; };
    strip.addEventListener('pointerdown', e => {
      if (e.button || !e.isPrimary) return;
      const g = e.target.closest('.grip'), move = !g && e.target.closest('.win') && b - a < last, from = dayAt(e), a0 = a, b0 = b, x0 = e.clientX;
      if (g) g.focus({ preventScroll: true });
      e.preventDefault(); strip.setPointerCapture(e.pointerId); dragging = true; let on = false;
      const step = m => {
        // A tap or a shaky click isn't a drag.
        if (!on && Math.abs(m.clientX - x0) < 4) return;
        on = true; const to = dayAt(m), by = Math.round(to - from);
        if (g) g.dataset.grip === 'a' ? pickDays(Math.max(0, Math.min(b - MIN, a0 + by)), b) : pickDays(a, Math.min(last, Math.max(a + MIN, b0 + by)));
        else if (move) { const s = Math.max(-a0, Math.min(last - b0, by)); pickDays(a0 + s, b0 + s); }
        else {
          const p = Math.max(0, Math.min(last, Math.round(from))), q = Math.max(0, Math.min(last, Math.round(to)));
          let i = Math.min(p, q), j = Math.max(p, q); if (j - i < MIN) { if (q < p) i = Math.max(0, j - MIN); else i = Math.min(i, last - MIN); j = Math.max(j, i + MIN); }
          pickDays(i, j);
        }
      };
      const stop = () => { dragging = false; strip.removeEventListener('pointermove', step); ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(t => strip.removeEventListener(t, stop)); };
      strip.addEventListener('pointermove', step); ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(t => strip.addEventListener(t, stop));
    });
    strip.addEventListener('keydown', e => {
      const g = e.target.closest('.grip'); if (!g || e.ctrlKey || e.metaKey || e.altKey) return;
      const s = e.shiftKey ? 30 : 1, by = { ArrowLeft: -s, ArrowDown: -s, ArrowRight: s, ArrowUp: s, PageDown: -30, PageUp: 30, Home: -last, End: last }[e.key]; if (!by) return;
      e.preventDefault();
      g.dataset.grip === 'a' ? pickDays(Math.max(0, Math.min(b - MIN, a + by)), b) : pickDays(a, Math.min(last, Math.max(a + MIN, b + by)));
    });
    document.querySelectorAll('[data-span]').forEach(q => q.addEventListener('click', () => pick(q.dataset.span)));

    const hover = on => { $('#cross').setAttribute('visibility', on ? 'visible' : 'hidden'); $('#dot').setAttribute('visibility', on ? 'visible' : 'hidden'); el.querySelector('.tip').style.display = on ? 'block' : 'none'; };
    el.addEventListener('pointerleave', () => hover(false));
    el.addEventListener('pointermove', e => {
      hover(true);
      const r = el.getBoundingClientRect(), k = W / r.width, at = a + ((e.clientX - r.left) * k - X0) / (W - R - X0) * (b - a), i = pts.reduce((m, p) => Math.abs(p - at) < Math.abs(m - at) ? p : m, pts[0]), tip = el.querySelector('.tip'), px = x(i) / k;
      $('#cross').setAttribute('x1', x(i)); $('#cross').setAttribute('x2', x(i)); $('#dot').setAttribute('cx', x(i)); $('#dot').setAttribute('cy', y(V[i]));
      tip.innerHTML = `<b>${full(i)}</b>` + (isPrivate() ? '' : `<br>Value ${money(V[i], ccy)}<br>Paid ${money(C[i], ccy)}`);
      tip.style.left = (px > r.width / 2 ? px - tip.offsetWidth - 12 : px + 12) + 'px'; tip.style.top = '10px';
    });
  }
  chart(); tell(true);
})();
