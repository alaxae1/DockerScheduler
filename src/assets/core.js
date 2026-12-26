/* Docker Scheduler — rdzeń UI. JS służy wyłącznie do interfejsu; cała logika harmonogramu jest w PHP. */
(function () {
  'use strict';
  const DS = (window.DS = window.DS || {});
  /* Shadow DOM: pełna izolacja stylów od webGUI Unraid (jego globalne reguły dla button/input/select nie mają tu wstępu). */
  const host = document.getElementById('ds-host');
  const shadow = host.attachShadow({ mode: 'open' });
  const root = document.createElement('div');
  root.id = 'ds-root';
  const link = document.createElement('link');
  link.rel = 'stylesheet'; link.href = host.dataset.css;
  root.style.visibility = 'hidden';                       // bez migania niestylowanej treści
  const reveal = () => { root.style.visibility = ''; };
  link.onload = reveal; link.onerror = reveal; setTimeout(reveal, 3000);
  shadow.appendChild(link); shadow.appendChild(root);
  DS.root = root; DS.host = host; DS.shadow = shadow;

  /* ---------- i18n: kluczem jest tekst polski; dodatkowy język = obiekt {pl: tłumaczenie} w window.DS_LANG ---------- */
  DS.t = (s, vars) => {
    let out = (window.DS_LANG && window.DS_LANG[s]) || s;
    if (vars) for (const k in vars) out = out.split('{' + k + '}').join(String(vars[k]));
    return out;
  };
  const t = DS.t;

  /* ---------- DOM (zawsze textContent — brak wstrzykiwania HTML z danych) ---------- */
  DS.h = function h(tag, attrs, ...kids) {
    const el = document.createElement(tag);
    for (const k in attrs || {}) {
      const v = attrs[k];
      if (v == null || v === false) continue;
      if (k === 'class') el.className = v;
      else if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2), v);
      else if (k === 'for') el.htmlFor = v;
      else if (k === 'style') el.setAttribute('style', v);
      else if (k in el && typeof v !== 'object' && !k.startsWith('aria') && k !== 'list') el[k] = v;
      else el.setAttribute(k, v === true ? '' : v);
    }
    const add = (c) => {
      if (c == null || c === false) return;
      if (Array.isArray(c)) c.forEach(add);
      else el.appendChild(c.nodeType ? c : document.createTextNode(String(c)));
    };
    kids.forEach(add);
    return el;
  };
  const h = DS.h;
  /** Dodaje dzieci, pomijając null/false (Node.append(null) wstawiłoby tekst „null”). */
  DS.put = (p, ...kids) => { kids.flat(Infinity).forEach((c) => { if (c != null && c !== false) p.appendChild(c.nodeType ? c : document.createTextNode(String(c))); }); return p; };
  DS.fill = (p, ...kids) => { p.replaceChildren(); return DS.put(p, ...kids); };
  /** Warstwa dla modali i toastów — ma klasę .dsx, więc dziedziczy te same style co #ds-root (odporne na CSS Unraid). */
  let layer;
  DS.layer = () => { if (!layer) { layer = h('div', { class: 'dsx', id: 'ds-layer' }); layer.dataset.accent = DS.prefs.accent; layer.dataset.theme = DS.prefs.theme; shadow.appendChild(layer); } return layer; };
  root.classList.add('dsx');

  /** Ikona Lucide (zaufany, wbudowany zestaw). */
  DS.ic = (name, size = 18) => {
    const s = h('span', { class: 'ds-ic', 'aria-hidden': 'true' });
    const inner = (window.DS_ICONS || {})[name] || '';
    s.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + inner + '</svg>';
    return s;
  };
  const ic = DS.ic;

  DS.btn = (label, icon, opts = {}) =>
    h('button', { type: 'button', class: 'ds-btn ' + (opts.cls || '') + (opts.busy ? ' ds-working' : ''), title: opts.title || label, 'aria-label': opts.title || label, onclick: opts.onclick, disabled: opts.disabled, 'aria-busy': opts.busy ? 'true' : null },
      opts.busy ? h('span', { class: 'ds-spinner', 'aria-hidden': 'true' }) : icon ? ic(icon, opts.size || 16) : null, label ? h('span', { class: 'lbl' }, label) : null);

  DS.sw = (on, onchange, label) =>
    h('button', { type: 'button', class: 'ds-switch', role: 'switch', 'aria-checked': String(!!on), 'aria-label': label || '', title: label || '',
      onclick: (e) => { const b = e.currentTarget; const nv = b.getAttribute('aria-checked') !== 'true'; b.setAttribute('aria-checked', String(nv)); onchange(nv); } });

  /** Przycisk „Co to znaczy?” — rozwija wyjaśnienie prostym językiem. */
  DS.help = (text) => {
    const box = h('div', { class: 'ds-help', hidden: true, role: 'note' }, text);
    const b = h('button', { type: 'button', class: 'ds-qm', 'aria-expanded': 'false', onclick: () => { box.hidden = !box.hidden; b.setAttribute('aria-expanded', String(!box.hidden)); } }, ic('circle-help', 14), t('Co to znaczy?'));
    return h('div', null, b, box);
  };

  /* ---------- preferencje (tylko ta przeglądarka — bez zapisów na pendrive) ---------- */
  const PREF_KEY = 'ds.prefs.v1';
  DS.prefs = { theme: 'ton', accent: 'blue', density: 'comfortable', view: 'list', rev: 4 };
  try {
    const saved = JSON.parse(localStorage.getItem(PREF_KEY) || '{}');
    /* 0.4.0: jednorazowe przejście na nowy domyślny wygląd „Toń” i zwartą listę. Poprzedni motyw i karty można przywrócić. */
    if (saved && typeof saved === 'object' && (saved.rev || 0) < 4) { delete saved.theme; delete saved.accent; delete saved.view; }
    Object.assign(DS.prefs, saved, { rev: 4 });
  } catch (e) { /* tryb prywatny */ }
  if (!['ton', 'grafit', 'szron', 'obsydian', 'zmierzch'].includes(DS.prefs.theme)) DS.prefs.theme = 'ton';
  DS.applyPrefs = () => {
    root.dataset.theme = DS.prefs.theme; root.dataset.accent = DS.prefs.accent; root.dataset.density = DS.prefs.density;
    const lay = shadow.getElementById('ds-layer'); if (lay) { lay.dataset.accent = DS.prefs.accent; lay.dataset.theme = DS.prefs.theme; }
    try { localStorage.setItem(PREF_KEY, JSON.stringify(DS.prefs)); } catch (e) { /* ignore */ }
  };
  DS.applyPrefs();

  /* ---------- API ---------- */
  DS.api = async (action, data = {}) => {
    if (window.DS_DEMO) return window.DS_DEMO_API(action, data);
    let res;
    try {
      res = await fetch(host.dataset.api, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': host.dataset.csrf || window.csrf_token || '' },
        body: JSON.stringify(Object.assign({}, data, { action })), /* „action” (nazwa wywołania API) nie może zostać nadpisane polami danych */
      });
    } catch (e) { return { ok: false, error: t('Brak połączenia z serwerem') }; }
    let j; try { j = await res.json(); } catch (e) { j = null; }
    if (!j) return { ok: false, error: t('Nieoczekiwana odpowiedź serwera (HTTP {code}). Odśwież stronę — sesja mogła wygasnąć.', { code: res.status }) };
    if ((j.error && /csrf_token/.test(j.error)) || res.status === 403) j.error = t('Sesja wygasła — odśwież stronę.');
    if (j.ok === false && !j.error) j.error = t('Błąd serwera (HTTP {code})', { code: res.status });
    return j;
  };

  /* ---------- czas w strefie SERWERA (Intl) ---------- */
  const fmtCache = {};
  DS.parts = (ts) => {
    const tz = (DS.data && DS.data.tz) || 'UTC';
    const f = (fmtCache[tz] = fmtCache[tz] || new Intl.DateTimeFormat('en-GB', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', weekday: 'short' }));
    const o = {}; f.formatToParts(new Date(ts * 1000)).forEach((p) => (o[p.type] = p.value));
    const dow = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 }[o.weekday];
    return { y: +o.year, m: +o.month, d: +o.day, h: +o.hour, mi: +o.minute, dow, date: o.year + '-' + o.month + '-' + o.day, hm: o.hour + ':' + o.minute };
  };
  DS.DAYS = ['pn', 'wt', 'śr', 'cz', 'pt', 'sb', 'nd'];
  DS.DAYS_FULL = ['poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota', 'niedziela'];
  DS.fmtTs = (ts) => {
    const p = DS.parts(ts), now = DS.parts(DS.data ? DS.data.now : Math.floor(Date.now() / 1000));
    const dayDiff = Math.round((Date.UTC(p.y, p.m - 1, p.d) - Date.UTC(now.y, now.m - 1, now.d)) / 86400);
    const day = dayDiff === 0 ? t('dziś') : dayDiff === 1 ? t('jutro') : DS.DAYS[p.dow - 1] + ' ' + String(p.d).padStart(2, '0') + '.' + String(p.m).padStart(2, '0');
    return day + ' ' + p.hm;
  };

  /** Względny czas do zdarzenia: „za 12 min”, „za 3 h 30 min”, „za 4 dni”. */
  DS.fmtRel = (ts) => {
    const now = DS.data ? DS.data.now : Math.floor(Date.now() / 1000);
    const m = Math.max(0, Math.round((ts - now) / 60));
    if (m < 1) return t('za chwilę');
    if (m < 60) return t('za {m} min', { m });
    const hh = Math.floor(m / 60), mm = m % 60;
    if (hh < 24) return mm ? t('za {h} h {m} min', { h: hh, m: mm }) : t('za {h} h', { h: hh });
    const d = Math.round(m / 1440);
    return d === 1 ? t('za 1 dzień') : t('za {d} dni', { d });
  };
  /** Sam dzień zdarzenia (bez godziny): „dziś”, „jutro”, „nd 06.12”. */
  DS.fmtDay = (ts) => DS.fmtTs(ts).replace(/ \d\d:\d\d$/, '');

  DS.ACTION = {
    start: { label: 'Uruchom', icon: 'play', short: 'uruchom' },
    stop: { label: 'Zatrzymaj', icon: 'square', short: 'zatrzymaj' },
    restart: { label: 'Restart', icon: 'rotate-cw', short: 'restart' },
    run_window: { label: 'Działa w przedziale', icon: 'sun', short: 'działa w przedziale' },
    off_window: { label: 'Wyłączony w przedziale', icon: 'moon', short: 'wyłączony w przedziale' },
  };
  DS.STATE = {
    running: ['Działa', 'ok'], stopped: ['Zatrzymany', ''], partial: ['Częściowo', 'warn'], down: ['Nie utworzony', ''],
    paused: ['Wstrzymany', 'warn'], restarting: ['Restartuje', 'info'], created: ['Utworzony', ''], other: ['Inny', ''],
  };

  /* ---------- toasty i modale ---------- */
  let toasts;
  DS.toast = (msg, kind = 'ok', ms = 5000) => {
    if (kind === 'err' && ms === 5000) ms = 12000;
    if (!msg) msg = kind === 'err' ? t('Nieznany błąd') : '';
    if (!toasts) { toasts = h('div', { class: 'ds-toasts', role: 'status', 'aria-live': 'polite' }); DS.layer().appendChild(toasts); }
    const el = h('div', { class: 'ds-toast ' + kind }, msg);
    toasts.appendChild(el);
    setTimeout(() => el.remove(), ms);
  };

  DS.openModal = (build, opts = {}) => {
    const prev = shadow.activeElement || document.activeElement;
    const overlay = h('div', { class: 'ds-overlay' });
    const modal = h('div', { class: 'ds-modal', role: 'dialog', 'aria-modal': 'true', style: opts.width ? 'width:min(' + opts.width + 'px,100%)' : null });
    const close = () => { document.removeEventListener('keydown', onKey); overlay.remove(); DS.modalOpen = Math.max(0, (DS.modalOpen || 1) - 1); if (prev && prev.focus) try { prev.focus(); } catch (e) { /* */ } };
    const onKey = (e) => { if (e.key === 'Escape' && opts.dismiss !== false) close(); };
    document.addEventListener('keydown', onKey);
    overlay.addEventListener('mousedown', (e) => { if (e.target === overlay && opts.dismiss !== false) close(); });
    build(modal, close);
    overlay.appendChild(modal);
    DS.layer().appendChild(overlay);
    DS.modalOpen = (DS.modalOpen || 0) + 1;
    const coarse = window.matchMedia && window.matchMedia('(pointer:coarse)').matches; // na dotyku nie wymuszamy fokusu (klawiatura + zoom iOS)
    modal.tabIndex = -1; if (!coarse) modal.focus({ preventScroll: true });   // fokus na oknie, nie na przycisku „zamknij”
    return close;
  };

  /** Potwierdzenie z listą ostrzeżeń. Zwraca Promise<boolean>. */
  DS.confirm = (title, lines, okLabel = t('Potwierdzam'), danger = false) =>
    new Promise((resolve) => {
      let done = false;
      const fin = (v, close) => { if (!done) { done = true; close(); resolve(v); } };
      DS.openModal((m, close) => {
        m.appendChild(h('h2', null, title));
        m.appendChild(h('div', { class: 'ds-stack', style: 'margin-top:10px' }, (Array.isArray(lines) ? lines : [lines]).map((l) => h('div', { class: 'ds-banner ' + (danger ? 'warn' : 'info') }, ic('triangle-alert', 18), h('div', null, l)))));
        m.appendChild(h('div', { class: 'ds-modal-foot' },
          DS.btn(t('Anuluj'), 'x', { onclick: () => fin(false, close) }),
          DS.btn(okLabel, 'check', { cls: danger ? 'primary' : 'primary', onclick: () => fin(true, close) })));
      }, { width: 520 });
    });

  DS.byName = (list, key, val) => list.find((x) => x[key] === val);
  DS.targetLabel = (tg) => {
    if (!tg) return '?';
    if (tg.type === 'group') { const g = DS.byName(DS.data.groups, 'id', tg.id); return g ? t('grupa') + ' „' + g.name + '”' : t('grupa (usunięta)'); }
    if (tg.type === 'stack') return t('stos') + ' ' + tg.name;
    return tg.name;
  };
  DS.targetKey = (tg) => (tg.type === 'group' ? 'group:' + tg.id : tg.type + ':' + tg.name);
  /** Kolorowy znak pozycji: ikona z Unraid, a gdy jej brak — inicjały w stałym kolorze nazwy. */
  DS.avatar = (type, name, icon) => {
    let n = 0; for (const ch of name) n = (n * 31 + ch.charCodeAt(0)) % 9973;
    const w = name.split(/[^A-Za-z0-9]+/).filter(Boolean);
    const sign = () => (type === 'stack' ? ic('layers', 18) : document.createTextNode(((w[0] || '?')[0] + (w[1] ? w[1][0] : (w[0] || '')[1] || '')).toUpperCase()));
    const el = h('span', { class: 'ds-av h' + (n % 8), 'aria-hidden': 'true' });
    if (icon) el.appendChild(h('img', { src: icon, alt: '', loading: 'lazy', referrerPolicy: 'no-referrer', onerror: (e) => e.target.replaceWith(sign()) })); else el.appendChild(sign());
    return el;
  };
  /** Kontener lub stos z bieżących danych (undefined, gdy już nie istnieje). */
  DS.itemOf = (x) => (x.type === 'stack' ? DS.data.stacks : DS.data.containers).find((c) => c.name === x.name);
  DS.depOf = (x) => (DS.data.dependencies || []).find((d) => d.target.type === x.type && d.target.name === x.name);

  /** Okienko przy przycisku. Zamyka je klik obok lub Escape. build(el, close) wypełnia treść. */
  DS.popover = (anchor, build) => {
    if (DS.closePop) DS.closePop();
    const r = anchor.getBoundingClientRect(), el = h('div', { class: 'ds-pop', role: 'dialog' });
    const close = () => { shadow.removeEventListener('mousedown', out, true); document.removeEventListener('mousedown', outDoc, true); document.removeEventListener('keydown', key, true); el.remove(); DS.closePop = null; DS.modalOpen = Math.max(0, (DS.modalOpen || 1) - 1); };
    const out = (e) => { if (!el.contains(e.target)) close(); };
    const outDoc = (e) => { if (e.target !== host) close(); };
    const key = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
    build(el, close);
    DS.layer().appendChild(el);
    DS.modalOpen = (DS.modalOpen || 0) + 1; DS.closePop = close;
    const b = el.getBoundingClientRect(), vw = window.innerWidth, vh = window.innerHeight;
    el.style.left = Math.max(8, Math.min(r.left, vw - b.width - 8)) + 'px';
    el.style.top = Math.max(8, r.bottom + 6 + b.height > vh ? Math.min(r.top - b.height - 6, vh - b.height - 8) : r.bottom + 6) + 'px';
    shadow.addEventListener('mousedown', out, true); document.addEventListener('mousedown', outDoc, true); document.addEventListener('keydown', key, true);
    return close;
  };
  DS.isProtected = (type, name) => DS.data.protected.some((p) => p.type === type && p.name === name);

  /** Odświeża dane z serwera i przerysowuje widok. */
  DS.refresh = async (quiet) => {
    const r = await DS.api('state');
    if (!r.ok) { if (!quiet) DS.toast(r.error || t('Nie udało się pobrać danych'), 'err'); return false; }
    DS.data = r;
    DS.render && DS.render();
    return true;
  };

  /* Pozycje, na których trwa akcja (klucz → czasownik). Przeżywa przerysowanie widoku i blokuje odświeżanie w tle oraz podwójne kliknięcia. */
  DS.busy = new Map();
  DS.keyOf = (tg) => (tg.type === 'group' ? 'group:' + tg.id : tg.type + ':' + tg.name);
  const DONE = { start: 'Uruchomiono', stop: 'Zatrzymano', restart: 'Zrestartowano' };
  const WANT = { start: ['running'], stop: ['stopped', 'down', 'created'], restart: ['running', 'restarting'] };

  /** Akcja w tle: serwer od razu oddaje numer zadania, a my pytamy o wynik (długie zatrzymywanie grupy nie kończy się błędem 504). */
  DS.act = async (data) => {
    const r = await DS.api('act', Object.assign({}, data, { background: true }));
    if (!r.ok || !r.job) return r;
    let miss = 0;
    for (let i = 1; ; i++) {
      await new Promise((ok) => setTimeout(ok, i < 5 ? 400 : 1500));
      const j = await DS.api('job', { id: r.job });
      if (j.ok && j.status === 'done') return j;
      if (j.ok) miss = 0;
      else if (j.code || ++miss > 20) return j;          // odpowiedź serwera = koniec; chwilowy brak połączenia = próbuj dalej
      const typing = shadow.activeElement && /INPUT|SELECT|TEXTAREA/.test(shadow.activeElement.tagName);
      if (i % 4 === 0 && !DS.modalOpen && !typing) await DS.refresh(true); // pokazuj na bieżąco, co już się zatrzymało
    }
  };

  DS.runAction = async (targets, action, busyEls, options) => {
    const extra = options || {};
    const keys = targets.map(DS.keyOf);
    if (keys.some((k) => DS.busy.has(k))) { DS.toast(t('Ta pozycja jest właśnie przetwarzana — poczekaj na zakończenie.'), 'warn'); return; }
    keys.forEach((k) => DS.busy.set(k, action));
    DS.render && DS.render();
    try {
      let r = await DS.act(Object.assign({ targets, op: action }, extra));
      if (r.ok && r.needs_confirm) {
        const ok = await DS.confirm(action === 'stop' ? t('Na pewno zatrzymać?') : t('Na pewno zrestartować?'), r.warnings, DS.ACTION[action].label, true);
        if (!ok) return;
        r = await DS.act(Object.assign({ targets, op: action, confirm: true }, extra));
      }
      if (!r.ok) { DS.toast(r.error, 'err'); return; }
      const res = r.results || [];
      const cnt = (k) => res.filter((x) => x.result === k).length;
      const msg = [];
      Object.keys(DONE).forEach((a) => { const n = res.filter((x) => x.result === 'ok' && x.action === a).map((x) => x.target); if (n.length) msg.push(t(DONE[a]) + ': ' + n.join(', ')); });
      if (cnt('dry-run')) msg.push(t('{n} symulacja (nic nie zmieniono)', { n: cnt('dry-run') }));
      if (cnt('skipped')) msg.push(t('{n} pominięto: {why}', { n: cnt('skipped'), why: res.filter((x) => x.result === 'skipped').map((x) => x.target + ' — ' + x.message).join('; ') }));
      if (cnt('error')) msg.push(t('{n} błąd: {why}', { n: cnt('error'), why: res.filter((x) => x.result === 'error').map((x) => x.target + ' — ' + x.message).join('; ') }));
      if (!res.length) msg.push(t('Serwer nie wykonał żadnej akcji.'));
      DS.toast(msg.join(' · '), cnt('error') || !res.length ? 'err' : cnt('skipped') ? 'warn' : 'ok', 8000);
      DS.pendingCheck = { action, okTargets: res.filter((x) => x.result === 'ok' && x.action === action).map((x) => x.target) };
    } catch (e) {
      DS.toast(t('Nieoczekiwany błąd: {m}', { m: e && e.message ? e.message : String(e) }), 'err');
    } finally {
      keys.forEach((k) => DS.busy.delete(k));
      await DS.refresh(true);
      /* Weryfikacja: Docker zgłosił sukces — sprawdź, czy stan faktycznie się zmienił. */
      const pc = DS.pendingCheck; DS.pendingCheck = null;
      if (pc && DS.data && WANT[pc.action]) {
        const bad = (DS.data.containers || []).filter((c) => pc.okTargets.includes(c.name) && !WANT[pc.action].includes(c.state)).map((c) => c.name + ' (' + c.state + ')');
        if (bad.length) DS.toast(t('Docker zgłosił sukces, ale stan się nie zmienił: {n}. Sprawdź logi kontenera lub politykę restartu.', { n: bad.join(', ') }), 'warn', 12000);
      }
    }
  };
})();
