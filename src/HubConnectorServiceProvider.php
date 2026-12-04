<?php

namespace Aisenger\HubConnector;

use Illuminate\Support\ServiceProvider;
use Aisenger\HubConnector\Console\InstallCommand;
use Aisenger\HubConnector\Contracts\Commerce;

class HubConnectorServiceProvider extends ServiceProvider
{
    /** Reported to the Hub in the ping, shown on its Integrations page. */
    public const VERSION = '1.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/hub.php', 'hub');

        $this->app->bind(Commerce::class, function ($app) {
            $class = (string) config('hub.commerce');
            if (! class_exists($class)) {
                throw new \RuntimeException("Hub commerce class {$class} not found: run php artisan hub:install");
            }

            return $app->make($class);
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/hub.php');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/hub.php' => config_path('hub.php')], 'hub-config');
            $this->commands([InstallCommand::class]);
        }
    }
}
