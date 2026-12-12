<?php

namespace Yurun\Util\YurunHttp\Handler\Swoole;

use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Http2\Client;
use Yurun\Util\YurunHttp\Http\Psr7\Uri;
use Yurun\Util\YurunHttp\Pool\BaseConnectionPool;

class SwooleHttp2ConnectionPool extends BaseConnectionPool
{
    /**
     * 队列.
     *
     * @var Channel
     */
    protected $channel;

    /**
     * 连接数组.
     *
     * @var Client[]
     */
    protected $connections = [];

    /**
     * 连接对应的安全设置标识.
     *
     * @var array
     */
    protected $connectionSettingsKeys = [];

    /**
     * @param \Yurun\Util\YurunHttp\Pool\Config\PoolConfig $config
     */
    public function __construct($config)
    {
        parent::__construct($config);
        $maxConnections = $config->getMaxConnections();
        $capacity = $maxConnections > 0 ? $maxConnections : 1024;
        $this->channel = new Channel($capacity);
    }

    /**
     * 关闭连接池和连接池中的连接.
     *
     * @return void
     */
    public function close()
    {
        $connections = $this->connections;
        $this->connections = [];
        $this->connectionSettingsKeys = [];
        $maxConnections = $this->config->getMaxConnections();
        $capacity = $maxConnections > 0 ? $maxConnections : 1024;
        $this->channel = new Channel($capacity);
        foreach ($connections as $connection)
        {
            $connection->close();
        }
    }

    /**
     * 创建一个连接，但不受连接池管理.
     *
     * @param array $options 连接设置，必须在 connect() 前应用
     *
     * @return mixed
     */
    public function createConnection($options = [])
    {
        $config = $this->config;
        $uri = new Uri($config->getUrl());
        $scheme = $uri->getScheme();
        $client = new Client($uri->getHost(), Uri::getServerPort($uri), 'https' === $scheme || 'wss' === $scheme);
        if ($options)
        {
            // TLS、代理等设置必须在 connect() 前生效，否则握手不验证证书
            $client->set($options);
        }
        if ($client->connect())
        {
            return $client;
        }
        else
        {
            throw new \RuntimeException(sprintf('Http2 connect failed! errCode: %s, errMsg:%s', $client->errCode, swoole_strerror($client->errCode)));
        }
    }

    /**
     * 获取连接.
     *
     * @param array       $options     连接设置，仅创建新连接时使用
     * @param string|null $settingsKey 安全设置标识，不一致的连接不会被复用
     *
     * @return mixed
     */
    public function getConnection($options = [], $settingsKey = null)
    {
        if (null === $settingsKey)
        {
            // 外部直接调用时，按传入的连接设置生成标识，避免复用设置不一致的连接
            $settingsKey = md5(serialize($options));
        }
        $config = $this->getConfig();
        $maxConnections = $config->getMaxConnections();
        $timeout = $config->getWaitTimeout();
        $timeout = null === $timeout ? -1 : $timeout;
        while (true)
        {
            if ($this->getFree() > 0 || (0 != $maxConnections && $this->getCount() >= $maxConnections))
            {
                $connection = $this->channel->pop($timeout);
                if (null === $connection)
                {
                    return null;
                }
                if ($this->getConnectionSettingsKey($connection) === $settingsKey)
                {
                    return $connection;
                }
                // 安全设置不一致，丢弃该连接后重新获取
                $connection->close();
                $this->removeConnection($connection);
                continue;
            }
            $connection = $this->createConnection($options);
            $this->connections[] = $connection;
            $this->connectionSettingsKeys[spl_object_hash($connection)] = $settingsKey;

            return $connection;
        }
    }

    /**
     * 获取连接的安全设置标识.
     *
     * @param mixed $connection
     *
     * @return string|null
     */
    private function getConnectionSettingsKey($connection)
    {
        $hash = spl_object_hash($connection);

        return isset($this->connectionSettingsKeys[$hash]) ? $this->connectionSettingsKeys[$hash] : null;
    }

    /**
     * 从连接池中移除连接.
     *
     * @param mixed $connection
     *
     * @return void
     */
    private function removeConnection($connection)
    {
        $index = array_search($connection, $this->connections, true);
        if (false !== $index)
        {
            unset($this->connections[$index]);
        }
        unset($this->connectionSettingsKeys[spl_object_hash($connection)]);
    }

    /**
     * 释放连接占用.
     *
     * @param Client $connection
     *
     * @return void
     */
    public function release($connection)
    {
        if ($connection->connected)
        {
            if (\in_array($connection, $this->connections))
            {
                $this->channel->push($connection);
            }
        }
        else
        {
            $index = array_search($connection, $this->connections, true);
            if (false !== $index)
            {
                unset($this->connections[$index]);
            }
            unset($this->connectionSettingsKeys[spl_object_hash($connection)]);
        }
    }

    /**
     * 获取当前池子中连接总数.
     *
     * @return int
     */
    public function getCount()
    {
        return \count($this->connections);
    }

    /**
     * 获取当前池子中空闲连接总数.
     *
     * @return int
     */
    public function getFree()
    {
        return $this->channel->length();
    }

    /**
     * 获取当前池子中正在使用的连接总数.
     *
     * @return int
     */
    public function getUsed()
    {
        return $this->getCount() - $this->getFree();
    }
}
