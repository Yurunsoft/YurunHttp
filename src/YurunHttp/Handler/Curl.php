<?php

namespace Yurun\Util\YurunHttp\Handler;

use Psr\Http\Message\UriInterface;
use Yurun\Util\YurunHttp;
use Yurun\Util\YurunHttp\Attributes;
use Yurun\Util\YurunHttp\ConnectionPool;
use Yurun\Util\YurunHttp\FormDataBuilder;
use Yurun\Util\YurunHttp\Handler\Curl\CurlHttpConnectionManager;
use Yurun\Util\YurunHttp\Http\Psr7\Consts\MediaType;
use Yurun\Util\YurunHttp\Http\Response;
use Yurun\Util\YurunHttp\Stream\MemoryStream;
use Yurun\Util\YurunHttp\Traits\TCookieManager;
use Yurun\Util\YurunHttp\Traits\THandler;
use Yurun\Util\YurunHttp\Traits\TLogger;

class Curl implements IHandler
{
    use TCookieManager;
    use THandler;
    use TLogger;

    /**
     * 请求结果.
     *
     * @var \Yurun\Util\YurunHttp\Http\Response
     */
    private $result;

    /**
     * curl 句柄.
     *
     * @var resource|\CurlHandle|null
     */
    private $handler;

    /**
     * 请求内容.
     *
     * @var \Yurun\Util\YurunHttp\Http\Request
     */
    private $request;

    /**
     * 连接池键.
     *
     * @var string
     */
    private $poolKey;

    /**
     * 连接池是否启用.
     *
     * @var bool
     */
    private $poolIsEnabled = false;

    /**
     * 配置选项.
     *
     * @var array
     */
    private $options = [];

    /**
     * 代理认证方式.
     *
     * @var array
     */
    public static $proxyAuths = [
        'basic' => \CURLAUTH_BASIC,
        'ntlm'  => \CURLAUTH_NTLM,
    ];

    /**
     * 代理类型.
     *
     * @var array
     */
    public static $proxyType = [
        'http'      => \CURLPROXY_HTTP,
        'socks4'    => \CURLPROXY_SOCKS4,
        'socks4a'   => 6, // CURLPROXY_SOCKS4A
        'socks5'    => \CURLPROXY_SOCKS5,
    ];

    /**
     * 本 Handler 默认的 User-Agent.
     *
     * @var string
     */
    private static $defaultUA;

    /**
     * @param array $options
     */
    public function __construct($options = [])
    {
        $this->options = $options;
        if (null === self::$defaultUA)
        {
            $version = curl_version();
            self::$defaultUA = sprintf('Mozilla/5.0 YurunHttp/%s Curl/%s', YurunHttp::VERSION, isset($version['version']) ? $version['version'] : 'unknown');
        }
        $this->initCookieManager();
    }

    /**
     * 关闭并释放所有资源.
     *
     * @return void
     */
    public function close()
    {
        if ($this->handler)
        {
            if ($this->poolIsEnabled)
            {
                CurlHttpConnectionManager::getInstance()->release($this->poolKey, $this->handler);
            }
            elseif (\PHP_VERSION_ID < 80000)
            {
                curl_close($this->handler);
            }
            $this->handler = null;
        }
    }

