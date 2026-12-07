<?php

namespace App\Services\PatchbayChange;

use App\Models\DefaultSettings;
use App\Models\Dialplans;
use App\Models\FusionCache;
use App\Services\DialplanService;

/**
 * Clears this node's FreeSWITCH cache and then looks at the files themselves:
 * FusionCache reports nothing when it cannot delete one.
 */
class CacheProbe
{
    public static function dialplan(Dialplans $dialplan, string $context): CacheTarget
    {
        $xml = (string) $dialplan->dialplan_xml;
        $enabled = (bool) $dialplan->dialplan_enabled;
        $marks = [
            'uuid="' . $dialplan->dialplan_uuid . '"',
            'name="' . htmlspecialchars((string) $dialplan->dialplan_name, ENT_QUOTES | ENT_XML1) . '"',
        ];

        return new CacheTarget(
            $context,
            'dialplan.' . $context,
            true,
            fn () => app(DialplanService::class)->clearDialplanCache($context),
            // dialplan.lua joins the stored XML unchanged. The main file holds every enabled
            // dialplan of the context; a child file holds one destination's.
            function (string $content, bool $main) use ($xml, $enabled, $marks): bool {
                if ($enabled && $xml !== '' && str_contains($content, $xml)) {
                    return false;
                }

                return ($enabled && $main) || str_contains($content, $marks[0]) || str_contains($content, $marks[1]);
            }
        );
    }

    /** A cache entry that is one file, such as directory:1001@tenant. */
    public static function entry(string $key, callable $stale): CacheTarget
    {
        return new CacheTarget(
            $key,
            str_replace([':', '/', '\\'], ['.', '_', '_'], $key),
            false,
            fn () => FusionCache::clear($key),
            fn (string $content, bool $main): bool => $stale($content)
        );
    }

    /**
     * Clear, then count. A call in progress can write the old value back between the two,
     * so a non-zero count gets two more tries.
     *
     * @param CacheTarget[] $targets
     */
    public function clear(array $targets): ?int
    {
        $stale = null;
        for ($try = 0; $try < 3; $try++) {
            if ($try > 0) {
                usleep(300000);
            }
            foreach ($targets as $target) {
                ($target->clear)();
            }
            $stale = $this->staleEntries($targets);
            if ($stale === 0 || $stale === null) {
                break;
            }
        }

        return $stale;
    }

    /**
     * Entries on this node that do not match its database as it is now. Clears nothing.
     * Null = could not read.
     *
     * @param CacheTarget[] $targets
     */
    public function staleEntries(array $targets): ?int
    {
        if ($targets === []) {
            return 0;
        }
        $location = $this->location();
        if ($location === null) {
            return null;
        }
        clearstatcache();
        // Without write access to the directory a clear deletes nothing.
        $names = is_writable($location) ? @scandir($location) : false;
        if ($names === false) {
            return null;
        }

        $stale = 0;
        foreach ($names as $name) {
            // FreeSWITCH never reads a Syncthing conflict copy or a half-written entry.
            if (str_contains($name, '.sync-conflict-') || str_ends_with($name, '.tmp')) {
                continue;
            }
            foreach ($targets as $target) {
                $main = $name === $target->file;
                if (! $main && ! ($target->children && str_starts_with($name, $target->file . '.'))) {
                    continue;
                }
                $path = $location . '/' . $name;
                $content = @file_get_contents($path);
                if ($content === false) {
                    clearstatcache();
                    if (file_exists($path)) {
                        return null;
                    }
                    continue; // removed since the listing
                }
                $stale += ($target->stale)($content, $main) ? 1 : 0;
            }
        }

        return $stale;
    }

    /**
     * FusionCache clears where v_default_settings points. The Lua scripts read and write
     * where config.conf points. Both must name the same file cache, or the count is meaningless.
     */
    private function location(): ?string
    {
        $settings = DefaultSettings::where('default_setting_category', 'cache')
            ->whereIn('default_setting_subcategory', ['method', 'location'])
            ->where('default_setting_enabled', true)
            ->pluck('default_setting_value', 'default_setting_subcategory');
        $method = $settings['method'] ?? null;
        $location = rtrim((string) ($settings['location'] ?? ''), '/');

        $path = (string) config('patchbay.fusion_config');
        if ($path !== '' && is_file($path)) {
            $text = @file_get_contents($path);
            if ($text === false) {
                return null;
            }
            preg_match('/^\s*cache\.method\s*=\s*(\S+)/m', $text, $luaMethod);
            preg_match('/^\s*cache\.location\s*=\s*(\S+)/m', $text, $luaLocation);
            if (($luaMethod[1] ?? $method) !== $method
                || rtrim($luaLocation[1] ?? $location, '/') !== $location) {
                return null;
            }
        }

        return $method === 'file' && $location !== '' && is_dir($location) ? $location : null;
    }
}
