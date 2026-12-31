<?php

namespace Softlab180\Bancard\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Softlab180\Bancard\BancardServiceProvider;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [BancardServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'testing');
        // Por defecto SQLite en memoria. Con BANCARD_TEST_PGSQL_PORT corre contra PostgreSQL, que
        // es estricto con los tipos (SQLite no vio que payable_id es una columna uuid).
        $app['config']->set('database.connections.testing', getenv('BANCARD_TEST_PGSQL_PORT') ? [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => getenv('BANCARD_TEST_PGSQL_PORT'),
            'database' => 'bancard_test',
            'username' => 'prueba',
            'password' => 'prueba',
            'prefix' => '',
        ] : [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('bancard.public_key', 'test_public_key');
        $app['config']->set('bancard.private_key', 'test_private_key');
        $app['config']->set('bancard.environment', 'production');
        // En tests no aplicamos throttle a las rutas de webhook.
        $app['config']->set('bancard.webhook.middleware', []);
    }
}
