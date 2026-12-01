<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to boot a test against anything but a dedicated test database.
     *
     * This runs before the framework sets up traits such as RefreshDatabase,
     * which would otherwise wipe whatever database the app is pointed at.
     * It also catches a stale `php artisan config:cache`, which makes Laravel
     * ignore the values from phpunit.xml altogether.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $environment = $app->environment();
        $connection = $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        if ($environment !== 'testing' || ! str_ends_with($database, '_test')) {
            throw new RuntimeException(sprintf(
                'Refusing to run tests: environment is "%s" and the database is "%s". '
                .'Expected the "testing" environment and a database whose name ends with "_test". '
                .'Check phpunit.xml and run "php artisan config:clear".',
                $environment,
                $database,
            ));
        }

        return $app;
    }
}
