<?php

use App\Services\LegacyPolycomTemplateOverlay;

/**
 * Plain-PHP checks for the legacy Polycom overlay. PHPUnit calls the function.
 * Run directly with: php tests/Unit/run-legacy-polycom-overlay.php
 */
function legacy_polycom_overlay_checks(): void
{
    $overlay = new LegacyPolycomTemplateOverlay();
    $committed = file_get_contents(dirname(__DIR__, 2).'/resources/legacy-provision-overlays/polycom/6.x_old/{$mac}.cfg');
    legacy_polycom_check(is_string($committed) && str_contains($committed, 'fixedDayEnable="0"'), 'committed overlay keeps fixedDayEnable 0');
    legacy_polycom_check(is_string($committed) && ! str_contains($committed, 'fixedDayEnable="1"'), 'committed overlay has no fixedDayEnable 1');

    $root = sys_get_temp_dir().'/fspbx-polycom-overlay-'.bin2hex(random_bytes(4));
    mkdir($root, 0755, true);
    try {
        $stock = str_replace(
            'tcpIpApp.sntp.daylightSavings.fixedDayEnable="0"',
            'tcpIpApp.sntp.daylightSavings.fixedDayEnable="1"',
            $committed
        );
        $sixPath = $root.'/'.LegacyPolycomTemplateOverlay::SIX_X_OLD_RELATIVE;
        mkdir(dirname($sixPath), 0755, true);
        $replaced = $stock."\n<!-- tenant-local-marker -->\n";
        file_put_contents($sixPath, $replaced);
        touch($sixPath, 1_700_000_000);

        $first = $overlay->apply($root);
        legacy_polycom_check($first['6.x_old'] === 'patched', 'first apply patches fixedDayEnable');
        $patched = file_get_contents($sixPath);
        legacy_polycom_check(is_string($patched) && str_contains($patched, 'fixedDayEnable="0"'), 'patched file is fixedDayEnable 0');
        legacy_polycom_check(is_string($patched) && ! str_contains($patched, 'fixedDayEnable="1"'), 'patched file dropped fixedDayEnable 1');
        legacy_polycom_check(is_string($patched) && str_contains($patched, 'tenant-local-marker'), 'public replace keeps the rest of the template');
        legacy_polycom_check($first['6.x'] === 'skipped', 'phoneMAC is skipped when FusionPBX templates are absent');

        file_put_contents($sixPath, $replaced);
        $second = $overlay->apply($root);
        legacy_polycom_check($second['6.x_old'] === 'patched', 'a later public replace is patched again');
        legacy_polycom_check(file_get_contents($sixPath) === $patched, 'second replace matches the first patch');

        $third = $overlay->apply($root);
        legacy_polycom_check($third['6.x_old'] === 'unchanged', 'a correct file is left unchanged');
        $mtime = filemtime($sixPath);
        $fourth = $overlay->apply($root);
        legacy_polycom_check($fourth['6.x_old'] === 'unchanged' && filemtime($sixPath) === $mtime, 'unchanged file is not rewritten');

        unlink($sixPath);
        $installed = $overlay->apply($root);
        legacy_polycom_check($installed['6.x_old'] === 'installed', 'missing 6.x_old file is installed from the overlay');
        legacy_polycom_check(file_get_contents($sixPath) === $committed, 'installed file is the committed template');
        legacy_polycom_check((fileperms($sixPath) & 0777) === 0644, 'installed template is mode 644');

        $phoneDir = $root.'/resources/templates/provision/polycom/6.x';
        mkdir($phoneDir, 0755, true);
        $threw = false;
        try {
            $overlay->apply($root);
        } catch (RuntimeException $exception) {
            $threw = str_contains($exception->getMessage(), 'phoneMAC.cfg');
        }
        legacy_polycom_check($threw, 'a 6.x directory without phoneMAC.cfg fails the overlay');

        $phonePath = $root.'/'.LegacyPolycomTemplateOverlay::PHONE_MAC_RELATIVE;
        $stockPhone = legacy_polycom_stock_phone_mac("\r\n");
        file_put_contents($phonePath, $stockPhone);
        $phoneResult = $overlay->apply($root);
        legacy_polycom_check($phoneResult['6.x'] === 'patched', 'stock phoneMAC.cfg is patched');
        $phonePatched = file_get_contents($phonePath);
        legacy_polycom_check(is_string($phonePatched), 'patched phoneMAC can be read');
        legacy_polycom_assert_phone_mac($phonePatched, "\r\n");
        $again = $overlay->apply($root);
        legacy_polycom_check($again['6.x'] === 'unchanged' && file_get_contents($phonePath) === $phonePatched, 'patched phoneMAC stays patched');

        file_put_contents($phonePath, $stockPhone);
        $reapplied = $overlay->apply($root);
        legacy_polycom_check($reapplied['6.x'] === 'patched' && file_get_contents($phonePath) === $phonePatched, 'public replace of phoneMAC is patched back');

        $lfPath = $phonePath.'.lf';
        file_put_contents($lfPath, legacy_polycom_stock_phone_mac("\n"));
        $lfPatched = $overlay->guardLineKeyLoop(file_get_contents($lfPath));
        legacy_polycom_assert_phone_mac($lfPatched, "\n");

        try {
            $value = '';
            $step = 1;
            // Smarty 4.3.1's compiled {for} total. An empty line_key_value_N hits this.
            $unused = (int) ceil(($step > 0 ? $value + 1 - 1 : 1 - ($value) + 1) / abs($step));
            unset($unused);
            legacy_polycom_check(false, 'empty line_key_value must throw string + int');
        } catch (TypeError $exception) {
            legacy_polycom_check(str_contains($exception->getMessage(), 'string + int'), 'empty count throws string + int');
        }
    } finally {
        legacy_polycom_delete_tree($root);
    }
}

