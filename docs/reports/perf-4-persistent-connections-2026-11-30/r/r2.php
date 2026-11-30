<?php
// Reproduction through the Symfony path of the cart limiter: a persistent PDO pgsql connection and the two lazy Redis
// connections of rate_limiter.lock_connection (Lock RedisStore) and cache.rate_limiter (RedisAdapter pool), to a host
// that refuses connections. ?pdo=persistent|plain|none &m=lock|pool|both|raw &host=pg|redis &log=0|1
require '/app/vendor/autoload.php';

use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;

header('Content-Type: text/plain');
$pdo = $_GET['pdo'] ?? 'persistent';
if ('none' !== $pdo) {
    $d = new PDO('pgsql:host=pg;dbname=shop', 'shop', getenv('PGPW'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => 'persistent' === $pdo]);
    $d->query('select 1')->fetchColumn();
}
$dsn = 'redis://'.($_GET['host'] ?? 'pg').':6379?timeout=1&read_timeout=1';
$m = $_GET['m'] ?? 'both';
$log = '1' === ($_GET['log'] ?? '0');
if ('lock' === $m || 'both' === $m) {
    try {
        $lock = new LockFactory(new RedisStore(RedisAdapter::createConnection($dsn, ['lazy' => true])))->createLock('k'.mt_rand(), 5);
        $lock->acquire(false);
        $lock->release();
    } catch (Throwable $e) {
        if ($log) { error_log('lock: '.$e->getMessage()); }
    }
}
if ('pool' === $m || 'both' === $m) {
    $pool = new RedisAdapter(RedisAdapter::createConnection($dsn, ['lazy' => true]));
    $pool->getItem('x'.mt_rand());
}
if ('raw' === $m) {
    // RedisTrait::createConnection without the lazy proxy: @connect, then isConnected().
    try {
        RedisAdapter::createConnection($dsn);
    } catch (Throwable $e) {
        if ($log) { error_log('raw: '.$e->getMessage()); }
    }
}
echo "ok\n";
