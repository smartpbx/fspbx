<?php

namespace App\Services\Messaging\Group;

use App\Models\SmsDestinations;

/**
 * The only place that decides whether group messaging exists for a domain and
 * number: config flag, listed domain, listed number, and an enabled Telnyx SMS
 * destination for that number in that domain.
 */
class GroupMessagingGate
{
    /** @return string[] E.164 numbers usable by this domain. */
    public function numbersFor(?string $domainUuid): array
    {
        if (! $domainUuid || ! config('group_messaging.enabled')
            || ! in_array($domainUuid, config('group_messaging.domains', []), true)) {
            return [];
        }

        return $this->destinations()
            ->where('domain_uuid', $domainUuid)
            ->pluck('destination')
            ->map(fn ($number) => PhoneNumbers::canonical($number))
            ->unique()
            // Same single-owner rule as inbound, or replies would not come back here.
            ->filter(fn ($number) => $this->domainForNumber($number) === $domainUuid)
            ->values()
            ->all();
    }

    /** Tenant owning a gated number, for webhooks (no session). */
    public function domainForNumber(string $number): ?string
    {
        $number = PhoneNumbers::canonical($number);

        if (! config('group_messaging.enabled') || ! in_array($number, $this->listedNumbers(), true)) {
            return null;
        }

        $domains = $this->destinations()
            ->get(['domain_uuid', 'destination'])
            ->filter(fn ($row) => PhoneNumbers::canonical($row->destination) === $number)
            ->pluck('domain_uuid')
            ->unique();

        // A number claimed by two tenants is ambiguous: refuse it.
        if ($domains->count() !== 1) {
            return null;
        }

        return in_array($domains->first(), config('group_messaging.domains', []), true)
            ? $domains->first()
            : null;
    }

    private function listedNumbers(): array
    {
        return array_map([PhoneNumbers::class, 'canonical'], config('group_messaging.numbers', []));
    }

    private function destinations()
    {
        return SmsDestinations::query()->where('enabled', 'true')->where('carrier', 'telnyx');
    }
}
