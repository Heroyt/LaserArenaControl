<?php

declare(strict_types=1);
use Lsr\Caching\Cache;
use Lsr\Core\App;
use Nette\Caching\Storages\DevNullStorage;

define('ROOT', dirname(__DIR__) . '/');
const INDEX = true;

// Unit tests never talk to a database: skip the connection in Loader::initDB().
// Set LAC_TEST_DB=1 to connect (integration suite).
if (getenv('LAC_TEST_DB') !== '1') {
    $_ENV['noDb'] = '1';
}

// Directories the app expects to exist: private config, the compiled DI container and the Latte cache.
foreach (['private', 'temp/di', 'temp/latte'] as $dir) {
    if ( ! is_dir(ROOT . $dir) && ! mkdir(ROOT . $dir, 0777, true) && ! is_dir(ROOT . $dir)) {
        throw new \RuntimeException(sprintf('Directory "%s" was not created', ROOT . $dir));
    }
}
if ( ! file_exists(ROOT . 'private/config.ini')) {
    copy(ROOT . 'tests/private/config.ini', ROOT . 'private/config.ini');
}

require_once ROOT . 'include/load.php';

// Unit tests never talk to Redis either: the application cache stores nothing instead of connecting to the `redis`
// host of the DI configuration (a CI container has none, and the connection warning ends up in the output of the code
// under test). A test that needs Redis passes its own double, like RedisSessionTest.
$container = App::getContainer();
$container->removeService('cache');
$container->addService('cache', new Cache(new DevNullStorage(), null, false));
unset($container);
