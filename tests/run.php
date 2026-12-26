<?php
/** Testy bez zależności: php tests/run.php. Używają atrap docker/update_cron w katalogu tymczasowym (bez Unraida). */
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/ds-test-' . getmypid();
mkdir($tmp . '/flash', 0777, true); mkdir($tmp . '/ram', 0777, true); mkdir($tmp . '/state', 0777, true);
$fakeDocker = $tmp . '/docker';
file_put_contents($fakeDocker, <<<'SH'
#!/bin/bash
# stateful fake docker: stan kontenera w $DS_TEST_STATE/<nazwa> (domyślnie "exited" dla web, "running" dla db i app)
echo "$@" >> "$DS_TEST_LOG"
st() { f="$DS_TEST_STATE/$1"; if [ -f "$f" ]; then cat "$f"; else [ "$1" = web ] && echo exited || echo running; fi; }
case "$1" in
  ps) [ -f "$DS_TEST_STATE/.down" ] && { echo "Cannot connect to the Docker daemon" >&2; exit 1; }; for n in web db app; do s=$(st $n); echo "{\"ID\":\"id$n\",\"Names\":\"$n\",\"Image\":\"img\",\"State\":\"$s\",\"Status\":\"$s\",\"Labels\":\"\"}"; done;;
  inspect) echo '[{"Id":"idweb","Name":"/web","HostConfig":{"NetworkMode":"bridge"},"Config":{"Labels":{}}},{"Id":"iddb","Name":"/db","HostConfig":{"NetworkMode":"bridge"},"Config":{"Labels":{}}},{"Id":"idapp","Name":"/app","HostConfig":{"NetworkMode":"container:idweb"},"Config":{"Labels":{}}}]';;
  stop) n="${@: -1}"; sleep "${DS_TEST_SLOW:-0}"; echo exited > "$DS_TEST_STATE/$n";;
  unpause) echo running > "$DS_TEST_STATE/$2";;
  start) if [ "$(st "$2")" = paused ]; then echo "cannot start a paused container, try unpause instead" >&2; exit 1; fi; echo running > "$DS_TEST_STATE/$2";;
  restart) n="${@: -1}"; echo running > "$DS_TEST_STATE/$n";;
  compose) echo "[]";;
esac
exit 0
SH);
$fakeCron = $tmp . '/update_cron';
file_put_contents($fakeCron, "#/bin/bash\n[ -f \"\$DS_TEST_CRON_OK\" ] || exit 3\ncat \"\$DS_FLASH_DIR\"/*.cron > \"\$DS_CRONTAB\"\n"); // bez „!” — jak w Unraid
// atrapa dcron: „crontab -c <katalog> <plik>” podmienia <katalog>/crontab; bez -c wpis trafiłby nie tam, gdzie czyta crond Unraida
$fakeCrontab = $tmp . '/crontab-bin';
file_put_contents($fakeCrontab, "#!/bin/bash\n[ \"\$1\" = -c ] || exit 1\ncp \"\$3\" \"\$2/crontab\"\n");
chmod($fakeCrontab, 0755);
chmod($fakeDocker, 0755);
$env = ['DS_FLASH_DIR' => $tmp . '/flash', 'DS_RAM_DIR' => $tmp . '/ram', 'DS_DOCKER_BIN' => $fakeDocker, 'DS_UPDATE_CRON' => $fakeCron,
        'DS_CRONTAB' => $tmp . '/crontab', 'DS_CRONTAB_BIN' => $fakeCrontab, 'DS_TZ' => 'UTC', 'DS_TEST_LOG' => $tmp . '/docker.log', 'DS_TEST_CRON_OK' => $tmp . '/cron-ok', 'DS_TEST_STATE' => $tmp . '/state'];
foreach ($env as $k => $v) putenv("$k=$v");
file_put_contents($env['DS_CRONTAB'], "# root\n");

require __DIR__ . '/../src/include/bootstrap.php';
use DS\{Api, Compose, Config, Cron, Docker, Util};

