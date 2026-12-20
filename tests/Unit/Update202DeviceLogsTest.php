<?php

namespace Tests\Unit;

use App\Console\Commands\Updates\Update202;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Update202DeviceLogsTest extends TestCase
{
    private string $temporaryDirectory;

    private string $previousPublicPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryDirectory = sys_get_temp_dir().'/fspbx-device-logs-'.bin2hex(random_bytes(5));
        $this->previousPublicPath = public_path();
        $this->app->usePublicPath($this->temporaryDirectory.'/public');
    }

    protected function tearDown(): void
    {
        $this->app->usePublicPath($this->previousPublicPath);
        File::deleteDirectory($this->temporaryDirectory);

        parent::tearDown();
    }

    public function test_update_installs_device_logger_compatible_with_the_included_permissions_class(): void
    {
        Http::fake([
            Update202::DEVICE_LOG_URL => Http::response($this->canonicalDeviceLogger()),
        ]);

        ob_start();
        try {
            $this->assertTrue((new Update202())->apply());
        } finally {
            ob_end_clean();
        }

        $installed = File::get(public_path(Update202::DEVICE_LOG_PATH));

        $this->assertStringNotContainsString('permissions::new()', $installed);
        $this->assertSame(2, substr_count($installed, '$p = new permissions;'));
        $this->assertStringContainsString('$database->save($array, false);', $installed);
        Http::assertSent(fn ($request) => $request->url() === Update202::DEVICE_LOG_URL);
        Http::assertSentCount(1);
    }

    public function test_update_rejects_empty_or_unexpected_source_without_overwriting_the_logger(): void
    {
        $target = public_path(Update202::DEVICE_LOG_PATH);
        File::ensureDirectoryExists(dirname($target));
        File::put($target, 'existing logger');
        Http::fakeSequence()
            ->push('', 200)
            ->push("<?php\n\$p = permissions::new();\n", 200);

        ob_start();
        try {
            $this->assertFalse((new Update202())->apply());
            $this->assertSame('existing logger', File::get($target));
            $this->assertFalse((new Update202())->apply());
            $this->assertSame('existing logger', File::get($target));
        } finally {
            ob_end_clean();
        }
    }

    private function canonicalDeviceLogger(): string
    {
        return <<<'PHP'
<?php
$p = permissions::new();
$p->add('device_log_add', 'temp');
$database = new database;
$database->save($array, false);
$p = permissions::new();
$p->delete('device_log_add', 'temp');
PHP;
    }
}
