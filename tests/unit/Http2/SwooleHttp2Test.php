<?php

namespace Yurun\Util\YurunHttp\Test\Http2;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Yurun\Util\HttpRequest;
use Yurun\Util\YurunHttp\Attributes;
use Yurun\Util\YurunHttp\ConnectionPool;
use Yurun\Util\YurunHttp\Handler\Swoole as SwooleHandler;
use Yurun\Util\YurunHttp\Handler\Swoole\SwooleHttp2ConnectionManager;
use Yurun\Util\YurunHttp\Http\Psr7\Uri;
use Yurun\Util\YurunHttp\Http\Request;
use Yurun\Util\YurunHttp\Http2\SwooleClient;
use Yurun\Util\YurunHttp\Test\BaseTest;
use Yurun\Util\YurunHttp\Test\Traits\TSwooleHandlerTest;

class SwooleHttp2Test extends BaseTest
{
    use TSwooleHandlerTest;

    public function testHttp2(): void
    {
        $this->call(function () {
            $http = new HttpRequest();
            $http->protocolVersion = '2.0';
            $http->timeout = 3000;

            $date = strtotime('2017-03-24 17:12:14');
            $response = $http->post($this->http2Host, [
                'date'  => $date,
            ], 'json');
            $data = $response->json(true);
            $this->assertEquals($date, isset($data['date']) ? $data['date'] : null);
            $this->assertGreaterThan(1, isset($data['fd']) ? $data['fd'] : null);
            $this->assertEquals('yurun', $response->getHeaderLine('trailer'));
            $this->assertEquals('niubi', $response->getHeaderLine('yurun'));

            $date = strtotime('2017-03-29 10:50:51');
            $response = $http->post($this->http2Host, [
                'date'  => $date,
            ], 'json');
            $data2 = $response->json(true);
            $this->assertEquals($date, isset($data2['date']) ? $data2['date'] : null);
            $this->assertEquals($data['fd'], isset($data2['fd']) ? $data2['fd'] : null);
            $this->assertEquals('yurun', $response->getHeaderLine('trailer'));
            $this->assertEquals('niubi', $response->getHeaderLine('yurun'));
        });
    }

    public function testHttp2ByUrl(): void
    {
        $this->call(function () {
            $http = new HttpRequest();
            $http->protocolVersion = '2.0';
            $http->timeout = 3000;

            $date = strtotime('2017-03-24 17:12:14');
            $response = $http->post($this->http2Host . 'get?date=' . $date);
            $data = $response->json(true);
            $this->assertEquals($date, isset($data['date']) ? $data['date'] : null);
            $this->assertGreaterThan(1, isset($data['fd']) ? $data['fd'] : null);
            $this->assertEquals('yurun', $response->getHeaderLine('trailer'));
            $this->assertEquals('niubi', $response->getHeaderLine('yurun'));

            $date = strtotime('2017-03-29 10:50:51');
            $response = $http->post($this->http2Host, [
                'date'  => $date,
            ], 'json');
            $data2 = $response->json(true);
            $this->assertEquals($date, isset($data2['date']) ? $data2['date'] : null);
            $this->assertEquals($data['fd'], isset($data2['fd']) ? $data2['fd'] : null);
            $this->assertEquals('yurun', $response->getHeaderLine('trailer'));
            $this->assertEquals('niubi', $response->getHeaderLine('yurun'));
        });
    }

    public function testMuiltCo(): void
    {
        $this->call(function () {
            $uri = new Uri($this->http2Host);
            $client = new SwooleClient($uri->getHost(), Uri::getServerPort($uri), 'https' === $uri->getScheme());
            $client->setTimeout(3);

            $this->assertTrue($client->connect());
            $this->assertTrue($client->ping());

            go(function () use ($client) {
                $result = $client->recv();
                $this->assertNotFalse($result);
                $this->assertFalse($result->success);
            });

            $httpRequest = new HttpRequest();
            $date = strtotime('2017-03-24 17:12:14');
            $request = $httpRequest->buildRequest($this->http2Host, [
                'date'  => $date,
            ], 'POST', 'json');

            $streamId = $client->send($request);
            $this->assertGreaterThan(0, $streamId);

            Coroutine::sleep(1);

            $response = $client->recv($streamId, 3);
            $this->assertNotFalse($response);
            $data = $response->json(true);
            $this->assertGreaterThan(1, isset($data['fd']) ? $data['fd'] : null);
            $fd = $data['fd'];

            $count = 10;
            $channel = new Channel($count);
            for ($i = 0; $i < $count; ++$i)
            {
                go(function () use ($i, $client, $channel, $httpRequest, $fd) {
                    $request = $httpRequest->buildRequest($this->http2Host, [
                        'date'  => $i,
                    ], 'POST', 'json');
                    $streamId = $client->send($request);
                    $this->assertGreaterThan(0, $streamId);
                    $response = $client->recv($streamId, 3);
                    $this->assertNotFalse($response);
                    $data = $response->json(true);
                    $this->assertEquals($fd, isset($data['fd']) ? $data['fd'] : null);
                    $channel->push(1);
                });
            }
            $returnCount = 0;
            do
            {
                if ($channel->pop())
                {
                    ++$returnCount;
                }
            }
            while ($returnCount < $count);

            $client->close();
        });
    }

