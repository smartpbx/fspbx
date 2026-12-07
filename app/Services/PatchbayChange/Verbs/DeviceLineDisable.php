<?php

namespace App\Services\PatchbayChange\Verbs;

use App\Models\DeviceLines;
use App\Models\Devices;
use App\Models\Extensions;
use App\Services\DeviceService;
use App\Services\PatchbayChange\ChangeVerb;
use App\Services\PatchbayChange\Input;
use App\Services\PatchbayChange\Refusal;

/** Turns off a phone line that still points at a disabled or deleted extension. */
final class DeviceLineDisable extends ChangeVerb
{
    private Devices $device;
    private DeviceLines $line;

    public static function parse(array $args, bool $dryRun): array
    {
        Input::keys($args, ['mac', 'line_number', 'extension'], ['expected_before'], 'args');
        $mac = strtolower(preg_replace('/[:.\-]/', '', is_string($args['mac']) ? $args['mac'] : ''));
        $line = $args['line_number'];

        return [[
            'mac' => Input::match($mac, '/^[0-9a-f]{12}$/D', 'mac'),
            'line_number' => Input::match(is_int($line) ? (string) $line : $line, '/^(0|[1-9]\d{0,2})$/D', 'line_number'),
            'extension' => Input::match($args['extension'], '/^\d{2,10}$/D', 'extension'),
        ], self::expected($args, $dryRun)];
    }

    public static function value(mixed $value): array
    {
        Input::keys($value, ['enabled'], [], 'expected_before');

        return ['enabled' => Input::bool($value['enabled'], 'expected_before.enabled')];
    }

    public function resolve(): void
    {
        $mac = $this->args['mac'];
        $forms = [$mac, strtoupper($mac)];
        foreach ([':', '-'] as $separator) {
            $forms[] = implode($separator, str_split($mac, 2));
            $forms[] = strtoupper(implode($separator, str_split($mac, 2)));
        }
        $devices = Devices::query()->whereIn('device_address', $forms)->get(['device_uuid', 'domain_uuid']);
        $mine = $devices->where('domain_uuid', $this->ctx->domainUuid)->values();
        if ($mine->isEmpty()) {
            throw $devices->isEmpty()
                ? Refusal::notFound('No device with that MAC address.')
                : new Refusal('not_in_tenant', 'That device belongs to another tenant.');
        }
        if ($mine->count() > 1) {
            throw Refusal::ambiguous('More than one device has that MAC address.');
        }
        $this->device = $mine[0];

        // The password column is never loaded.
        $lines = $this->locked(DeviceLines::query())
            ->where('device_uuid', $this->device->device_uuid)
            ->where('line_number', $this->args['line_number'])
            ->get(['device_line_uuid', 'device_uuid', 'line_number', 'user_id', 'auth_id', 'external_line', 'enabled']);
        if ($lines->isEmpty()) {
            throw Refusal::notFound('The device has no such line.');
        }
        if ($lines->count() > 1) {
            throw Refusal::ambiguous('The device has that line number more than once.');
        }
        $this->line = $lines[0];
        if ((string) $this->line->user_id !== $this->args['extension']
            || ! in_array((string) $this->line->auth_id, ['', $this->args['extension']], true)) {
            throw Refusal::notFound('That line does not use that extension.');
        }
        if (Input::isOn($this->line->getRawOriginal('external_line'))) {
            throw Refusal::invalid('That line registers to another provider.');
        }
    }

    public function guard(): void
    {
        $enabled = Extensions::query()
            ->where('domain_uuid', $this->ctx->domainUuid)
            ->where(fn ($query) => $query->where('extension', $this->args['extension'])
                ->orWhere('number_alias', $this->args['extension']))
            ->get(['extension_uuid', 'enabled'])
            ->contains(fn ($row) => Input::isOn($row->getRawOriginal('enabled')));
        if ($enabled) {
            throw Refusal::invalid('That extension is enabled, so its line stays on.');
        }
    }

    public function desired(): ?array
    {
        return ['enabled' => false];
    }

    public function read(): array
    {
        // Provisioning treats an empty value as enabled.
        $raw = $this->line->getRawOriginal('enabled');

        return ['value' => ['enabled' => $raw === null || $raw === '' || Input::isOn($raw)], 'in_sync' => true];
    }

    public function snapshot(): array
    {
        $raw = $this->line->getRawOriginal('enabled');

        return ['enabled' => $raw === null || $raw === '' || Input::isOn($raw) ? 'true' : 'false'];
    }

    public function write(): void
    {
        $this->set('false');
    }

    public function restore(array $snapshot): void
    {
        $this->set($snapshot['enabled']);
    }

    public function plan(): array
    {
        return [
            'reboot' => false,
            // ProvisioningController loads every line, whatever its enabled flag says.
            'skipped_by' => ['/app/provision' => true, '/prov' => false],
        ];
    }

    private function set(string $enabled): void
    {
        app(DeviceService::class)->bulkUpdateLineSettings(
            [$this->device->device_uuid],
            ['enabled' => $enabled],
            ['mode' => 'list', 'line_numbers' => [$this->args['line_number']]]
        );
    }
}
