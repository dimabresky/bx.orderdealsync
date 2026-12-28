<?php

declare(strict_types=1);

/**
 * Zero-dependency CLI test runner.
 *
 * Usage: php tests/run.php
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/OrderStateTest.php';
require __DIR__ . '/ConfigTest.php';
require __DIR__ . '/SyncGuardTest.php';
require __DIR__ . '/LoggerTest.php';
require __DIR__ . '/SyncServiceTest.php';
require __DIR__ . '/MetadataProviderTest.php';
require __DIR__ . '/SettingsFormHandlerTest.php';

$ok = true;
$ok = (new OrderStateTest())->run() && $ok;
$ok = (new ConfigTest())->run() && $ok;
$ok = (new SyncGuardTest())->run() && $ok;
$ok = (new LoggerTest())->run() && $ok;
$ok = (new SyncServiceTest())->run() && $ok;
$ok = (new MetadataProviderTest())->run() && $ok;
$ok = (new SettingsFormHandlerTest())->run() && $ok;

echo $ok ? "ALL TESTS PASSED\n" : "SOME TESTS FAILED\n";
exit($ok ? 0 : 1);
