<?php

declare(strict_types=1);

// Hold the second event until the same client makes a separate request.
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
flush();

function acceptRequest($server)
{
    $socket = stream_socket_accept($server, 5);
    while (($line = fgets($socket)) !== false && $line !== "\r\n") {
        // Consume the GET request headers.
    }
    return $socket;
}

$feed = acceptRequest($server);
fwrite($feed, "HTTP/1.1 200 OK\r\nContent-Type: application/x-ndjson\r\nConnection: close\r\n\r\n");
fwrite($feed, "{\"id\":1}\n");

$other = acceptRequest($server);
$json = gzencode('{"title":"Missing name"}');
fwrite($other, "HTTP/1.1 422 Unprocessable Content\r\nContent-Type: application/problem+json\r\n"
    . "Content-Encoding: gzip\r\nContent-Length: " . strlen($json) . "\r\nConnection: close\r\n\r\n" . $json);
fclose($other);

fwrite($feed, "{\"id\":2}\n");
fclose($feed);
fclose($server);
