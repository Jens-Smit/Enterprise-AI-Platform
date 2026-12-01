<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

/*
 * Functional tests run against a real PostgreSQL database (with pgvector), named "<db>_test".
 * The schema is recreated from the migrations once per run, so tests always exercise the
 * production schema including triggers and the chunk table. Each test runs inside a
 * transaction that is rolled back (dama/doctrine-test-bundle).
 * Set SKIP_TEST_DB_SETUP=1 to reuse an existing test database.
 */
if (!getenv('SKIP_TEST_DB_SETUP') && false === in_array('--testsuite=unit', $_SERVER['argv'] ?? [], true)) {
    $console = escapeshellarg(\PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/bin/console').' --env=test --no-interaction --quiet ';
    foreach (['doctrine:database:drop --force --if-exists', 'doctrine:database:create', 'doctrine:migrations:migrate --allow-no-migration'] as $command) {
        passthru($console.$command, $exitCode);
        if (0 !== $exitCode) {
            fwrite(\STDERR, "Test database setup failed at: {$command}\n");
            exit(1);
        }
    }
}
