<?php

namespace App\Services\PatchbayChange\Verbs;

use App\Models\Extensions;
use App\Services\PatchbayChange\CacheProbe;
use App\Services\PatchbayChange\ChangeVerb;
use App\Services\PatchbayChange\Input;
use App\Services\PatchbayChange\NumberSpace;
use App\Services\PatchbayChange\Refusal;

/** "Forward all calls" for up to 50 extensions, all or nothing. Same writes as the Extensions page. */
final class CallForwardBulkSet extends ChangeVerb
{
    private const MAX = 50;
    private const EXTENSION = '/^\d{2,10}$/D';

    /** @var array<string, Extensions> */
    private array $rows = [];

    public static function parse(array $args, bool $dryRun): array
    {
        Input::keys($args, ['items'], [], 'args');
        $items = $expected = [];
        foreach (Input::items($args['items'], self::MAX, 'items') as $item) {
            Input::keys($item, ['extension', 'destination'], ['expected_before'], 'item');
            $extension = Input::match($item['extension'], self::EXTENSION, 'extension');
            if (isset($items[$extension])) {
                throw Refusal::invalid("Extension {$extension} is listed twice.");
            }
            $destination = $item['destination'];
            if ($destination !== null) {
                Input::match($destination, '/^(\+?\d{2,15}|\*99\d{2,10})$/D', 'destination');
                if ($destination === $extension) {
                    throw Refusal::invalid("Extension {$extension} cannot forward to itself.");
                }
            }
            $items[$extension] = ['extension' => $extension, 'destination' => $destination];
            if (isset($item['expected_before'])) {
                $before = Input::keys($item['expected_before'], ['enabled', 'destination'], [], 'expected_before');
                $expected[] = ['extension' => $extension] + $before;
            } elseif (! $dryRun) {
                throw Refusal::invalid('expected_before is missing.');
            }
        }
        if ($items === []) {
            throw Refusal::invalid('items is empty.');
        }
        if ($expected !== [] && count($expected) !== count($items)) {
            throw Refusal::invalid('expected_before is missing on some items.');
        }
        ksort($items, SORT_STRING);

        return [['items' => array_values($items)], $expected === [] ? null : self::value(['items' => $expected])];
    }

    public static function value(mixed $value): array
    {
        Input::keys($value, ['items'], [], 'expected_before');
        $items = [];
        foreach (Input::items($value['items'], self::MAX, 'expected_before.items') as $item) {
            Input::keys($item, ['extension', 'enabled', 'destination'], [], 'expected_before item');
            $extension = Input::match($item['extension'], self::EXTENSION, 'extension');
            $items[$extension] = [
                'extension' => $extension,
                'enabled' => Input::bool($item['enabled'], 'expected_before.enabled'),
                'destination' => $item['destination'] === null ? null
                    : Input::match($item['destination'], '/^.{1,255}$/Du', 'expected_before.destination'),
            ];
        }
        ksort($items, SORT_STRING);

        return ['items' => array_values($items)];
    }

    public function resolve(): void
    {
        $this->rows = [];
        $numbers = array_column($this->args['items'], 'extension');
        // The SIP password is never loaded. The observer needs the other columns.
        $rows = $this->locked(Extensions::query())
            ->where('domain_uuid', $this->ctx->domainUuid)
            ->whereIn('extension', $numbers)
            ->orderBy('extension')
            ->get(['extension_uuid', 'domain_uuid', 'extension', 'number_alias', 'user_context',
                'effective_caller_id_name', 'enabled', 'forward_all_enabled', 'forward_all_destination']);
        foreach ($rows as $row) {
            if (isset($this->rows['x' . $row->extension])) {
                throw Refusal::ambiguous("Extension {$row->extension} is in the tenant more than once.");
            }
            $this->rows['x' . $row->extension] = $row;
        }
        foreach ($numbers as $number) {
            if (! isset($this->rows['x' . $number])) {
                throw Refusal::notFound("No extension {$number} in this tenant.");
            }
        }
    }

    public function guard(): void
    {
        foreach ($this->args['items'] as ['extension' => $extension, 'destination' => $destination]) {
            if ($destination === null) {
                continue;
            }
            if (! Input::isOn($this->rows['x' . $extension]->getRawOriginal('enabled'))) {
                throw Refusal::invalid("Extension {$extension} is disabled.");
            }
            // Short numbers must exist in the tenant. This also keeps 911 and service codes out.
            if (preg_match('/^(\*99\d+|\d{2,6})$/D', $destination)) {
                app(NumberSpace::class)->find($this->ctx->domainUuid, $destination);
            }
        }
    }

    public function desired(): ?array
    {
        return ['items' => array_map(fn ($item) => [
            'extension' => $item['extension'],
            'enabled' => $item['destination'] !== null,
            'destination' => $item['destination'],
        ], $this->args['items'])];
    }

    public function read(): array
    {
        return ['value' => ['items' => array_map(function ($item) {
            $row = $this->rows['x' . $item['extension']];
            $destination = trim((string) $row->getRawOriginal('forward_all_destination'));

            return [
                'extension' => $item['extension'],
                'enabled' => Input::isOn($row->getRawOriginal('forward_all_enabled')),
                'destination' => $destination === '' ? null : $destination,
            ];
        }, $this->args['items'])], 'in_sync' => true];
    }

    public function snapshot(): array
    {
        return $this->read()['value'];
    }

    public function write(): void
    {
        $this->save($this->desired()['items']);
    }

    public function restore(array $snapshot): void
    {
        $this->save($snapshot['items']);
    }

    public function cacheTargets(): array
    {
        $targets = [];
        foreach ($this->read()['value']['items'] as $item) {
            $row = $this->rows['x' . $item['extension']];
            // directory.lua stores one entry under the number and one under its alias.
            foreach (array_unique(array_filter([$row->extension, $row->number_alias], 'filled')) as $user) {
                foreach (array_unique(array_filter([$this->ctx->domainName, $row->user_context], 'filled')) as $domain) {
                    $targets[] = CacheProbe::entry("directory:{$user}@{$domain}", fn (string $xml) => self::stale($xml, $item));
                }
            }
        }

        return $targets;
    }

    public function plan(): array
    {
        // The Extensions page does not do these either; only the *72 feature code does.
        return ['phone_notified' => false, 'do_not_disturb_changed' => false];
    }

    private function save(array $items): void
    {
        foreach ($items as $item) {
            $this->rows['x' . $item['extension']]->update([
                'forward_all_enabled' => $item['enabled'] ? 'true' : 'false',
                'forward_all_destination' => (string) $item['destination'],
            ]);
        }
    }

    private static function stale(string $xml, array $item): bool
    {
        $cached = fn (string $name) => preg_match('/<variable name="' . $name . '" value="([^"]*)"/', $xml, $match) ? $match[1] : '';
        $enabled = Input::isOn($cached('forward_all_enabled'));

        return $enabled !== $item['enabled']
            || ($enabled && html_entity_decode($cached('forward_all_destination')) !== (string) $item['destination']);
    }
}
