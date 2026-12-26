<?php
declare(strict_types=1);
/**
 * DockerScheduler — bootstrap: ładuje moduły i ustawia strefę czasową z systemu.
 */
foreach (['Version','Util','Proc','Config','Logger','Notifier','Docker','Compose','Schedule','Cron','Executor','Jobs','Api'] as $m) {
    require_once __DIR__ . "/$m.php";
}
// cron startuje z minimalnym PATH — dopisz standardowe katalogi (jak robi to webGUI Unraid)
putenv('PATH=' . (getenv('PATH') ?: '') . ':/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin');
date_default_timezone_set(DS\Util::tzName());
