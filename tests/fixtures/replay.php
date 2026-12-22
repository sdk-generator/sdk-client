<?php

declare(strict_types=1);

// Real HTTP framing and cURL credentials, isolated on a random loopback port.
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
flush();

foreach ([
    ['/start', 'old', '302 Found', 'Location: /next'],
    ['/next', 'old', '401 Unauthorized', 'WWW-Authenticate: Bearer error="invalid_token"'],
    ['/next', 'new', '429 Too Many Requests', 'Retry-After: 0'],
    ['/next', 'new', '200 OK', 'Content-Type: text/plain'],
] as [$path, $token, $status, $header]) {
    $socket = stream_socket_accept($server, 5);
    $line = fgets($socket);
    $auth = [];
    while (($field = fgets($socket)) !== false && $field !== "\r\n") {
        if (str_starts_with(strtolower($field), 'authorization:')) {
            $auth[] = trim(substr($field, 14));
        }
    }
    if (!str_starts_with($line, "GET $path ") || $auth !== ["Bearer $token"]) {
        $status = '400 Bad Request';
    }
    fwrite($socket, "HTTP/1.1 $status\r\n$header\r\nConnection: close\r\nContent-Length: 4\r\n\r\ndone");
    fclose($socket);
}
fclose($server);
