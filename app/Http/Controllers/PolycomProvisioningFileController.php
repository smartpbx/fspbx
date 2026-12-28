<?php

namespace App\Http\Controllers;

use App\Models\Devices;
use App\Services\Provisioning\Legacy\ProvisioningTarget;
use App\Services\Provisioning\Legacy\SmartyProvisioner;
use App\Services\Provisioning\ProvisioningSettingsResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PolycomProvisioningFileController extends Controller
{
    private const LOG_SIZE_LIMIT_BYTES = 524288;

    private const BUCKETS = [
        'logs',
        'phoneconfigs',
        'directories',
        'calls',
        'corefiles',
    ];

    public function handle(Request $request, string $bucket, string $id, string $kind, string $ext)
    {
        /** @var Devices|null $device */
        $device = $request->attributes->get('prov.device');

        if (!$device || strtolower((string) $device->device_vendor) !== 'polycom') {
            return response('', 404);
        }

        if ($this->isGeneratedDirectoryRequest($request, $bucket, $id, $kind, $ext)) {
            return $this->generatedDirectory($request, $device);
        }

        $mac = $this->normalizeMac($id);
        if ($mac === '' || $mac !== $this->normalizeMac((string) $device->device_address)) {
            return response('', 404);
        }

        if (!in_array($bucket, self::BUCKETS, true)) {
            return response('', 404);
        }

        $filename = "{$mac}-{$kind}.{$ext}";
        if (!$this->isSafeFilename($filename)) {
            return response('', 404);
        }

        $path = "{$bucket}/{$filename}";

        if ($request->isMethod('PUT')) {
            if (!$this->storeUpload($bucket, $path, $request->getContent())) {
                return response('', 500);
            }

            return response('OK', 200);
        }

        if (!Storage::disk('polycom_provisioning_uploads')->exists($path)) {
            return response('', 404);
        }

        if ($request->isMethod('HEAD')) {
            return response('', 200);
        }

        return response(
            Storage::disk('polycom_provisioning_uploads')->get($path),
            200,
            ['Content-Type' => Storage::disk('polycom_provisioning_uploads')->mimeType($path) ?: 'application/octet-stream']
        );
    }

    private function isGeneratedDirectoryRequest(
        Request $request,
        string $bucket,
        string $id,
        string $kind,
        string $ext
    ): bool
    {
        return in_array($request->getMethod(), ['GET', 'HEAD'], true)
            && strtolower($bucket) === 'directories'
            && $this->normalizeMac($id) === '000000000000'
            && strtolower($kind) === 'directory'
            && strtolower($ext) === 'xml';
    }

    private function generatedDirectory(Request $request, Devices $device)
    {
        $mac = $this->normalizeMac((string) $device->device_address);
        if ($mac === '') {
            return response('', 404);
        }

        $domainName = (string) ($device->getAttribute('domain_name')
            ?: $device->domain()->value('domain_name'));
        if ($domainName === '') {
            return response('', 404);
        }
        $device->setAttribute('domain_name', $domainName);

        // Reuse the existing legacy template so /prov/ returns the same
        // tenant-scoped directory bytes without creating an upload file.
        $settings = app(ProvisioningSettingsResolver::class)
            ->resolve((string) $device->domain_uuid);
        $rendered = app(SmartyProvisioner::class)->render(
            $device,
            $settings,
            new ProvisioningTarget($mac, '{$mac}-directory.xml')
        );

        if ($rendered === null) {
            return response('', 404);
        }

        [, $body] = $rendered;
        $headers = [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'text/xml; charset=utf-8',
        ];

        return $request->isMethod('HEAD')
            ? response('', 200, $headers)
            : response($body, 200, $headers);
    }

    private function normalizeMac(string $value): string
    {
        return strtolower(preg_replace('/[^0-9a-f]/i', '', $value) ?? '');
    }

    private function storeUpload(string $bucket, string $path, string $content): bool
    {
        $disk = Storage::disk('polycom_provisioning_uploads');

        if ($bucket === 'logs') {
            if (
                $disk->exists($path)
                && ($disk->size($path) + strlen($content)) > self::LOG_SIZE_LIMIT_BYTES
            ) {
                return $disk->delete($path) && $disk->put($path, $content);
            }

            return $disk->append($path, $content, '');
        }

        return $disk->put($path, $content);
    }

    private function isSafeFilename(string $filename): bool
    {
        return $filename !== ''
            && $filename === basename($filename)
            && !str_contains($filename, '..')
            && preg_match('/^[A-Za-z0-9._-]+$/', $filename);
    }
}
