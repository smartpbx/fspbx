<?php

namespace App\Services\PatchbayChange\Verbs;

use App\Http\Controllers\BusinessHoursController;
use App\Models\BusinessHour;
use App\Models\Dialplans;
use App\Services\CallRoutingOptionsService;
use App\Services\PatchbayChange\CacheProbe;
use App\Services\PatchbayChange\ChangeVerb;
use App\Services\PatchbayChange\DialplanXml;
use App\Services\PatchbayChange\Input;
use App\Services\PatchbayChange\NumberSpace;
use App\Services\PatchbayChange\Refusal;

/** Replaces the weekly opening periods. Holidays and the after-hours target stay as they are. */
final class BusinessHoursSet extends ChangeVerb
{
    /** day_of_week holds the FreeSWITCH wday: 1 is Sunday, whatever the migration's comment says. */
    private const DAYS = ['sun' => 1, 'mon' => 2, 'tue' => 3, 'wed' => 4, 'thu' => 5, 'fri' => 6, 'sat' => 7];
    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/D';
    private const MAX = 100;

    /** Number column per target type, for the types the business-hours template can render. */
    private const NUMBER = [
        'extensions' => 'extension',
        'ring_groups' => 'ring_group_extension',
        'ivrs' => 'ivr_menu_extension',
        'time_conditions' => 'dialplan_number',
        'business_hours' => 'extension',
        'contact_centers' => 'queue_extension',
        'faxes' => 'fax_extension',
        'call_flows' => 'call_flow_extension',
        'voicemails' => 'voicemail_id',
        'bridges' => 'bridge_uuid',
        'recordings' => 'recording_filename',
    ];

    private BusinessHour $hours;
    private Dialplans $dialplan;

    public static function parse(array $args, bool $dryRun): array
    {
        Input::keys($args, ['business_hours_extension', 'periods'], ['expected_before'], 'args');
        $periods = self::periods($args['periods'], 'periods', false);
        if ($periods === []) {
            throw Refusal::invalid('periods is empty.');
        }
        $expected = self::expected($args, $dryRun);

        // Both nodes must work out the same default target, so it comes from the request.
        if ($expected !== null) {
            $periods = self::withTargets($periods, $expected['periods']);
        }

        return [[
            'business_hours_extension' => Input::match($args['business_hours_extension'], '/^\d{2,10}$/D', 'business_hours_extension'),
            'periods' => self::sorted($periods),
        ], $expected];
    }

    public static function value(mixed $value): array
    {
        Input::keys($value, ['periods'], [], 'expected_before');

        return ['periods' => self::sorted(self::periods($value['periods'], 'expected_before.periods', true))];
    }

    public function resolve(): void
    {
        $rows = $this->locked(BusinessHour::query())
            ->where('domain_uuid', $this->ctx->domainUuid)
            ->where('extension', $this->args['business_hours_extension'])
            ->get();
        if ($rows->count() > 1) {
            throw Refusal::ambiguous('More than one Business Hours set has that number.');
        }
        $this->hours = $rows->first() ?? throw Refusal::notFound('No Business Hours set has that number in this tenant.');
        $this->dialplan = (filled($this->hours->dialplan_uuid)
            ? Dialplans::query()->where('dialplan_uuid', $this->hours->dialplan_uuid)->first()
            : null) ?? throw Refusal::notFound('That Business Hours set has no dialplan.');
    }

    public function guard(): void
    {
        if (! $this->dialplan->dialplan_enabled) {
            throw Refusal::invalid('That Business Hours set is disabled.');
        }
        $before = $this->read()['value']['periods'];
        foreach ($this->desired()['periods'] as $period) {
            // FsPBX may already hold an overnight period. Keeping one is fine, adding one is not.
            if ($period['start'] >= $period['end'] && ! in_array($period, $before, true)) {
                throw Refusal::invalid('A period must end after it starts. Split it at midnight.');
            }
        }
        $this->targets();
    }

    public function desired(): ?array
    {
        $periods = $this->args['periods'];
        // Only a dry run without expected_before still has gaps here.
        if (count(array_column($periods, 'target_extension')) < count($periods)) {
            $periods = self::withTargets($periods, $this->read()['value']['periods']);
        }

        return ['periods' => self::sorted($periods)];
    }

    public function read(): array
    {
        $slots = DialplanXml::parse($this->dialplan->dialplan_xml)?->weeklySlots();
        $inSync = $slots !== null && $this->dialplan->dialplan_enabled;
        $periods = [];
        foreach ($this->hours->periods as $row) {
            $number = isset(self::NUMBER[$row->action]) ? $row->target?->{self::NUMBER[$row->action]} : null;
            $start = substr((string) $row->start_time, 0, 5);
            $end = substr((string) $row->end_time, 0, 5);
            $periods[] = [
                'day' => array_search((int) $row->day_of_week, self::DAYS, true) ?: 'unknown',
                'start' => $start,
                'end' => $end,
                'target_extension' => self::label((string) $row->action, $number),
            ];
            $route = buildDestinationAction(['type' => $row->action, 'extension' => $number], $this->ctx->domainName);
            $inSync = $inSync && $route !== [] && in_array(implode('|', [
                $row->day_of_week, $start, $end, $route['destination_app'], $route['destination_data'],
            ]), $slots, true);
        }

        return ['value' => ['periods' => self::sorted($periods)], 'in_sync' => $inSync];
    }

