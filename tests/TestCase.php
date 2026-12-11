<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * The default test environment matches production, including which modules
     * are mounted.
     *
     * Excel Lab is unmounted on the server (see `app/Platform/config/platform.php`)
     * and its code is untouched, so its tests still have to run — but turning the
     * flag on globally in `phpunit.xml` would mean the whole suite testing a
     * surface production does not serve. The route authorization work in
     * particular is only meaningful against the routes that actually exist.
     *
     * So the module is enabled for its own tests and nothing else, keyed on the
     * namespace rather than on a trait each file has to remember to use. A new
     * Excel Lab test gets this without knowing it exists, and a test outside that
     * namespace cannot pick it up by accident.
     *
     * `putenv`, `$_ENV` and `$_SERVER` are all set because the flag is read by
     * `env()` during config resolution, which happens inside `parent::setUp()` —
     * after that point it is too late.
     */
    protected function setUp(): void
    {
        if (str_contains(static::class, '\\ExcelLab\\')) {
            putenv('EXCEL_LAB_ENABLED=true');
            $_ENV['EXCEL_LAB_ENABLED'] = 'true';
            $_SERVER['EXCEL_LAB_ENABLED'] = 'true';
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        // Cleared unconditionally. PHPUnit runs the whole suite in one process,
        // so a flag left set by an Excel Lab test would silently mount the module
        // for whatever ran next, and the failure would surface as a routing bug in
        // an unrelated file.
        putenv('EXCEL_LAB_ENABLED');
        unset($_ENV['EXCEL_LAB_ENABLED'], $_SERVER['EXCEL_LAB_ENABLED']);

        parent::tearDown();
    }
}
