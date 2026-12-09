<?php

namespace App\Services\PatchbayChange;

use App\Models\AiAgent;
use App\Models\BusinessHour;
use App\Models\CallCenterQueues;
use App\Models\CallFlows;
use App\Models\ConferenceCenter;
use App\Models\Conferences;
use App\Models\Dialplans;
use App\Models\DynamicRoute;
use App\Models\Extensions;
use App\Models\Faxes;
use App\Models\IvrMenus;
use App\Models\RingGroups;
use App\Models\Voicemails;

/**
 * Finds the one enabled object behind a number in a tenant. The sources are those of
 * GeneratesUniqueExtensions; the types are those of buildDestinationAction().
 */
class NumberSpace
{
    /** type => [model, number column, enabled column] */
    private const SOURCES = [
        'extensions' => [Extensions::class, 'extension', 'enabled'],
        'ring_groups' => [RingGroups::class, 'ring_group_extension', 'ring_group_enabled'],
        'ivrs' => [IvrMenus::class, 'ivr_menu_extension', 'ivr_menu_enabled'],
        'business_hours' => [BusinessHour::class, 'extension', 'enabled'],
        'contact_centers' => [CallCenterQueues::class, 'queue_extension', null],
        'faxes' => [Faxes::class, 'fax_extension', null],
        'call_flows' => [CallFlows::class, 'call_flow_extension', 'call_flow_enabled'],
        'dynamic_routes' => [DynamicRoute::class, 'extension', 'enabled'],
        'conferences' => [Conferences::class, 'conference_extension', 'conference_enabled'],
        'conference_centers' => [ConferenceCenter::class, 'conference_center_extension', 'conference_center_enabled'],
        'ai_agents' => [AiAgent::class, 'extension', 'enabled'],
    ];

    private const TIME_CONDITION = '/\b(year|yday|mon|mday|week|mweek|wday|hour|minute|minute-of-day|time-of-day|date-time)=/i';

    public const PATTERN = '/^(\*99)?\d{2,10}$/D';

    /**
     * `*99<box>` always means the mailbox. A bare number means the mailbox only when nothing
     * else has that number, because an extension and its mailbox share one.
     *
     * @return array{type: string, number: string, label: string, id: string}
     */
    public function find(string $domainUuid, string $number): array
    {
        if (str_starts_with($number, '*99')) {
            return $this->voicemail($domainUuid, substr($number, 3))
                ?? throw Refusal::notFound("No enabled mailbox {$number} in this tenant.");
        }

        $hits = [];
        foreach (self::SOURCES as $type => [$model, $column, $enabled]) {
            $key = (new $model)->getKeyName();
            $columns = array_filter([$key, $column, $enabled, $type === 'ai_agents' ? 'provisioning_status' : null]);
            foreach ($model::query()->where('domain_uuid', $domainUuid)->where($column, $number)->get($columns) as $row) {
                if ($enabled !== null && ! Input::isOn($row->getRawOriginal($enabled))) {
                    continue;
                }
                if ($type === 'ai_agents' && $row->getRawOriginal('provisioning_status') !== 'synced') {
                    continue;
                }
                $hits[] = ['type' => $type, 'number' => $number, 'label' => $number, 'id' => (string) $row->getKey()];
            }
        }
        if (count($hits) > 1) {
            throw Refusal::ambiguous("More than one enabled object has number {$number}.");
        }

        return $hits[0]
            ?? $this->schedule($domainUuid, $number)
            ?? $this->voicemail($domainUuid, $number)
            ?? throw Refusal::notFound("No enabled object has number {$number} in this tenant.");
    }

    private function voicemail(string $domainUuid, string $box): ?array
    {
        $rows = Voicemails::query()->where('domain_uuid', $domainUuid)->where('voicemail_id', $box)
            ->get(['voicemail_uuid', 'voicemail_id', 'voicemail_enabled'])
            ->filter(fn ($row) => Input::isOn($row->getRawOriginal('voicemail_enabled')));
        if ($rows->count() > 1) {
            throw Refusal::ambiguous("More than one mailbox {$box} in this tenant.");
        }

        return $rows->isEmpty() ? null : [
            'type' => 'voicemails',
            'number' => $box,
            'label' => '*99' . $box,
            'id' => (string) $rows->first()->voicemail_uuid,
        ];
    }

    /** A FusionPBX time condition exists only as a dialplan. */
    private function schedule(string $domainUuid, string $number): ?array
    {
        $rows = Dialplans::query()->where('domain_uuid', $domainUuid)->where('dialplan_number', $number)
            ->where('dialplan_context', '<>', 'public')
            ->get(['dialplan_uuid', 'dialplan_number', 'dialplan_enabled', 'dialplan_xml'])
            ->filter(fn ($row) => $row->dialplan_enabled && preg_match(self::TIME_CONDITION, (string) $row->dialplan_xml)
                // A disabled or deleted Business Hours set can leave its dialplan behind.
                && ! str_contains((string) $row->dialplan_xml, 'business_hours='));
        if ($rows->count() > 1) {
            throw Refusal::ambiguous("More than one schedule has number {$number}.");
        }

        return $rows->isEmpty() ? null : [
            'type' => 'time_conditions',
            'number' => $number,
            'label' => $number,
            'id' => (string) $rows->first()->dialplan_uuid,
        ];
    }
}
