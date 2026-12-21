<?php

namespace App\Console\Commands\Updates;

use App\Services\FreeSwitch\OpusConfigPatcher;
use Throwable;

class Update202
{
    private const VERSION = '2.0.2';

    public function apply(): bool
    {
        try {
            $this->patchOpusConfiguration();
            echo 'Update '.self::VERSION." completed successfully.\n";

            return true;
        } catch (Throwable $exception) {
            echo 'Error applying update '.self::VERSION.': '.$exception->getMessage()."\n";

            return false;
        }
    }

    private function patchOpusConfiguration(): void
    {
        $path = '/etc/freeswitch/autoload_configs/opus.conf.xml';

        try {
            $result = (new OpusConfigPatcher())->patchFile($path);
        } catch (Throwable $exception) {
            echo "WARNING: Opus configuration was not changed ({$exception->getMessage()}).\n";
            $this->printReloadCommand();

            return;
        }

        if (str_starts_with($result, 'updated:')) {
            echo "Set maxaveragebitrate=32000 and bitrate-negotiation=1 in {$path}.\n";
        } elseif (str_starts_with($result, 'unchanged:')) {
            echo "{$path} already caps Opus at 32000 bps with bitrate negotiation.\n";
        } else {
            echo "WARNING: Opus configuration was not changed ({$result}).\n";
        }

        $this->printReloadCommand();
    }

    private function printReloadCommand(): void
    {
        echo "FreeSWITCH was not reloaded. After rollout gates pass, run: fs_cli -x 'reload mod_opus'\n";
    }
}
