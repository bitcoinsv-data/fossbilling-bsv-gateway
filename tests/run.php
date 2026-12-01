<?php

declare(strict_types=1);

/**
 * Runs every tests/*Test.php file. Usage: php tests/run.php [FileNameFilter]
 * Needs no network and no database. Exit code 1 when a test fails.
 */

require __DIR__ . '/bootstrap.php';

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/*Test.php') ?: [];
sort($files);
foreach ($files as $file) {
    if ($filter !== '' && !str_contains(basename($file), $filter)) {
        continue;
    }
    echo "\n=== " . basename($file) . " ===\n";
    try {
        (static function (string $f): void {
            require $f;
        })($file);
    } catch (Throwable $e) {
        $GLOBALS['bsv_test']['failed']++;
        echo '[FAIL] ' . basename($file) . ' stopped with ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}

$t = $GLOBALS['bsv_test'];
echo "\n=== Results: {$t['passed']} passed, {$t['failed']} failed ===\n";
exit($t['failed'] > 0 ? 1 : 0);