$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void { global $fail; echo ($ok ? 'OK   ' : 'FAIL ') . $name . ($ok || $extra === '' ? '' : " — $extra") . "\n"; if (!$ok) $fail++; }

/* 1. Akcja „act” — czasownik w polu op (regresja: pole action nadpisywało nazwę wywołania) */
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'web']], 'op' => 'start']);
check('act/start zwraca ok', ($r['ok'] ?? false) === true, json_encode($r));
check('act/start: wynik "ok"', ($r['results'][0]['result'] ?? '') === 'ok', json_encode($r));
check('docker start web został wywołany', str_contains((string)@file_get_contents($env['DS_TEST_LOG']), 'start web'));
$r = Api::handle('start', ['targets' => []]);
check('czasownik jako nazwa wywołania jest odrzucany', ($r['ok'] ?? true) === false);
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'web']], 'op' => 'nope']);
check('niepoprawny op → błąd', ($r['ok'] ?? true) === false);

/* 2. Grupa: natychmiast (bez opóźnienia) */
$g = Api::handle('save_group', ['group' => ['name' => 'G', 'members' => [['type' => 'container', 'name' => 'web'], ['type' => 'container', 'name' => 'web']], 'delay' => 30]]);
check('zapis grupy', ($g['ok'] ?? false) === true, json_encode($g));
$t0 = microtime(true);
$r = Api::handle('act', ['targets' => [['type' => 'group', 'id' => $g['id'] ?? 'x']], 'op' => 'start', 'immediate' => true]);
check('Uruchom grupę nie czeka na opóźnienie', ($r['ok'] ?? false) && microtime(true) - $t0 < 10, json_encode($r));

/* 3. Cron: rejestracja, ponowienie, plan B */
$sched = ['schedule' => ['target' => ['type' => 'container', 'name' => 'web'], 'action' => 'start', 'enabled' => true, 'days' => [1,2,3,4,5,6,7], 'time' => '08:00']];
$s = Api::handle('save_schedule', $sched);
check('zapis harmonogramu', ($s['ok'] ?? false) === true, json_encode($s));
check('plik crona utworzony', Cron::installed());
// update_cron zawodzi (brak $DS_TEST_CRON_OK) → plan B dopisuje wpis do crontaba
check('plan B: wpis w crontabie mimo błędu update_cron', Cron::registered());
// symulacja: wpis zniknął po „restarcie”, a plik został na pendrive
file_put_contents($env['DS_CRONTAB'], "# root\n");
touch($env['DS_TEST_CRON_OK']);
$st = Api::handle('state', []);
check('state samo rejestruje cron', ($st['cron_active'] ?? false) === true && Cron::registered(), json_encode([$st['cron_active'] ?? null, $st['cron_error'] ?? null]));
file_put_contents($env['DS_CRONTAB'], "# root\n");
Cron::sync(Config::load());
check('sync ponownie rejestruje przy istniejącym pliku', Cron::registered());
$cfg = Config::load();
foreach ($cfg['schedules'] as &$x) $x['enabled'] = false; unset($x);
check('brak aktywnych harmonogramów → cron niepotrzebny', Cron::desired($cfg) === '');

/* 4. Frontend: czasownik nie może nadpisać nazwy wywołania */
$core = (string)file_get_contents(__DIR__ . '/../src/assets/core.js');
check('core.js: action ustawiane po danymi', str_contains($core, 'Object.assign({}, data, { action })'));
check('core.js: czasownik w polu op', substr_count($core, 'op: action') === 2 && substr_count($core, 'DS.act(Object.assign(') === 2);


