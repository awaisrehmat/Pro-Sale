<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        if ($app->configurationIsCached()) {
            throw new \RuntimeException(
                'Refusing to run tests while config is cached (bootstrap/cache/config.php). Run `php artisan config:clear` first so tests cannot touch your live database.'
            );
        }

        $connection = (string) $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        if ($connection !== 'sqlite' || $database !== ':memory:') {
            throw new \RuntimeException(
                "Refusing to run tests against non-isolated database [{$connection}:{$database}]. Expected [sqlite::memory:]."
            );
        }

        return $app;
    }
}
