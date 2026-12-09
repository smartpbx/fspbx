<?php

namespace App\Services\PatchbayChange;

use RuntimeException;

/** A refusal always means that nothing changed. The message is shown to people: no secrets in it. */
final class Refusal extends RuntimeException
{
    public function __construct(public readonly string $refusal, string $detail)
    {
        parent::__construct($detail);
    }

    public static function invalid(string $detail): self
    {
        return new self('invalid_arguments', $detail);
    }

    public static function notFound(string $detail): self
    {
        return new self('target_not_found', $detail);
    }

    public static function ambiguous(string $detail): self
    {
        return new self('target_ambiguous', $detail);
    }

    public static function unavailable(string $detail): self
    {
        return new self('upstream_unavailable', $detail);
    }
}