/* 5. Zatrzymaj / Restart — pełny przepływ, w tym potwierdzenie zależności i ochrona */
$stopDb = ['targets' => [['type' => 'container', 'name' => 'db']], 'op' => 'stop'];
$r = Api::handle('act', $stopDb);
check('Zatrzymaj: działający kontener bez zależnych → wykonano', ($r['results'][0]['result'] ?? '') === 'ok', json_encode($r));
check('Zatrzymaj: wywołano docker stop -t 30 db', str_contains((string)file_get_contents($env['DS_TEST_LOG']), 'stop -t 30 db'));
check('Zatrzymaj: stan kontenera faktycznie się zmienił', trim((string)@file_get_contents($tmp . '/state/db')) === 'exited');
$r = Api::handle('act', $stopDb);
check('Zatrzymaj: już zatrzymany → pominięto z komunikatem', ($r['results'][0]['result'] ?? '') === 'skipped' && ($r['results'][0]['message'] ?? '') !== '', json_encode($r));
$stopWeb = ['targets' => [['type' => 'container', 'name' => 'web']], 'op' => 'stop'];
file_put_contents($tmp . '/state/web', "running\n");
$r = Api::handle('act', $stopWeb);
check('Zatrzymaj: zależny kontener (app ← web) → prośba o potwierdzenie', ($r['needs_confirm'] ?? false) === true && !empty($r['warnings']), json_encode($r));
check('Zatrzymaj: bez potwierdzenia nic nie zatrzymano', trim((string)file_get_contents($tmp . '/state/web')) === 'running');
$r = Api::handle('act', $stopWeb + ['confirm' => true]);
check('Zatrzymaj: z potwierdzeniem → wykonano', ($r['results'][0]['result'] ?? '') === 'ok' && trim((string)file_get_contents($tmp . '/state/web')) === 'exited', json_encode($r));
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'db']], 'op' => 'restart', 'confirm' => true]);
check('Restart: wykonano, kontener działa', ($r['results'][0]['result'] ?? '') === 'ok' && trim((string)file_get_contents($tmp . '/state/db')) === 'running', json_encode($r));
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'nie-ma']], 'op' => 'stop']);
check('Zatrzymaj: nieistniejący kontener → błąd widoczny dla UI', ($r['results'][0]['result'] ?? '') === 'error' && !empty($r['results'][0]['message']), json_encode($r));
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => '../x; rm']], 'op' => 'stop']);
check('Niepoprawna nazwa kontenera jest odrzucana', ($r['ok'] ?? true) === false);
$r = Api::handle('act', ['targets' => [], 'op' => 'stop']);
check('Pusta lista celów → błąd', ($r['ok'] ?? true) === false);

/* Ochrona dotyczy harmonogramu, nie ręcznego kliknięcia (regresja: Zatrzymaj „nie działało” dla chronionych) */
Api::handle('save_protected', ['protected' => [['type' => 'container', 'name' => 'db']]]);
$r = Api::handle('act', $stopDb);
check('Chroniony kontener: ręczne Zatrzymaj prosi o potwierdzenie z informacją', ($r['needs_confirm'] ?? false) === true && str_contains(implode(' ', $r['warnings'] ?? []), 'chroniony'), json_encode($r));
$r = Api::handle('act', $stopDb + ['confirm' => true]);
check('Chroniony kontener: ręczne Zatrzymaj z potwierdzeniem działa', ($r['results'][0]['result'] ?? '') === 'ok' && trim((string)file_get_contents($tmp . '/state/db')) === 'exited', json_encode($r));
file_put_contents($tmp . '/state/db', "running\n");
$ex = new DS\Executor(Config::load());
$u = $ex->runUnit(['type' => 'container', 'name' => 'db'], 'stop', 'schedule');
check('Chroniony kontener: harmonogram nadal go nie zatrzyma', $u['result'] === 'skipped' && trim((string)file_get_contents($tmp . '/state/db')) === 'running', json_encode($u));
Api::handle('save_protected', ['protected' => []]);

