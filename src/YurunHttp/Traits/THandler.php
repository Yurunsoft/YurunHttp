<?php

namespace Yurun\Util\YurunHttp\Traits;

use Psr\Http\Message\UriInterface;
use Yurun\Util\YurunHttp\Http\Psr7\Uri;

trait THandler
{
    /**
     * 处理重定向的 location.
     *
     * @param string       $location
     * @param UriInterface $currentUri
     *
     * @return UriInterface|null 非 http/https 协议时返回 null
     */
    public function parseRedirectLocation($location, $currentUri)
    {
        $locationUri = new Uri($location);
        $scheme = strtolower($locationUri->getScheme());
        if ('' !== $scheme && 'http' !== $scheme && 'https' !== $scheme)
        {
            // 只允许重定向到 http/https，防止 file:// 等协议被用来读取本地文件或发起 SSRF
            return null;
        }
        if ('' === $locationUri->getHost())
        {
            if (!isset($location[0]))
            {
                throw new \InvalidArgumentException(sprintf('Invalid $location: %s', $location));
            }
            if ('/' === $location[0])
            {
                $uri = $currentUri->withQuery('')->withPath($location);
            }
            else
            {
                $uri = $currentUri;
                $path = $currentUri->getPath();
                if ('/' !== substr($path, -1, 1))
                {
                    $path .= '/';
                }
                $path .= $location;
                $uri = $uri->withPath($path);
            }
            $uri = $uri->withHost($currentUri->getHost())->withPort($currentUri->getPort());
        }
        else
        {
            if ('' === $scheme)
            {
                // 协议相对地址，沿用当前协议
                $locationUri = $locationUri->withScheme($currentUri->getScheme());
            }
            $uri = $locationUri;
        }

        return $uri;
    }

    /**
     * 获取 URI 的来源标识（协议 + 主机 + 端口），用于判断重定向是否跨源.
     *
     * @param UriInterface $uri
     *
     * @return string
     */
    protected function getUriOrigin(UriInterface $uri)
    {
        $scheme = strtolower($uri->getScheme());
        $port = $uri->getPort();
        if (null === $port)
        {
            if ('https' === $scheme || 'wss' === $scheme)
            {
                $port = 443;
            }
            elseif ('http' === $scheme || 'ws' === $scheme)
            {
                $port = 80;
            }
            else
            {
                $port = 0;
            }
        }

        return $scheme . '://' . strtolower($uri->getHost()) . ':' . $port;
    }

    /**
     * 检查请求对象
     *
     * @param \Yurun\Util\YurunHttp\Http\Request[] $requests
     *
     * @return void
     */
    protected function checkRequests($requests)
    {
        foreach ($requests as $request)
        {
            if (!$request instanceof \Yurun\Util\YurunHttp\Http\Request)
            {
                throw new \InvalidArgumentException('Request must be instance of \Yurun\Util\YurunHttp\Http\Request');
            }
        }
    }
}
