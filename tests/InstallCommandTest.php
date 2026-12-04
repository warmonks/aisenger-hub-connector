<?php

namespace Aisenger\HubConnector\Tests;

use Illuminate\Support\Facades\File;

class InstallCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        File::deleteDirectory(app_path('Hub'));
        File::delete(config_path('hub.php'));
        parent::tearDown();
    }

    public function test_it_publishes_config_and_creates_the_commerce_class_once(): void
    {
        $this->artisan('hub:install')->assertSuccessful();
        $this->assertFileExists(config_path('hub.php'));
        $this->assertFileExists(app_path('Hub/HubCommerce.php'));
        $this->assertStringContainsString('class HubCommerce implements Commerce', File::get(app_path('Hub/HubCommerce.php')));

        File::put(app_path('Hub/HubCommerce.php'), '<?php // mine');
        $this->artisan('hub:install')->expectsOutputToContain('already exists')->assertSuccessful();
        $this->assertSame('<?php // mine', File::get(app_path('Hub/HubCommerce.php')));
    }
}