/* 6. Grupy: zatrzymanie w odwrotnej kolejności, usuwanie, blokada usuwania używanej grupy */
file_put_contents($tmp . '/state/web', "exited\n"); file_put_contents($tmp . '/state/db', "running\n"); file_put_contents($tmp . '/state/app', "running\n");
$g2 = Api::handle('save_group', ['group' => ['name' => 'Stos', 'members' => [['type' => 'container', 'name' => 'db'], ['type' => 'container', 'name' => 'app']], 'delay' => 0]]);
file_put_contents($env['DS_TEST_LOG'], '');
$r = Api::handle('act', ['targets' => [['type' => 'group', 'id' => $g2['id']]], 'op' => 'stop', 'confirm' => true]);
$log = (string)file_get_contents($env['DS_TEST_LOG']);
check('Zatrzymaj grupę: obie pozycje, odwrotna kolejność', count($r['results'] ?? []) === 2 && strpos($log, 'stop -t 30 app') < strpos($log, 'stop -t 30 db') && str_contains($log, 'stop -t 30 app'), json_encode($r) . $log);
$r = Api::handle('act', ['targets' => [['type' => 'group', 'id' => 'deadbeef']], 'op' => 'stop', 'confirm' => true]);
check('Grupa nieistniejąca → błąd', ($r['ok'] ?? true) === false);
$r = Api::handle('save_schedule', ['schedule' => ['target' => ['type' => 'group', 'id' => $g2['id']], 'action' => 'stop', 'enabled' => true, 'days' => [1], 'time' => '23:00']]);
$sid = $r['id'] ?? '';
$r = Api::handle('delete_group', ['id' => $g2['id']]);
check('Usuń grupę używaną przez harmonogram → odmowa z komunikatem', ($r['ok'] ?? true) === false && !empty($r['error']), json_encode($r));
$r = Api::handle('delete_schedule', ['id' => $sid]);
check('Usuń harmonogram', ($r['ok'] ?? false) === true && !array_filter(Config::load()['schedules'], fn($x) => $x['id'] === $sid));
$r = Api::handle('delete_group', ['id' => $g2['id']]);
check('Usuń grupę', ($r['ok'] ?? false) === true && !array_filter(Config::load()['groups'], fn($x) => $x['id'] === $g2['id']));

/* 7. Pozostałe przyciski: przełącznik harmonogramu, ustawienia, ochrona, symulacja, podgląd, kalendarz, historia, eksport/import */
$mk = Api::handle('save_schedule', ['schedule' => ['target' => ['type' => 'container', 'name' => 'db'], 'action' => 'stop', 'enabled' => true, 'days' => [1,2,3,4,5], 'time' => '23:00']]);
$id = $mk['id'] ?? '';
$mine = fn() => array_values(array_filter(Config::load()['schedules'], fn($x) => $x['id'] === $id))[0];
$nSched = count(Config::load()['schedules']);
$r = Api::handle('toggle_schedule', ['id' => $id, 'enabled' => false]);
check('Przełącznik harmonogramu: wyłącz', ($r['ok'] ?? false) && $mine()['enabled'] === false);
$r = Api::handle('toggle_schedule', ['id' => $id, 'enabled' => true]);
check('Przełącznik harmonogramu: włącz', ($r['ok'] ?? false) && $mine()['enabled'] === true);
$r = Api::handle('save_settings', ['settings' => ['dry_run' => true, 'stop_timeout' => 45]]);
check('Ustawienia: zapis', ($r['ok'] ?? false) && Config::load()['settings']['dry_run'] === true && Config::load()['settings']['stop_timeout'] === 45, json_encode($r));
file_put_contents($tmp . '/state/app', "running\n");
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'app']], 'op' => 'stop', 'confirm' => true]);
check('Tryb symulacji: ręczne Zatrzymaj niczego nie zmienia', ($r['results'][0]['result'] ?? '') === 'dry-run' && trim((string)file_get_contents($tmp . '/state/app')) === 'running', json_encode($r));
Api::handle('save_settings', ['settings' => ['dry_run' => false, 'stop_timeout' => 30]]);
$r = Api::handle('save_settings', ['settings' => ['stop_timeout' => 'abc']]);
check('Ustawienia: niepoprawna wartość jest odrzucona lub poprawiona', ($r['ok'] ?? false) === false || is_int(Config::load()['settings']['stop_timeout']));
$r = Api::handle('simulate_schedule', ['schedule' => $mine()]);
check('Symulacja harmonogramu', ($r['ok'] ?? false) === true && isset($r['results']['stop']), json_encode($r));
$r = Api::handle('preview', ['schedule' => $mine(), 'days' => 7]);
check('Podgląd kreatora', ($r['ok'] ?? false) && ($r['valid'] ?? false) && count($r['occurrences']) > 0, json_encode($r));
$r = Api::handle('calendar', []);
check('Kalendarz', ($r['ok'] ?? false) === true && count($r['occurrences']) > 0);
$r = Api::handle('history', []);
check('Historia zawiera wpisy akcji', ($r['ok'] ?? false) && count($r['entries']) > 0);
$r = Api::handle('export', []);
check('Eksport', ($r['ok'] ?? false) && isset($r['config']['schedules']));
$cfgOut = $r['config'];
$r = Api::handle('import', ['config' => $cfgOut, 'mode' => 'merge']);
check('Import (merge)', ($r['ok'] ?? false) === true && count(Config::load()['schedules']) === $nSched * 2, json_encode($r));
$r = Api::handle('import', ['config' => $cfgOut, 'mode' => 'replace']);
check('Import (replace)', ($r['ok'] ?? false) === true && count(Config::load()['schedules']) === $nSched, json_encode($r));
$r = Api::handle('register_cron', []);
check('Przycisk „Zarejestruj zegar teraz”', ($r['ok'] ?? false) === true && Cron::registered(), json_encode($r));
$r = Api::handle('clear_history', []);
check('Wyczyść historię', ($r['ok'] ?? false) && Api::handle('history', [])['entries'] === []);
$r = Api::handle('delete_schedule', ['id' => 'zzzz']);
check('Niepoprawne ID → błąd walidacji', ($r['ok'] ?? true) === false);

