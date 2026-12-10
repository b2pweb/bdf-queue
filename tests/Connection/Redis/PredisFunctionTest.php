<?php

namespace Bdf\Queue\Connection\Redis;

class PredisFunctionTest extends RedisFunctionalTest
{
    protected function redisConfig(): array
    {
        $config = parent::redisConfig();
        $config['vendor'] = 'predis';

        return $config;
    }

    public function test_connect()
    {
        $this->assertInstanceOf(PRedis::class, $this->connection->connect());
    }
}
