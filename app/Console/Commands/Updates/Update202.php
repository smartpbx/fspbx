<?php

namespace App\Console\Commands\Updates;

use App\Services\LegacyPolycomTemplateOverlay;
use Throwable;

class Update202
{
    private const VERSION = '2.0.2';

    public function apply(): bool
    {
        try {
            $result = (new LegacyPolycomTemplateOverlay())->apply(public_path());
            foreach ($result as $template => $status) {
                echo 'Legacy Polycom '.$template.': '.$status."\n";
            }
            echo 'Update '.self::VERSION." completed successfully.\n";

            return true;
        } catch (Throwable $exception) {
            echo 'Error applying update '.self::VERSION.': '.$exception->getMessage()."\n";

            return false;
        }
    }
}
