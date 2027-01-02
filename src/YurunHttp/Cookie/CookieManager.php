<?php

namespace Yurun\Util\YurunHttp\Cookie;

class CookieManager
{
    /**
     * Cookie 列表.
     *
     * @var CookieItem[]
     */
    protected $cookieList;

    /**
     * 关联集合.
     *
     * @var array
     */
    protected $relationMap;

    /**
     * 自增ID
     * 会比当前列表长度+1.
     *
     * @var int
     */
    protected $autoIncrementId;

    /**
     * __construct.
     *
     * @param array $cookieList
     */
    public function __construct($cookieList = [])
    {
        $this->setCookieList($cookieList);
    }

    /**
     * 设置 Cookie 列表.
     *
     * @param array $cookieList
     *
     * @return void
     */
    public function setCookieList($cookieList)
    {
        $this->autoIncrementId = 1;
        $this->cookieList = [];
        $this->relationMap = [];
        foreach ($cookieList as $item)
        {
            $item = CookieItem::newInstance($item);
            $this->insertCookie($item);
        }
    }

    /**
     * 获取 Cookie 列表.
     *
     * @return CookieItem[]
     */
    public function getCookieList()
    {
        return $this->cookieList;
    }

    /**
     * 添加 Set-Cookie.
     *
     * @param string                              $setCookie
     * @param \Psr\Http\Message\UriInterface|null $uri       发送响应的地址，用于绑定 Cookie 来源主机
     *
     * @return \Yurun\Util\YurunHttp\Cookie\CookieItem|null
     */
    public function addSetCookie($setCookie, $uri = null)
    {
        $item = CookieItem::fromSetCookie($setCookie);
        if (null === $item)
        {
            return null;
        }
        if (null !== $uri)
        {
            $host = strtolower($uri->getHost());
            if ($item->hostOnly)
            {
                // 没有 Domain 属性时，Cookie 仅属于响应主机
                $item->domain = $host;
            }
            else
            {
                $domain = strtolower(ltrim($item->domain, '.'));
                // Domain 必须与响应主机匹配，否则拒绝该 Cookie
                if (!$this->checkDomain($host, $domain))
                {
                    return null;
                }
                $item->domain = $domain;
            }
        }
        if (($id = $this->findCookie($item)) > 0)
        {
            $this->updateCookie($id, $item);
        }
        else
        {
            $this->insertCookie($item);
        }

        return $item;
    }

    /**
     * 设置 Cookie.
     *
     * @param string $name
     * @param string $value
     * @param int    $expires
     * @param string $path
     * @param string $domain
     * @param bool   $secure
     * @param bool   $httpOnly
     *
     * @return \Yurun\Util\YurunHttp\Cookie\CookieItem
     */
    public function setCookie($name, $value, $expires = 0, $path = '/', $domain = '', $secure = false, $httpOnly = false)
    {
        $item = new CookieItem($name, $value, $expires, $path, $domain, $secure, $httpOnly);
        if (($id = $this->findCookie($item)) > 0)
        {
            $this->updateCookie($id, $item);
        }
        else
        {
            $this->insertCookie($item);
        }

        return $item;
    }

    /**
     * Cookie 数量.
     *
     * @return int
     */
    public function count()
    {
        return \count($this->cookieList);
    }

    /**
     * 获取请求所需 Cookie 关联数组.
     *
     * Cookie 名称和值中的 CR、LF、NUL 会被百分号编码，防止注入额外请求头.
     *
     * @param \Psr\Http\Message\UriInterface $uri
     * @param array                          $extraCookies 请求级 Cookie，仅在本次请求中生效
     *
     * @return array
     */
    public function getRequestCookies($uri, array $extraCookies = [])
    {
        // @phpstan-ignore-next-line
        if (\defined('SWOOLE_VERSION') && \SWOOLE_VERSION < 4.4)
        {
            // Fix bug: https://github.com/swoole/swoole-src/pull/2644
            $result = json_decode('[]', true);
        }
        else
        {
            $result = [];
        }
        $uriHost = strtolower($uri->getHost());
        $uriPath = $uri->getPath();
        $cookieList = &$this->cookieList;
        $time = time();
        foreach ($this->relationMap as $relationDomain => $list1)
        {
            // 空域名是用户手动设置的全局 Cookie；其它 Cookie 必须与请求主机匹配
            if ('' !== $relationDomain && !$this->checkDomain($uriHost, $relationDomain))
            {
                continue;
            }
            foreach ($list1 as $path => $idList)
            {
                if ($this->checkPath($uriPath, $path))
                {
                    foreach ($idList as $id)
                    {
                        $cookieItem = $cookieList[$id];
                        // host-only Cookie 只发送给来源主机
                        if ($cookieItem->hostOnly && $uriHost !== strtolower($relationDomain))
                        {
                            continue;
                        }
                        if ((0 === $cookieItem->expires || $cookieItem->expires > $time) && (!$cookieItem->secure || 'https' === $uri->getScheme() || 'wss' === $uri->getScheme()))
                        {
                            $result[$cookieItem->name] = $cookieItem->value;
                        }
                    }
                }
            }
        }

        foreach ($extraCookies as $name => $value)
        {
            $result[$name] = $value;
        }
        $cookies = [];
        foreach ($result as $name => $value)
        {
            $cookies[self::encodeCookiePart($name)] = self::encodeCookiePart($value);
        }

        return $cookies;
    }

    /**
     * 获取请求所需 Cookie 字符串.
     *
     * @param \Psr\Http\Message\UriInterface $uri
     * @param array                          $extraCookies 请求级 Cookie，仅在本次请求中生效
     *
     * @return string
     */
    public function getRequestCookieString($uri, array $extraCookies = [])
    {
        $cookies = $this->getRequestCookies($uri, $extraCookies);
        $content = '';
        foreach ($cookies as $name => $value)
        {
            $content .= "{$name}={$value}; ";
        }

        return $content;
    }