    /**
     * 发送请求
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     *
     * @return void
     */
    public function send(&$request)
    {
        $this->poolIsEnabled = $poolIsEnabled = ConnectionPool::isEnabled() && false !== $request->getAttribute(Attributes::CONNECTION_POOL);
        if ($poolIsEnabled)
        {
            $httpConnectionManager = CurlHttpConnectionManager::getInstance();
        }
        try
        {
            $this->request = $request;
            $request = &$this->request;
            $handler = &$this->handler;
            if ($handler)
            {
                curl_reset($handler);
            }
            else
            {
                if ($poolIsEnabled)
                {
                    $this->poolKey = $poolKey = ConnectionPool::getKey($request->getUri());
                    $handler = $httpConnectionManager->getConnection($poolKey);
                    curl_reset($handler);
                }
                else
                {
                    $handler = curl_init();
                }
            }
            $files = $request->getUploadedFiles();
            $body = (string) $request->getBody();

            if (!empty($files))
            {
                $body = FormDataBuilder::build($body, $files, $boundary);
                $request = $request->withHeader('Content-Type', MediaType::MULTIPART_FORM_DATA . '; boundary=' . $boundary);
            }
            $this->buildCurlHandlerBase($request, $handler, $receiveHeaders, $saveFileFp);
            if ([] !== ($queryParams = $request->getQueryParams()))
            {
                $request = $request->withUri($request->getUri()->withQuery(http_build_query($queryParams, '', '&')));
            }
            $uri = $request->getUri();
            $isLocation = false;
            $stripSensitiveHeaders = false;
            $statusCode = 0;
            $redirectCount = 0;
            $retry = $request->getAttribute(Attributes::RETRY, 0);
            $retryCallback = $request->getAttribute(Attributes::RETRY_CALLBACK);
            $beginTime = microtime(true);
            while (true)
            {
                // 请求方法
                if ($isLocation && \in_array($statusCode, [301, 302, 303]))
                {
                    $method = 'GET';
                }
                else
                {
                    $method = $request->getMethod();
                }
                if ('GET' !== $method)
                {
                    $bodyContent = $body;
                }
                else
                {
                    $bodyContent = false;
                }
                $this->buildCurlHandlerEx($request, $handler, $uri, $method, $bodyContent, $stripSensitiveHeaders);
                for ($i = 0; $i <= $retry; ++$i)
                {
                    $receiveHeaders = [];
                    $curlResult = curl_exec($handler);
                    $this->result = $this->getResponse($request, $handler, $curlResult, $receiveHeaders, $uri);
                    $result = &$this->result;
                    if ($retryCallback)
                    {
                        if ($retryCallback($request, $result, $i))
                        {
                            break;
                        }
                    }
                    else
                    {
                        $statusCode = $result->getStatusCode();
                        // 状态码为5XX或者0才需要重试
                        if (!(0 === $statusCode || (5 === (int) ($statusCode / 100))))
                        {
                            break;
                        }
                    }
                }
                if (isset($result))
                {
                    if ($request->getAttribute(Attributes::FOLLOW_LOCATION, true) && ($statusCode >= 300 && $statusCode < 400) && '' !== ($location = $result->getHeaderLine('location')))
                    {
                        $maxRedirects = $request->getAttribute(Attributes::MAX_REDIRECTS, 10);
                        if (++$redirectCount <= $maxRedirects)
                        {
                            $newUri = $this->parseRedirectLocation($location, $uri);
                            if (null === $newUri)
                            {
                                // 不允许重定向到 http/https 以外的协议
                                $result = $result->withErrno(-1)
                                                ->withError(sprintf('Redirect to unsupported protocol: %s', $location));
                            }
                            else
                            {
                                // 重定向清除之前下载的文件
                                if (null !== $saveFileFp)
                                {
                                    ftruncate($saveFileFp, 0);
                                    fseek($saveFileFp, 0);
                                }
                                $isLocation = true;
                                if ($this->getUriOrigin($newUri) !== $this->getUriOrigin($uri))
                                {
                                    // 跨源（含 https 降级为 http）重定向时，不再携带凭据
                                    $stripSensitiveHeaders = true;
                                    curl_setopt($handler, \CURLOPT_USERPWD, '');
                                }
                                $uri = $newUri;
                                continue;
                            }
                        }
                        else
                        {
                            $result = $result->withErrno(-1)
                                            ->withError(sprintf('Maximum (%s) redirects followed', $maxRedirects));
                        }
                    }
                    $result = $result->withTotalTime(microtime(true) - $beginTime);
                    $this->logRequest($request, $result);
                }
                $this->cookieManager->gc();
                $this->saveCookieJar();
                break;
            }

            // 关闭保存至文件的句柄
            if (null !== $saveFileFp)
            {
                fclose($saveFileFp);
                $saveFileFp = null;
            }
        }
        finally
        {
            if ($this->handler)
            {
                if ($poolIsEnabled)
                {
                    // @phpstan-ignore-next-line
                    $httpConnectionManager->release($this->poolKey, $this->handler);
                    $this->handler = null;
                }
            }
        }
    }

