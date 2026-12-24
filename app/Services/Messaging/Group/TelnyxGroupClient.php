<?php

namespace App\Services\Messaging\Group;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * One POST per call, never retried here. Never logs the request or response:
 * both carry message text and every participant's number.
 */
class TelnyxGroupClient
{
    public function configured(): bool
    {
        return (string) config('telnyx.api_key') !== '' && (string) config('telnyx.message_base_url') !== '';
    }

    /** @return array{status: string, id: ?string} status: accepted, failed or unconfirmed */
    public function send(string $from, array $to, string $text, string $idempotencyKey): array
    {
        try {
            $response = Http::withToken((string) config('telnyx.api_key'))
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('telnyx.timeout', 30))
                ->post(rtrim((string) config('telnyx.message_base_url'), '/') . '/messages/group_mms', [
                    'from' => $from,
                    'to' => array_values($to),
                    'text' => $text,
                ]);
        } catch (Throwable) {
            return ['status' => 'unconfirmed', 'id' => null];
        }

        $id = $response->json('data.id');

        if ($response->successful()) {
            return ['status' => $id ? 'accepted' : 'unconfirmed', 'id' => $id];
        }

        // 408/409 and server errors may have been accepted upstream.
        $definite = $response->clientError() && ! in_array($response->status(), [408, 409], true);

        return ['status' => $definite ? 'failed' : 'unconfirmed', 'id' => null];
    }
}
