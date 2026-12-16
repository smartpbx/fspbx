<?php

namespace App\Console\Commands;

use App\Services\LegacyPolycomTemplateOverlay;
use Illuminate\Console\Command;
use Throwable;

class ApplyLegacyPolycomTemplateOverlay extends Command
{
    protected $signature = 'provision:polycom-legacy-overlay';

    protected $description = 'Reapply legacy Polycom 6.x_old DST and 6.x line-key template fixes under public/';

    public function handle(LegacyPolycomTemplateOverlay $overlay): int
    {
        try {
            $result = $overlay->apply(public_path());
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return 1;
        }

        foreach ($result as $template => $status) {
            $this->info('Legacy Polycom '.$template.': '.$status);
        }

        return 0;
    }
}