    /**
     * 构建基础 Curl Handler.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param resource|\CurlHandle               $handler
     * @param array|null                         $headers
     * @param resource|null                      $saveFileFp
     *
     * @return void
     */
    private function buildCurlHandlerBase(&$request, $handler, &$headers = null, &$saveFileFp = null)
    {
        $options = $request->getAttribute(Attributes::OPTIONS, []);
        // 返回内容
        if (!isset($options[\CURLOPT_RETURNTRANSFER]))
        {
            $options[\CURLOPT_RETURNTRANSFER] = true;
        }
        // 允许复用连接
        if (!isset($options[\CURLOPT_FORBID_REUSE]))
        {
            $options[\CURLOPT_FORBID_REUSE] = false;
        }
        // 自动重定向
        if (!isset($options[\CURLOPT_MAXREDIRS]))
        {
            $options[\CURLOPT_MAXREDIRS] = $request->getAttribute(Attributes::MAX_REDIRECTS, 10);
        }
        // 只允许 http/https 协议，防止 file:// 等协议被利用
        $protocols = \CURLPROTO_HTTP | \CURLPROTO_HTTPS;
        if (\defined('CURLOPT_PROTOCOLS_STR'))
        {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        }
        else
        {
            $options[\CURLOPT_PROTOCOLS] = $protocols;
        }
        if (\defined('CURLOPT_REDIR_PROTOCOLS_STR'))
        {
            $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
        }
        elseif (\defined('CURLOPT_REDIR_PROTOCOLS'))
        {
            $options[\CURLOPT_REDIR_PROTOCOLS] = $protocols;
        }

        // 自动解压缩支持
        $acceptEncoding = $request->getHeaderLine('Accept-Encoding');
        if ('' !== $acceptEncoding)
        {
            $options[\CURLOPT_ENCODING] = $acceptEncoding;
        }
        else
        {
            $options[\CURLOPT_ENCODING] = '';
        }
        $this->parseOptions($request, $options, $headers, $saveFileFp);
        $this->parseSSL($request, $options);
        $this->parseProxy($request, $options);
        $this->parseHeaders($request, $options);
        $this->parseNetwork($request, $options);
        curl_setopt_array($handler, $options);
    }

