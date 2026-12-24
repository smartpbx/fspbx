<?php

namespace App\Services\Messaging\Group;

use App\Models\MessageGroupConversation;
use App\Models\MessageGroupMessage;
use App\Services\Messaging\Data\DeliveryStatusEventData;
use App\Services\Messaging\Data\InboundMessageEventData;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GroupWebhookService
{
    private const UNMATCHED_LIMIT = 100;

    public function __construct(
        private GroupMessagingGate $gate,
        private OptOutService $optOuts,
    ) {}

    /**
     * Returns true when the message belongs to group messaging and must not
     * reach the 1:1 path (which would drop the other participants).
     */
    public function handleInbound(InboundMessageEventData $event): bool
    {
        if ($event->provider !== 'telnyx' || ! config('group_messaging.enabled')) {
            return false;
        }

        $from = PhoneNumbers::canonical($event->from);
        $handled = false;

        foreach ($event->to as $to) {
            $domainUuid = $this->gate->domainForNumber((string) $to);

            if (! $domainUuid) {
                continue;
            }

            $this->optOuts->recordKeyword($domainUuid, $from, $event->text);

            $local = PhoneNumbers::canonical($to);
            $participants = collect([$from, ...$event->cc, ...$event->to])
                ->map(fn ($number) => PhoneNumbers::canonical($number))
                ->reject(fn ($number) => $number === '' || $number === $local)
                ->unique()
                ->sort()
                ->values()
                ->all();

            // One other party is an ordinary 1:1 text.
            if (count($participants) < 2) {
                continue;
            }

            $this->store($event, $domainUuid, $local, $from, $participants);
            $handled = true;
        }

        return $handled;
    }

    /** Returns true when the delivery report belongs to a group message. */
    public function handleStatus(DeliveryStatusEventData $event): bool
    {
        if ($event->provider !== 'telnyx' || ! $event->groupReferenceId || ! config('group_messaging.enabled')) {
            return false;
        }

        $message = MessageGroupMessage::where('provider_message_id', $event->groupReferenceId)->first();

        if (! $message) {
            // The report can beat our own write of the send response: retry.
            if ($event->from && MessageGroupMessage::query()
                ->where('status', 'pending')
                ->where('sender_number', PhoneNumbers::canonical($event->from))
                ->where('created_at', '>=', now()->subMinutes(2))
                ->exists()) {
                throw new RuntimeException('Group message not recorded yet');
            }

            return false;
        }

        foreach ($event->recipients as $recipient) {
            $delivery = $message->deliveries()
                ->where('phone_number', PhoneNumbers::canonical($recipient['phone_number']))
                ->first();

            // Delivered is final; reports can arrive out of order.
            if (! $delivery || $delivery->status === 'delivered') {
                continue;
            }

            $status = match ($recipient['status']) {
                'delivered', 'read' => 'delivered',
                'sending_failed', 'delivery_failed', 'failed', 'expired' => 'failed',
                'queued', 'sending', 'sent' => 'sent',
                default => 'unknown',
            };

            $delivery->update([
                'status' => $status,
                'error_code' => $status === 'failed' ? $event->errorCode : null,
            ]);
        }

        return true;
    }

    private function store(
        InboundMessageEventData $event,
        string $domainUuid,
        string $local,
        string $from,
        array $participants,
    ): void {
        $reference = (string) $event->providerReferenceId;

        if ($reference === '') {
            return;
        }

        $mediaCount = count($event->mediaUrls);

        $conversation = MessageGroupConversation::where([
            'domain_uuid' => $domainUuid,
            'local_number' => $local,
            'participant_hash' => PhoneNumbers::setHash($participants),
        ])->first();

        try {
            if (! $conversation) {
                $this->storeUnmatched($domainUuid, $local, $from, $participants, $event->text, $mediaCount, $reference);

                return;
            }

            DB::transaction(function () use ($conversation, $from, $event, $mediaCount, $reference) {
                MessageGroupMessage::create([
                    'conversation_uuid' => $conversation->conversation_uuid,
                    'direction' => 'in',
                    'sender_number' => $from,
                    'message' => $event->text,
                    'media_count' => $mediaCount,
                    'status' => 'received',
                    'provider_message_id' => $reference,
                ]);

                $conversation->update(['last_message_at' => now()]);
            });
        } catch (UniqueConstraintViolationException) {
            // Duplicate webhook delivery.
        }
    }

    private function storeUnmatched(
        string $domainUuid,
        string $local,
        string $from,
        array $participants,
        string $text,
        int $mediaCount,
        string $reference,
    ): void {
        DB::table('message_group_unmatched')->insert([
            'domain_uuid' => $domainUuid,
            'local_number' => $local,
            'sender_number' => $from,
            'participants' => json_encode($participants),
            'message' => $text,
            'media_count' => $mediaCount,
            'provider_message_id' => $reference,
            'created_at' => now(),
        ]);

        $oldestKept = DB::table('message_group_unmatched')
            ->where('local_number', $local)
            ->orderByDesc('id')
            ->skip(self::UNMATCHED_LIMIT - 1)
            ->value('id');

        if ($oldestKept) {
            DB::table('message_group_unmatched')->where('local_number', $local)->where('id', '<', $oldestKept)->delete();
        }

        logger('Group message did not match a conversation; kept in message_group_unmatched');
    }
}
