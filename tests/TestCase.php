<?php

namespace NarpatBishnoi\UserDiscounts\Tests;

use NarpatBishnoi\UserDiscounts\DiscountsServiceProvider;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Orchestra\Testbench\TestCase as Base;

abstract class TestCase extends Base
{
    protected function getPackageProviders($app)
    {
        return [DiscountsServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        // sqlite in-memory
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function defineDatabaseMigrations()
    {
        // users table for tests
        $this->loadMigrationsFrom(__DIR__.'/Migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
