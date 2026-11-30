<?php
// PERF-4 preparation: behaviour of persistent PDO pgsql connections between requests (one FrankenPHP thread).
header('Content-Type: text/plain');
$dsn = 'pgsql:host=pg;dbname=shop';
$opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$a = $_GET['a'] ?? 'state';
$p = ($_GET['p'] ?? '1') === '1';
function db(bool $persistent) { global $dsn, $opt; return new PDO($dsn, 'shop', getenv('PGPW'), $opt + [PDO::ATTR_PERSISTENT => $persistent]); }
function state(PDO $d): string {
  return json_encode($d->query("select pg_backend_pid() pid, current_setting('statement_timeout') st, current_setting('lock_timeout') lt,
    (select count(*) from pg_locks where pid = pg_backend_pid() and locktype = 'advisory') adv,
    (select count(*) from pg_prepared_statements) prep,
    (select count(*) from pg_class where relpersistence = 't') tmp,
    (select state from pg_stat_activity where pid = pg_backend_pid()) st_act, now() = statement_timestamp() in_tx_false")->fetch(PDO::FETCH_ASSOC)) . "\n";
}
switch ($a) {
  case 'state': $d = db($p); echo state($d); break;
  case 'leave_tx': $d = db($p); $d->beginTransaction(); $d->query('select 1'); echo "left tx on ", $d->query('select pg_backend_pid()')->fetchColumn(), "\n"; break;
  case 'leave_raw_tx': $d = db($p); $d->exec('BEGIN'); echo "left raw BEGIN, inTransaction=", var_export($d->inTransaction(), true), "\n"; break;
  case 'leave_lock': $d = db($p); $d->query('select pg_advisory_lock(42)'); echo "left session lock\n"; break;
  case 'leave_set': $d = db($p); $d->exec('SET statement_timeout = 90000'); echo "left SET\n"; break;
  case 'leave_tmp': $d = db($p); $d->exec('CREATE TEMP TABLE t_leak (x int)'); echo "left temp table\n"; break;
  case 'leave_prep': $d = db($p); for ($i = 0; $i < 50; $i++) { $s = $d->prepare("select $i + ?"); $s->execute([1]); $keep[] = $s; } echo state($d); ini_set('memory_limit', '8M'); $x = str_repeat('x', 64 << 20); break;
  case 'fatal_slot': $d = db($p); $d->query('select pg_try_advisory_lock(20550, 1)'); try { ini_set('memory_limit', '8M'); $x = str_repeat('x', 64 << 20); } finally { $d->query('select pg_advisory_unlock(20550, 1)'); } break;
  case 'fatal_tx': $d = db($p); $d->beginTransaction(); $d->query('select pg_advisory_xact_lock(7)'); ini_set('memory_limit', '8M'); $x = str_repeat('x', 64 << 20); break;
  case 'timeout_slot': $d = db($p); $d->query('select pg_try_advisory_lock(20550, 2)'); set_time_limit(1); try { $t = microtime(true); while (microtime(true) - $t < 5) {} } finally { $d->query('select pg_advisory_unlock(20550, 2)'); echo "finally ran\n"; } break;
  case 'discard': $d = db($p); $t = hrtime(true); $d->exec('DISCARD ALL'); $ms = (hrtime(true) - $t) / 1e6; echo "DISCARD ALL ", round($ms, 3), " ms\n", state($d); break;
  case 'unlock_all': $d = db($p); $t = hrtime(true); $d->query('select pg_advisory_unlock_all()'); echo "unlock_all ", round((hrtime(true) - $t) / 1e6, 3), " ms\n"; break;
  case 'cost':
    $n = (int) ($_GET['n'] ?? 50); $r = [];
    $t = hrtime(true); for ($i = 0; $i < $n; $i++) { $d = db(false); $d->query('select 1'); $d = null; } $r['new_connection_ms'] = (hrtime(true) - $t) / 1e6 / $n;
    $d = db(true); $d->query('select 1');
    $t = hrtime(true); for ($i = 0; $i < $n; $i++) { $d = db(true); $d->query('select 1'); } $r['persistent_reuse_ms'] = (hrtime(true) - $t) / 1e6 / $n;
    $t = hrtime(true); for ($i = 0; $i < $n; $i++) { $d->query('select 1'); } $r['select1_ms'] = (hrtime(true) - $t) / 1e6 / $n;
    $t = hrtime(true); for ($i = 0; $i < $n; $i++) { $d->exec('DISCARD ALL'); } $r['discard_all_ms'] = (hrtime(true) - $t) / 1e6 / $n;
    $t = hrtime(true); for ($i = 0; $i < $n; $i++) { $d->exec('SET statement_timeout = 3000; SET idle_in_transaction_session_timeout = 60000; SET lock_timeout = 5000'); } $r['timeouts_set_ms'] = (hrtime(true) - $t) / 1e6 / $n;
    echo json_encode($r), "\n"; break;
  case 'dead':
    try { $d = db($p); echo "q1 ", $d->query('select pg_backend_pid()')->fetchColumn(), "\n"; }
    catch (PDOException $e) { echo "q1 failed: ", $e->getCode(), ' ', substr($e->getMessage(), 0, 120), "\n";
      try { $d = null; $d = db($p); echo "retry ", $d->query('select pg_backend_pid()')->fetchColumn(), "\n"; } catch (PDOException $e2) { echo "retry failed: ", substr($e2->getMessage(), 0, 120), "\n"; } }
    break;
  case 'ini': echo ini_get('max_execution_time'), ' ', ini_get('memory_limit'), "\n"; break;
  case 'pid': $d = db($p); echo $d->query('select pg_backend_pid()')->fetchColumn(), "\n"; break;
}
