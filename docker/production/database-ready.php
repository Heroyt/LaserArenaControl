<?php

/**
 * Start of the production image: ends with a message when no database password is set, then waits for the database, so
 * that the schema is updated also when the database container starts after the application. Ends with an error when it
 * does not answer in time: the schema would never be updated by a start that went on without it.
 *
 *     php docker/production/database-ready.php [seconds]
 */

declare(strict_types=1);

use App\Core\App;

define('ROOT', dirname(__DIR__, 2) . '/');
// The bootstrap connects on its own otherwise, and a missing database would end it before the message below.
$_ENV['noDb'] = '1';

require ROOT . 'include/load.php';

/** @var array{host: string, port: int, database: string, user: string, password: string} $db */
$db = App::getContainer()->getParameters()['db'];

if ($db['password'] === '') {
    fwrite(
        STDERR,
        "ERROR: no database password is set. Set DB_PASSWORD (environment or .env) to the password of this installation's "
        . "database, or parameters.db.password in private/config.neon.\n",
    );
    exit(1);
}

$deadline = time() + (int) ($argv[1] ?? 120);
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s', $db['host'], $db['port'], $db['database']);
while (true) {
    try {
        new PDO($dsn, $db['user'], $db['password'], [PDO::ATTR_TIMEOUT => 3]);
        exit(0);
    } catch (PDOException $e) {
        if (time() >= $deadline) {
            fwrite(
                STDERR,
                '[lac-start] ERROR: the database does not answer, the container ends and Docker starts it again: '
                . $e->getMessage() . "\n",
            );
            exit(1);
        }
        sleep(2);
    }
}
