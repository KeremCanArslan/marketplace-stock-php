<?php

declare(strict_types=1);

// Usage: DB_SOCKET=... DB_USER=... DB_NAME=stock_test php tests/run.php

require __DIR__ . '/support.php';

use MarketplaceStock\Database;

/** @var array<string, Closure> $tests */
$tests = [];

function test(string $name, Closure $test): void
{
    global $tests;
    $tests[$name] = $test;
}

// The tables are dropped below, so never run against a database that is not for tests.
if (!str_ends_with((string) getenv('DB_NAME'), '_test')) {
    fwrite(STDERR, "DB_NAME must end in _test\n");
    exit(1);
}

$database = Database::fromEnvironment();
$database->query('DROP TABLE IF EXISTS channel_updates, order_lines, orders, products');
$schema = preg_replace('/^--.*$/m', '', file_get_contents(__DIR__ . '/../sql/schema.sql'));
foreach (array_filter(array_map(trim(...), explode(';', $schema))) as $statement) {
    $database->query($statement);
}
echo 'PHP ', PHP_VERSION, ', MariaDB ', $database->query('SELECT VERSION()')->fetch_column(), "\n";

foreach (glob(__DIR__ . '/*_test.php') as $file) {
    require $file;
}

// Expected errors are logged by the code under test. Keep them out of the report.
ini_set('error_log', '/dev/null');

$failed = 0;
$started = microtime(true);
foreach ($tests as $name => $test) {
    try {
        $note = $test();
        echo "ok    $name", $note === null ? '' : " ($note)", "\n";
    } catch (Throwable $error) {
        $failed++;
        echo "FAIL  $name\n      {$error->getMessage()} ({$error->getFile()}:{$error->getLine()})\n";
    }
}
printf("%d tests, %d failed, %.1f s\n", count($tests), $failed, microtime(true) - $started);
exit($failed === 0 ? 0 : 1);
