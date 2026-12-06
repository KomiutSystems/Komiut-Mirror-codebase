<?php

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
stream_set_blocking($server, false);
echo stream_socket_get_name($server, false)."\n";
flush();
$clients = [];
$deadline = microtime(true) + 15;
while (microtime(true) < $deadline) {
    $read = [$server];
    $write = $except = null;
    if (stream_select($read, $write, $except, 0, 100000) > 0) {
        $client = stream_socket_accept($server, 0);
        if ($client !== false) {
            $clients[] = $client;
            echo "accepted\n";
            flush();
        }
    }
}
foreach ($clients as $client) {
    fclose($client);
}
fclose($server);
