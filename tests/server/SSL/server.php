<?php

// Lightweight HTTPS server used by Swoole TLS hostname verification tests.
// Usage: php server.php <port> <cert_file> <key_file> [lifetime_seconds]

$port = isset($argv[1]) ? (int) $argv[1] : 0;
$certFile = isset($argv[2]) ? $argv[2] : '';
$keyFile = isset($argv[3]) ? $argv[3] : '';
$lifetime = isset($argv[4]) ? (int) $argv[4] : 30;

if ($port <= 0 || '' === $certFile || '' === $keyFile)
{
    fwrite(\STDERR, "Usage: php server.php <port> <cert_file> <key_file> [lifetime_seconds]\n");
    exit(1);
}

$context = stream_context_create([
    'ssl' => [
        'local_cert'  => $certFile,
        'local_pk'    => $keyFile,
        'verify_peer' => false,
    ],
]);

$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN, $context);
if (false === $server)
{
    fwrite(\STDERR, sprintf("Failed to start SSL server on 127.0.0.1:%d: %s (%d)\n", $port, $errstr, $errno));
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
    $cryptoMethod = defined('STREAM_CRYPTO_METHOD_TLS_SERVER') ? \STREAM_CRYPTO_METHOD_TLS_SERVER : (\STREAM_CRYPTO_METHOD_SSLv23_SERVER);
    if (true !== @stream_socket_enable_crypto($client, true, $cryptoMethod))
    {
        @fclose($client);
        continue;
    }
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
        $body = 'OK';
        @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    }
    @fclose($client);
}

@fclose($server);
