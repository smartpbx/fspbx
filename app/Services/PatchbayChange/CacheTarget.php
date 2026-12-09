<?php

namespace App\Services\PatchbayChange;

use Closure;

final class CacheTarget
{
    /**
     * @param string $context name shown in the answer
     * @param string $file cache file name on disk
     * @param bool $children also look at "<file>.*" (single dialplan mode)
     * @param Closure(): void $clear
     * @param Closure(string, bool): bool $stale gets the file content and whether it is the main file
     */
    public function __construct(
        public readonly string $context,
        public readonly string $file,
        public readonly bool $children,
        public readonly Closure $clear,
        public readonly Closure $stale,
    ) {}
}
