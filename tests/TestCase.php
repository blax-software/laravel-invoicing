<?php

namespace Blax\Invoicing\Tests;

use Blax\Invoicing\InvoicingServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [InvoicingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        $root = sys_get_temp_dir().'/blax-invoicing-tests/'.getmypid();
        $app['config']->set('filesystems.disks.local', ['driver' => 'local', 'root' => $root]);
        $app['config']->set('filesystems.disks.public', ['driver' => 'local', 'root' => $root.'/public', 'url' => 'http://localhost/storage']);
        $app['config']->set('files.disk', 'local');

        $app['config']->set('invoicing.seller', [
            'name' => 'Nirioci e.U.',
            'line1' => 'Hauptstraße 1',
            'line2' => null,
            'postal_code' => '1010',
            'city' => 'Wien',
            'country' => 'AT',
            'email' => 'office@example.com',
            'phone' => '+43 1 234 5678',
            'uid' => 'ATU12345678',
            'iban' => 'AT61 1904 3002 3457 3201',
            'bic' => 'BKAUATWW',
            'logo' => null,
        ]);
        $app['config']->set('invoicing.tax_mode', 'vat');
        $app['config']->set('invoicing.default_locale', 'en');
        $app['config']->set('invoicing.auto_issue', false);
        $app['config']->set('invoicing.mail.enabled', false);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../workbench/database/migrations');
    }

    protected function tearDown(): void
    {
        $root = sys_get_temp_dir().'/blax-invoicing-tests/'.getmypid();
        if (is_dir($root)) {
            (new Filesystem)->deleteDirectory($root);
        }

        parent::tearDown();
    }
}
