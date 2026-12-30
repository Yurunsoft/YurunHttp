<?php

namespace Yurun\Util\YurunHttp\Test\Handler;

use Yurun\Util\HttpRequest;
use Yurun\Util\YurunHttp\Attributes;
use Yurun\Util\YurunHttp\Handler\Swoole as SwooleHandler;
use Yurun\Util\YurunHttp\Http\Psr7\Uri;
use Yurun\Util\YurunHttp\Http\Request;
use Yurun\Util\YurunHttp\Test\BaseTest;
use Yurun\Util\YurunHttp\Test\Traits\TSwooleHandlerTest;

class SwooleSslTest extends BaseTest
{
    use TSwooleHandlerTest;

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
    public function testParseSslSetsHostnameVerification()
    {
        $this->requireSwoole();
        $request = new Request('https://example.com/path');
        $request = $request->withAttribute(Attributes::IS_VERIFY_CA, true)
                           ->withAttribute(Attributes::CA_CERT, '/path/to/ca.pem')
                           ->withAttribute(Attributes::OPTIONS, ['timeout' => 10]);
        $request = $this->invokeParseSsl($request);
        $settings = (array) $request->getAttribute(Attributes::OPTIONS, []);
        $this->assertTrue($settings['ssl_verify_peer']);
        $this->assertSame('example.com', $settings['ssl_host_name']);
        $this->assertTrue($settings['ssl_verify_host']);
        $this->assertSame('/path/to/ca.pem', $settings['ssl_cafile']);
        $this->assertSame(10, $settings['timeout']);
    }

    /**
     * @return void
     */
    public function testParseSslStripsIpv6Brackets()
    {
        $this->requireSwoole();
        $request = new Request('https://[::1]:8443/path');
        $request = $request->withAttribute(Attributes::IS_VERIFY_CA, true);
        $request = $this->invokeParseSsl($request);
        $settings = (array) $request->getAttribute(Attributes::OPTIONS, []);
        $this->assertSame('::1', $settings['ssl_host_name']);
        $this->assertTrue($settings['ssl_verify_host']);
    }

    /**
     * @return void
     */
    public function testParseSslDisabledDoesNotSetHostnameVerification()
    {
        $this->requireSwoole();
        $request = new Request('https://example.com/path');
        $request = $request->withAttribute(Attributes::IS_VERIFY_CA, false);
        $request = $this->invokeParseSsl($request);
        $settings = (array) $request->getAttribute(Attributes::OPTIONS, []);
        $this->assertFalse($settings['ssl_verify_peer']);
        $this->assertArrayNotHasKey('ssl_host_name', $settings);
        $this->assertArrayNotHasKey('ssl_verify_host', $settings);
    }

    /**
     * @return void
     */
    public function testParseSslUpdatesHostnameWhenUriChanges()
    {
        $this->requireSwoole();
        $request = new Request('https://a.example.com/path');
        $request = $request->withAttribute(Attributes::IS_VERIFY_CA, true);
        $request = $this->invokeParseSsl($request);
        $request = $request->withUri(new Uri('https://b.example.com/path'));
        $request = $this->invokeParseSsl($request);
        $settings = (array) $request->getAttribute(Attributes::OPTIONS, []);
        $this->assertSame('b.example.com', $settings['ssl_host_name']);
        $this->assertTrue($settings['ssl_verify_host']);
    }

    /**
     * @return void
     */
    public function testHostnameMismatchIsRejected()
    {
        $this->requireSwoole();
        $port = $this->startSslServer('wrong-host.crt', 'wrong-host.key');
        try
        {
            $url = 'https://127.0.0.1:' . $port . '/';
            $caCert = $this->sslFile('wrong-host.crt');
            $response = null;
            $this->call(function () use ($url, $caCert, &$response) {
                $http = new HttpRequest();
                $http->isVerifyCA = true;
                $http->caCert = $caCert;
                $http->timeout(5000, 5000);
                $response = $http->get($url);
            });
            if (null === $response)
            {
                $this->fail('Request did not return a response');
            }
            $this->assertNotEquals(0, $response->errno(), $response->error());
            $this->assertNotEquals(200, $response->getStatusCode());
            $this->assertNotEquals('OK', (string) $response->getBody());
        }
        finally
        {
            $this->stopSslServer();
        }
    }

