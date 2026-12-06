<?php

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
echo stream_socket_get_name($server, false)."\n";
flush();
$client = stream_socket_accept($server, 5);
if ($client === false) {
    exit(1);
}
echo "accepted\n";
flush();
sleep(5);
fclose($client);
fclose($server);
