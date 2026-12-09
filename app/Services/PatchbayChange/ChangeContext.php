<?php

namespace App\Services\PatchbayChange;

final class ChangeContext
{
    /** True inside the write transaction: the rows a verb loads are then locked. */
    public bool $locking = false;

    public function __construct(
        public readonly string $domainUuid,
        public readonly string $domainName,
        public readonly string $requestId,
        public readonly string $role,
        public readonly bool $dryRun,
        /** pbx-fspbx-change kills PHP at this time. */
        public readonly float $deadline,
    ) {}

    public function secondsLeft(): float
    {
        return $this->deadline - microtime(true);
    }

    public function standby(): bool
    {
        return $this->role === 'standby';
    }
}
