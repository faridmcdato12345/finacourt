<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");

        $allowedDatabases = [
            'court_marketplace_test',
            // Used only by scripts/testing/run-sales-partner-concurrency.sh.
            // Keeping this explicit prevents an accidental test run against a
            // developer, staging, or production database.
            'court_marketplace_sales_partner_concurrency_test',
        ];

        if (! $app->environment('testing') || ! in_array($database, $allowedDatabases, true)) {
            throw new \RuntimeException(
                'Refusing to run tests outside an approved disposable test database. Use: docker compose run --rm test',
            );
        }

        return $app;
    }
}
