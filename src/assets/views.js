/* Docker Scheduler — widoki. */
(function () {
  'use strict';
  const DS = window.DS, h = DS.h, ic = DS.ic, t = DS.t, btn = DS.btn;
  const S = (DS.S = { tab: 'dash', filter: 'all', q: '', sel: new Set(), calFrom: null, hist: [], histFilter: 'all', depQ: '', depFilter: 'all' });

  /* ================= szkielet ================= */
  DS.render = () => {
    if (!DS.data) return;
    const d = DS.data, keep = {};
    DS.root.querySelectorAll('[data-keep]').forEach((e) => (keep[e.dataset.keep] = e.scrollTop)); // przerysowanie nie przewija list na początek
    const act = DS.shadow.activeElement, typing = act && act.type === 'search' && DS.root.contains(act) ? [act.selectionStart, act.selectionEnd] : null; // ani nie zabiera kursora z wyszukiwarki
    DS.fill(DS.root,
      h('div', { class: 'ds-head' },
        h('div', { class: 'ds-title' }, h('div', { class: 'ds-logo' }, ic('clock', 22)),
          h('div', null, h('h1', null, 'Docker Scheduler'),
            h('div', { class: 'ds-meta' }, h('span', null, t('Harmonogram kontenerów i stosów')),
              h('span', { class: 'ds-mchip', title: t('Strefa czasowa serwera') }, d.tz), h('span', { class: 'ds-mchip' }, 'v' + d.version), clockChip()))),
        h('div', { class: 'ds-row' },
          btn(t('Odśwież'), 'refresh-cw', { onclick: () => DS.refresh().then((ok) => ok && DS.toast(t('Dane odświeżone'))), title: t('Pobierz aktualny stan kontenerów z Dockera') }),
          btn(t('Nowy harmonogram'), 'plus', { cls: 'primary keep', onclick: () => DS.editSchedule(null), title: t('Zaplanuj uruchamianie lub zatrzymywanie — krok po kroku') }))),
      banners(), tabs(), views[S.tab]());
    const box = typing && DS.root.querySelector('input[type=search]'); if (box) { box.focus({ preventScroll: true }); box.setSelectionRange(...typing); }
    DS.root.querySelectorAll('[data-keep]').forEach((e) => { if (keep[e.dataset.keep]) e.scrollTop = keep[e.dataset.keep]; });
  };

  /** Stan zegara harmonogramu w nagłówku — szczegóły (i co zrobić) pokazują banery poniżej. */
  function clockChip() {
    const d = DS.data, active = d.schedules.some((s) => s.enabled);
    const chip = (cls, label, title) => h('span', { class: 'ds-mchip ' + cls, title: title || label }, h('span', { class: 'ds-pulse' }), label);
    if (!d.settings.enabled) return chip('warn', t('Wtyczka wyłączona'));
    if (!active) return chip('', t('Brak aktywnych harmonogramów'));
    if (!d.cron_active) return chip('err', t('Zegar nie działa'));
    if (!d.last_tick) return chip('ok', t('Zegar aktywny'));
    const ago = Math.max(0, d.now - d.last_tick);
    if (ago > 180) return chip('warn', t('Zegar nie tyka'), t('Ostatni tick: {t}', { t: DS.fmtTs(d.last_tick) }));
    return chip('ok', t('Zegar aktywny · {a} temu', { a: ago < 60 ? ago + ' s' : Math.round(ago / 60) + ' min' }));
  }

  async function registerCron() {
    const r = await DS.api('register_cron');
    DS.toast(r.ok ? t('Zegar zarejestrowany.') : (r.error || t('Nie udało się zarejestrować zegara')), r.ok ? 'ok' : 'err', 10000);
    await DS.refresh(true);
  }

  function banners() {
    const d = DS.data, out = [];
    if (!d.docker_ok) out.push(h('div', { class: 'ds-banner err' }, ic('triangle-alert'), h('div', null, h('b', null, t('Nie mogę połączyć się z Dockerem. ')), d.docker_error, ' ', t('Czy usługa Docker jest włączona (Ustawienia → Docker)?'))));
    if (d.settings.dry_run) out.push(h('div', { class: 'ds-banner info' }, ic('flask-conical'), h('div', null, h('b', null, t('Tryb symulacji jest włączony. ')), t('Nic nie jest uruchamiane ani zatrzymywane — w historii zobaczysz tylko, co by się wykonało. Wyłączysz go w Ustawieniach.'))));
    if (!d.settings.enabled) out.push(h('div', { class: 'ds-banner warn' }, ic('power'), h('div', null, h('b', null, t('Wtyczka jest wyłączona. ')), t('Harmonogramy nie będą się wykonywać, ale ręczne przyciski nadal działają.'))));
    else if (d.schedules.some((s) => s.enabled) && !d.cron_active) out.push(h('div', { class: 'ds-banner err' }, ic('triangle-alert'), h('div', null, h('b', null, t('Harmonogramy się nie wykonują: zegar (cron) nie jest zarejestrowany w systemie. ')),
      t('Panel próbuje go zarejestrować sam przy każdym odświeżeniu. Możesz też zrobić to teraz przyciskiem poniżej.'),
      d.cron_error ? h('div', { class: 'ds-rule', style: 'margin-top:6px;word-break:break-word' }, t('Powód: {e}', { e: d.cron_error })) : null,
      h('div', { style: 'margin-top:8px' }, DS.btn(t('Zarejestruj zegar teraz'), 'refresh-cw', { cls: 'sm', onclick: registerCron })))));
    else if (d.schedules.some((s) => s.enabled) && d.last_tick && d.now - d.last_tick > 180) out.push(h('div', { class: 'ds-banner warn' }, ic('triangle-alert'), h('div', null, h('b', null, t('Zegar harmonogramu nie tyka. ')), t('Ostatni tick: {t}. Harmonogramy mogą się nie wykonywać.', { t: DS.fmtTs(d.last_tick) }))));
    return out.length ? h('div', { class: 'ds-stack', style: 'margin-bottom:var(--gap)' }, out) : null;
  }

  function tabs() {
    const d = DS.data;
    const defs = [['dash', 'layout-grid', 'Pulpit', null], ['sched', 'clock', 'Harmonogramy', d.schedules.length], ['cal', 'calendar-days', 'Kalendarz', null], ['groups', 'users', 'Grupy i ochrona', d.groups.length], ['hist', 'history', 'Historia', null], ['set', 'settings', 'Ustawienia', null]];
    return h('div', { class: 'ds-tabs', role: 'tablist' }, defs.map(([id, icon, label, n]) =>
      h('button', { type: 'button', class: 'ds-tab', role: 'tab', 'aria-selected': String(S.tab === id), onclick: () => { S.tab = id; if (id === 'hist') loadHist(); DS.render(); } },
        ic(icon, 16), t(label), n ? h('span', { class: 'ds-count' }, n) : null)));
  }

  const views = { dash: dashboard, sched: schedules, cal: calendar, groups: groups, hist: history, set: settings };

  /* ================= pulpit ================= */
  function allItems() {
    const d = DS.data;
    const c = d.containers.map((x) => ({ type: 'container', name: x.name, title: x.name, sub: x.image, icon: x.icon, state: x.state, tag: x.project ? t('stos') + ': ' + x.project : '' }));
    const s = d.stacks.map((x) => ({ type: 'stack', name: x.name, title: x.display || x.name, sub: (x.services ? t('{n} usług', { n: x.services }) : t('liczba usług nieznana')) + (x.containers_total ? ' · ' + x.containers_running + '/' + x.containers_total + ' ' + t('działa') : ''), state: x.state, tag: x.source === 'compose.manager' ? 'Compose Manager' : '' }));
    return s.concat(c);
  }
  function nextFor(it) {
    let best = null, via = '';
    DS.data.schedules.forEach((sc) => {
      if (!sc.enabled || !sc.next) return;
      let hit = false;
      if (sc.target.type === it.type && sc.target.name === it.name) hit = true;
      else if (sc.target.type === 'group') { const g = DS.byName(DS.data.groups, 'id', sc.target.id); if (g && g.members.some((m) => m.type === it.type && m.name === it.name)) hit = true; }
      if (hit && (!best || sc.next.ts < best.ts)) { best = sc.next; via = sc.target.type === 'group' ? DS.targetLabel(sc.target) : ''; }
    });
    return best ? { ev: best, via } : null;
  }
  function filtered() {
    const q = S.q.trim().toLowerCase();
    return allItems().filter((it) => {
      if (q && !(it.title + ' ' + it.sub + ' ' + it.name + ' ' + it.tag).toLowerCase().includes(q)) return false;
      switch (S.filter) {
        case 'container': return it.type === 'container';
        case 'stack': return it.type === 'stack';
        case 'running': return it.state === 'running' || it.state === 'partial';
        case 'stopped': return it.state !== 'running' && it.state !== 'partial';
        case 'scheduled': return !!nextFor(it);
        case 'protected': return DS.isProtected(it.type, it.name);
      }
      return true;
    });
  }

  function dashboard() {
    const d = DS.data;
    const wrap = h('div', { class: 'ds-stack' });
    const list = h('div');
    const draw = () => {
      const items = filtered();
      list.replaceChildren(items.length ? h('div', { class: 'ds-cards ' + (DS.prefs.view === 'list' ? 'list' : '') }, items.map(DS.prefs.view === 'list' ? row : card))
        : h('div', { class: 'ds-empty ds-panel' }, ic('search', 28), h('p', null, t('Nic nie pasuje do filtrów.'))));
      selbar.replaceChildren(...selbarKids());
      selbar.hidden = S.sel.size === 0;
    };
    const selbar = h('div', { class: 'ds-panel ds-selbar' });
    const selbarKids = () => {
      const targets = [...S.sel].map((k) => { const [type, ...n] = k.split(':'); return { type, name: n.join(':') }; });
      return [h('b', null, t('Zaznaczono: {n}', { n: S.sel.size })), h('span', { class: 'ds-grow' }),
        btn(t('Uruchom'), 'play', { cls: 'good sm', onclick: () => DS.runAction(targets, 'start'), title: t('Uruchom zaznaczone pozycje') }),
        btn(t('Zatrzymaj'), 'square', { cls: 'danger sm', onclick: () => DS.runAction(targets, 'stop'), title: t('Zatrzymaj zaznaczone pozycje (poprosimy o potwierdzenie)') }),
        btn(t('Restart'), 'rotate-cw', { cls: 'sm info', onclick: () => DS.runAction(targets, 'restart') }),
        btn(t('Utwórz grupę'), 'users', { cls: 'sm', onclick: () => DS.editGroup({ name: '', members: targets }), title: t('Zapisz zaznaczone jako grupę z kolejnością startu') }),
        btn(t('Wyczyść'), 'x', { cls: 'sm ghost', onclick: () => { S.sel.clear(); draw(); } })];
    };
    const chips = [['all', 'Wszystko'], ['container', 'Kontenery'], ['stack', 'Stosy Compose'], ['running', 'Działające'], ['stopped', 'Zatrzymane'], ['scheduled', 'Z harmonogramem'], ['protected', 'Chronione']];
    const chipBox = h('div', { class: 'ds-chips', role: 'group', 'aria-label': t('Filtry') });
    const drawChips = () => chipBox.replaceChildren(...chips.map(([id, l]) => h('button', { type: 'button', class: 'ds-chip', 'aria-pressed': String(S.filter === id), onclick: () => { S.filter = id; drawChips(); draw(); } }, t(l))));
    drawChips();
    const view = h('div', { class: 'ds-seg', role: 'group', 'aria-label': t('Widok') },
      ['grid', 'list'].map((v) => h('button', { type: 'button', 'aria-pressed': String(DS.prefs.view === v), title: v === 'grid' ? t('Siatka kart') : t('Lista'), 'aria-label': v === 'grid' ? t('Siatka kart') : t('Lista'),
        onclick: () => { DS.prefs.view = v; DS.applyPrefs(); DS.render(); } }, ic(v === 'grid' ? 'layout-grid' : 'list', 16))));
    DS.put(wrap,
      stats(() => { drawChips(); draw(); }), quickGroups(),
      h('div', { class: 'ds-row ds-tools' },
        h('div', { class: 'ds-search' }, ic('search', 16), h('input', { class: 'ds-input', type: 'search', placeholder: t('Szukaj po nazwie lub obrazie…'), 'aria-label': t('Szukaj'), value: S.q, oninput: (e) => { S.q = e.target.value; draw(); } })), chipBox, view),
      selbar, list);
    DS.redrawDash = draw;
    draw();
    return wrap;
  }

  /** Kafelki podsumowania. Kafelki stanu działają jak filtry (drugie kliknięcie zdejmuje filtr). */
  function stats(redraw) {
    const d = DS.data, items = allItems();
    const run = items.filter((x) => x.state === 'running').length, part = items.filter((x) => x.state === 'partial').length;
    const stopped = items.length - run - part, en = d.schedules.filter((s) => s.enabled).length;
    const nextAll = d.schedules.filter((s) => s.enabled && s.next).sort((a, b) => a.next.ts - b.next.ts)[0];
    const box = h('div', { class: 'ds-stats' });
    const tile = (cls, icon, label, value, sub, opts) => h('button', Object.assign({ type: 'button', class: 'ds-stat ' + cls }, opts),
      h('span', { class: 'ds-sico' }, ic(icon, 22)), h('span', { class: 'ds-stat-tx' }, h('span', { class: 'ds-stat-l' }, label), h('span', { class: 'ds-stat-v' }, value), h('span', { class: 'ds-stat-s', title: sub }, sub)));
    const filt = (id) => ({ 'aria-pressed': String(S.filter === id), onclick: () => { S.filter = S.filter === id ? 'all' : id; draw(); redraw(); } });
    const draw = () => DS.fill(box,
      tile('c-start', 'play', t('Działa'), [String(run + part), ' ', h('small', null, '/ ' + items.length)], part ? t('w tym częściowo: {n}', { n: part }) : t('kontenerów i stosów'), Object.assign({ title: t('Pokaż tylko działające') }, filt('running'))),
      tile('c-neutral', 'square', t('Zatrzymane'), String(stopped), t('kontenerów i stosów'), Object.assign({ title: t('Pokaż tylko zatrzymane') }, filt('stopped'))),
      tile('c-accent', 'clock', t('Aktywne harmonogramy'), [String(en), ' ', h('small', null, '/ ' + d.schedules.length)], d.schedules.length - en ? t('wstrzymane: {n}', { n: d.schedules.length - en }) : t('wszystkie włączone'),
        { title: t('Przejdź do harmonogramów'), onclick: () => { S.tab = 'sched'; DS.render(); } }),
      nextAll
        ? tile('c-' + nextAll.next.action, DS.ACTION[nextAll.next.action].icon, t('Następne zdarzenie'), DS.parts(nextAll.next.ts).hm,
          DS.fmtDay(nextAll.next.ts) + ' · ' + t(DS.ACTION[nextAll.next.action].short) + ' ' + DS.targetLabel(nextAll.target) + ' · ' + DS.fmtRel(nextAll.next.ts),
          { title: t('Przejdź do kalendarza'), onclick: () => { S.tab = 'cal'; DS.render(); } })
        : tile('c-neutral', 'bell', t('Następne zdarzenie'), '—', t('nic nie jest zaplanowane'), { title: t('Utwórz harmonogram'), onclick: () => DS.editSchedule(null) }));
    draw();
    return box;
  }

  /** Grupy pod ręką: uruchom lub zatrzymaj jednym kliknięciem, bez zmiany zakładki. */
  const groupUp = (g) => g.members.filter((m) => { const x = DS.itemOf(m); return x && (x.state === 'running' || x.state === 'partial'); }).length;
  const groupBtns = (g) => {
    const tg = [{ type: 'group', id: g.id }], bv = DS.busy.get('group:' + g.id), up = groupUp(g);
    return [btn('', 'play', { cls: 'icon sm good', title: t('Uruchom grupę „{n}”', { n: g.name }), busy: bv === 'start', disabled: !!bv || !g.members.length || up === g.members.length, onclick: () => DS.runAction(tg, 'start', null, { immediate: true }) }),
      btn('', 'square', { cls: 'icon sm danger', title: t('Zatrzymaj grupę „{n}”', { n: g.name }), busy: bv === 'stop', disabled: !!bv || !up, onclick: () => DS.runAction(tg, 'stop') })];
  };
  function quickGroups() {
    if (!DS.data.groups.length) return null;
    return h('div', { class: 'ds-quick', role: 'group', 'aria-label': t('Grupy') }, DS.data.groups.map((g) => h('div', { class: 'ds-qg' },
      h('button', { type: 'button', class: 'ds-qg-n', title: t('Edytuj grupę'), onclick: () => DS.editGroup(g) }, h('b', null, g.name), h('span', null, groupUp(g) + '/' + g.members.length + ' ' + t('działa'))), groupBtns(g))));
  }

  const needsText = (it) => { const dp = DS.depOf(it); return dp ? dp.needs.map((n) => n.name).join(', ') : ''; };

  /** Zwarty wiersz pulpitu: stan, najbliższe zdarzenie i jedna główna akcja zależna od stanu. */
  function row(it) {
    const key = it.type + ':' + it.name, next = nextFor(it), prot = DS.isProtected(it.type, it.name), needs = needsText(it);
    const [stl] = DS.STATE[it.state] || DS.STATE.other, on = ['running', 'partial', 'paused', 'restarting'].includes(it.state);
    const target = [{ type: it.type, name: it.name }], bv = DS.busy.get(key);
    const el = h('div', { class: 'ds-item' + (S.sel.has(key) ? ' sel' : '') + (on ? ' on' : '') },
      h('label', { class: 'ds-item-sel', title: t('Zaznacz, aby działać na wielu naraz') }, h('input', { type: 'checkbox', class: 'ds-sel', checked: S.sel.has(key), 'aria-label': t('Zaznacz {n}', { n: it.title }),
        onchange: (e) => { e.target.checked ? S.sel.add(key) : S.sel.delete(key); el.classList.toggle('sel', e.target.checked); DS.redrawDash && DS.redrawDash(); } })),
      DS.avatar(it.type, it.name, it.icon),
      h('div', { class: 'ds-item-tx' }, h('div', { class: 'ds-item-n' }, h('b', { title: it.title }, it.title), h('span', { class: 'ds-dotstate st-' + it.state }), h('span', { class: 'ds-item-st st-' + it.state }, t(stl)), prot ? h('span', { class: 'ds-item-p', title: t('Harmonogram nie zatrzyma tej pozycji') }, ic('shield-check', 14)) : null),
        h('div', { class: 'ds-item-s' }, needs ? h('span', { class: 'ds-need', title: t('Uruchamia też: {n}', { n: needs }) }, ic('link-2', 14), needs) : null,
          next ? h('span', { class: 'ds-item-nx c-' + next.ev.action, title: DS.fmtRel(next.ev.ts) + (next.via ? ' (' + next.via + ')' : '') }, ic(DS.ACTION[next.ev.action].icon, 12), DS.fmtTs(next.ev.ts)) : needs ? null : h('span', { title: it.sub }, it.sub))),
      h('div', { class: 'ds-item-a' },
        btn('', 'link-2', { cls: 'icon sm quiet' + (needs ? ' dep' : ''), title: t('Co ma się włączać razem z tą pozycją?'), onclick: (e) => DS.editNeeds(e.currentTarget, it) }),
        btn('', 'calendar-days', { cls: 'icon sm quiet', title: t('Dodaj harmonogram dla tej pozycji'), onclick: () => DS.editSchedule({ target: { type: it.type, name: it.name } }) }),
        btn('', 'rotate-cw', { cls: 'icon sm quiet', title: t('Restart teraz'), busy: bv === 'restart', disabled: !!bv || !on, onclick: () => DS.runAction(target, 'restart') }),
        on && !(it.state === 'partial' && bv !== 'stop') ? btn(t('Zatrzymaj'), 'square', { cls: 'sm danger main', title: t('Zatrzymaj teraz'), busy: bv === 'stop', disabled: !!bv, onclick: () => DS.runAction(target, 'stop') })
          : btn(t('Uruchom'), 'play', { cls: 'sm good main', title: needs ? t('Uruchom razem z: {n}', { n: needs }) : t('Uruchom teraz'), busy: bv === 'start', disabled: !!bv, onclick: () => DS.runAction(target, 'start') }),
        it.state === 'partial' ? btn('', 'square', { cls: 'icon sm danger', title: t('Zatrzymaj teraz'), disabled: !!bv, onclick: () => DS.runAction(target, 'stop') }) : null));
    return el;
  }

  function card(it) {
    const key = it.type + ':' + it.name, next = nextFor(it), prot = DS.isProtected(it.type, it.name);
    const [stl, stc] = DS.STATE[it.state] || DS.STATE.other;
    const on = ['running', 'partial', 'paused', 'restarting'].includes(it.state);
    const target = [{ type: it.type, name: it.name }], bv = DS.busy.get(key);
    const el = h('div', { class: 'ds-panel ds-card' + (S.sel.has(key) ? ' sel' : '') },
      h('label', { class: 'ds-selbox', title: t('Zaznacz, aby działać na wielu naraz') }, h('input', { type: 'checkbox', class: 'ds-sel', checked: S.sel.has(key), 'aria-label': t('Zaznacz {n}', { n: it.title }),
        onchange: (e) => { e.target.checked ? S.sel.add(key) : S.sel.delete(key); el.classList.toggle('sel', e.target.checked); DS.redrawDash && DS.redrawDash(); } })),
      h('div', { class: 'ds-card-top' },
        DS.avatar(it.type, it.name, it.icon),
        h('div', { class: 'ds-card-main' }, h('div', { class: 'ds-card-name', title: it.title }, it.title), h('div', { class: 'ds-card-sub', title: it.sub }, it.sub))),
      h('div', { class: 'ds-row', style: 'gap:6px' }, h('span', { class: 'ds-pill ' + stc }, t(stl)), it.type === 'stack' ? h('span', { class: 'ds-tag' }, ic('layers', 12), t('stos')) : null,
        it.tag ? h('span', { class: 'ds-tag' }, it.tag) : null, prot ? h('span', { class: 'ds-tag prot', title: t('Harmonogram nie zatrzyma tej pozycji') }, ic('shield-check', 12), t('chroniony')) : null, needsText(it) ? h('span', { class: 'ds-need', title: t('Uruchamia też: {n}', { n: needsText(it) }) }, ic('link-2', 13), needsText(it)) : null),
      next
        ? h('div', { class: 'ds-next c-' + next.ev.action, title: DS.fmtRel(next.ev.ts) }, ic('clock', 14), h('span', null, DS.fmtTs(next.ev.ts) + ' · ', h('b', null, t(DS.ACTION[next.ev.action].short)), next.via ? ' (' + next.via + ')' : ''))
        : h('div', { class: 'ds-next' }, ic('clock', 14), t('brak zaplanowanych zdarzeń')),
      h('div', { class: 'ds-card-actions' },
        btn(bv === 'start' ? t('Uruchamianie…') : t('Uruchom'), 'play', { cls: 'sm good keep', title: t('Uruchom teraz'), busy: bv === 'start', disabled: !!bv || it.state === 'running', onclick: () => DS.runAction(target, 'start') }),
        btn(bv === 'stop' ? t('Zatrzymywanie…') : t('Zatrzymaj'), 'square', { cls: 'sm danger keep', title: t('Zatrzymaj teraz'), busy: bv === 'stop', disabled: !!bv || !on, onclick: () => DS.runAction(target, 'stop') }),
        btn(bv === 'restart' ? t('Restartowanie…') : t('Restart'), 'rotate-cw', { cls: 'sm info keep', title: t('Restart teraz'), busy: bv === 'restart', disabled: !!bv, onclick: () => DS.runAction(target, 'restart') }),
        h('span', { class: 'ds-grow' }),
        btn('', 'shield-check', { cls: 'icon sm ' + (prot ? 'good' : ''), title: prot ? t('Chroniony — kliknij, aby zdjąć ochronę') : t('Chroń przed zatrzymaniem przez harmonogram'), onclick: () => toggleProtect(it) }),
        btn('', 'calendar-days', { cls: 'icon sm acc', title: t('Dodaj harmonogram dla tej pozycji'), onclick: () => DS.editSchedule({ target: { type: it.type, name: it.name } }) })));
    return el;
  }

  async function toggleProtect(it) {
    const cur = DS.data.protected.slice();
    const i = cur.findIndex((p) => p.type === it.type && p.name === it.name);
    if (i >= 0) cur.splice(i, 1); else cur.push({ type: it.type, name: it.name });
    const r = await DS.api('save_protected', { protected: cur });
    if (!r.ok) return DS.toast(r.error, 'err');
    DS.toast(i >= 0 ? t('Zdjęto ochronę z „{n}”', { n: it.name }) : t('„{n}” jest teraz chroniony przed harmonogramem', { n: it.name }));
    DS.refresh(true);
  }

  /* ================= harmonogramy ================= */
  function schedules() {
    const d = DS.data;
    if (!d.schedules.length) return h('div', { class: 'ds-panel ds-empty' }, ic('calendar-days', 34), h('h3', null, t('Nie masz jeszcze żadnych harmonogramów')),
      h('p', null, t('Przykład: „Plex zatrzymaj o 23:00 od poniedziałku do piątku, uruchom o 7:00”.')), h('div', { style: 'margin-top:12px' }, btn(t('Utwórz pierwszy harmonogram'), 'plus', { cls: 'primary keep', onclick: () => DS.editSchedule(null) })));
    const rows = d.schedules.map((s) => {
      const a = DS.ACTION[s.action];
      const tIcon = s.target.type === 'group' ? 'users' : s.target.type === 'stack' ? 'layers' : 'box';
      const tType = s.target.type === 'group' ? t('grupa') : s.target.type === 'stack' ? t('stos') : t('kontener');
      return h('tr', { class: s.enabled ? '' : 'off' },
        h('td', null, DS.sw(s.enabled, async (v) => { const r = await DS.api('toggle_schedule', { id: s.id, enabled: v }); if (!r.ok) DS.toast(r.error, 'err'); DS.refresh(true); }, t('Włącz lub wyłącz ten harmonogram bez usuwania'))),
        h('td', null, h('div', { class: 'ds-tgt' }, h('span', { class: 'ds-tgt-ic' }, ic(tIcon, 18)),
          h('div', { style: 'min-width:0' }, h('b', null, DS.targetLabel(s.target)), h('div', { class: 'ds-small ds-muted' }, s.label ? tType + ' · ' + s.label : tType)))),
        h('td', null, h('span', { class: 'ds-act c-' + s.action }, ic(a.icon, 15), t(a.label)), h('div', { class: 'ds-rule' }, s.description)),
        h('td', { class: 'ds-muted' }, s.date_from || s.date_to ? (s.date_from || '…') + ' → ' + (s.date_to || '…') : t('zawsze')),
        h('td', { class: 'ds-nowrap' }, s.enabled && s.next
          ? h('div', { class: 'ds-nxt' }, h('b', null, DS.parts(s.next.ts).hm), h('span', null, DS.fmtDay(s.next.ts) + ' · ' + t(DS.ACTION[s.next.action].short), h('span', { class: 'ds-rel' }, DS.fmtRel(s.next.ts))))
          : s.enabled ? h('span', { class: 'ds-faint' }, t('brak')) : h('span', { class: 'ds-pill warn' }, t('Wstrzymany'))),
        h('td', null, h('div', { class: 'ds-actions' },
          btn('', 'flask-conical', { cls: 'icon sim', title: t('Symulacja — pokaż, co by się wykonało, bez wykonywania'), onclick: () => simulate(s) }),
          btn('', 'copy', { cls: 'icon', title: t('Duplikuj'), onclick: () => { const c = JSON.parse(JSON.stringify(s)); delete c.id; DS.editSchedule(c); } }),
          btn('', 'pencil', { cls: 'icon acc', title: t('Edytuj'), onclick: () => DS.editSchedule(s) }),
          btn('', 'trash-2', { cls: 'icon danger', title: t('Usuń'), onclick: async () => { if (await DS.confirm(t('Usunąć harmonogram?'), t('„{d}” dla {n} zostanie trwale usunięty. Jeśli chcesz tylko wstrzymać, użyj przełącznika.', { d: s.description, n: DS.targetLabel(s.target) }), t('Usuń'), true)) { const r = await DS.api('delete_schedule', { id: s.id }); r.ok ? DS.toast(t('Usunięto')) : DS.toast(r.error, 'err'); DS.refresh(true); } } }))));
    });
    return h('div', { class: 'ds-panel' }, h('p', { class: 'ds-muted', style: 'margin-bottom:10px' }, t('Przełącznik po lewej wstrzymuje harmonogram bez usuwania. Fioletowa probówka pokazuje, co by się stało — niczego nie uruchamia.')),
      h('div', { class: 'ds-tablewrap' }, h('table', { class: 'ds-table' }, h('thead', null, h('tr', null, ['Aktywny', 'Cel', 'Co się dzieje', 'Okres', 'Następne zdarzenie', 'Akcje'].map((x) => h('th', null, t(x))))), h('tbody', null, rows))));
  }

  async function simulate(s) {
    const r = await DS.api('simulate_schedule', { schedule: s });
    if (!r.ok) return DS.toast(r.error, 'err');
    DS.openModal((m, close) => {
      m.appendChild(h('h2', null, t('Symulacja')));
      m.appendChild(h('p', { class: 'ds-muted' }, t('Tak zachowałby się ten harmonogram teraz. Niczego nie uruchomiono ani nie zatrzymano.')));
      Object.keys(r.results).forEach((a) => {
        m.appendChild(h('h3', { style: 'margin:12px 0 6px' }, t(DS.ACTION[a].label)));
        const res = r.results[a];
        m.appendChild(res.length ? h('div', { class: 'ds-stack', style: 'gap:6px' }, res.map((x) => h('div', { class: 'ds-banner' }, ic(x.result === 'error' ? 'triangle-alert' : x.result === 'skipped' ? 'info' : 'flask-conical', 16), h('div', null, h('b', null, x.target), ' — ', x.message)))) : h('p', { class: 'ds-muted' }, t('Brak pozycji do wykonania.')));
      });
      m.appendChild(h('div', { class: 'ds-modal-foot' }, btn(t('Zamknij'), 'check', { cls: 'primary', onclick: close })));
    });
  }

  /* ================= kalendarz ================= */
  function calendar() {
    const d = DS.data, wrap = h('div', { class: 'ds-panel ds-stack' });
    if (S.calFrom == null) { const p = DS.parts(d.now); S.calFrom = d.now - ((p.dow - 1) * 24 + p.h) * 3600 - p.mi * 60; }
    const grid = h('div', { class: 'ds-cal' }), title = h('b');
    const load = async () => {
      const r = await DS.api('calendar', { from: S.calFrom });
      if (!r.ok) return DS.toast(r.error, 'err');
      const days = [...Array(7)].map((_, i) => DS.parts(S.calFrom + i * 86400 + 43200));
      title.textContent = days[0].date + ' → ' + days[6].date;
      const todayDate = DS.parts(d.now).date;
      const cols = days.map(() => []);
      r.occurrences.forEach((o) => {
        const b = DS.parts(o.begin_ts), e = o.end_ts ? DS.parts(o.end_ts) : null;
        days.forEach((day, i) => {
          if (!e) { if (b.date === day.date) cols[i].push({ o, top: b.h * 60 + b.mi, bot: b.h * 60 + b.mi + 40, point: true }); return; }
          if (day.date < b.date || day.date > e.date) return;
          cols[i].push({ o, top: day.date === b.date ? b.h * 60 + b.mi : 0, bot: day.date === e.date ? e.h * 60 + e.mi : 1440 });
        });
      });
      const colEls = days.map((day, i) => {
        const evs = cols[i].sort((a, b2) => a.top - b2.top), lanes = [];
        evs.forEach((ev) => { let l = lanes.findIndex((end) => end <= ev.top); if (l < 0) { l = lanes.length; lanes.push(0); } lanes[l] = ev.bot; ev.lane = l; });
        const col = h('div', { class: 'ds-cal-col' + (day.date === todayDate ? ' today' : '') }, evs.map((ev) => {
          const o = ev.o, a = o.end_ts ? o.begin_action === 'start' ? 'run_window' : 'off_window' : o.begin_action, n = lanes.length || 1;
          const bp = DS.parts(o.begin_ts), tip = o.target + ' · ' + t(DS.ACTION[o.action || a].label) + ' · ' + bp.hm + (o.end_ts ? '–' + DS.parts(o.end_ts).hm : '');
          return h('div', { class: 'ds-cal-ev a-' + a + (ev.point ? ' point' : ''), title: tip, style: 'top:' + (ev.top / 1440 * 672) + 'px;height:' + (ev.point ? 22 : Math.max(18, (ev.bot - ev.top) / 1440 * 672)) + 'px;left:calc(' + (ev.lane / n * 100) + '% + 3px);right:auto;width:calc(' + (100 / n) + '% - 6px)' }, h('b', null, o.target), ev.point ? null : h('span', null, bp.hm + '–' + DS.parts(o.end_ts).hm));
        }));
        if (day.date === todayDate) { const np = DS.parts(d.now); col.appendChild(h('div', { class: 'ds-cal-now', style: 'top:' + ((np.h * 60 + np.mi) / 1440 * 672) + 'px' })); }
        return col;
      });
      grid.replaceChildren(h('div', { class: 'ds-cal-grid' },
        h('div', { class: 'ds-cal-dayh' }), days.map((day) => h('div', { class: 'ds-cal-dayh' + (day.date === todayDate ? ' today' : '') }, DS.DAYS[day.dow - 1] + ' ', h('b', null, String(day.d).padStart(2, '0') + '.' + String(day.m).padStart(2, '0')))),
        h('div', { class: 'ds-cal-hours' }, [...Array(24)].map((_, i) => h('span', null, String(i).padStart(2, '0') + ':00'))), colEls));
      if (!r.occurrences.length) grid.appendChild(h('p', { class: 'ds-empty' }, t('W tym tygodniu nic nie jest zaplanowane.')));
    };
    wrap.append(
      h('div', { class: 'ds-row' }, h('p', { class: 'ds-muted ds-grow' }, t('Tydzień pokazuje wszystkie aktywne harmonogramy. Kolorowe pasy to przedziały czasu, małe znaczniki to pojedyncze akcje.')),
        btn('', 'chevron-left', { cls: 'icon', title: t('Poprzedni tydzień'), onclick: () => { S.calFrom -= 7 * 86400; load(); } }), title,
        btn('', 'chevron-right', { cls: 'icon', title: t('Następny tydzień'), onclick: () => { S.calFrom += 7 * 86400; load(); } }),
        btn(t('Dziś'), null, { cls: 'sm', onclick: () => { S.calFrom = null; DS.render(); } })),
      h('div', { class: 'ds-legend' }, ['start', 'stop', 'restart', 'run_window', 'off_window'].map((a) => h('span', { class: 'a-' + a }, h('span', { class: 'ds-dot' }), t(DS.ACTION[a].label)))),
      grid);
    load();
    return wrap;
  }

  /* ================= grupy i ochrona ================= */
  function groups() {
    const d = DS.data;
    const gl = d.groups.map((g) => h('div', { class: 'ds-grp' },
      h('div', { class: 'ds-grp-h' }, h('div', { class: 'ds-grow' }, h('h3', null, g.name), h('span', null, groupUp(g) + '/' + g.members.length + ' ' + t('działa') + ' · ' + t('co {s} s', { s: g.delay == null ? d.settings.default_delay : g.delay }))),
        groupBtns(g),
        btn('', 'pencil', { cls: 'icon sm quiet', title: t('Edytuj grupę'), onclick: () => DS.editGroup(g) }),
        btn('', 'trash-2', { cls: 'icon sm quiet', title: t('Usuń grupę'), onclick: async () => { if (await DS.confirm(t('Usunąć grupę?'), t('Grupa „{n}” zostanie usunięta. Kontenery pozostaną bez zmian.', { n: g.name }), t('Usuń'), true)) { const r = await DS.api('delete_group', { id: g.id }); r.ok ? DS.toast(t('Usunięto')) : DS.toast(r.error, 'err'); DS.refresh(true); } } })),
      h('div', { class: 'ds-grp-m' }, g.members.length ? g.members.map((m) => { const x = DS.itemOf(m); return h('span', { title: x ? t((DS.STATE[x.state] || DS.STATE.other)[0]) : t('Nie istnieje') }, h('i', { class: 'ds-dotstate st-' + (x ? x.state : 'missing') }), m.name); }) : t('Pusta grupa'))));

    const list = h('div', { class: 'ds-deps', 'data-keep': 'deps' });
    const filters = [['all', 'Wszystkie'], ['deps', 'Z zależnościami'], ['protected', 'Chronione']];
    const chips = h('div', { class: 'ds-chips' });
    const draw = () => {
      const q = S.depQ.trim().toLowerCase();
      const items = allItems().filter((it) => (!q || (it.title + ' ' + needsText(it)).toLowerCase().includes(q)) && (S.depFilter === 'all' || (S.depFilter === 'deps' ? !!DS.depOf(it) : DS.isProtected(it.type, it.name))))
        .sort((a, b) => !!DS.depOf(b) - !!DS.depOf(a));
      DS.fill(chips, filters.map(([id, l]) => h('button', { type: 'button', class: 'ds-chip', 'aria-pressed': String(S.depFilter === id), onclick: () => { S.depFilter = id; draw(); } }, t(l))));
      DS.fill(list, items.length ? items.map(depRow) : h('div', { class: 'ds-empty' }, S.depFilter === 'deps' ? t('Nie ma jeszcze zależności. Wybierz „Wszystkie” i kliknij „Dodaj” przy kontenerze.') : t('Nic nie pasuje do filtrów.')));
    };
    draw();
    return h('div', { class: 'ds-split' },
      h('section', { class: 'ds-panel' },
        h('div', { class: 'ds-sech' }, h('h2', { class: 'ds-grow' }, t('Grupy')), btn(t('Nowa grupa'), 'plus', { cls: 'sm primary keep', onclick: () => DS.editGroup(null) })),
        h('div', { class: 'ds-grps', 'data-keep': 'groups' }, gl.length ? gl : h('div', { class: 'ds-empty' }, t('Grupa uruchamia kilka kontenerów jednym kliknięciem, w ustalonej kolejności.')))),
      h('section', { class: 'ds-panel' },
        h('div', { class: 'ds-sech' }, h('h2', { class: 'ds-grow' }, t('Zależności i ochrona')), chips,
          h('div', { class: 'ds-search' }, ic('search', 16), h('input', { class: 'ds-input', type: 'search', placeholder: t('Szukaj…'), 'aria-label': t('Szukaj'), value: S.depQ, oninput: (e) => { S.depQ = e.target.value; draw(); } }))),
        h('div', { class: 'ds-dep ds-dep-h', 'aria-hidden': 'true' }, h('span', null, t('Gdy włączam…')), h('span', null, t('…włącz też')), h('span', { title: t('Harmonogram nie zatrzyma i nie zrestartuje chronionej pozycji. Ręczne przyciski działają.') }, t('Ochrona'))),
        list));
  }

  function depRow(it) {
    const dp = DS.depOf(it), prot = DS.isProtected(it.type, it.name);
    return h('div', { class: 'ds-dep' + (dp ? ' has' : '') },
      h('div', { class: 'ds-dep-n' }, DS.avatar(it.type, it.name, it.icon), h('b', { title: it.title }, it.title), h('i', { class: 'ds-dotstate st-' + it.state, title: t((DS.STATE[it.state] || DS.STATE.other)[0]) })),
      h('div', { class: 'ds-dep-w' },
        dp ? dp.needs.map((n) => h('span', { class: 'ds-need big' }, ic('link-2', 14), n.name, DS.itemOf(n) ? null : ' (' + t('nie istnieje') + ')',
          h('button', { type: 'button', title: t('Usuń zależność'), 'aria-label': t('Usuń zależność od {n}', { n: n.name }), onclick: () => DS.saveNeeds(it, dp.needs.filter((x) => x !== n), dp.stop_with) }, ic('x', 13)))) : null,
        btn(t('Dodaj'), 'plus', { cls: 'sm add keep', size: 14, title: t('Wybierz, co ma się włączać razem z „{n}”', { n: it.title }), onclick: (e) => DS.editNeeds(e.currentTarget, it) }),
        dp ? h('label', { class: 'ds-with', title: t('Po zatrzymaniu „{n}” zatrzymaj też to, czego potrzebował, o ile nikt inny tego nie używa.', { n: it.title }) }, h('input', { type: 'checkbox', checked: dp.stop_with, onchange: (e) => DS.saveNeeds(it, dp.needs, e.target.checked) }), t('zatrzymuj razem')) : null),
      DS.sw(prot, () => toggleProtect(it), t('Chroń „{n}” przed harmonogramem', { n: it.title })));
  }

  /* ================= historia ================= */
  async function loadHist() { const r = await DS.api('history'); if (r.ok) { S.hist = r.entries; if (S.tab === 'hist') DS.render(); } }
  const SRC = { schedule: 'harmonogram', manual: 'ręcznie', boot: 'start systemu', simulation: 'symulacja' };
  const RES = { ok: 'Wykonano', error: 'Błąd', skipped: 'Pominięto', 'dry-run': 'Symulacja' };
  function history() {
    const fl = S.histFilter, rows = S.hist.filter((e) => fl === 'all' || e.result === fl);
    return h('div', { class: 'ds-panel ds-stack' },
      h('div', { class: 'ds-row' }, h('p', { class: 'ds-muted ds-grow' }, t('Ostatnie akcje. Historia jest trzymana w pamięci RAM (z limitem wpisów), więc znika po restarcie serwera i nie obciąża pendrive.')),
        btn(t('Odśwież'), 'refresh-cw', { cls: 'sm', onclick: loadHist }),
        btn(t('Wyczyść historię'), 'trash-2', { cls: 'sm danger', onclick: async () => { if (await DS.confirm(t('Wyczyścić historię?'), t('Wszystkie wpisy historii zostaną usunięte. Harmonogramy pozostaną bez zmian.'), t('Wyczyść'), true)) { await DS.api('clear_history'); S.hist = []; DS.render(); } } })),
      h('div', { class: 'ds-chips' }, [['all', 'Wszystko'], ['ok', 'Wykonano'], ['error', 'Błędy'], ['skipped', 'Pominięte'], ['dry-run', 'Symulacje']].map(([id, l]) => h('button', { type: 'button', class: 'ds-chip', 'aria-pressed': String(fl === id), onclick: () => { S.histFilter = id; DS.render(); } }, t(l)))),
      rows.length ? h('div', { class: 'ds-tablewrap' }, h('table', { class: 'ds-table' }, h('thead', null, h('tr', null, ['Czas', 'Źródło', 'Cel', 'Akcja', 'Wynik', 'Szczegóły'].map((x) => h('th', null, t(x))))),
        h('tbody', null, rows.map((e) => h('tr', null, h('td', { class: 'ds-nowrap' }, DS.parts(e.ts).date + ' ' + DS.parts(e.ts).hm), h('td', null, t(SRC[e.source] || e.source || '')), h('td', null, e.target || ''), h('td', null, t((DS.ACTION[e.action] || {}).label || e.action || '')),
          h('td', { class: 'ds-hist-' + e.result }, t(RES[e.result] || e.result)), h('td', { class: 'ds-small ds-muted' }, e.message || '')))))) : h('div', { class: 'ds-empty' }, t('Brak wpisów.')));
  }

  /* ================= ustawienia ================= */
  function settings() {
    const d = DS.data, s = d.settings;
    const save = async (patch, msg) => { const r = await DS.api('save_settings', { settings: patch }); if (!r.ok) DS.toast(r.error, 'err'); else if (msg !== false) DS.toast(msg || t('Zapisano')); DS.refresh(true); };
    const row = (title, desc, ctl) => h('div', { class: 'ds-set' }, h('div', null, h('b', null, title), h('div', { class: 'ds-hint' }, desc)), ctl);
    const num = (key, min, max) => h('input', { class: 'ds-input', type: 'number', min, max, value: s[key], 'aria-label': key, onchange: (e) => save({ [key]: e.target.value }) });
    const sw = (key, label) => DS.sw(s[key], (v) => save({ [key]: v }), label);
    const themes = [['ton', 'Toń', 'linear-gradient(150deg,#0a1826 45%,#2491ff)'], ['grafit', 'Grafit', 'linear-gradient(150deg,#0b0d12,#2b3550)'], ['szron', 'Szron', 'linear-gradient(150deg,#0a1322,#2a6df4)'], ['obsydian', 'Obsydian', 'linear-gradient(150deg,#0b0b0e,#5c5c78)'], ['zmierzch', 'Zmierzch', 'linear-gradient(150deg,#150c27,#a23cf0)']];
    const accents = { blue: '#0a84ff', teal: '#2fd3c4', green: '#34c759', orange: '#ff9f0a', pink: '#ff4f7b', violet: '#a78bfa' };
    const pref = (k, v) => { DS.prefs[k] = v; DS.applyPrefs(); DS.render(); };
    const file = h('input', { type: 'file', accept: 'application/json,.json', hidden: true, onchange: (e) => importFile(e.target.files[0]) });
    return h('div', { class: 'ds-stack ds-sets' },
      h('div', { class: 'ds-panel ds-sec' }, h('h2', null, t('Ogólne')),
        row(t('Wtyczka włączona'), t('Wyłączenie zatrzymuje wszystkie harmonogramy (usuwa wpis zegara). Ręczne przyciski nadal działają.'), sw('enabled', t('Wtyczka włączona'))),
        row(t('Tryb symulacji'), t('Pokazuje w historii, co by się wykonało, ale niczego nie uruchamia ani nie zatrzymuje. Dobre do bezpiecznego sprawdzenia nowych harmonogramów.'), sw('dry_run', t('Tryb symulacji'))),
        row(t('Opóźnienie między pozycjami (s)'), t('Przerwa między kolejnymi kontenerami w grupie, żeby np. baza danych zdążyła wystartować. Grupa może mieć własną wartość.'), num('default_delay', 0, 3600)),
        row(t('Czas na zatrzymanie (s)'), t('Ile sekund kontener ma na łagodne zamknięcie, zanim Docker wymusi zatrzymanie.'), num('stop_timeout', 1, 600)),
        row(t('Poziom logów'), t('Błędy: tylko problemy. Informacje: wszystkie akcje. Debug: także szczegóły pomijania.'),
          h('select', { class: 'ds-select', onchange: (e) => save({ log_level: e.target.value }) }, [['error', 'Błędy'], ['info', 'Informacje'], ['debug', 'Debug']].map(([v, l]) => h('option', { value: v, selected: s.log_level === v }, t(l))))),
        row(t('Limit wpisów historii'), t('Najstarsze wpisy są usuwane. Historia mieszka w RAM.'), num('history_limit', 20, 5000))),
      h('div', { class: 'ds-panel ds-sec' }, h('h2', null, t('Powiadomienia')), h('p', { class: 'ds-muted' }, t('Wysyłane przez system powiadomień Unraid (kanały ustawisz w Ustawienia → Powiadomienia). Akcje ręczne i symulacje nie wysyłają powiadomień.')),
        row(t('Przy błędzie'), t('Powiadomienie, gdy zaplanowana akcja się nie powiedzie.'), sw('notify_error', t('Powiadom przy błędzie'))),
        row(t('Po wykonaniu'), t('Powiadomienie po każdej udanej zaplanowanej akcji (może być uciążliwe).'), sw('notify_success', t('Powiadom po wykonaniu')))),
      h('div', { class: 'ds-panel ds-sec' }, h('h2', null, t('Po starcie serwera')),
        row(t('Przywróć stan przedziałów po starcie Dockera'), t('Unraid po starcie uruchamia kontenery z autostartu — także te, które według harmonogramu mają być teraz wyłączone. Po włączeniu wtyczka po starcie Dockera zatrzyma/uruchomi je zgodnie z przedziałem, w którym akurat jesteśmy.'), sw('reconcile_on_start', t('Przywróć stan po starcie'))),
        row(t('Zwłoka po starcie Dockera (s)'), t('Czas na dokończenie autostartu Unraid, zanim wtyczka przywróci stan.'), num('boot_delay', 0, 900))),
      h('div', { class: 'ds-panel ds-sec' }, h('h2', null, t('Wygląd')), h('p', { class: 'ds-muted' }, t('Zapisywane tylko w tej przeglądarce.')),
        h('div', { class: 'ds-row' }, themes.map(([id, l, bg]) => h('button', { type: 'button', class: 'ds-theme-card', 'aria-pressed': String(DS.prefs.theme === id), onclick: () => pref('theme', id) }, h('i', { style: 'background:' + bg }), t(l)))),
        h('div', { class: 'ds-set' }, h('div', null, h('b', null, t('Kolor akcentu'))), h('div', { class: 'ds-swatches' }, Object.keys(accents).map((k) => h('button', { type: 'button', class: 'ds-sw', style: 'background:' + accents[k], title: k, 'aria-label': k, 'aria-pressed': String(DS.prefs.accent === k), onclick: () => pref('accent', k) })))),
        h('div', { class: 'ds-set' }, h('div', null, h('b', null, t('Gęstość widoku')), h('div', { class: 'ds-hint' }, t('Kompaktowa mieści więcej kart na ekranie.'))),
          h('div', { class: 'ds-seg' }, [['comfortable', 'Komfortowa'], ['compact', 'Kompaktowa']].map(([v, l]) => h('button', { type: 'button', 'aria-pressed': String(DS.prefs.density === v), onclick: () => pref('density', v) }, t(l)))))),
      h('div', { class: 'ds-panel ds-sec' }, h('h2', null, t('Kopia zapasowa i przenoszenie')), h('p', { class: 'ds-muted' }, t('Eksport zapisuje harmonogramy, grupy, zależności, listę chronionych i ustawienia do pliku JSON — możesz go wczytać na innym serwerze.')),
        h('div', { class: 'ds-row' }, btn(t('Eksportuj do pliku'), 'download', { onclick: exportCfg }), btn(t('Importuj z pliku'), 'upload', { onclick: () => file.click() }), file)),
      h('div', { class: 'ds-panel ds-sec' }, h('h2', null, t('Diagnostyka')),
        h('dl', { class: 'ds-kv' }, h('dt', null, t('Wersja')), h('dd', null, d.version), h('dt', null, t('Strefa czasowa (z systemu)')), h('dd', null, d.tz), h('dt', null, t('Docker')), h('dd', null, d.docker_ok ? t('połączono') : t('brak połączenia')),
          h('dt', null, t('Zegar (cron)')), h('dd', null, d.cron_active ? t('zarejestrowany — jeden tick na minutę') : d.cron_file ? t('NIE zarejestrowany w systemie (plik jest na pendrive)') : t('nieaktywny (brak aktywnych harmonogramów lub wtyczka wyłączona)')), h('dt', null, t('Ostatni tick')), h('dd', null, d.last_tick ? DS.fmtTs(d.last_tick) : t('jeszcze nie było')), h('dt', null, 'Compose Manager'), h('dd', null, d.compose_manager ? t('wykryty — jego stosy są na liście') : t('nie wykryty — stosy są wykrywane z Dockera')))));
  }

  async function exportCfg() {
    const r = await DS.api('export');
    if (!r.ok) return DS.toast(r.error, 'err');
    const a = h('a', { href: URL.createObjectURL(new Blob([JSON.stringify(r.config, null, 2)], { type: 'application/json' })), download: r.filename });
    document.body.appendChild(a); a.click(); a.remove();
    DS.toast(t('Wyeksportowano: {f}', { f: r.filename }));
  }
  async function importFile(f) {
    if (!f) return;
    let cfg;
    try { cfg = JSON.parse(await f.text()); } catch (e) { return DS.toast(t('To nie jest poprawny plik JSON.'), 'err'); }
    DS.openModal((m, close) => {
      let mode = 'merge';
      m.appendChild(h('h2', null, t('Import ustawień')));
      m.appendChild(h('p', { class: 'ds-muted' }, t('Plik: {f}. Co zrobić z istniejącą konfiguracją?', { f: f.name })));
      m.appendChild(h('div', { class: 'ds-stack', style: 'margin-top:10px' },
        [['merge', 'Dodaj do istniejących', 'Zachowuje to, co masz, i dopisuje zawartość pliku.'], ['replace', 'Zastąp wszystko', 'Usuwa obecne harmonogramy, grupy i ustawienia, i wczytuje plik.']].map(([v, l, dsc]) =>
          h('label', { class: 'ds-check' }, h('input', { type: 'radio', name: 'imode', value: v, checked: v === mode, onchange: () => (mode = v) }), h('div', null, h('b', null, t(l)), h('div', { class: 'ds-hint' }, t(dsc)))))));
      m.appendChild(h('div', { class: 'ds-modal-foot' }, btn(t('Anuluj'), 'x', { onclick: close }), btn(t('Importuj'), 'upload', { cls: 'primary', onclick: async () => {
        const r = await DS.api('import', { config: cfg, mode });
        close();
        if (!r.ok) return DS.toast(r.error, 'err');
        DS.toast(t('Zaimportowano: {s} harmonogramów, {g} grup.', { s: r.imported.schedules, g: r.imported.groups }) + (r.warnings && r.warnings.length ? ' ' + t('Pominięto niepoprawne wpisy: {n}.', { n: r.warnings.length }) : ''), r.warnings && r.warnings.length ? 'warn' : 'ok', 9000);
        DS.refresh(true);
      } })));
    }, { width: 520 });
  }

  /* ================= start + odświeżanie w tle ================= */
  DS.start = async () => {
    DS.root.replaceChildren(h('div', { class: 'ds-empty' }, t('Ładowanie…')));
    await DS.refresh();
    setInterval(() => {
      const busy = DS.busy.size > 0 || DS.modalOpen || document.hidden || (DS.shadow.activeElement && /INPUT|SELECT|TEXTAREA/.test(DS.shadow.activeElement.tagName));
      if (!busy && (S.tab === 'dash' || S.tab === 'sched' || S.tab === 'groups')) DS.refresh(true);
    }, 20000);
  };
})();