    public function testPipeline1(): void
    {
        $this->call(function () {
            $uri = new Uri($this->http2Host);
            $client = new SwooleClient($uri->getHost(), Uri::getServerPort($uri), 'https' === $uri->getScheme());

            $this->assertTrue($client->connect());

            $client->setTimeout(3);

            $http = new HttpRequest();
            $http->protocolVersion = '2.0';
            $http->timeout = 3000;

            $date = strtotime('2017-03-24 17:12:14');
            $data = json_encode([
                'date'  => $date,
            ]);

            $request = $http->buildRequest($this->http2Host, substr($data, 0, 2));
            $streamId = $client->send($request, true);
            $this->assertGreaterThan(0, $streamId);
            $this->assertTrue($client->write($streamId, substr($data, 2), true));

            $response = $client->recv($streamId);
            $data = $response->json(true);

            $this->assertEquals($date, isset($data['date']) ? $data['date'] : null);
            $this->assertGreaterThan(1, isset($data['fd']) ? $data['fd'] : null);
            $this->assertEquals('yurun', $response->getHeaderLine('trailer'));
            $client->close();
            /* @phpstan-ignore-next-line */
            if (version_compare(\SWOOLE_VERSION, '4.4.13', '<'))
            {
                // Swoole <= 4.4.12 BUG
                $this->markTestSkipped(sprintf('Swoole version %s < 4.4.13', \SWOOLE_VERSION));
            }
            else
            {
                $this->assertEquals('niubi', $response->getHeaderLine('yurun'));
            }
        });
    }

    public function testPipeline2(): void
    {
        $this->call(function () {
            $uri = new Uri($this->http2Host);
            $client = new SwooleClient($uri->getHost(), Uri::getServerPort($uri), 'https' === $uri->getScheme());

            $this->assertTrue($client->connect());

            $http = new HttpRequest();
            $http->protocolVersion = '2.0';
            $http->timeout = 3000;

            $date = strtotime('2017-03-24 17:12:14');
            $data = json_encode([
                'date'  => $date,
            ]);

            $request = $http->buildRequest($this->http2Host, substr($data, 0, 2));
            $streamId = $client->send($request, true);
            $this->assertGreaterThan(0, $streamId);
            $this->assertTrue($client->write($streamId, substr($data, 2)));
            $this->assertTrue($client->end($streamId));

            $response = $client->recv($streamId);
            $data = $response->json(true);

            $this->assertEquals($date, isset($data['date']) ? $data['date'] : null);
            $this->assertGreaterThan(1, isset($data['fd']) ? $data['fd'] : null);
            $this->assertEquals('yurun', $response->getHeaderLine('trailer'));
            $client->close();
            /* @phpstan-ignore-next-line */
            if (version_compare(\SWOOLE_VERSION, '4.4.13', '<'))
            {
                // Swoole <= 4.4.12 BUG
                $this->markTestSkipped(sprintf('Swoole version %s < 4.4.13', \SWOOLE_VERSION));
            }
            else
            {
                $this->assertEquals('niubi', $response->getHeaderLine('yurun'));
            }
        });
    }