    /**
     * @return void
     */
    public function testMatchingHostnameIsAccepted()
    {
        $this->requireSwoole();
        $port = $this->startSslServer('server.crt', 'server.key');
        try
        {
            $url = 'https://127.0.0.1:' . $port . '/';
            $caCert = $this->sslFile('server.crt');
            $response = null;
            $this->call(function () use ($url, $caCert, &$response) {
                $http = new HttpRequest();
                $http->isVerifyCA = true;
                $http->caCert = $caCert;
                $http->timeout(5000, 5000);
                $response = $http->get($url);
            });
            if (null === $response)
            {
                $this->fail('Request did not return a response');
            }
            $this->assertResponse($response);
            $this->assertEquals(200, $response->getStatusCode());
            $this->assertEquals('OK', (string) $response->getBody());
        }
        finally
        {
            $this->stopSslServer();
        }
    }

    /**
     * @return void
     */
    public function testHostnameVerificationDisabledAllowsMismatch()
    {
        $this->requireSwoole();
        $port = $this->startSslServer('wrong-host.crt', 'wrong-host.key');
        try
        {
            $url = 'https://127.0.0.1:' . $port . '/';
            $response = null;
            $this->call(function () use ($url, &$response) {
                $http = new HttpRequest();
                $http->isVerifyCA = false;
                $http->timeout(5000, 5000);
                $response = $http->get($url);
            });
            if (null === $response)
            {
                $this->fail('Request did not return a response');
            }
            $this->assertResponse($response);
            $this->assertEquals(200, $response->getStatusCode());
            $this->assertEquals('OK', (string) $response->getBody());
        }
        finally
        {
            $this->stopSslServer();
        }
    }

    /**
     * @return void
     */
    private function requireSwoole()
    {
        if (!\extension_loaded('swoole'))
        {
            $this->markTestSkipped('Does not installed ext/swoole');
        }
    }

    /**
     * @param Request $request
     *
     * @return Request
     */
    private function invokeParseSsl(Request $request)
    {
        $handler = new SwooleHandler();
        $method = new \ReflectionMethod(SwooleHandler::class, 'parseSSL');
        $method->setAccessible(true);
        $method->invokeArgs($handler, [&$request]);

        return $request;
    }

    /**
     * @param string $name
     *
     * @return string
     */
    private function sslFile($name)
    {
        return \dirname(\dirname(__DIR__)) . '/ssl/' . $name;
    }

    /**
     * @param string $certName
     * @param string $keyName
     *
     * @return int
     */
    private function startSslServer($certName, $keyName)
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

        $command = escapeshellarg(\PHP_BINARY)
            . ' ' . escapeshellarg(\dirname(\dirname(__DIR__)) . '/server/SSL/server.php')
            . ' ' . $port
            . ' ' . escapeshellarg($this->sslFile($certName))
            . ' ' . escapeshellarg($this->sslFile($keyName))
            . ' 30';
        if (!(\defined('IS_WIN') && IS_WIN))
        {
            $command = 'exec ' . $command;
        }

        $logFile = sys_get_temp_dir() . '/yurunhttp_ssl_test_' . getmypid() . '_' . $port . '.log';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $logFile, 'a'],
            2 => ['file', $logFile, 'a'],
        ];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes);
        if (!\is_resource($process))
        {
            throw new \RuntimeException('Failed to start local SSL server');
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
        $this->stopSslServer();
        throw new \RuntimeException('Local SSL server failed to start: ' . $log);
    }

    /**
     * @return void
     */
    private function stopSslServer()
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
