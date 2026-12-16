<?php

namespace App\Services;

use RuntimeException;

/**
 * Reapplies two legacy Polycom template fixes onto the untracked public/ tree.
 *
 * install/install-fspbx.sh fills public/ from a nemerald-voip/fusionpbx release.
 * That release ships polycom/6.x/phoneMAC.cfg and does not ship polycom/6.x_old.
 * app:update runs this on every deploy so a later public/ replace cannot put
 * fixedDayEnable back to 1 or restore the unguarded line-key loop.
 */
class LegacyPolycomTemplateOverlay
{
    public const SIX_X_OLD_RELATIVE = 'resources/templates/provision/polycom/6.x_old/{$mac}.cfg';

    public const PHONE_MAC_RELATIVE = 'resources/templates/provision/polycom/6.x/phoneMAC.cfg';

    private const FIXED_DAY_ON = 'tcpIpApp.sntp.daylightSavings.fixedDayEnable="1"';

    private const FIXED_DAY_OFF = 'tcpIpApp.sntp.daylightSavings.fixedDayEnable="0"';

    private const LINE_KEY_IF = '{if isset($line_key_value_{$row.line_number})}';

    private const LINE_KEY_GUARD = '{if isset($line_key_value_{$row.line_number}) && $line_key_value_{$row.line_number} > 0}';

    private const LINE_KEY_FOR = '{for $var=1 to $line_key_value_{$row.line_number}}';

    /**
     * @return array{6.x_old: string, 6.x: string}
     */
    public function apply(string $publicRoot): array
    {
        return [
            '6.x_old' => $this->applySixXOld($publicRoot),
            '6.x' => $this->applyPhoneMac($publicRoot),
        ];
    }

    private function applySixXOld(string $publicRoot): string
    {
        $path = $publicRoot.'/'.self::SIX_X_OLD_RELATIVE;
        $overlayPath = $this->overlayRoot().'/6.x_old/{$mac}.cfg';
        $committed = $this->readRequired($overlayPath);
        if (! str_contains($committed, self::FIXED_DAY_OFF) || str_contains($committed, self::FIXED_DAY_ON)) {
            throw new RuntimeException('Committed 6.x_old overlay must keep fixedDayEnable="0".');
        }

        if (! is_file($path)) {
            $this->write($path, $committed);

            return 'installed';
        }

        $original = $this->readRequired($path);
        if (str_contains($original, self::FIXED_DAY_ON)) {
            $this->write($path, str_replace(self::FIXED_DAY_ON, self::FIXED_DAY_OFF, $original));

            return 'patched';
        }

        if (str_contains($original, self::FIXED_DAY_OFF)) {
            return 'unchanged';
        }

        throw new RuntimeException($path.' has no fixedDayEnable attribute to keep at 0.');
    }

    private function applyPhoneMac(string $publicRoot): string
    {
        $directory = $publicRoot.'/resources/templates/provision/polycom/6.x';
        $path = $publicRoot.'/'.self::PHONE_MAC_RELATIVE;
        if (! is_file($path)) {
            if (is_dir($directory)) {
                throw new RuntimeException($path.' is missing, so the line-key loop cannot be guarded.');
            }

            return 'skipped';
        }

        $original = $this->readRequired($path);
        $updated = $this->guardLineKeyLoop($original);
        if ($updated === $original) {
            return 'unchanged';
        }

        $this->write($path, $updated);

        return 'patched';
    }

    /**
     * Smarty 4.3.1 compiles `{for $var=1 to $line_key_value_N}` to `$value + 1`.
     * An unset count is stored as an empty string and that addition throws
     * "Unsupported operand types: string + int" before the SNTP block renders.
     * A positive count keeps the stock loop. Any other value emits one line key,
     * matching the existing lineKeys="1" fallback.
     */
    public function guardLineKeyLoop(string $contents): string
    {
        $forCount = substr_count($contents, self::LINE_KEY_FOR);
        if ($forCount !== 1) {
            throw new RuntimeException(
                'polycom/6.x/phoneMAC.cfg has '.$forCount.' line_key_value for-loops; expected 1.'
            );
        }

        if (str_contains($contents, self::LINE_KEY_IF)) {
            $contents = str_replace(self::LINE_KEY_IF, self::LINE_KEY_GUARD, $contents);
        } elseif (! str_contains($contents, self::LINE_KEY_GUARD)) {
            throw new RuntimeException(
                'polycom/6.x/phoneMAC.cfg line-key count check does not match the stock or patched template.'
            );
        }

        $guardBeforeFor = '/'.preg_quote(self::LINE_KEY_GUARD, '/').'\r?\n[ \t]*'.preg_quote(self::LINE_KEY_FOR, '/').'/';
        if (preg_match($guardBeforeFor, $contents) === 1) {
            return $contents;
        }

        $count = 0;
        $updated = preg_replace_callback(
            '/^([ \t]*)'.preg_quote(self::LINE_KEY_FOR, '/').'(\r?\n)(.*?)\{(\/for)\}(\r?\n)/ms',
            function (array $match): string {
                $indent = $match[1];
                $newline = $match[2];
                $statements = rtrim($match[3], " \t\r\n");
                $elseBody = str_replace('{$var}', '1', $statements);
                $forBlock = $indent.self::LINE_KEY_FOR.$newline.$match[3].'{/for}'.$match[5];

                return $indent.self::LINE_KEY_GUARD.$newline
                    .$forBlock
                    .$indent.'{else}'.$newline
                    .$elseBody.$newline
                    .$indent.'{/if}'.$newline;
            },
            $contents,
            1,
            $count
        );

        if ($count !== 1 || ! is_string($updated)) {
            throw new RuntimeException('Could not guard the line_key_value for-loop in polycom/6.x/phoneMAC.cfg.');
        }

        return $updated;
    }

    private function overlayRoot(): string
    {
        return dirname(__DIR__, 2).'/resources/legacy-provision-overlays/polycom';
    }

    private function readRequired(string $path): string
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Could not read '.$path.'.');
        }

        return $contents;
    }

    private function write(string $path, string $contents): void
    {
        if (is_link($path)) {
            throw new RuntimeException($path.' is a symlink; the overlay will not replace it.');
        }

        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create '.$directory.'.');
        }

        $temporary = $directory.'/.'.basename($path).'.fspbx-tmp';
        if (file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException('Could not write '.$path.'.');
        }

        chmod($temporary, 0644);
        if (! rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Could not replace '.$path.'.');
        }

        chmod($path, 0644);
    }
}
