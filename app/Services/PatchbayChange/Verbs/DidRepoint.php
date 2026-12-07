<?php

namespace App\Services\PatchbayChange\Verbs;

use App\Jobs\BuildDialplanForPhoneNumber;
use App\Models\Destinations;
use App\Models\Dialplans;
use App\Services\PatchbayChange\CacheProbe;
use App\Services\PatchbayChange\ChangeVerb;
use App\Services\PatchbayChange\DialplanXml;
use App\Services\PatchbayChange\Input;
use App\Services\PatchbayChange\NumberSpace;
use App\Services\PatchbayChange\Refusal;
use App\Services\PhoneNumberService;

/** Sends an inbound number to another object in the same tenant. Same path as the API v1 PATCH. */
final class DidRepoint extends ChangeVerb
{
    private Destinations $destination;
    private Dialplans $dialplan;

    public static function parse(array $args, bool $dryRun): array
    {
        Input::keys($args, ['did', 'target_extension'], ['expected_before'], 'args');

        return [[
            'did' => Input::match($args['did'], '/^\+[1-9]\d{6,14}$/D', 'did'),
            'target_extension' => Input::match($args['target_extension'], NumberSpace::PATTERN, 'target_extension'),
        ], self::expected($args, $dryRun)];
    }

    public static function value(mixed $value): array
    {
        Input::keys($value, ['target'], [], 'expected_before');

        return ['target' => Input::match($value['target'], '/^.{1,1000}$/Dsu', 'expected_before.target')];
    }

    public function resolve(): void
    {
        $matches = $this->matching($this->locked(Destinations::query())->where('domain_uuid', $this->ctx->domainUuid));
        if ($matches === []) {
            throw $this->matching(Destinations::query()) === []
                ? Refusal::notFound('That number is not on this system.')
                : new Refusal('not_in_tenant', 'That number belongs to another tenant.');
        }
        if (count($matches) > 1) {
            throw Refusal::ambiguous('That number is in the tenant more than once.');
        }
        $this->destination = $matches[0];

        $dialplan = filled($this->destination->dialplan_uuid)
            ? Dialplans::query()->where('dialplan_uuid', $this->destination->dialplan_uuid)->first()
            : null;
        if (! $dialplan) {
            throw Refusal::notFound('That number has no dialplan.');
        }
        $this->dialplan = $dialplan;
    }

    public function guard(): void
    {
        if (! Input::isOn($this->destination->getRawOriginal('destination_enabled'))) {
            throw Refusal::invalid('That number is disabled.');
        }
    }

    public function desired(): ?array
    {
        return ['target' => $this->target()['label']];
    }

    /** Calls follow the dialplan, so that is the live value. */
    public function read(): array
    {
        $route = DialplanXml::parse($this->dialplan->dialplan_xml)?->inboundRoute();
        $live = $route === null ? 'unreadable dialplan' : $this->label($route['actions']);

        return [
            'value' => ['target' => $live],
            'in_sync' => $route !== null && $route['field'] !== '' && $this->dialplan->dialplan_enabled
                && $live === $this->label($this->rowActions()),
        ];
    }

    public function snapshot(): array
    {
        return [
            'destination_actions' => $this->destination->getRawOriginal('destination_actions'),
            'destination_app' => $this->destination->getRawOriginal('destination_app'),
            'destination_data' => $this->destination->getRawOriginal('destination_data'),
            'dialplan_xml' => $this->dialplan->dialplan_xml,
        ];
    }

    public function write(): void
    {
        $target = $this->target();
        $this->destination->update(app(PhoneNumberService::class)->buildUpdateData([
            'routing_options' => [['type' => $target['type'], 'extension' => $target['number']]],
            // Legacy columns that the old pages would otherwise still show.
            'destination_app' => null,
            'destination_data' => null,
        ], $this->ctx->domainUuid, $this->ctx->domainName));
        $this->rebuild($target['label']);
    }

    public function restore(array $snapshot): void
    {
        $old = DialplanXml::parse($snapshot['dialplan_xml'])?->inboundRoute();
        $label = $old === null ? null : $this->label($old['actions']);

        $this->destination->update(array_diff_key($snapshot, ['dialplan_xml' => true]));
        $this->rebuild($label);

        // The old dialplan was not what the generator makes from the row: put it back as it was.
        if ($label === null || $this->read()['value']['target'] !== $label) {
            $this->dialplan->dialplan_xml = $snapshot['dialplan_xml'];
            $this->dialplan->save();
        }
    }

    public function cacheTargets(): array
    {
        return array_map(
            fn (string $context) => CacheProbe::dialplan($this->dialplan, $context),
            array_values(array_unique(['public', (string) ($this->dialplan->dialplan_context ?: 'public')]))
        );
    }

    public function plan(): array
    {
        $plan = ['dialplan_matches_record' => $this->read()['in_sync']];
        if (filled($this->destination->destination_conditions)
            && ! in_array(trim((string) $this->destination->destination_conditions), ['[]', '{}'], true)) {
            $plan['caller_exceptions_kept'] = true;
        }

        return $plan;
    }

    /** The job skips its work without an error when its Redis throttle is busy. */
    private function rebuild(?string $label): void
    {
        for ($try = 0; $try < 2; $try++) {
            BuildDialplanForPhoneNumber::dispatchSync((string) $this->destination->destination_uuid, $this->ctx->domainName);
            $this->dialplan->refresh();
            if ($label === null || $this->read()['value']['target'] === $label) {
                return;
            }
        }
    }

    private function target(): array
    {
        return app(NumberSpace::class)->find($this->ctx->domainUuid, $this->args['target_extension']);
    }

    /** @return Destinations[] */
    private function matching($query): array
    {
        $numbers = app(PhoneNumberService::class);

        return $query->where('destination_number', 'like', '%' . substr($this->args['did'], -4))->get()
            ->filter(function (Destinations $row) use ($numbers) {
                if (! in_array($row->destination_type, [null, '', 'inbound'], true)) {
                    return false;
                }
                // Stored as +16135550100, as 16135550100, or as a prefix and a number.
                $number = (string) $row->destination_number;
                $full = '+' . ltrim((string) $row->destination_prefix, '+') . $row->destination_area_code . $number;

                return in_array($this->args['did'], array_map(
                    fn ($form) => $numbers->dialplanMatchForDomain($form, $row->domain_uuid)['canonical'],
                    str_starts_with($number, '+') ? [$number] : [$number, $full]
                ), true);
            })->values()->all();
    }

    private function rowActions(): array
    {
        $actions = json_decode((string) $this->destination->destination_actions, true);
        if (is_array($actions) && $actions !== []) {
            return array_map(fn ($action) => [
                (string) ($action['destination_app'] ?? ''),
                (string) ($action['destination_data'] ?? ''),
            ], array_values($actions));
        }

        return filled($this->destination->destination_app)
            ? [[(string) $this->destination->destination_app, (string) $this->destination->destination_data]]
            : [];
    }

    /** "1001" or "*991001" for one transfer inside the tenant; otherwise every action in full. */
    private function label(array $actions): string
    {
        if (count($actions) === 1 && $actions[0][0] === 'transfer'
            && preg_match('/^(\*?\d+) XML ' . preg_quote($this->ctx->domainName, '/') . '$/D', $actions[0][1], $match)) {
            return $match[1];
        }

        return $actions === [] ? 'none'
            : mb_substr(implode('; ', array_map(fn ($action) => trim(implode(' ', $action)), $actions)), 0, 1000);
    }
}
