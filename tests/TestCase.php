<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * The test database guard.
     *
     * `phpunit.xml` points the tests at an in-memory sqlite (`:memory:`), but `RefreshDatabase`
     * runs `migrate:fresh` on whatever database it finds. So if `bootstrap/cache/config.php` stayed
     * stale — or an `.env.testing` pointing at a file appeared — the development database
     * `database/database.sqlite` would be wiped without warning.
     *
     * The check is here, not in `tests/Pest.php`: that one is loaded before PHPUnit applies the
     * `<env>` elements, so it would see NULL instead of the actual database and stop every run.
     * This function is called after the application is built and before `setUpTraits()`, that is,
     * right before `RefreshDatabase`.
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        $connection = $this->app['config']->get('database.default');
        $database = $this->app['config']->get("database.connections.{$connection}.database");

        $isolated = $database === ':memory:'
            || (is_string($database) && str_contains(strtolower($database), 'test'));

        if ($isolated) {
            return;
        }

        fwrite(STDERR, PHP_EOL.'  توقّفت الاختبارات: قاعدة البيانات ليست معزولة.'.PHP_EOL
            .'  الاتصال: '.var_export($connection, true).'  |  القاعدة: '.var_export($database, true).PHP_EOL
            .'  تشغيل RefreshDatabase عليها يعني مسح بيانات العمل.'.PHP_EOL
            .'  الحل: php artisan config:clear  ثم أعد التشغيل (المتوقع DB_DATABASE=:memory:).'.PHP_EOL.PHP_EOL);

        exit(1);
    }
}