function legacy_polycom_stock_phone_mac(string $newline): string
{
    $lines = [
        '{foreach $lines as $row}',
        '                {if isset($line_key_value_{$row.line_number})}reg.{$row.line_number}.lineKeys="{$line_key_value_{$row.line_number}}"{else}reg.{$row.line_number}.lineKeys="1"{/if}',
        '        {for $var=1 to $line_key_value_{$row.line_number}}',
        '        	linekey.{$var}.category="Line"',
        '        	linekey.{$var}.index="{$row.line_number}"',
        '        	{$position=$position+1}',
        '        {/for}',
        '		{if isset($row.outbound_proxy)}reg.{$row.line_number}.outboundProxy.address = "{$row.outbound_proxy}"{/if}',
        '{/foreach}',
        '<SNTP tcpIpApp.sntp.daylightSavings.fixedDayEnable="0" tcpIpApp.sntp.daylightSavings.start.date="8" tcpIpApp.sntp.daylightSavings.stop.date="1" />',
    ];

    return implode($newline, $lines).$newline;
}

function legacy_polycom_assert_phone_mac(string $patched, string $newline): void
{
    legacy_polycom_check(str_contains($patched, 'fixedDayEnable="0"'), 'SNTP block remains in phoneMAC');
    legacy_polycom_check(str_contains($patched, 'start.date="8"') && str_contains($patched, 'stop.date="1"'), 'SNTP dates remain in phoneMAC');
    legacy_polycom_check(substr_count($patched, '{for $var=1 to $line_key_value_{$row.line_number}}') === 1, 'the line-key for-loop remains for a positive count');
    legacy_polycom_check(
        str_contains($patched, '{if isset($line_key_value_{$row.line_number}) && $line_key_value_{$row.line_number} > 0}'.$newline.'        {for $var=1 to $line_key_value_{$row.line_number}}'),
        'the for-loop runs only when the count is a positive number'
    );
    legacy_polycom_check(str_contains($patched, 'linekey.1.category="Line"'), 'an empty count still emits one line key');
    legacy_polycom_check(str_contains($patched, '{$position=$position+1}'), 'the line-key fallback still advances the key position');
    legacy_polycom_check(str_contains($patched, 'outboundProxy.address'), 'the lines after the loop stay in place');
    $rendered = legacy_polycom_render_phone_mac($patched, null);
    legacy_polycom_check(str_contains($rendered, 'lineKeys="1"'), 'unset count renders lineKeys 1');
    legacy_polycom_check(str_contains($rendered, 'linekey.1.category="Line"'), 'unset count renders one line key');
    legacy_polycom_check(str_contains($rendered, 'fixedDayEnable="0"'), 'unset count still renders the SNTP block');
    $empty = legacy_polycom_render_phone_mac($patched, '');
    legacy_polycom_check(str_contains($empty, 'lineKeys="1"') && str_contains($empty, 'fixedDayEnable="0"'), 'empty count renders the same SNTP block');
    $two = legacy_polycom_render_phone_mac($patched, '2');
    legacy_polycom_check(str_contains($two, 'lineKeys="2"') && str_contains($two, 'linekey.2.category="Line"'), 'a count of 2 still expands the stock loop');
    legacy_polycom_check(str_contains($two, 'fixedDayEnable="0"'), 'a count of 2 still renders the SNTP block');
}