/* 7b. Zależności: włączenie jednej pozycji włącza wymagane, zatrzymanie zwalnia nieużywane */
$setSt = function (array $m) use ($tmp) { foreach ($m as $n => $v) file_put_contents("$tmp/state/$n", "$v\n"); DS\Docker::invalidate(); file_put_contents(getenv('DS_TEST_LOG'), ''); };
$getSt = fn(string $n) => trim((string)file_get_contents("$tmp/state/$n"));
$C = fn(string $n) => ['type' => 'container', 'name' => $n];
$dlog = fn() => (string)file_get_contents(getenv('DS_TEST_LOG'));
$dep = fn(string $t, array $needs, bool $sw = false) => Api::handle('save_dependency', ['dependency' => ['target' => $C($t), 'needs' => array_map($C, $needs), 'stop_with' => $sw]]);
$cfg0 = Config::load(); $cfg0['settings']['dry_run'] = false; $cfg0['settings']['default_delay'] = 0; $cfg0['protected'] = []; $cfg0['dependencies'] = []; Config::save($cfg0);
$r = $dep('db', ['web'], true);
check('Zależność: zapis', ($r['ok'] ?? false) && count(Api::handle('state', [])['dependencies']) === 1, json_encode($r));
$setSt(['web' => 'exited', 'db' => 'exited', 'app' => 'exited']);
$r = Api::handle('act', ['targets' => [$C('db')], 'op' => 'start']);
check('Zależność: start db najpierw uruchamia web', $getSt('web') === 'running' && $getSt('db') === 'running' && strpos($dlog(), 'start web') < strpos($dlog(), 'start db'), json_encode($r));
check('Zależność: wynik mówi, kto jej wymaga', str_contains($r['results'][0]['message'] ?? '', 'wymagany przez db'), json_encode($r));
$setSt(['web' => 'running', 'db' => 'exited', 'app' => 'exited']);
$r = Api::handle('act', ['targets' => [$C('db')], 'op' => 'start']);
check('Zależność: działająca nie jest ruszana', count($r['results']) === 1 && !str_contains($dlog(), 'start web'), json_encode($r));
$r = Api::handle('act', ['targets' => [$C('web')], 'op' => 'stop']);
check('Zależność: zatrzymanie wymaganej pozycji ostrzega', ($r['needs_confirm'] ?? false) && str_contains(implode(' ', $r['warnings']), 'web ← db'), json_encode($r));
$r = Api::handle('act', ['targets' => [$C('db')], 'op' => 'stop']);
check('Zależność: nieużywana zatrzymuje się razem (stop_with)', $getSt('db') === 'exited' && $getSt('web') === 'exited' && strpos($dlog(), 'db') < strrpos($dlog(), 'stop -t 30 web'), json_encode($r) . $dlog());
$setSt(['web' => 'running', 'db' => 'running', 'app' => 'running']); // app korzysta z web (sieć kontenera)
$r = Api::handle('act', ['targets' => [$C('db')], 'op' => 'stop']);
check('Zależność: używana przez inny kontener zostaje', $getSt('db') === 'exited' && $getSt('web') === 'running', json_encode($r));
Api::handle('save_protected', ['protected' => [$C('web')]]);
$setSt(['web' => 'running', 'db' => 'running', 'app' => 'exited']);
Api::handle('act', ['targets' => [$C('db')], 'op' => 'stop']);
check('Zależność: chroniona zostaje', $getSt('web') === 'running');
Api::handle('save_protected', ['protected' => [$C('db')]]);
$setSt(['web' => 'running', 'db' => 'running', 'app' => 'exited']);
(new DS\Executor(Config::load()))->runMany([$C('db') + ['delay' => 0]], 'stop', 'schedule');
check('Zależność: gdy harmonogram pominął chroniony db, web też zostaje', $getSt('web') === 'running' && $getSt('db') === 'running');
Api::handle('save_protected', ['protected' => []]);
$dep('db', ['web'], false);
$setSt(['web' => 'running', 'db' => 'running', 'app' => 'exited']);
Api::handle('act', ['targets' => [$C('db')], 'op' => 'stop']);
check('Zależność: bez stop_with wymagana pozycja zostaje', $getSt('web') === 'running');
$setSt(['web' => 'exited', 'db' => 'exited', 'app' => 'exited']);
(new DS\Executor(Config::load()))->runMany([$C('db') + ['delay' => 0]], 'start', 'schedule');
check('Zależność: działa też w harmonogramie', $getSt('web') === 'running' && $getSt('db') === 'running');
$setSt(['web' => 'exited', 'db' => 'running', 'app' => 'exited']);
$r = Api::handle('act', ['targets' => [$C('db')], 'op' => 'restart', 'confirm' => true]);
check('Zależność: restart uruchamia brakującą, nie restartuje jej', $getSt('web') === 'running' && str_contains($dlog(), 'start web') && str_contains($dlog(), 'restart -t 30 db'), $dlog());
$dep('web', ['app']);
$r = $dep('app', ['db']);
check('Zależność: pętla przez trzy pozycje jest odrzucana', ($r['ok'] ?? true) === false && str_contains($r['error'], 'pętla') && count(Config::load()['dependencies']) === 2, json_encode($r));
check('Zależność: pozycja nie może wymagać siebie', ($dep('app', ['app'])['ok'] ?? true) === false);
$setSt(['web' => 'exited', 'db' => 'exited', 'app' => 'exited']);
Api::handle('act', ['targets' => [$C('db')], 'op' => 'start']);
check('Zależność: łańcuch db → web → app startuje od końca', strpos($dlog(), 'start app') < strpos($dlog(), 'start web') && strpos($dlog(), 'start web') < strpos($dlog(), 'start db') && str_contains($dlog(), 'start app'), $dlog());
$exp = Api::handle('export', [])['config'];
Api::handle('import', ['config' => $exp, 'mode' => 'merge']);
check('Zależność: eksport i import (scalanie) bez duplikatów', count(Config::load()['dependencies']) === 2);
$dep('db', []); $dep('web', []);
check('Zależność: pusta lista usuwa wpis', Config::load()['dependencies'] === []);

