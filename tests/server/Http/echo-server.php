<?php

// Lightweight HTTP server used by Curl Cookie header injection tests.
// It echoes the raw request headers so tests can inspect what was sent on the wire.
// Usage: php echo-server.php <port> [lifetime_seconds]

$port = isset($argv[1]) ? (int) $argv[1] : 0;
$lifetime = isset($argv[2]) ? (int) $argv[2] : 30;

if ($port <= 0)
{
    fwrite(\STDERR, "Usage: php echo-server.php <port> [lifetime_seconds]\n");
    exit(1);
}

$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN);
if (false === $server)
{
    fwrite(\STDERR, sprintf("Failed to start server on 127.0.0.1:%d: %s (%d)\n", $port, $errstr, $errno));
    exit(1);
}

stream_set_blocking($server, false);
$deadline = microtime(true) + $lifetime;

while (microtime(true) < $deadline)
{
    $client = @stream_socket_accept($server, 0.2);
    if (false === $client)
    {
        continue;
    }
    stream_set_blocking($client, true);
    stream_set_timeout($client, 2);
    $request = '';
    $headerEnd = strpos($request, "\r\n\r\n");
    while (false === $headerEnd && strlen($request) < 65536)
    {
        $chunk = @fread($client, 8192);
        if (false === $chunk || '' === $chunk)
        {
            break;
        }
        $request .= $chunk;
        $headerEnd = strpos($request, "\r\n\r\n");
    }
    if ('' !== $request)
    {
        $body = json_encode(['raw' => base64_encode($request)]);
        @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    }
    @fclose($client);
}

@fclose($server);