    /**
     * 获取 CookieItem.
     *
     * 未指定 $domain 时，优先返回全局 Cookie，其次按插入顺序返回其它域名中的同名 Cookie.
     *
     * @param string $name
     * @param string $domain
     * @param string $path
     *
     * @return \Yurun\Util\YurunHttp\Cookie\CookieItem|null
     */
    public function getCookieItem($name, $domain = '', $path = '/')
    {
        if ('' === $domain)
        {
            // 未指定域名时，优先取全局 Cookie，再按插入顺序查找其它域名
            if (isset($this->relationMap[''][$path][$name]))
            {
                return $this->cookieList[$this->relationMap[''][$path][$name]];
            }
            foreach ($this->relationMap as $relationDomain => $list1)
            {
                if ('' === (string) $relationDomain)
                {
                    continue;
                }
                if (isset($list1[$path][$name]))
                {
                    return $this->cookieList[$list1[$path][$name]];
                }
            }

            return null;
        }
        if (isset($this->relationMap[$domain][$path][$name]))
        {
            $id = $this->relationMap[$domain][$path][$name];

            return $this->cookieList[$id];
        }

        return null;
    }

    /**
     * 自动回收过期 Cookie 占用的空间.
     *
     * @return void
     */
    public function gc()
    {
        if ($this->cookieList)
        {
            $time = time();
            foreach ($this->cookieList as $id => $item)
            {
                if ($item->expires > 0 && $time >= $item->expires)
                {
                    unset($this->cookieList[$id]);
                    if (isset($this->relationMap[$item->domain][$item->path][$item->name]) && $id === $this->relationMap[$item->domain][$item->path][$item->name])
                    {
                        unset($this->relationMap[$item->domain][$item->path][$item->name]);
                    }
                }
            }
        }
    }

    /**
     * 检查 uri 主机和 cookie 域名是否匹配（RFC 6265 domain-match）.
     *
     * @param string $uriHost
     * @param string $cookieDomain
     *
     * @return bool
     */
    private function checkDomain($uriHost, $cookieDomain)
    {
        $cookieDomain = ltrim(strtolower($cookieDomain), '.');
        if ('' === $uriHost || '' === $cookieDomain)
        {
            return false;
        }
        if ($uriHost === $cookieDomain)
        {
            return true;
        }
        // IP 地址必须完全匹配
        if (filter_var($uriHost, \FILTER_VALIDATE_IP))
        {
            return false;
        }

        return \strlen($uriHost) > \strlen($cookieDomain) && '.' . $cookieDomain === substr($uriHost, -\strlen($cookieDomain) - 1);
    }

    /**
     * 检查 uri 路径和 cookie 路径.
     *
     * @param string $uriPath
     * @param string $cookiePath
     *
     * @return bool
     */
    private function checkPath($uriPath, $cookiePath)
    {
        $uriPath = rtrim($uriPath, '/');
        $cookiePath = rtrim($cookiePath, '/');
        if ($uriPath === $cookiePath)
        {
            return true;
        }
        $uriPathDSCount = substr_count($uriPath, '/');
        $cookiePathDSCount = substr_count($cookiePath, '/');
        if ('' === $uriPath)
        {
            $uriPath = '/';
        }
        if ('' === $cookiePath)
        {
            $cookiePath = '/';
        }
        if ($uriPathDSCount > $cookiePathDSCount)
        {
            if (version_compare(\PHP_VERSION, '7.0', '>='))
            {
                $path = \dirname($uriPath, $uriPathDSCount - $cookiePathDSCount);
            }
            else
            {
                $count = $uriPathDSCount - $cookiePathDSCount;
                $path = $uriPath;
                while ($count--)
                {
                    $path = \dirname($path);
                }
            }
            if ('\\' === \DIRECTORY_SEPARATOR && str_contains($path, \DIRECTORY_SEPARATOR))
            {
                $path = str_replace(\DIRECTORY_SEPARATOR, '/', $path);
            }

            return $path === $cookiePath;
        }
        else
        {
            return false;
        }
    }

    /**
     * 更新 Cookie 数据.
     *
     * @param int                                     $id
     * @param \Yurun\Util\YurunHttp\Cookie\CookieItem $item
     *
     * @return void
     */
    private function updateCookie($id, $item)
    {
        if (isset($this->cookieList[$id]))
        {
            $object = $this->cookieList[$id];
            // @phpstan-ignore-next-line
            foreach ($item as $k => $v)
            {
                $object->$k = $v;
            }
        }
    }

    /**
     * 插入 Cookie 数据.
     *
     * @param \Yurun\Util\YurunHttp\Cookie\CookieItem $item
     *
     * @return int
     */
    private function insertCookie($item)
    {
        $id = $this->autoIncrementId++;
        $this->cookieList[$id] = $item;
        $this->relationMap[$item->domain][$item->path][$item->name] = $id;

        return $id;
    }

    /**
     * 编码 Cookie 名称或值中的 CR、LF、NUL.
     *
     * @param string|int $value
     *
     * @return string
     */
    private static function encodeCookiePart($value)
    {
        return str_replace(["\r", "\n", "\0"], ['%0D', '%0A', '%00'], (string) $value);
    }

    /**
     * 查找 Cookie ID.
     *
     * @param \Yurun\Util\YurunHttp\Cookie\CookieItem $item
     *
     * @return int|null
     */
    private function findCookie($item)
    {
        if (isset($this->relationMap[$item->domain][$item->path][$item->name]))
        {
            return $this->relationMap[$item->domain][$item->path][$item->name];
        }
        else
        {
            return null;
        }
    }
}
