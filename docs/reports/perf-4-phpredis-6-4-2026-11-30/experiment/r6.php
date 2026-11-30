<?php
// #992: does a persistent PHP stream (STREAM_CLIENT_PERSISTENT, used by Predis) survive between requests of a thread?
header('Content-Type: text/plain');
$s = stream_socket_client('tcp://redis:6379', $c, $m, 1.0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT);
fwrite($s, "*2\r\n\$6\r\nCLIENT\r\n\$2\r\nID\r\n");
echo 'client=', trim(fgets($s)), "\n";
