<?php
/** Testy bez zależności: php tests/run.php. Używają atrap docker/update_cron w katalogu tymczasowym (bez Unraida). */
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/ds-test-' . getmypid();
mkdir($tmp . '/flash', 0777, true); mkdir($tmp . '/ram', 0777, true);
$fakeDocker = $tmp . '/docker';
file_put_contents($fakeDocker, <<<'SH'
#!/bin/bash
echo "$@" >> "$DS_TEST_LOG"
if [ "$1" = ps ]; then
  echo '{"ID":"abc","Names":"web","Image":"nginx","State":"exited","Status":"Exited","Labels":""}'
fi
exit 0
SH);
$fakeCron = $tmp . '/update_cron';
file_put_contents($fakeCron, "#/bin/bash\n[ -f \"\$DS_TEST_CRON_OK\" ] || exit 3\ncat \"\$DS_FLASH_DIR\"/*.cron > \"\$DS_CRONTAB\"\n"); // bez „!” — jak w Unraid
chmod($fakeDocker, 0755);
$env = ['DS_FLASH_DIR' => $tmp . '/flash', 'DS_RAM_DIR' => $tmp . '/ram', 'DS_DOCKER_BIN' => $fakeDocker, 'DS_UPDATE_CRON' => $fakeCron,
        'DS_CRONTAB' => $tmp . '/crontab', 'DS_TZ' => 'UTC', 'DS_TEST_LOG' => $tmp . '/docker.log', 'DS_TEST_CRON_OK' => $tmp . '/cron-ok'];
foreach ($env as $k => $v) putenv("$k=$v");
file_put_contents($env['DS_CRONTAB'], "# root\n");

require __DIR__ . '/../src/include/bootstrap.php';
use DS\{Api, Config, Cron};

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
check('core.js: czasownik w polu op', substr_count($core, 'op: action') === 2);

exec('rm -rf ' . escapeshellarg($tmp));
echo $fail ? "\n$fail testów nie przeszło\n" : "\nWszystkie testy przeszły\n";
exit($fail ? 1 : 0);