    /**
     * 构建扩展 Curl Handler.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param resource|\CurlHandle               $handler
     * @param UriInterface|null                  $uri
     * @param string|null                        $method
     * @param string|null                        $body
     * @param bool                               $stripSensitiveHeaders 是否移除敏感请求头（跨源重定向时）
     *
     * @return void
     */
    private function buildCurlHandlerEx(&$request, $handler, $uri = null, $method = null, $body = null, $stripSensitiveHeaders = false)
    {
        if (null === $uri)
        {
            $uri = $request->getUri();
        }
        if (null === $method)
        {
            $method = $request->getMethod();
        }
        if (null === $body)
        {
            $body = (string) $request->getBody();
        }
        switch ($request->getProtocolVersion())
        {
            case '1.0':
                $httpVersion = \CURL_HTTP_VERSION_1_0;
                break;
            case '2.0':
                $ssl = 'https' === $uri->getScheme();
                if ($ssl)
                {
                    $httpVersion = \CURL_HTTP_VERSION_2TLS;
                }
                else
                {
                    $httpVersion = \CURL_HTTP_VERSION_2;
                }
                break;
            case '3.0':
                // HTTP/3 基于 QUIC，需 libcurl >= 7.66 且编译了 QUIC 支持
                $httpVersion = \defined('\CURL_HTTP_VERSION_3') ? CURL_HTTP_VERSION_3 : 30;
                break;
            default:
                $httpVersion = \CURL_HTTP_VERSION_1_1;
                break;
        }
        $requestOptions = [
            \CURLOPT_URL             => (string) $uri,
            \CURLOPT_HTTP_VERSION    => $httpVersion,
        ];
        // 请求方法
        if ($body && 'GET' !== $method)
        {
            $requestOptions[\CURLOPT_POSTFIELDS] = $body;
        }
        $requestOptions[\CURLOPT_CUSTOMREQUEST] = $method;
        if ('HEAD' === $method)
        {
            $requestOptions[\CURLOPT_NOBODY] = true;
        }
        // headers
        $headers = $this->parseHeadersFormat($request);
        if ($stripSensitiveHeaders)
        {
            $headers = $this->removeSensitiveHeaders($headers);
        }
        // cookie（必须按当前请求的 URI 计算，重定向后不能复用上一次的 Cookie）
        if (!$stripSensitiveHeaders && '' !== ($cookie = $this->parseCookies($request, $uri)))
        {
            $headers[] = 'Cookie: ' . $cookie;
        }
        $this->assertHeaders($headers);
        $requestOptions[\CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($handler, $requestOptions);
    }

    /**
     * 校验最终请求头，禁止 CR、LF、NUL，防止请求头注入.
     *
     * @param string[] $headers
     *
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    private function assertHeaders(array $headers)
    {
        foreach ($headers as $header)
        {
            if (preg_match('/[\r\n\0]/', $header))
            {
                throw new \InvalidArgumentException('header values must not contain CR, LF or NUL characters');
            }
        }
    }

    /**
     * 移除携带凭据的请求头.
     *
     * @param string[] $headers
     *
     * @return string[]
     */
    private function removeSensitiveHeaders(array $headers)
    {
        $result = [];
        foreach ($headers as $header)
        {
            if (!preg_match('/^\s*(authorization|cookie|proxy-authorization)\s*:/i', $header))
            {
                $result[] = $header;
            }
        }

        return $result;
    }

    /**
     * 接收请求
     *
     * @return \Yurun\Util\YurunHttp\Http\Response|null
     */
    public function recv()
    {
        return $this->result;
    }

    /**
     * 获取响应对象
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param resource|\CurlHandle               $handler
     * @param string|bool                        $body
     * @param array                              $receiveHeaders
     * @param UriInterface|null                  $uri            当前请求的地址（重定向时与 $request 中的地址可能不同）
     *
     * @return \Yurun\Util\YurunHttp\Http\Response
     */
    private function getResponse($request, $handler, $body, $receiveHeaders, $uri = null)
    {
        // PHP 7.0.0开始substr()的 string 字符串长度与 start 相同时将返回一个空字符串。在之前的版本中，这种情况将返回 FALSE 。
        if (false === $body)
        {
            $body = '';
        }
        if (null === $uri)
        {
            $uri = $request->getUri();
        }

        // body
        $result = new Response($body, curl_getinfo($handler, \CURLINFO_HTTP_CODE));

        // 实际使用的 HTTP 协议版本（CURLINFO_HTTP_VERSION 自 PHP 7.3 引入）
        $curlHttpVersion = \defined('\CURLINFO_HTTP_VERSION') ? curl_getinfo($handler, \CURLINFO_HTTP_VERSION) : 0;
        $httpVersion = $this->getCurlHttpVersion($curlHttpVersion);

        // headers
        $headers = $this->parseHeaderOneRequest($receiveHeaders);
        foreach ($headers as $name => $value)
        {
            $result = $result->withAddedHeader($name, $value);
        }

        // cookies
        $cookies = [];
        $cookieManager = $this->cookieManager;
        foreach ($result->getHeader('set-cookie') as $content)
        {
            $cookieItem = $cookieManager->addSetCookie($content, $uri);
            if (null !== $cookieItem)
            {
                $cookies[$cookieItem->name] = (array) $cookieItem;
            }
        }

        // 下载文件名
        if ($savedFileName = $request->getAttribute(Attributes::SAVE_FILE_PATH))
        {
            $result = $result->withSavedFileName($savedFileName);
        }

        return $result->withRequest($request)
                      ->withCookieOriginParams($cookies)
                      ->withHttpVersion($httpVersion)
                      ->withError(curl_error($handler))
                      ->withErrno(curl_errno($handler));
    }

    /**
     * 将 curl 的 CURLINFO_HTTP_VERSION 枚举值转换为协议版本字符串.
     *
     * @param int $version
     *
     * @return string
     */
    private function getCurlHttpVersion($version)
    {
        switch ($version)
        {
            case \defined('\CURL_HTTP_VERSION_1_0') ? \CURL_HTTP_VERSION_1_0 : 1:
                return '1.0';
            case \defined('\CURL_HTTP_VERSION_1_1') ? \CURL_HTTP_VERSION_1_1 : 2:
                return '1.1';
            case \defined('\CURL_HTTP_VERSION_2') ? \CURL_HTTP_VERSION_2 : 3:
                return '2.0';
            case \defined('\CURL_HTTP_VERSION_3') ? CURL_HTTP_VERSION_3 : 30:
                return '3.0';
            default:
                return '';
        }
    }

    /**
     * parseHeaderOneRequest.
     *
     * @param string[] $headers
     *
     * @return array
     */
    private function parseHeaderOneRequest($headers)
    {
        $tmpHeaders = [];
        $count = \count($headers);
        // 从1开始，第0行包含了协议信息和状态信息，排除该行
        for ($i = 1; $i < $count; ++$i)
        {
            $line = trim($headers[$i]);
            if (empty($line) || false === strstr($line, ':'))
            {
                continue;
            }
            list($key, $value) = explode(':', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if (isset($tmpHeaders[$key]))
            {
                if (\is_array($tmpHeaders[$key]))
                {
                    $tmpHeaders[$key][] = $value;
                }
                else
                {
                    $tmp = $tmpHeaders[$key];
                    $tmpHeaders[$key] = [
                        $tmp,
                        $value,
                    ];
                }
            }
            else
            {
                $tmpHeaders[$key] = $value;
            }
        }

        return $tmpHeaders;
    }

    /**
     * 处理加密访问.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param array                              $options
     *
     * @return void
     */
    private function parseSSL(&$request, &$options)
    {
        if ($request->getAttribute(Attributes::IS_VERIFY_CA, true))
        {
            $options[\CURLOPT_SSL_VERIFYPEER] = true;
            $options[\CURLOPT_SSL_VERIFYHOST] = 2;
            $caCert = $request->getAttribute(Attributes::CA_CERT);
            if (null !== $caCert && '' !== $caCert)
            {
                $options[\CURLOPT_CAINFO] = $caCert;
            }
        }
        else
        {
            $options[\CURLOPT_SSL_VERIFYPEER] = false;
            $options[\CURLOPT_SSL_VERIFYHOST] = 0;
        }
        $certPath = $request->getAttribute(Attributes::CERT_PATH, '');
        if ('' !== $certPath)
        {
            $options[\CURLOPT_SSLCERT] = $certPath;
            $options[\CURLOPT_SSLCERTPASSWD] = $request->getAttribute(Attributes::CERT_PASSWORD);
            $options[\CURLOPT_SSLCERTTYPE] = $request->getAttribute(Attributes::CERT_TYPE, 'pem');
        }
        $keyPath = $request->getAttribute(Attributes::KEY_PATH, '');
        if ('' !== $keyPath)
        {
            $options[\CURLOPT_SSLKEY] = $keyPath;
            $options[\CURLOPT_SSLKEYPASSWD] = $request->getAttribute(Attributes::KEY_PASSWORD);
            $options[\CURLOPT_SSLKEYTYPE] = $request->getAttribute(Attributes::KEY_TYPE, 'pem');
        }
    }

    /**
     * 处理设置项.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param array                              $options
     * @param array                              $headers
     * @param resource|null                      $saveFileFp
     *
     * @return void
     */
    private function parseOptions(&$request, &$options, &$headers = null, &$saveFileFp = null)
    {
        if (isset($options[\CURLOPT_HEADERFUNCTION]))
        {
            $headerCallable = $options[\CURLOPT_HEADERFUNCTION];
        }
        else
        {
            $headerCallable = null;
        }
        $headers = [];
        $options[\CURLOPT_HEADERFUNCTION] = function ($handler, $header) use ($headerCallable, &$headers) {
            $headers[] = $header;
            if ($headerCallable)
            {
                $headerCallable($handler, $header);
            }

            return \strlen($header);
        };
        // 请求结果保存为文件
        if (null !== ($saveFilePath = $request->getAttribute(Attributes::SAVE_FILE_PATH)))
        {
            $last = substr($saveFilePath, -1, 1);
            if ('/' === $last || '\\' === $last)
            {
                // 自动获取文件名
                $saveFilePath .= basename($request->getUri()->__toString());
            }
            $saveFileFp = fopen($saveFilePath, $request->getAttribute(Attributes::SAVE_FILE_MODE, 'w+'));
            if (false === $saveFileFp)
            {
                throw new \RuntimeException(sprintf('fopen save file failed: %s', $saveFilePath));
            }
            $options[\CURLOPT_HEADER] = false;
            $options[\CURLOPT_RETURNTRANSFER] = false;
            $options[\CURLOPT_FILE] = $saveFileFp;
        }
    }

    /**
     * 处理代理.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param array                              $options
     *
     * @return void
     */
    private function parseProxy(&$request, &$options)
    {
        if ($request->getAttribute(Attributes::USE_PROXY, false))
        {
            $type = $request->getAttribute(Attributes::PROXY_TYPE, 'http');
            $options[\CURLOPT_PROXYAUTH] = self::$proxyAuths[$request->getAttribute(Attributes::PROXY_AUTH, 'basic')];
            $options[\CURLOPT_PROXY] = $request->getAttribute(Attributes::PROXY_SERVER);
            $options[\CURLOPT_PROXYPORT] = $request->getAttribute(Attributes::PROXY_PORT);
            $options[\CURLOPT_PROXYUSERPWD] = $request->getAttribute(Attributes::PROXY_USERNAME, '') . ':' . $request->getAttribute(Attributes::PROXY_PASSWORD, '');
            $options[\CURLOPT_PROXYTYPE] = 'socks5' === $type ? (\defined('CURLPROXY_SOCKS5_HOSTNAME') ? \CURLPROXY_SOCKS5_HOSTNAME : self::$proxyType[$type]) : self::$proxyType[$type];
        }
    }

    /**
     * 处理headers.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param array                              $options
     *
     * @return void
     */
    private function parseHeaders(&$request, &$options)
    {
        if (!$request->hasHeader('User-Agent'))
        {
            $request = $request->withHeader('User-Agent', $request->getAttribute(Attributes::USER_AGENT, self::$defaultUA));
        }
        if (!$request->hasHeader('Connection') && $request->getProtocolVersion() >= 1.1 && '3.0' !== $request->getProtocolVersion())
        {
            $request = $request->withHeader('Connection', 'Keep-Alive')->withHeader('Keep-Alive', '300');
        }
        $options[\CURLOPT_HTTPHEADER] = $this->parseHeadersFormat($request);
    }

    /**
     * 处理成CURL可以识别的headers格式.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     *
     * @return array
     */
    private function parseHeadersFormat($request)
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $value)
        {
            $headers[] = $name . ': ' . implode(',', $value);
        }

        return $headers;
    }

