<?php

namespace Yurun\Util\YurunHttp\Test\Handler;

use Yurun\Util\HttpRequest;
use Yurun\Util\YurunHttp\Cookie\CookieManager;
use Yurun\Util\YurunHttp\Http\Psr7\Uri;
use Yurun\Util\YurunHttp\Test\BaseTest;

class CurlCookieTest extends BaseTest
{
    /**
     * @var resource|null
     */
    private $serverProcess;

    /**
     * @var string|null
     */
    private $serverLogFile;

    /**
     * @return void
     */
    public function testCookieManagerEncodesLineBreaks()
    {
        $manager = new CookieManager();
        $manager->setCookie('normal', 'value');
        $manager->setCookie('value', "1\r\nX-Injected: value\n2\0");
        $manager->setCookie("name\r\nX-Injected: name", '3');
        $uri = new Uri('http://example.com/');
        $extraCookies = [
            'extra'                              => "4\r\nX-Injected: extra",
            "extra\r\nX-Injected: extraName"     => '5',
        ];
        $cookies = $manager->getRequestCookies($uri, $extraCookies);
        $this->assertSame('value', $cookies['normal']);
        $this->assertSame('1%0D%0AX-Injected: value%0A2%00', $cookies['value']);
        $this->assertSame('3', $cookies['name%0D%0AX-Injected: name']);
        $this->assertSame('4%0D%0AX-Injected: extra', $cookies['extra']);
        $this->assertSame('5', $cookies['extra%0D%0AX-Injected: extraName']);

        $cookieString = $manager->getRequestCookieString($uri, $extraCookies);
        $this->assertStringNotContainsString("\r", $cookieString);
        $this->assertStringNotContainsString("\n", $cookieString);
        $this->assertStringNotContainsString("\0", $cookieString);
    }

    /**
     * @return void
     */
    public function testCurlCookieHeaderDoesNotInjectHeaders()
    {
        $port = $this->startServer();
        try
        {
            $url = 'http://127.0.0.1:' . $port . '/';
            $raw = null;
            $this->call(function () use ($url, &$raw) {
                $http = new HttpRequest();
                $http->cookie('a', "1\r\nX-Injected: 1")
                     ->cookies([
                         "b\nX-Bare: 2" => "3\0",
                     ]);
                $response = $http->get($url);
                $this->assertResponse($response);
                $this->assertEquals(200, $response->getStatusCode());
                $raw = $this->decodeRawRequest($response);
            });
            $this->assertStringContainsString('Cookie: a=1%0D%0AX-Injected: 1', $raw);
            $this->assertStringContainsString('b%0AX-Bare: 2=3%00', $raw);
            $this->assertSame(0, preg_match('/^X-Injected:/mi', $raw), $raw);
            $this->assertSame(0, preg_match('/^X-Bare:/mi', $raw), $raw);

            $raw = null;
            $this->call(function () use ($url, &$raw) {
                $http = new HttpRequest();
                $http->get($url);
                $http->getHandler()->getCookieManager()->setCookie('m', "6\r\nX-Manager: 6");
                $response = $http->get($url);
                $this->assertResponse($response);
                $this->assertEquals(200, $response->getStatusCode());
                $raw = $this->decodeRawRequest($response);
            });
            $this->assertStringContainsString('m=6%0D%0AX-Manager: 6', $raw);
            $this->assertSame(0, preg_match('/^X-Manager:/mi', $raw), $raw);
        }
        finally
        {
            $this->stopServer();
        }
    }

    /**
     * @param \Yurun\Util\YurunHttp\Http\Response $response
     *
     * @return string
     */
    private function decodeRawRequest($response)
    {
        $data = $response->json(true);
        $this->assertArrayHasKey('raw', $data);

        return (string) base64_decode($data['raw']);
    }

    /**
     * @return int
     */
    private function startServer()
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $socket)
        {
            throw new \RuntimeException('Unable to allocate local port: ' . $errstr);
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (false === $name)
        {
            throw new \RuntimeException('Unable to resolve allocated local port');
        }
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $serverFile = realpath(__DIR__ . '/../../server/Http/echo-server.php');
        if (false === $serverFile)
        {
            throw new \RuntimeException('Local echo server script not found');
        }
        $command = 'php "' . $serverFile . '" ' . $port . ' 30';
        if (!(\defined('IS_WIN') && IS_WIN))
        {
            $command = 'exec ' . $command;
        }

        $logFile = sys_get_temp_dir() . '/yurunhttp_cookie_test_' . getmypid() . '_' . $port . '.log';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $logFile, 'a'],
            2 => ['file', $logFile, 'a'],
        ];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes);
        if (!\is_resource($process))
        {
            throw new \RuntimeException('Failed to start local echo server');
        }
        if (isset($pipes[0]) && \is_resource($pipes[0]))
        {
            fclose($pipes[0]);
        }
        $this->serverProcess = $process;
        $this->serverLogFile = $logFile;

        for ($i = 0; $i < 100; ++$i)
        {
            $client = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.1);
            if (\is_resource($client))
            {
                fclose($client);

                return $port;
            }
            usleep(20000);
        }

        $log = is_file($logFile) ? (string) file_get_contents($logFile) : '';
        $this->stopServer();
        throw new \RuntimeException('Local echo server failed to start: ' . $log);
    }

    /**
     * @return void
     */
    private function stopServer()
    {
        if (\is_resource($this->serverProcess))
        {
            $status = @proc_get_status($this->serverProcess);
            if (\defined('IS_WIN') && IS_WIN && $status['pid'] > 0)
            {
                @exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>nul');
            }
            else
            {
                @proc_terminate($this->serverProcess);
            }
            @proc_close($this->serverProcess);
        }
        $this->serverProcess = null;
        if (null !== $this->serverLogFile && is_file($this->serverLogFile))
        {
            @unlink($this->serverLogFile);
        }
        $this->serverLogFile = null;
    }
}