    public function snapshot(): array
    {
        return [
            'periods' => $this->hours->periods->map(fn ($row) => $row->only([
                'day_of_week', 'start_time', 'end_time', 'action', 'target_type', 'target_id',
            ]))->values()->all(),
            'dialplan_xml' => $this->dialplan->dialplan_xml,
        ];
    }

    public function write(): void
    {
        $targets = $this->targets();
        $this->replace(array_map(fn ($period) => [
            'day_of_week' => self::DAYS[$period['day']],
            'start_time' => $period['start'] . ':00',
            'end_time' => $period['end'] . ':00',
        ] + $targets['t' . $period['target_extension']], $this->desired()['periods']));
    }

    public function restore(array $snapshot): void
    {
        $this->replace($snapshot['periods']);
    }

    public function cacheTargets(): array
    {
        return [CacheProbe::dialplan($this->dialplan, (string) ($this->dialplan->dialplan_context ?: $this->ctx->domainName))];
    }

    public function plan(): array
    {
        return ['dialplan_matches_record' => $this->read()['in_sync'], 'timezone' => (string) $this->hours->timezone];
    }

    /** Same steps as BusinessHoursController::update. */
    private function replace(array $rows): void
    {
        $this->hours->periods()->delete();
        foreach ($rows as $row) {
            $this->hours->periods()->create($row);
        }
        $this->hours->unsetRelation('periods');
        app(BusinessHoursController::class)->generateDialPlanXML($this->hours);
    }

    /** @return array<string, array{action: string, target_type: ?string, target_id: ?string}> by "t" + label */
    private function targets(): array
    {
        $targets = [];
        foreach ($this->hours->periods as $row) {
            $number = isset(self::NUMBER[$row->action]) ? $row->target?->{self::NUMBER[$row->action]} : null;
            $targets['t' . self::label((string) $row->action, $number)] = $row->only(['action', 'target_type', 'target_id']);
        }
        foreach ($this->desired()['periods'] as ['target_extension' => $label]) {
            if (isset($targets['t' . $label])) {
                continue;
            }
            if (! preg_match(NumberSpace::PATTERN, $label)) {
                throw Refusal::invalid('target_extension must be a number, or a target the set already uses.');
            }
            if ($label === (string) $this->hours->extension) {
                throw Refusal::invalid('A Business Hours set cannot send calls to itself.');
            }
            $hit = app(NumberSpace::class)->find($this->ctx->domainUuid, $label);
            if (! isset(self::NUMBER[$hit['type']])) {
                throw Refusal::invalid("Business Hours cannot send calls to {$label}.");
            }
            $targets['t' . $label] = [
                'action' => $hit['type'],
                'target_type' => app(CallRoutingOptionsService::class)->mapActionToModel($hit['type']),
                'target_id' => $hit['id'],
            ];
        }

        return $targets;
    }

    /** A period without a target keeps the target of the same slot, or else the one target all periods share. */
    private static function withTargets(array $periods, array $current): array
    {
        $targets = fn (array $rows) => array_values(array_unique(array_column($rows, 'target_extension')));
        $shared = $targets($current);

        return array_map(function (array $period) use ($current, $targets, $shared) {
            if (isset($period['target_extension'])) {
                return $period;
            }
            $slot = $targets(array_filter($current, fn ($row) => [$row['day'], $row['start'], $row['end']]
                === [$period['day'], $period['start'], $period['end']]));
            $match = count($slot) === 1 ? $slot : $shared;

            return $period + ['target_extension' => count($match) === 1 ? $match[0]
                : throw Refusal::invalid('target_extension is needed: the current periods do not share one target.')];
        }, $periods);
    }

    private static function label(string $action, mixed $number): string
    {
        return match (true) {
            ! isset(self::NUMBER[$action]) => $action === '' ? 'none' : $action,
            $number === null || $number === '' => $action . ':missing',
            $action === 'voicemails' => '*99' . $number,
            in_array($action, ['bridges', 'recordings'], true) => $action . ':' . $number,
            default => (string) $number,
        };
    }

    private static function periods(mixed $value, string $where, bool $live): array
    {
        $periods = [];
        foreach (Input::items($value, self::MAX, $where) as $item) {
            Input::keys($item, ['day', 'start', 'end'], ['target_extension'], $where);
            $period = [
                'day' => Input::match($item['day'], $live ? '/^(sun|mon|tue|wed|thu|fri|sat|unknown)$/D' : '/^(sun|mon|tue|wed|thu|fri|sat)$/D', 'day'),
                'start' => Input::match($item['start'], self::TIME, 'start'),
                // The generator turns a stored 24:00 into 00:00, which never matches.
                'end' => $item['end'] !== '24:00' ? Input::match($item['end'], self::TIME, 'end')
                    : ($live ? '24:00' : throw Refusal::invalid('Use 23:59 for the end of the day.')),
            ];
            if ($live || isset($item['target_extension'])) {
                $period['target_extension'] = Input::match($item['target_extension'] ?? null, '/^.{1,300}$/Du', 'target_extension');
            }
            if (! $live && in_array($period, $periods, true)) {
                throw Refusal::invalid('A period is listed twice.');
            }
            $periods[] = $period;
        }

        return $periods;
    }

    private static function sorted(array $periods): array
    {
        usort($periods, fn ($a, $b) => [self::DAYS[$a['day']] ?? 9, $a['start'], $a['end'], $a['target_extension'] ?? '']
            <=> [self::DAYS[$b['day']] ?? 9, $b['start'], $b['end'], $b['target_extension'] ?? '']);

        return $periods;
    }
}
