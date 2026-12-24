<?php

namespace App\Services\Messaging\Group;

use App\Models\Messages;
use Illuminate\Support\Facades\DB;

class OptOutService
{
    private const STOP = ['stop', 'stopall', 'stop all', 'unsubscribe', 'cancel', 'end', 'quit', 'arret', 'arrêt'];

    private const START = ['start', 'unstop'];

    public function recordKeyword(string $domainUuid, string $number, string $text): void
    {
        $keyword = $this->keyword($text);

        if ($keyword === null) {
            return;
        }

        DB::table('message_group_suppressions')->updateOrInsert(
            ['domain_uuid' => $domainUuid, 'phone_number' => PhoneNumbers::canonical($number)],
            ['opted_out' => $keyword, 'changed_at' => now()],
        );
    }

    /**
     * Numbers whose latest STOP/START, in the group records or the 1:1 history, is STOP.
     *
     * @return string[]
     */
    public function blocked(string $domainUuid, array $numbers): array
    {
        $latest = DB::table('message_group_suppressions')
            ->where('domain_uuid', $domainUuid)
            ->whereIn('phone_number', $numbers)
            ->get()
            ->mapWithKeys(fn ($row) => [$row->phone_number => [(string) $row->changed_at, (bool) $row->opted_out]])
            ->all();

        $keywords = [...self::STOP, ...self::START];
        $history = Messages::query()
            ->where('domain_uuid', $domainUuid)
            ->where('direction', 'in')
            ->whereIn('source', $numbers)
            ->whereRaw("rtrim(ltrim(lower(message), ' .!'), ' .!') in (" . implode(',', array_fill(0, count($keywords), '?')) . ')', $keywords)
            ->toBase()
            ->get(['source', 'message', 'created_at']);

        foreach ($history as $row) {
            $at = (string) $row->created_at;

            if (! isset($latest[$row->source]) || $at > $latest[$row->source][0]) {
                $latest[$row->source] = [$at, $this->keyword($row->message)];
            }
        }

        return array_keys(array_filter($latest, fn ($entry) => $entry[1]));
    }

    /** true = opt out, false = opt back in, null = ordinary text. */
    private function keyword(?string $text): ?bool
    {
        $text = mb_strtolower(trim((string) $text, " \t\n\r\0\x0B.!"));

        return match (true) {
            in_array($text, self::STOP, true) => true,
            in_array($text, self::START, true) => false,
            default => null,
        };
    }
}
