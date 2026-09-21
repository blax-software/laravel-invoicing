<?php

namespace Blax\Invoicing;

use Blax\Invoicing\Events\InvoiceIssued;
use Blax\Invoicing\Listeners\IssueInvoiceOnOrderPaid;
use Blax\Invoicing\Listeners\SendInvoiceMail;
use Blax\Invoicing\Services\InvoiceNumberService;
use Blax\Invoicing\Services\InvoicePdfRenderer;
use Blax\Invoicing\Services\InvoiceService;
use Blax\Invoicing\Services\InvoiceStorage;
use Blax\Mail\Services\MailDispatcher;
use Blax\Shop\Events\OrderPaid;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class InvoicingServiceProvider extends ServiceProvider
{
    /**
     * Merge the package config and bind the services as singletons.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/invoicing.php', 'invoicing');

        $this->app->singleton(InvoiceNumberService::class);
        $this->app->singleton(InvoicePdfRenderer::class);
        $this->app->singleton(InvoiceStorage::class);
        $this->app->singleton(InvoiceService::class);
    }

    /**
     * Load migrations, views and translations; offer publishing; wire the
     * optional listeners (auto-issue on OrderPaid, mail on InvoiceIssued).
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'invoicing');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'invoicing');

        $this->offerPublishing();
        $this->registerListeners();
    }

    /**
     * Auto-issue on laravel-shop's OrderPaid and mail on InvoiceIssued are
     * both opt-in via config AND depend on a soft dependency being installed.
     * The listeners re-check at handle time, so flipping config at runtime
     * (tests, tinker) behaves as expected too.
     */
    protected function registerListeners(): void
    {
        $config = $this->app['config'];

        if ($config->get('invoicing.auto_issue') && class_exists(OrderPaid::class)) {
            Event::listen(OrderPaid::class, IssueInvoiceOnOrderPaid::class);
        }

        if ($config->get('invoicing.mail.enabled') && class_exists(MailDispatcher::class)) {
            Event::listen(InvoiceIssued::class, SendInvoiceMail::class);
        }
    }

    /**
     * `php artisan vendor:publish --tag=invoicing` publishes everything;
     * the finer tags publish one asset group each.
     */
    protected function offerPublishing(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/invoicing.php' => $this->app->configPath('invoicing.php'),
        ], ['invoicing-config', 'invoicing']);

        $this->publishes([
            __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
        ], ['invoicing-migrations', 'invoicing']);

        $this->publishes([
            __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/invoicing'),
        ], ['invoicing-views', 'invoicing']);

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/invoicing'),
        ], ['invoicing-lang', 'invoicing']);
    }
}