function legacy_polycom_render_phone_mac(string $template, ?string $count): string
{
    $start = strpos($template, '{foreach $lines as $row}');
    $end = strpos($template, '{/foreach}');
    legacy_polycom_check($start !== false && $end !== false && $end > $start, 'phoneMAC fixture has a line foreach');
    $inner = substr($template, $start + strlen('{foreach $lines as $row}'), $end - ($start + strlen('{foreach $lines as $row}')));
    if (! preg_match('/\{if isset\(\$line_key_value_\{\$row\.line_number\}\) && \$line_key_value_\{\$row\.line_number\} > 0\}\r?\n[ \t]*\{for \$var=1 to \$line_key_value_\{\$row\.line_number\}\}/', $inner, $guardMatch, PREG_OFFSET_CAPTURE)) {
        throw new RuntimeException('renderer found no guarded line-key loop');
    }
    $forStart = $guardMatch[0][1];
    $elseAt = strpos($inner, '{else}', $forStart);
    $endIf = strpos($inner, '{/if}', $elseAt === false ? 0 : $elseAt);
    legacy_polycom_check($elseAt !== false && $endIf !== false, 'renderer found the loop else');
    $positive = $count !== null && $count !== '' && is_numeric($count) && (int) $count > 0;
    if ($positive) {
        $chosen = substr($inner, $forStart, $elseAt - $forStart);
        if (! preg_match('/\{for \$var=1 to \$line_key_value_\{\$row\.line_number\}\}(.*)\{\/for\}/s', $chosen, $match)) {
            throw new RuntimeException('positive branch lost the for-loop');
        }
        $body = '';
        for ($var = 1; $var <= (int) $count; $var++) {
            $body .= str_replace(['{$var}', '{$row.line_number}', '{$position=$position+1}'], [(string) $var, '1', ''], $match[1]);
        }
        $chosen = preg_replace('/\{for \$var=1 to \$line_key_value_\{\$row\.line_number\}\}.*\{\/for\}/s', $body, $chosen, 1);
    } else {
        $chosen = substr($inner, $elseAt + strlen('{else}'), $endIf - ($elseAt + strlen('{else}')));
    }
    $chosen = str_replace(['{$row.line_number}', '{$position=$position+1}'], ['1', ''], $chosen);
    $lineKeys = $positive
        ? 'reg.1.lineKeys="'.$count.'"'
        : 'reg.1.lineKeys="1"';
    $head = substr($template, 0, $start);
    $tail = substr($template, $end + strlen('{/foreach}'));

    return $head.$lineKeys.$chosen.$tail;
}

function legacy_polycom_check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function legacy_polycom_delete_tree(string $root): void
{
    if (! is_dir($root)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require_once dirname(__DIR__, 2).'/app/Services/LegacyPolycomTemplateOverlay.php';
    try {
        legacy_polycom_overlay_checks();
        echo "ok\n";
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage()."\n");
        exit(1);
    }
}
