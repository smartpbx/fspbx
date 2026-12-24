<?php

namespace App\Services\Messaging\Group;

use App\Models\MessageGroupConversation;
use App\Models\MessageGroupMessage;
use App\Models\SmsDestinations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GroupConversationService
{
    public const MIN_RECIPIENTS = 2;

    public const MAX_RECIPIENTS = 8;

    public function __construct(
        private GroupMessagingGate $gate,
        private OptOutService $optOuts,
        private TelnyxGroupClient $client,
    ) {}

    /**
     * Participants are fixed for the life of a conversation. The same number set
     * on the same local number returns the existing conversation.
     */
    public function create(
        string $domainUuid,
        ?string $userUuid,
        string $localNumber,
        array $recipients,
        ?string $label,
        string $consentBasis,
    ): MessageGroupConversation {
        $this->assertNumber($domainUuid, $localNumber);

        $numbers = [];
        foreach ($recipients as $recipient) {
            $number = PhoneNumbers::recipient($recipient);

            if ($number === null) {
                $this->fail('participants', __('Enter US or Canadian mobile numbers only.'));
            }

            $numbers[$number] = $number;
        }
        $numbers = array_values($numbers);

        if (count($numbers) < self::MIN_RECIPIENTS || count($numbers) > self::MAX_RECIPIENTS) {
            $this->fail('participants', __('A group needs 2 to 8 different numbers.'));
        }

        $ownNumbers = SmsDestinations::query()->pluck('destination')
            ->map(fn ($number) => PhoneNumbers::canonical($number))->all();

        if (array_intersect($numbers, [...$ownNumbers, PhoneNumbers::canonical($localNumber)])) {
            $this->fail('participants', __('Your own business numbers cannot be group participants.'));
        }

        $this->assertNotOptedOut($domainUuid, $numbers, 'participants');

        $identity = [
            'domain_uuid' => $domainUuid,
            'local_number' => $localNumber,
            'participant_hash' => PhoneNumbers::setHash($numbers),
        ];

        if ($existing = MessageGroupConversation::where($identity)->first()) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($identity, $numbers, $userUuid, $label, $consentBasis) {
                $conversation = MessageGroupConversation::create($identity + [
                    'label' => $label,
                    'created_by' => $userUuid,
                    'consent_basis' => $consentBasis,
                    'consent_attested_by' => $userUuid,
                    'consent_attested_at' => now(),
                ]);

                $conversation->participants()->createMany(
                    array_map(fn ($number) => ['phone_number' => $number], $numbers)
                );

                return $conversation;
            });
        } catch (UniqueConstraintViolationException) {
            return MessageGroupConversation::where($identity)->firstOrFail();
        }
    }

    /**
     * Records the attempt before calling Telnyx. A repeated request key returns
     * the recorded attempt and never calls Telnyx again.
     */
    public function send(
        MessageGroupConversation $conversation,
        ?string $userUuid,
        string $text,
        string $requestKey,
    ): MessageGroupMessage {
        $this->assertNumber($conversation->domain_uuid, $conversation->local_number);

        $identity = ['conversation_uuid' => $conversation->conversation_uuid, 'request_key' => $requestKey];

        if ($existing = MessageGroupMessage::where($identity)->first()) {
            return $existing;
        }

        $numbers = $conversation->participantNumbers();
        $this->assertNotOptedOut($conversation->domain_uuid, $numbers, 'message');

        if (! $this->client->configured()) {
            $this->fail('message', __('Telnyx is not configured.'));
        }

        try {
            $message = DB::transaction(function () use ($conversation, $identity, $numbers, $userUuid, $text) {
                $message = MessageGroupMessage::create($identity + [
                    'direction' => 'out',
                    'sender_number' => $conversation->local_number,
                    'sent_by' => $userUuid,
                    'message' => $text,
                    'status' => 'pending',
                    'provider_key' => (string) \Illuminate\Support\Str::uuid(),
                ]);

                $message->deliveries()->createMany(
                    array_map(fn ($number) => ['phone_number' => $number, 'status' => 'pending'], $numbers)
                );

                $conversation->update(['last_message_at' => now()]);

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            return MessageGroupMessage::where($identity)->firstOrFail();
        }

        $result = $this->client->send($conversation->local_number, $numbers, $text, $message->provider_key);

        $message->update(['status' => $result['status'], 'provider_message_id' => $result['id']]);

        if ($result['status'] === 'failed') {
            $message->deliveries()->update(['status' => 'failed']);
        }

        return $message->refresh();
    }

    private function assertNumber(string $domainUuid, string $localNumber): void
    {
        if (! in_array($localNumber, $this->gate->numbersFor($domainUuid), true)) {
            $this->fail('from', __('Group messaging is not enabled for this number.'));
        }
    }

    private function assertNotOptedOut(string $domainUuid, array $numbers, string $field): void
    {
        if ($blocked = $this->optOuts->blocked($domainUuid, $numbers)) {
            $this->fail($field, __('Nothing was sent. These numbers have opted out: :numbers', [
                'numbers' => implode(', ', $blocked),
            ]));
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
