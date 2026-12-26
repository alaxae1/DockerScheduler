/* Docker Scheduler — kreator harmonogramu, edytor grup i listy chronionych. */
(function () {
  'use strict';
  const DS = window.DS, h = DS.h, ic = DS.ic, t = DS.t, btn = DS.btn;

  const ACTION_HELP = {
    start: 'O wybranej godzinie włącza kontener. Jeśli już działa — nic się nie dzieje.',
    stop: 'O wybranej godzinie wyłącza kontener. Dane zostają, to jak zamknięcie programu.',
    restart: 'Wyłącza i od razu włącza ponownie, np. co noc, żeby odświeżyć usługę.',
    run_window: 'Włącza o godzinie początku, a wyłącza o końcu. Poza przedziałem jest wyłączony.',
    off_window: 'Wyłącza o godzinie początku, a włącza o końcu, np. przez cały weekend.',
  };
  const OFFSETS = ['tego samego dnia', 'następnego dnia', 'po 2 dniach', 'po 3 dniach', 'po 4 dniach', 'po 5 dniach', 'po 6 dniach'];
  const STEP_TITLES = [
    ['Co zaplanować?', 'Wybierz kontener, stos albo grupę, której ma dotyczyć harmonogram.'],
    ['Co ma się dziać?', 'Wybierz rodzaj akcji.'],
    ['Kiedy?', 'Ustaw dni i godziny.'],
    ['Gotowe do zapisu', 'Sprawdź podsumowanie i podgląd.'],
  ];

  /** Wspólny wybierak pozycji (kontenery/stosy/grupy) z wyszukiwarką. */
  function picker(kinds, selectedFn, onPick) {
    const list = h('div', { class: 'ds-picklist', role: 'listbox' });
    let q = '';
    const items = () => {
      const d = DS.data, out = [];
      if (kinds.includes('container')) d.containers.forEach((c) => out.push({ type: 'container', name: c.name, label: c.name, sub: c.image, icon: 'box', state: c.state }));
      if (kinds.includes('stack')) d.stacks.forEach((s) => out.push({ type: 'stack', name: s.name, label: s.display || s.name, sub: t('stos') + ' · ' + (s.services ? t('{n} usług', { n: s.services }) : t('liczba usług nieznana')), icon: 'layers', state: s.state }));
      if (kinds.includes('group')) d.groups.forEach((g) => out.push({ type: 'group', id: g.id, name: g.name, label: g.name, sub: t('{n} pozycji', { n: g.members.length }), icon: 'users' }));
      return out;
    };
    const draw = () => {
      const all = items().filter((x) => (x.label + ' ' + x.sub).toLowerCase().includes(q));
      DS.fill(list, all.length ? all.map((x) => {
        const sel = !!selectedFn(x);
        return h('button', { type: 'button', class: 'ds-pick', role: 'option', 'aria-pressed': String(sel), 'aria-selected': String(sel), onclick: () => { onPick(x); draw(); } },
          h('span', { class: 'ds-pick-ic' }, ic(x.icon, 18)),
          h('span', { class: 'ds-pick-tx' }, h('b', null, x.label), h('small', null, x.sub)),
          x.state ? h('span', { class: 'ds-dotstate st-' + x.state, title: t((DS.STATE[x.state] || DS.STATE.other)[0]) }) : null,
          h('span', { class: 'ds-pick-ck' }, ic('check', 16)));
      }) : h('div', { class: 'ds-empty' }, t('Brak pozycji.')));
    };
    draw();
    const box = h('div', { class: 'ds-picker' },
      h('div', { class: 'ds-search' }, ic('search', 16), h('input', { class: 'ds-input', type: 'search', placeholder: t('Szukaj po nazwie…'), 'aria-label': t('Szukaj'), oninput: (e) => { q = e.target.value.toLowerCase(); draw(); } })), list);
    box.redraw = draw;
    return box;
  }

  /** Nagłówek okna: tytuł, podtytuł i przycisk zamknięcia. */
  const modalHead = (title, sub, close) => h('div', { class: 'ds-modal-head' }, h('div', null, h('h2', null, title), sub ? h('p', { class: 'ds-modal-sub' }, sub) : null),
    h('button', { type: 'button', class: 'ds-x', 'aria-label': t('Zamknij'), title: t('Zamknij'), onclick: close }, ic('x', 18)));

  /* ================= kreator harmonogramu ================= */
  DS.editSchedule = (init, opts = {}) => {
    const d = DS.data;
    const draft = Object.assign({ label: '', enabled: true, target: null, action: 'stop', days: [1, 2, 3, 4, 5], time: '23:00', end_time: '07:00', end_day_offset: 1, date_from: '', date_to: '' }, init ? JSON.parse(JSON.stringify(init)) : {});
    if (!draft.end_time) draft.end_time = '07:00';
    delete draft.description; delete draft.next;
    draft.date_from = draft.date_from || ''; draft.date_to = draft.date_to || '';
    const isEdit = !!draft.id;
    let step = opts.step || (isEdit ? 4 : draft.target ? 2 : 1), kind = draft.target ? draft.target.type : 'container', useDates = !!(draft.date_from || draft.date_to), closeFn;
    const isWin = () => draft.action === 'run_window' || draft.action === 'off_window';
    const payload = () => {
      const p = { id: draft.id, label: draft.label, enabled: draft.enabled, target: draft.target, action: draft.action, days: draft.days, time: draft.time,
        end_time: isWin() ? draft.end_time : null, end_day_offset: isWin() ? +draft.end_day_offset : 0, date_from: useDates && draft.date_from ? draft.date_from : null, date_to: useDates && draft.date_to ? draft.date_to : null };
      if (!p.id) delete p.id;
      return p;
    };

    DS.openModal((m, close) => {
      closeFn = close;
      const head = h('div'), stepper = h('ol', { class: 'ds-stepper', 'aria-label': t('Kroki kreatora') });
      const body = h('div', { class: 'ds-wbody' }), preview = h('div'), foot = h('div', { class: 'ds-modal-foot' });
      DS.put(m, head, stepper, body, foot);
      let timer;

      const drawHead = () => DS.fill(head, modalHead(isEdit ? t('Edytuj harmonogram') : t('Nowy harmonogram'), t('Krok {n} z 4 — {s}', { n: step, s: t(STEP_TITLES[step - 1][0]) }), close));
      const drawSteps = () => DS.fill(stepper, ['Co?', 'Jak?', 'Kiedy?', 'Gotowe'].map((l, i) => {
        const n = i + 1, cls = n < step ? 'done' : n === step ? 'cur' : '';
        return h('li', { class: cls }, h('button', { type: 'button', class: 'ds-st ' + cls, 'aria-current': n === step ? 'step' : null, title: t(STEP_TITLES[i][0]),
          onclick: () => { if (n <= step || draft.target) { step = n; draw(); } } }, h('span', { class: 'n' }, n < step ? ic('check', 15) : String(n)), h('span', { class: 'l' }, t(l))));
      }));

      const refreshPreview = () => {
        clearTimeout(timer);
        timer = setTimeout(async () => {
          if (!draft.target) { DS.fill(preview); return; }
          const r = await DS.api('preview', { schedule: payload(), days: 7 });
          if (!r.ok) return;
          if (!r.valid) { DS.fill(preview, h('div', { class: 'ds-banner warn' }, ic('triangle-alert', 16), h('div', null, r.errors.join('; ')))); return; }
          const ev = [];
          r.occurrences.forEach((o) => { ev.push({ ts: o.begin_ts, a: o.begin_action }); if (o.end_ts) ev.push({ ts: o.end_ts, a: o.end_action }); });
          ev.sort((a, b) => a.ts - b.ts);
          DS.fill(preview, h('div', { class: 'ds-prevbox' }, h('div', { class: 'ds-label' }, ic('calendar-days', 15), t('Co się wydarzy w najbliższych 7 dniach')),
            ev.length ? h('div', { class: 'ds-prev' }, ev.map((e) => h('div', { class: 'ds-prev-row a-' + e.a }, h('span', { class: 'ds-prev-ic' }, ic(DS.ACTION[e.a].icon, 13)), h('b', null, DS.fmtTs(e.ts)), h('span', { class: 'ds-muted' }, t(DS.ACTION[e.a].short)))))
              : h('div', { class: 'ds-muted ds-small' }, t('W najbliższych 7 dniach nic się nie wydarzy (sprawdź dni tygodnia i zakres dat).'))));
        }, 200);
      };

      const step1 = () => h('div', { class: 'ds-stack' },
        h('div', { class: 'ds-seg ds-seg-full', role: 'group', 'aria-label': t('Rodzaj celu') }, [['container', 'Kontener', 'box'], ['stack', 'Stos Compose', 'layers'], ['group', 'Grupa', 'users']].map(([k, l, i]) => h('button', { type: 'button', 'aria-pressed': String(kind === k), onclick: () => { kind = k; draw(); } }, ic(i, 16), t(l)))),
        picker([kind], (x) => draft.target && draft.target.type === x.type && (x.type === 'group' ? draft.target.id === x.id : draft.target.name === x.name), (x) => { draft.target = x.type === 'group' ? { type: 'group', id: x.id } : { type: x.type, name: x.name }; drawFoot(); }),
        DS.help(t('Kontener to pojedyncza aplikacja (np. Plex). Stos Compose to kilka kontenerów zarządzanych razem. Grupa to Twój własny zestaw, który tworzysz w zakładce „Grupy i ochrona”.')));

      const choice = (a) => h('button', { type: 'button', class: 'ds-choice a-' + a, 'aria-pressed': String(draft.action === a), onclick: () => { draft.action = a; draw(); } },
        h('span', { class: 'ci' }, ic(DS.ACTION[a].icon, 20)), h('span', { class: 'ct' }, h('b', null, t(DS.ACTION[a].label)), h('span', { class: 'd' }, t(ACTION_HELP[a]))), h('span', { class: 'ck' }, ic('check', 16)));

      const step2 = () => h('div', { class: 'ds-stack' },
        h('div', { class: 'ds-target-chip' }, ic(draft.target && draft.target.type === 'stack' ? 'layers' : draft.target && draft.target.type === 'group' ? 'users' : 'box', 16), h('b', null, DS.targetLabel(draft.target))),
        h('div', { class: 'ds-group-h' }, t('W jednej chwili')), h('div', { class: 'ds-choices' }, ['start', 'stop', 'restart'].map(choice)),
        h('div', { class: 'ds-group-h' }, t('W przedziale czasu')), h('div', { class: 'ds-choices two' }, ['run_window', 'off_window'].map(choice)),
        DS.help(t('Wybierz „Uruchom” lub „Zatrzymaj”, jeśli chodzi o jedną chwilę w ciągu dnia. Wybierz „przedział”, jeśli to ma trwać od–do, np. kontener działa tylko 9:00–17:00.')));

      const step3 = () => {
        const dayBtns = DS.DAYS.map((n, i) => h('button', { type: 'button', class: 'ds-day', 'aria-pressed': String(draft.days.includes(i + 1)), title: DS.DAYS_FULL[i], 'aria-label': DS.DAYS_FULL[i],
          onclick: () => { const v = i + 1; draft.days = draft.days.includes(v) ? draft.days.filter((x) => x !== v) : draft.days.concat(v).sort(); draw(); } }, n));
        const quick = (label, days) => h('button', { type: 'button', class: 'ds-chip', 'aria-pressed': String(JSON.stringify(draft.days) === JSON.stringify(days)), onclick: () => { draft.days = days; draw(); } }, t(label));
        const timeIn = (key, label, icon) => h('div', { class: 'ds-field ds-timef' }, h('label', null, ic(icon, 14), label), h('input', { class: 'ds-input ds-time', type: 'time', value: draft[key], required: true, onchange: (e) => { draft[key] = e.target.value; refreshPreview(); } }));
        return h('div', { class: 'ds-stack' },
          h('section', { class: 'ds-card2' }, h('div', { class: 'ds-label' }, t('W które dni?')), h('div', { class: 'ds-days' }, dayBtns),
            h('div', { class: 'ds-chips' }, quick('Dni robocze', [1, 2, 3, 4, 5]), quick('Weekend', [6, 7]), quick('Codziennie', [1, 2, 3, 4, 5, 6, 7])),
            isWin() ? h('div', { class: 'ds-hint' }, t('Dla przedziałów dotyczy to dnia, w którym przedział się zaczyna.')) : null),
          h('section', { class: 'ds-card2' }, h('div', { class: 'ds-label' }, isWin() ? t('Przedział czasu') : t('O której godzinie?')),
            h('div', { class: 'ds-timerow' }, timeIn('time', isWin() ? t('Początek') : t('Godzina'), 'clock'),
              isWin() ? h('span', { class: 'ds-arrow' }, ic('arrow-right', 18)) : null, isWin() ? timeIn('end_time', t('Koniec'), 'clock') : null,
              isWin() ? h('div', { class: 'ds-field ds-timef' }, h('label', null, t('Koniec przypada')), h('select', { class: 'ds-select', onchange: (e) => { draft.end_day_offset = +e.target.value; refreshPreview(); } }, OFFSETS.map((o, i) => h('option', { value: i, selected: +draft.end_day_offset === i }, t(o))))) : null),
            isWin() ? DS.help(t('Jeśli przedział przechodzi przez północ (np. 22:00 → 6:00), wybierz „następnego dnia”. Dla „sobota 2:00 → niedziela 18:00” zaznacz sobotę i wybierz „następnego dnia”.')) : null),
          h('section', { class: 'ds-card2' }, h('label', { class: 'ds-check' }, h('input', { type: 'checkbox', checked: useDates, onchange: (e) => { useDates = e.target.checked; draw(); } }),
            h('div', null, h('b', null, t('Tylko w wybranym okresie')), h('div', { class: 'ds-hint' }, t('Np. na wakacje: od 1 lipca do 31 sierpnia. Poza tym okresem harmonogram nic nie robi.')))),
            useDates ? h('div', { class: 'ds-timerow' }, [['date_from', 'Od'], ['date_to', 'Do']].map(([k, l]) => h('div', { class: 'ds-field ds-timef' }, h('label', null, t(l)), h('input', { class: 'ds-input', type: 'date', value: draft[k], onchange: (e) => { draft[k] = e.target.value; refreshPreview(); } })))) : null),
          preview);
      };

      const step4 = () => {
        const warns = [];
        if (draft.target && draft.target.type !== 'group' && ['stop', 'restart', 'off_window'].includes(draft.action) && DS.isProtected(draft.target.type, draft.target.name)) warns.push(t('Ta pozycja jest chroniona — harmonogram jej nie zatrzyma (zdarzenia zostaną pominięte). Zdejmij ochronę w „Grupy i ochrona”.'));
        if (draft.target && draft.target.type === 'group') { const g = DS.byName(d.groups, 'id', draft.target.id); if (g && !g.members.length) warns.push(t('Ta grupa jest pusta.')); }
        const sumText = h('div', { class: 'ds-sum-tx' }, t('Sprawdzam…'));
        DS.api('preview', { schedule: payload(), days: 7 }).then((r) => { DS.fill(sumText, r.valid ? [h('b', null, DS.targetLabel(draft.target)), h('span', null, r.description)] : t('Uzupełnij poprzednie kroki: ') + r.errors.join('; ')); });
        return h('div', { class: 'ds-stack' }, h('div', { class: 'ds-sum', id: 'ds-sum' }, h('span', { class: 'ds-sum-ic a-' + draft.action }, ic(DS.ACTION[draft.action].icon, 22)), sumText),
          warns.map((w) => h('div', { class: 'ds-banner warn' }, ic('shield-check', 16), h('div', null, w))),
          h('div', { class: 'ds-field' }, h('label', { for: 'ds-label' }, t('Nazwa (opcjonalnie)')), h('input', { class: 'ds-input', id: 'ds-label', maxLength: 80, placeholder: t('np. Noc — oszczędzanie energii'), value: draft.label, oninput: (e) => (draft.label = e.target.value) })),
          h('label', { class: 'ds-check ds-card2' }, h('input', { type: 'checkbox', checked: draft.enabled, onchange: (e) => (draft.enabled = e.target.checked) }), h('div', null, h('b', null, t('Harmonogram aktywny')), h('div', { class: 'ds-hint' }, t('Odznacz, aby zapisać go wstrzymanego.')))), preview);
      };

      async function save() {
        const r = await DS.api('save_schedule', { schedule: payload() });
        if (!r.ok) return DS.toast(r.error, 'err', 8000);
        DS.toast(t('Zapisano harmonogram')); close(); DS.refresh(true);
      }
      async function sim() {
        const r = await DS.api('simulate_schedule', { schedule: payload() });
        if (!r.ok) return DS.toast(r.error, 'err');
        const lines = []; Object.keys(r.results).forEach((a) => r.results[a].forEach((x) => lines.push(t(DS.ACTION[a].short) + ': ' + x.target + ' — ' + x.message)));
        DS.toast(lines.join(' · ') || t('Brak pozycji do wykonania.'), 'warn', 12000);
      }

      function drawFoot() {
        DS.fill(foot,
          btn(t('Anuluj'), null, { cls: 'ghost', onclick: close }), h('span', { class: 'ds-grow' }),
          step > 1 ? btn(t('Wstecz'), 'chevron-left', { onclick: () => { step--; draw(); } }) : null,
          step === 4 ? btn(t('Symulacja'), 'flask-conical', { title: t('Pokaż, co by się wykonało — bez uruchamiania'), onclick: sim }) : null,
          step < 4 ? btn(t('Dalej'), 'arrow-right', { cls: 'primary keep rev', disabled: step === 1 && !draft.target, onclick: () => { if (step === 3 && !draft.days.length) return DS.toast(t('Wybierz co najmniej jeden dzień.'), 'warn'); step++; draw(); } })
            : btn(t('Zapisz harmonogram'), 'check', { cls: 'primary keep', onclick: save }));
      }
      function draw() {
        drawHead(); drawSteps();
        DS.fill(body, [step1, step2, step3, step4][step - 1]());
        drawFoot();
        if (step >= 3) refreshPreview();
      }
      draw();
    }, { width: 700 });
    return closeFn;
  };

  /* ================= grupy ================= */
  DS.editGroup = (init) => {
    const g = Object.assign({ name: '', members: [], delay: null }, init ? JSON.parse(JSON.stringify(init)) : {});
    DS.openModal((m, close) => {
      const membersBox = h('div', { class: 'ds-stack', style: 'gap:6px' });
      let pick;
      const drawMembers = () => DS.fill(membersBox, g.members.length ? g.members.map((x, i) => h('div', { class: 'ds-member' },
        h('span', { class: 'ds-member-n' }, String(i + 1)), ic(x.type === 'stack' ? 'layers' : 'box', 16), h('b', { class: 'ds-grow' }, x.name),
        btn('', 'chevron-left', { cls: 'icon sm', title: t('Wcześniej'), disabled: i === 0, onclick: () => { [g.members[i - 1], g.members[i]] = [g.members[i], g.members[i - 1]]; drawMembers(); } }),
        btn('', 'chevron-right', { cls: 'icon sm', title: t('Później'), disabled: i === g.members.length - 1, onclick: () => { [g.members[i + 1], g.members[i]] = [g.members[i], g.members[i + 1]]; drawMembers(); } }),
        btn('', 'x', { cls: 'icon sm danger', title: t('Usuń z grupy'), onclick: () => { g.members.splice(i, 1); drawMembers(); pick.redraw(); } }))) : h('div', { class: 'ds-muted' }, t('Dodaj pozycje z listy poniżej.')));
      const has = (x) => g.members.some((mm) => mm.type === x.type && mm.name === x.name);
      pick = picker(['container', 'stack'], has, (x) => { const i = g.members.findIndex((mm) => mm.type === x.type && mm.name === x.name); if (i >= 0) g.members.splice(i, 1); else g.members.push({ type: x.type, name: x.name }); drawMembers(); });
      DS.put(m, modalHead(g.id ? t('Edytuj grupę') : t('Nowa grupa'), t('Grupa uruchamia się w podanej kolejności, a zatrzymuje w odwrotnej.'), close),
        h('div', { class: 'ds-stack', style: 'margin-top:14px' },
          h('div', { class: 'ds-field' }, h('label', { for: 'ds-gname' }, t('Nazwa grupy')), h('input', { class: 'ds-input', id: 'ds-gname', maxLength: 60, value: g.name, placeholder: t('np. Multimedia'), oninput: (e) => (g.name = e.target.value) })),
          h('div', { class: 'ds-field' }, h('label', { for: 'ds-gdelay' }, t('Opóźnienie między pozycjami (s) — puste = domyślne')), h('input', { class: 'ds-input', id: 'ds-gdelay', type: 'number', min: 0, max: 3600, value: g.delay == null ? '' : g.delay, oninput: (e) => (g.delay = e.target.value === '' ? null : +e.target.value) }),
            DS.help(t('Gdy grupa się uruchamia, kontenery startują po kolei, a między nimi jest przerwa — np. żeby baza danych zdążyła wystartować przed aplikacją. Zatrzymanie odbywa się w odwrotnej kolejności.'))),
          h('div', { class: 'ds-field' }, h('span', { class: 'ds-label' }, t('Kolejność uruchamiania')), membersBox),
          h('div', { class: 'ds-field' }, h('span', { class: 'ds-label' }, t('Dodaj lub usuń pozycje (kliknij)')), pick)),
        h('div', { class: 'ds-modal-foot' }, btn(t('Anuluj'), null, { cls: 'ghost', onclick: close }), h('span', { class: 'ds-grow' }), btn(t('Zapisz grupę'), 'check', { cls: 'primary keep', onclick: async () => {
          const r = await DS.api('save_group', { group: { id: g.id, name: g.name, members: g.members, delay: g.delay } });
          if (!r.ok) return DS.toast(r.error, 'err'); DS.toast(t('Zapisano grupę')); close(); DS.refresh(true);
        } })));
      drawMembers();
    }, { width: 660 });
  };

  /* ================= lista chronionych ================= */
  DS.editProtected = () => {
    const list = DS.data.protected.map((p) => ({ type: p.type, name: p.name }));
    DS.openModal((m, close) => {
      const has = (x) => list.some((p) => p.type === x.type && p.name === x.name);
      DS.put(m, modalHead(t('Chronione pozycje'), t('Zaznaczone pozycje nie zostaną zatrzymane ani zrestartowane przez harmonogram.'), close),
        h('div', { style: 'margin-top:14px' }, picker(['container', 'stack'], has, (x) => { const i = list.findIndex((p) => p.type === x.type && p.name === x.name); if (i >= 0) list.splice(i, 1); else list.push({ type: x.type, name: x.name }); })),
        h('div', { class: 'ds-modal-foot' }, btn(t('Anuluj'), null, { cls: 'ghost', onclick: close }), h('span', { class: 'ds-grow' }), btn(t('Zapisz'), 'check', { cls: 'primary keep', onclick: async () => {
          const r = await DS.api('save_protected', { protected: list });
          if (!r.ok) return DS.toast(r.error, 'err'); DS.toast(t('Zapisano')); close(); DS.refresh(true);
        } })));
    }, { width: 580 });
  };
})();
