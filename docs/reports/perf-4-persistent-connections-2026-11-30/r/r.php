<?php
// Minimal reproduction: a persistent PDO pgsql connection and a failed phpredis connection in the same request.
// ?pdo=persistent|plain|none &redis=refused|ok|none &rp=0|1 (persistent Redis connect)
header('Content-Type: text/plain');
$pdo = $_GET['pdo'] ?? 'persistent';
if ($pdo !== 'none') {
    $d = new PDO('pgsql:host=pg;dbname=shop', 'shop', getenv('PGPW'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => $pdo === 'persistent']);
    $d->query('select 1')->fetchColumn();
}
$mode = $_GET['redis'] ?? 'refused';
if ($mode !== 'none') {
    $host = $mode === 'ok' ? 'redis' : 'pg';
    for ($i = 0; $i < 2; $i++) {
        $r = new Redis();
        try { (($_GET['rp'] ?? '0') === '1') ? $r->pconnect($host, 6379, 1.0) : $r->connect($host, 6379, 1.0); $r->ping(); }
        catch (RedisException $e) { }
    }
}
echo "ok\n";