/* 8. Frontend: spójność z API (każde DS.api('x') istnieje w ACTIONS, brak pola „action” w danych, stan ładowania) */
$apiSrc = (string)file_get_contents(__DIR__ . '/../src/include/Api.php');
preg_match("/ACTIONS = \[(.*?)\];/s", $apiSrc, $m);
preg_match_all("/'([a-z_]+)'/", $m[1], $mm);
$known = $mm[1];
$bad = [];
foreach (glob(__DIR__ . '/../src/assets/*.js') as $f) {
    $js = (string)file_get_contents($f);
    preg_match_all("/DS\.api\('([a-z_]+)'/", $js, $calls);
    foreach ($calls[1] as $c) if (!in_array($c, $known, true)) $bad[] = basename($f) . ':' . $c;
    if (preg_match("/DS\.api\('[a-z_]+',\s*\{[^}]*\baction\s*:/", $js)) $bad[] = basename($f) . ': pole action w danych';
}
check('Wszystkie wywołania DS.api trafiają w istniejące akcje', !$bad, implode(', ', $bad));
$views = (string)file_get_contents(__DIR__ . '/../src/assets/views.js');
check('Karta: przyciski blokowane i ze spinnerem podczas akcji', str_contains($views, "busy: bv === 'stop'") && str_contains($views, 'DS.busy.get(key)'));
check('Odświeżanie w tle nie przerywa trwającej akcji', str_contains($views, 'DS.busy.size > 0'));
check('core.js: podwójne kliknięcie jest blokowane', str_contains($core, 'DS.busy.has(k)'));