    /**
     * 处理cookie.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param \Psr\Http\Message\UriInterface     $uri
     *
     * @return string
     */
    private function parseCookies(&$request, $uri)
    {
        // 请求级 Cookie 仅在本次请求中生效，不写入 Cookie 管理器，避免跨源重定向或其它主机请求携带
        return $this->cookieManager->getRequestCookieString($uri, $request->getCookieParams());
    }

    /**
     * 处理网络相关.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request $request
     * @param array                              $options
     *
     * @return void
     */
    private function parseNetwork(&$request, &$options)
    {
        // 用户名密码处理
        $username = $request->getAttribute(Attributes::USERNAME);
        if (null !== $username)
        {
            $userPwd = $username . ':' . $request->getAttribute(Attributes::PASSWORD, '');
        }
        else
        {
            $userPwd = null;
        }
        // 连接超时
        $options[\CURLOPT_CONNECTTIMEOUT_MS] = $request->getAttribute(Attributes::CONNECT_TIMEOUT, 30000);
        // 总超时
        $options[\CURLOPT_TIMEOUT_MS] = $request->getAttribute(Attributes::TIMEOUT, 0);
        // 下载限速
        $options[\CURLOPT_MAX_RECV_SPEED_LARGE] = $request->getAttribute(Attributes::DOWNLOAD_SPEED);
        // 上传限速
        $options[\CURLOPT_MAX_SEND_SPEED_LARGE] = $request->getAttribute(Attributes::UPLOAD_SPEED);
        if (null !== $userPwd)
        {
            // 连接中用到的用户名和密码
            $options[\CURLOPT_USERPWD] = $userPwd;
        }
    }

