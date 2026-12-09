<?php

namespace App\Console\Commands;

use App\Services\PatchbayChange\ChangeRunner;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Called as www-data by /usr/local/sbin/pbx-fspbx-change. JSON request on stdin, exactly one
 * JSON object on stdout, exit 0 for a result and for a refusal (smartpbx/patchbay#4386).
 */
class PatchbayChange extends Command
{
    protected $signature = 'patchbay:change';
    protected $description = 'Run one approved Patchbay configuration change (JSON on stdin)';
    protected $hidden = true;

    public function handle(ChangeRunner $runner): int
    {
        // Anything that echoes while the change runs is dropped.
        $level = ob_get_level();
        ob_start();
        try {
            $answer = $runner->handle(
                (string) stream_get_contents(STDIN, ChangeRunner::MAX_REQUEST + 1),
                defined('LARAVEL_START') ? LARAVEL_START : null
            );
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $this->output->write(json_encode(
            $answer,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        ), true, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
