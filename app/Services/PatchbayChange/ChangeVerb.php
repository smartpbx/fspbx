<?php

namespace App\Services\PatchbayChange;

/**
 * One kind of change. An instance serves one request.
 *
 * A "value" is the before/after object from the contract. read() returns the value that
 * is live now, taken from the rendered dialplan where the change has one.
 */
abstract class ChangeVerb
{
    /** @param array $args normalised arguments, without expected_before */
    public function __construct(protected ChangeContext $ctx, protected array $args) {}

    /**
     * @return array{0: array, 1: ?array} normalised arguments, expected value
     *
     * The expected value may be left out of a dry run only: that is how a card reads it.
     */
    abstract public static function parse(array $args, bool $dryRun): array;

    /** Validate and normalise a before/after value that came from outside. */
    abstract public static function value(mixed $value): array;

    /** Load the rows. Called again for every fresh read. */
    abstract public function resolve(): void;

    /** Conditions for making the change. Not applied to an undo. */
    public function guard(): void {}

    /** The value this change leads to, or null when that is not known yet. */
    abstract public function desired(): ?array;

    /** @return array{value: array, in_sync: bool} */
    abstract public function read(): array;

    /** What restore() needs to put the old state back. No secrets. */
    abstract public function snapshot(): array;

    /** Slow outside work, before the transaction. */
    public function prepare(): void {}

    /** Remove what prepare() or write() left outside the database after a rollback. */
    public function discard(): void {}

    abstract public function write(): void;

    abstract public function restore(array $snapshot): void;

    /** @return CacheTarget[] */
    public function cacheTargets(): array
    {
        return [];
    }

    /** Whether this node has the files a value needs. Default: the live value. */
    public function filesPresent(?array $value = null): bool
    {
        return true;
    }

    /** Part of the answer's `after` that cannot be read back later. */
    public function extra(): array
    {
        return [];
    }

    public function plan(): array
    {
        return [];
    }

    protected static function expected(array $args, bool $dryRun): ?array
    {
        if (! isset($args['expected_before'])) {
            if ($dryRun) {
                return null;
            }
            throw Refusal::invalid('expected_before is missing.');
        }

        return static::value($args['expected_before']);
    }

    protected function locked($query)
    {
        return $this->ctx->locking ? $query->lockForUpdate() : $query;
    }
}
