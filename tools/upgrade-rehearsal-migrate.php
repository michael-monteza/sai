<?php
// Helper of tools/upgrade-rehearsal.php: runs tools/migrate.php against the rehearsal copy (database name in $_SERVER['REHEARSAL_DB'] via the environment), never the live database.
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);
$db = getenv('REHEARSAL_DB');
if (!$db || !str_starts_with($db, 'saip_rehearsal')) { fwrite(STDERR, "Refusing to run: REHEARSAL_DB must name a saip_rehearsal* database.\n"); exit(2); }
require dirname(__DIR__) . '/app/bootstrap.php';
Saip\Config::get('db.name');
$r = new ReflectionProperty(Saip\Config::class, 'data'); $r->setAccessible(true);
$d = $r->getValue(); $d['db']['name'] = $db; $r->setValue(null, $d);
require __DIR__ . '/migrate.php';