/* 9. Akcja w tle (regresja 0.3.4: limit 60 s nginx przerywał zatrzymywanie dużych grup) */
$set = static function (string $n, string $st) use ($tmp) { file_put_contents("$tmp/state/$n", "$st\n"); Docker::invalidate(); };
$get = static fn(string $n) => trim((string)@file_get_contents("$tmp/state/$n"));
$wait = static function (string $id): array { for ($i = 0; $i < 100; $i++) { $j = Api::handle('job', ['id' => $id]); if (!in_array($j['status'] ?? '', ['queued', 'running'], true)) return $j; usleep(100000); } return $j; };
Api::handle('save_settings', ['settings' => ['default_delay' => 0]]);
putenv('DS_TEST_SLOW=1');
$set('db', 'running'); $set('app', 'running');
$t0 = microtime(true);
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'db'], ['type' => 'container', 'name' => 'app']], 'op' => 'stop', 'confirm' => true, 'background' => true]);
$took = microtime(true) - $t0;
check('Akcja w tle: żądanie wraca od razu z numerem zadania', isset($r['job']) && $took < 0.9 && $get('app') === 'running', json_encode($r) . " $took s");
$j = $wait((string)($r['job'] ?? ''));
check('Akcja w tle: wynik ma obie pozycje', ($j['status'] ?? '') === 'done' && array_column($j['results'] ?? [], 'result') === ['ok', 'ok'], json_encode($j));
check('Akcja w tle: kontenery zatrzymane', $get('db') === 'exited' && $get('app') === 'exited');
putenv('DS_TEST_SLOW=2');
$set('db', 'running');
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'db']], 'op' => 'stop', 'confirm' => true, 'background' => true]);
usleep(700000);
$run = Api::handle('job', ['id' => $r['job']]);
exec('pkill -9 -f ' . escapeshellarg('ds-job ' . $r['job']));
usleep(1800000); // blokadę trzyma też trwające jeszcze „docker stop” — zadanie uznajemy za przerwane dopiero po nim
$j = Api::handle('job', ['id' => $r['job']]);
check('Akcja w tle: przerwany proces → błąd zamiast wiecznego oczekiwania', ($run['status'] ?? '') === 'running' && ($j['ok'] ?? true) === false && !empty($j['error']), json_encode([$run, $j]));
putenv('DS_TEST_SLOW');
check('Zadanie: nieznane lub niepoprawne ID → błąd', Api::handle('job', ['id' => 'deadbeef'])['ok'] === false && Api::handle('job', ['id' => '../x'])['ok'] === false);

/* 10. Kontener wstrzymany (Pause) */
$set('db', 'paused');
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'db']], 'op' => 'start']);
check('Wstrzymany: Uruchom wznawia', ($r['results'][0]['result'] ?? '') === 'ok' && $get('db') === 'running', json_encode($r));
$set('db', 'paused');
$r = Api::handle('act', ['targets' => [['type' => 'container', 'name' => 'db']], 'op' => 'stop', 'confirm' => true]);
check('Wstrzymany: Zatrzymaj zatrzymuje', ($r['results'][0]['result'] ?? '') === 'ok' && $get('db') === 'exited', json_encode($r));

