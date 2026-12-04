<?php

namespace Aisenger\HubConnector\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Aisenger\HubConnector\HubConnectorServiceProvider;
use Aisenger\HubConnector\Signature;

abstract class TestCase extends Orchestra
{
    protected const KEY = 'hk_test_key';
    protected const SECRET = 'hs_test_secret';

    protected function getPackageProviders($app): array
    {
        return [HubConnectorServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('hub.key', self::KEY);
        $app['config']->set('hub.secret', self::SECRET);
        $app['config']->set('hub.url', 'https://hub.example.com');
        $app['config']->set('hub.app_name', 'Test store');
        $app['config']->set('hub.commerce', FakeCommerce::class);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
    }

    /** A request signed the way the Hub signs it. */
    protected function hubCall(string $method, string $uri, array $json = [], ?int $now = null, string $secret = self::SECRET)
    {
        $body = $method === 'GET' ? '' : json_encode($json);
        $headers = Signature::headers(self::KEY, $secret, $method, $uri, $body, $now);

        return $this->call(
            $method,
            $uri,
            [],
            [],
            [],
            $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json']),
            $body,
        );
    }
}