    /**
     * $response->getRequest().
     *
     * @return void
     */
    public function testHttp2ResponseGetRequest(): void
    {
        $this->call(function () {
            $http = new HttpRequest();
            $http->protocolVersion = '2.0';
            $http->timeout = 3000;

            $date = strtotime('2017-03-24 17:12:14');
            $response = $http->post($this->http2Host, [
                'date'  => $date,
            ], 'json');
            $data = $response->json(true);
            $this->assertEquals($date, isset($data['date']) ? $data['date'] : null);
            $this->assertGreaterThan(1, isset($data['fd']) ? $data['fd'] : null);
            $this->assertEquals('yurun', $response->getHeaderLine('trailer'));
            $this->assertEquals('niubi', $response->getHeaderLine('yurun'));
            $this->assertNotNull($response->getRequest());
            $this->assertEquals($this->http2Host, $response->getRequest()->getUri());
        });
    }

    /**
     * $response->getRequest().
     *
     * @return void
     */
    public function testHttp2ResponseGetRequest2(): void
    {
        $this->call(function () {
            $uri = new Uri($this->http2Host);
            $client = new SwooleClient($uri->getHost(), Uri::getServerPort($uri), 'https' === $uri->getScheme());
            $this->assertTrue($client->connect());

            $httpRequest = new HttpRequest();
            $date = strtotime('2017-03-24 17:12:14');
            $request = $httpRequest->buildRequest($this->http2Host, [
                'date'  => $date,
            ], 'POST', 'json');

            $streamId = $client->send($request);

            $response = $client->recv($streamId, 3);
            $data = $response->json(true);
            $this->assertGreaterThan(1, isset($data['fd']) ? $data['fd'] : null);
            $this->assertNotNull($response->getRequest());
            $this->assertEquals($this->http2Host, $response->getRequest()->getUri());
            $client->close();
        });
    }

    /**
     * 请求超时后不应把带有未完成 stream 的 HTTP/2 连接放回连接池.
     */
    public function testTimeoutConnectionIsNotReused(): void
    {
        $this->call(function () {
            $baseUrl = rtrim($this->http2Host, '/');
            ConnectionPool::enable();
            ConnectionPool::setConfig($baseUrl, 1);
            try
            {
                $firstDate = strtotime('2017-03-24 17:12:14');
                $http = new HttpRequest();
                $http->protocolVersion = '2.0';
                $http->timeout = 200;
                $firstResponse = $http->post($baseUrl . '/sleep', [
                    'date' => $firstDate,
                ], 'json');
                $this->assertEquals(0, $firstResponse->getStatusCode());
                $this->assertNotEquals(0, $firstResponse->errno());

                // 等待首个请求的迟到响应到达，旧实现在此时会把它留给下一个请求
                Coroutine::sleep(1.2);

                $secondDate = strtotime('2017-03-29 10:50:51');
                $http2 = new HttpRequest();
                $http2->protocolVersion = '2.0';
                $http2->timeout = 3000;
                $secondResponse = $http2->post($baseUrl . '/', [
                    'date' => $secondDate,
                ], 'json');
                $data = $secondResponse->json(true);
                $this->assertEquals($secondDate, isset($data['date']) ? $data['date'] : null);
                $this->assertNotEquals($firstDate, isset($data['date']) ? $data['date'] : null);
            }
            finally
            {
                ConnectionPool::disable();
                SwooleHttp2ConnectionManager::getInstance()->close();
            }
        });
    }

    /**
     * streamId 与当前请求不一致的响应应被丢弃.
     */
    public function testMismatchedStreamIdResponseIsDiscarded(): void
    {
        if (!\extension_loaded('swoole'))
        {
            $this->markTestSkipped('Does not installed ext/swoole');
        }
        $request = new Request('http://127.0.0.1/');
        $request = $request->withAttribute(Attributes::PRIVATE_HTTP2_STREAM_ID, 3);
        $connection = new class() {
            /**
             * @var \stdClass[]
             */
            public $responses = [];

            /**
             * @param float $timeout
             *
             * @return \stdClass|null
             */
            public function recv($timeout)
            {
                return array_shift($this->responses);
            }
        };
        $stale = new \stdClass();
        $stale->streamId = 1;
        $expected = new \stdClass();
        $expected->streamId = 3;
        $connection->responses = [$stale, $expected];

        $handler = new SwooleHandler();
        $method = new \ReflectionMethod(SwooleHandler::class, 'recvHttp2Response');
        $method->setAccessible(true);
        $shouldCloseConnection = false;
        $args = [$request, $connection, 1, &$shouldCloseConnection];
        $response = $method->invokeArgs($handler, $args);
        $this->assertSame($expected, $response);
        $this->assertTrue($shouldCloseConnection);
        $this->assertCount(0, $connection->responses);
    }
}