/* 11. Pamięć podręczna stanu */
touch("$tmp/state/.down"); Docker::invalidate();
$a = Api::handle('state', []); $b = Api::handle('state', []);
check('Docker niedostępny: błąd widać przy każdym odczycie', $a['docker_ok'] === false && $b['docker_ok'] === false && $b['docker_error'] !== '');
unlink("$tmp/state/.down");
check('Docker wrócił: lista od razu wraca', count(Api::handle('state', [])['containers']) === 3);
Docker::invalidate();
Docker::cached('wyscig', static function () { Docker::invalidate(); return ['stary']; });
check('Odczyt rozpoczęty przed akcją nie zapisuje starego stanu', Docker::cached('wyscig', static fn() => ['nowy']) === ['nowy']);

/* 12. Zegar: plan B przez „crontab -c” */
unlink($env['DS_TEST_CRON_OK']);
file_put_contents($env['DS_CRONTAB'], "# root\n");
Cron::register(Config::load());
check('Plan B: wpis dodany przez crontab -c, reszta zachowana', Cron::registered() && str_starts_with((string)file_get_contents($env['DS_CRONTAB']), "# root\n"));

/* 13. Uszkodzony config.json → kopia */
Api::handle('save_group', ['group' => ['name' => 'Kopia', 'members' => []]]);
Api::handle('save_settings', ['settings' => ['boot_delay' => 91]]);
file_put_contents(Config::path(), '');
check('Pusty config.json: konfiguracja z kopii .bak', in_array('Kopia', array_column(Config::load()['groups'], 'name'), true));
Api::handle('save_settings', ['settings' => ['boot_delay' => 92]]);
check('Zapis po awarii nie gubi grup', in_array('Kopia', array_column(Config::load()['groups'], 'name'), true));

/* 14. Compose Manager: katalog domyślny i nazwy projektów */
$cm = $tmp . '/cm'; $pr = "$cm/projects";
foreach (['Moj-Stos' => '', 'inny' => 'Media Server.1', 'media-x' => ''] as $dir => $nm) { mkdir("$pr/$dir", 0777, true); file_put_contents("$pr/$dir/docker-compose.yml", "services: {}\n"); if ($nm) file_put_contents("$pr/$dir/name", $nm); }
file_put_contents("$cm/.env-x", "A=1\n"); file_put_contents("$pr/inny/envpath", "$cm/.env-x");
putenv("DS_COMPOSE_MANAGER_CFG=$cm/compose.manager.cfg");
check('Compose Manager: katalog domyślny bez pliku cfg', Compose::managerRoot() === $pr);
$mgr = Compose::scanManagerProjects($pr);
check('Compose Manager: nazwy projektów jak w sanitizeStr', isset($mgr['moj_stos'], $mgr['media_server_1'], $mgr['media_x']), json_encode(array_keys($mgr)));
$m = array_column(Compose::merge([], ['media-x' => ['status' => 'running(1)', 'files' => ["$pr/media-x/docker-compose.yml"]]], $mgr), null, 'name');
check('Compose: istniejący stos rozpoznany po pliku, bez duplikatu', isset($m['media-x']) && !isset($m['media_x']) && count($m) === 3, json_encode(array_keys($m)));
$cmd = Compose::buildCommand($m['media_server_1'], 'start', 30);
check('Compose: plik .env z envpath trafia do polecenia', in_array("$cm/.env-x", $cmd, true) && in_array('--env-file', $cmd, true), json_encode($cmd));
Docker::invalidate();
check('Compose: harmonogram z dawną nazwą nadal znajduje stos', (Compose::find('moj-stos')['name'] ?? '') === 'moj_stos');

exec('rm -rf ' . escapeshellarg($tmp));
echo $fail ? "\n$fail testów nie przeszło\n" : "\nWszystkie testy przeszły\n";
exit($fail ? 1 : 0);
