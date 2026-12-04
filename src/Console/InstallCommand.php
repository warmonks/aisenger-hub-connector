<?php

namespace Aisenger\HubConnector\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/** `php artisan hub:install`: publishes config/hub.php and creates app/Hub/HubCommerce.php. */
class InstallCommand extends Command
{
    protected $signature = 'hub:install {--force : Overwrite existing files}';

    protected $description = 'Set up the Aisenger hub connector: config and the commerce class to fill in';

    public function handle(Filesystem $files): int
    {
        $this->callSilent('vendor:publish', [
            '--tag' => 'hub-config',
            '--force' => (bool) $this->option('force'),
        ]);
        $this->components->info('Published config/hub.php');

        $target = app_path('Hub/HubCommerce.php');
        if ($files->exists($target) && ! $this->option('force')) {
            $this->components->warn('app/Hub/HubCommerce.php already exists; left as it is');
        } else {
            $files->ensureDirectoryExists(dirname($target));
            $files->copy(__DIR__.'/../../stubs/HubCommerce.stub', $target);
            $this->components->info('Created app/Hub/HubCommerce.php: map your products and orders there');
        }

        $this->newLine();
        $this->line('Next:');
        $this->line('  1. In Aisenger → Settings → Integrations, connect this app and copy the keys.');
        $this->line('  2. Add HUB_URL, HUB_KEY and HUB_SECRET to .env.');
        $this->line('  3. Fill in app/Hub/HubCommerce.php, then click Test connection in Aisenger.');
        $this->line('  4. Add the SendsHubEvents trait to your Product and Order models.');

        return self::SUCCESS;
    }
}