    /**
     * 连接 WebSocket.
     *
     * @param \Yurun\Util\YurunHttp\Http\Request               $request
     * @param \Yurun\Util\YurunHttp\WebSocket\IWebSocketClient $websocketClient
     *
     * @return \Yurun\Util\YurunHttp\WebSocket\IWebSocketClient
     */
    public function websocket(&$request, $websocketClient = null)
    {
        throw new \RuntimeException('Curl Handler does not support WebSocket');
    }

    /**
     * 获取原始处理器对象
     *
     * @return mixed
     */
    public function getHandler()
    {
        return $this->handler;
    }

    /**
     * 批量运行并发请求
     *
     * @param \Yurun\Util\YurunHttp\Http\Request[] $requests
     * @param float|null                           $timeout  超时时间，单位：秒。默认为 null 不限制
     *
     * @return \Yurun\Util\YurunHttp\Http\Response[]
     */
    public function coBatch($requests, $timeout = null)
    {
        $this->checkRequests($requests);
        $mh = curl_multi_init();
        $curlHandlers = $recvHeaders = $saveFileFps = [];
        $result = [];
        $needRedirectRequests = [];
        try
        {
            foreach ($requests as $k => $request)
            {
                $result[$k] = null;
                $curlHandler = curl_init();
                $recvHeaders[$k] = $saveFileFps[$k] = null;
                $files = $request->getUploadedFiles();
                $body = (string) $request->getBody();
                if (!empty($files))
                {
                    $body = FormDataBuilder::build($body, $files, $boundary);
                    $request = $request->withHeader('Content-Type', MediaType::MULTIPART_FORM_DATA . '; boundary=' . $boundary);
                }
                $this->buildCurlHandlerBase($request, $curlHandler, $recvHeaders[$k], $saveFileFps[$k]);
                $this->buildCurlHandlerEx($request, $curlHandler, null, null, $body);
                curl_multi_add_handle($mh, $curlHandler);
                $curlHandlers[$k] = $curlHandler;
            }
            $running = null;
            $beginTime = microtime(true);
            // 执行批处理句柄
            while (true)
            {
                curl_multi_exec($mh, $running);
                if ($running > 0)
                {
                    if ($timeout && microtime(true) - $beginTime >= $timeout)
                    {
                        break;
                    }
                    if (-1 === curl_multi_select($mh, 0.5))
                    {
                        usleep(250);
                    }
                }
                else
                {
                    break;
                }
            }

            foreach ($requests as $k => $request)
            {
                $handler = $curlHandlers[$k];
                $receiveHeaders = $recvHeaders[$k];
                $curlResult = curl_multi_getcontent($handler);
                // @phpstan-ignore-next-line
                $response = $this->getResponse($request, $handler, $curlResult, $receiveHeaders);
                // 重定向处理
                $statusCode = $response->getStatusCode();
                $redirectCount = $request->getAttribute(Attributes::PRIVATE_REDIRECT_COUNT);
                if ($request->getAttribute(Attributes::FOLLOW_LOCATION, true) && ($statusCode >= 300 && $statusCode < 400) && '' !== ($location = $response->getHeaderLine('location')))
                {
                    $maxRedirects = $request->getAttribute(Attributes::MAX_REDIRECTS, 10);
                    if (++$redirectCount <= $maxRedirects)
                    {
                        $oldUri = $request->getUri();
                        $newUri = $this->parseRedirectLocation($location, $oldUri);
                        if (null === $newUri)
                        {
                            $response = $response->withErrno(-1)
                                                        ->withError(sprintf('Redirect to unsupported protocol: %s', $location));
                        }
                        else
                        {
                            $request = $request->withAttribute(Attributes::PRIVATE_REDIRECT_COUNT, $redirectCount);
                            if (\in_array($statusCode, [301, 302, 303]))
                            {
                                $request = $request->withMethod('GET')->withBody(new MemoryStream());
                            }
                            if ($this->getUriOrigin($newUri) !== $this->getUriOrigin($oldUri))
                            {
                                // 跨源（含 https 降级为 http）重定向时，不再携带凭据
                                $request = $request->withoutHeader('Authorization')
                                                   ->withoutHeader('Cookie')
                                                   ->withoutHeader('Proxy-Authorization')
                                                   ->withCookieParams([])
                                                   ->withAttribute(Attributes::USERNAME, null)
                                                   ->withAttribute(Attributes::PASSWORD, null);
                            }
                            $request = $request->withUri($newUri);
                            $needRedirectRequests[$k] = $request;
                            continue;
                        }
                    }
                    else
                    {
                        $response = $response->withErrno(-1)
                                                    ->withError(sprintf('Maximum (%s) redirects followed', $maxRedirects));
                    }
                }
                $response = $response->withTotalTime(microtime(true) - $beginTime);
                $this->logRequest($request, $response);
                $result[$k] = $response;
            }
            $this->cookieManager->gc();
            $this->saveCookieJar();
        }
        finally
        {
            foreach ($saveFileFps as $fp)
            {
                // @phpstan-ignore-next-line
                if ($fp)
                {
                    fclose($fp);
                }
            }
            foreach ($curlHandlers as $curlHandler)
            {
                curl_multi_remove_handle($mh, $curlHandler);
                if (\PHP_VERSION_ID < 80000)
                {
                    curl_close($curlHandler);
                }
            }
            curl_multi_close($mh);
        }
        if ($needRedirectRequests)
        {
            foreach ($this->coBatch($needRedirectRequests, $timeout) as $k => $response)
            {
                $result[$k] = $response;
            }
        }

        return $result;
    }
}
