<?php

namespace App\Console\Commands\Updates;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class Update202
{
    public const DEVICE_LOG_PATH = 'app/device_logs/resources/device_logs.php';

    public const DEVICE_LOG_URL = 'https://raw.githubusercontent.com/fusionpbx/fusionpbx-app-device_logs/c5a57d523c790588fbf12454b55af380244a1cea/resources/device_logs.php';

    public function apply(): bool
    {
        try {
            $response = Http::connectTimeout(10)->timeout(30)->get(self::DEVICE_LOG_URL);

            if (! $response->successful()) {
                throw new RuntimeException("download returned HTTP {$response->status()}");
            }

            $contents = $response->body();

            if (trim($contents) === '') {
                throw new RuntimeException('downloaded file was empty');
            }

            $legacyConstructor = '$p = permissions::new();';
            if (substr_count($contents, $legacyConstructor) !== 2) {
                throw new RuntimeException('canonical file did not contain the expected permission calls');
            }

            $contents = str_replace($legacyConstructor, '$p = new permissions;', $contents);
            $target = public_path(self::DEVICE_LOG_PATH);
            File::ensureDirectoryExists(dirname($target));
            File::replace($target, $contents);

            echo "Installed the legacy-compatible device logger.\n";
            echo "Update 2.0.2 completed successfully.\n";

            return true;
        } catch (Throwable $exception) {
            echo 'Error applying update 2.0.2: '.$exception->getMessage()."\n";

            return false;
        }
    }
}
