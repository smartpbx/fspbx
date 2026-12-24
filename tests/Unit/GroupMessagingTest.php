<?php

namespace Tests\Unit;

use App\Http\Controllers\GroupMessageController;
use App\Models\MessageGroupConversation;
use App\Services\Messaging\Data\DeliveryStatusEventData;
use App\Services\Messaging\Data\InboundMessageEventData;
use App\Services\Messaging\Group\GroupConversationService;
use App\Services\Messaging\Group\GroupMessagingGate;
use App\Services\Messaging\Group\GroupWebhookService;
use App\Services\Messaging\Providers\TelnyxWebhookParser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\WebhookClient\Models\WebhookCall;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class GroupMessagingTest extends TestCase
{
    private const DOMAIN = '11111111-1111-1111-1111-111111111111';

    private const OTHER_DOMAIN = '22222222-2222-2222-2222-222222222222';

    private const LOCAL = '+12015550100';

    private const ANN = '+12015550111';

    private const BOB = '+12015550122';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'group_messaging' => ['enabled' => true, 'domains' => [self::DOMAIN], 'numbers' => [self::LOCAL]],
            'telnyx.api_key' => 'test-key',
            'telnyx.message_base_url' => 'https://telnyx.test/v2',
        ]);
        DB::purge('sqlite');

        Schema::create('v_sms_destinations', function (Blueprint $table) {
            $table->string('domain_uuid');
            $table->string('destination');
            $table->string('carrier');
            $table->string('enabled');
        });
        Schema::create('messages', function (Blueprint $table) {
            $table->string('domain_uuid');
            $table->string('source');
            $table->string('direction');
            $table->text('message')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        foreach (['v_domain_settings' => 'domain', 'v_default_settings' => 'default'] as $name => $prefix) {
            Schema::create($name, function (Blueprint $table) use ($prefix) {
                $table->string('domain_uuid')->nullable();
                $table->string($prefix . '_setting_subcategory')->nullable();
                $table->string($prefix . '_setting_value')->nullable();
                $table->string($prefix . '_setting_enabled')->nullable();
            });
        }
        (require database_path('migrations/2026_12_24_000001_create_message_group_tables.php'))->up();

        DB::table('v_sms_destinations')->insert([
            'domain_uuid' => self::DOMAIN, 'destination' => self::LOCAL, 'carrier' => 'telnyx', 'enabled' => 'true',
        ]);

        Http::preventStrayRequests();
    }

    public function test_the_gate_is_closed_unless_flag_domain_and_number_all_match(): void
    {
        $gate = app(GroupMessagingGate::class);

        $this->assertSame([self::LOCAL], $gate->numbersFor(self::DOMAIN));
        $this->assertSame([], $gate->numbersFor(self::OTHER_DOMAIN));

        foreach (['enabled' => false, 'domains' => [], 'numbers' => []] as $key => $closed) {
            $open = config("group_messaging.$key");
            config(["group_messaging.$key" => $closed]);
            $this->assertSame([], $gate->numbersFor(self::DOMAIN), $key);
            $this->assertNull($gate->domainForNumber(self::LOCAL), $key);
            config(["group_messaging.$key" => $open]);
        }
    }

    public function test_a_number_claimed_by_two_tenants_is_refused_both_ways(): void
    {
        DB::table('v_sms_destinations')->insert([
            'domain_uuid' => self::OTHER_DOMAIN, 'destination' => self::LOCAL, 'carrier' => 'telnyx', 'enabled' => 'true',
        ]);
        $gate = app(GroupMessagingGate::class);

        $this->assertSame([], $gate->numbersFor(self::DOMAIN));
        $this->assertNull($gate->domainForNumber(self::LOCAL));
    }

    public function test_group_size_is_two_to_eight_unique_mobile_numbers_and_the_set_is_reused(): void
    {
        $eight = array_map(fn ($i) => '+1201555013' . $i, range(1, 8));

        $this->assertCount(8, $this->conversation($eight)->participants);
        $first = $this->conversation([self::ANN, self::BOB]);
        $this->assertSame($first->conversation_uuid, $this->conversation(['(201) 555-0122', self::ANN])->conversation_uuid);

        foreach ([
            [self::ANN],
            [self::ANN, self::ANN],
            [...$eight, self::ANN],
            [self::ANN, '+18005550199'],
            [self::ANN, '+442079460000'],
            [self::ANN, self::LOCAL],
        ] as $recipients) {
            $this->assertRefused(fn () => $this->conversation($recipients));
        }
    }

    public function test_send_posts_once_and_a_repeated_request_key_never_calls_again(): void
    {
        Http::fake(['telnyx.test/*' => Http::response(['data' => ['id' => 'group-1']])]);
        $conversation = $this->conversation();
        $key = (string) Str::uuid();

        $message = $this->send($conversation, 'Lunch at noon?', $key);
        $replay = $this->send($conversation, 'Lunch at noon?', $key);

        $this->assertSame('accepted', $message->status);
        $this->assertSame($message->id, $replay->id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://telnyx.test/v2/messages/group_mms'
            && $request->header('Idempotency-Key') === [$message->provider_key]
            && $request->data() === ['from' => self::LOCAL, 'to' => [self::ANN, self::BOB], 'text' => 'Lunch at noon?']);
    }

    /** @dataProvider providerOutcomes */
    public function test_refusals_are_failed_and_unclear_answers_stay_unconfirmed(?int $code, string $expected): void
    {
        Http::fake(function () use ($code) {
            if ($code === null) {
                throw new ConnectionException('timeout');
            }

            return Http::response([], $code);
        });
        $conversation = $this->conversation();
        $key = (string) Str::uuid();

        $this->assertSame($expected, $this->send($conversation, 'Hi', $key)->status);
        $this->assertSame($expected, $this->send($conversation, 'Hi', $key)->status);
        $this->assertSame(1, DB::table('message_group_messages')->count());
    }

    public static function providerOutcomes(): array
    {
        return [
            '400' => [400, 'failed'],
            '429' => [429, 'failed'],
            '409' => [409, 'unconfirmed'],
            '500' => [500, 'unconfirmed'],
            'timeout' => [null, 'unconfirmed'],
            '200 without id' => [200, 'unconfirmed'],
        ];
    }

    public function test_one_opted_out_participant_blocks_the_whole_group(): void
    {
        $conversation = $this->conversation();
        $this->inbound(self::BOB, 'STOP', [], 'stop-1');

        $this->assertRefused(fn () => $this->send($conversation, 'Hi'));
        $this->assertSame(0, DB::table('message_group_messages')->where('direction', 'out')->count());

        Http::fake(['telnyx.test/*' => Http::response(['data' => ['id' => 'group-1']])]);
        $this->travel(1)->minutes();
        $this->inbound(self::BOB, 'start', [], 'start-1');
        $this->assertSame('accepted', $this->send($conversation, 'Hi')->status);
    }

    public function test_a_stop_in_the_one_to_one_history_also_blocks(): void
    {
        DB::table('messages')->insert([
            'domain_uuid' => self::DOMAIN, 'source' => self::ANN, 'direction' => 'in',
            'message' => 'Stop.', 'created_at' => now()->subDay(),
        ]);
        DB::table('messages')->insert([
            'domain_uuid' => self::DOMAIN, 'source' => self::ANN, 'direction' => 'in',
            'message' => 'see you', 'created_at' => now(),
        ]);

        $this->assertRefused(fn () => $this->conversation());
    }

    public function test_inbound_replies_match_the_exact_participant_set_once(): void
    {
        $conversation = $this->conversation();

        // cc order does not matter, and Telnyx includes our own number in it.
        $this->assertTrue($this->inbound(self::BOB, 'Sure', [self::LOCAL, self::ANN], 'in-1'));
        $this->assertTrue($this->inbound(self::BOB, 'Sure', [self::ANN, self::LOCAL], 'in-1'));

        $this->assertSame(1, $conversation->messages()->count());
        $this->assertSame(self::BOB, $conversation->messages()->first()->sender_number);
    }

    public function test_an_unknown_participant_set_is_parked_not_guessed(): void
    {
        $conversation = $this->conversation();

        $this->assertTrue($this->inbound(self::BOB, 'Hi all', [self::ANN, '+12015550133'], 'in-2'));

        $this->assertSame(0, $conversation->messages()->count());
        $this->assertSame(1, DB::table('message_group_unmatched')->count());
    }

    public function test_one_to_one_and_ungated_messages_are_left_to_the_existing_path(): void
    {
        $this->assertFalse($this->inbound(self::ANN, 'Hi', [], 'in-3'));
        $this->assertFalse($this->inbound(self::ANN, 'Hi', [self::LOCAL], 'in-4'));

        config(['group_messaging.enabled' => false]);
        $this->assertFalse($this->inbound(self::ANN, 'Hi', [self::BOB], 'in-5'));

        $this->assertSame(0, DB::table('message_group_unmatched')->count());
    }

    public function test_delivery_reports_update_each_recipient_and_delivered_is_final(): void
    {
        Http::fake(['telnyx.test/*' => Http::response(['data' => ['id' => 'group-1']])]);
        $message = $this->send($this->conversation(), 'Hi');

        $this->assertTrue($this->report(self::ANN, 'delivered'));
        $this->assertTrue($this->report(self::ANN, 'sent'));
        $this->assertTrue($this->report(self::BOB, 'delivery_unconfirmed'));

        $this->assertSame(
            [self::ANN => 'delivered', self::BOB => 'unknown'],
            $message->deliveries()->orderBy('phone_number')->pluck('status', 'phone_number')->all(),
        );
        $this->assertFalse($this->report(self::ANN, 'delivered', 'someone-elses-id', '+12015550177'));
    }

    public function test_the_parser_keeps_the_group_fields(): void
    {
        [$inbound] = $this->parse('message.received', [
            'id' => 'in-6', 'text' => 'Hi', 'from' => ['phone_number' => self::ANN],
            'to' => [['phone_number' => self::LOCAL]], 'cc' => [self::BOB, ['phone_number' => self::LOCAL]],
        ]);
        $this->assertSame([self::BOB, self::LOCAL], $inbound->cc);

        [$status] = $this->parse('message.finalized', [
            'id' => 'record-1', 'group_message_id' => 'group-1', 'from' => ['phone_number' => self::LOCAL],
            'to' => [['phone_number' => self::ANN, 'status' => 'delivered']],
        ]);
        $this->assertSame('group-1', $status->groupReferenceId);
        $this->assertSame([['phone_number' => self::ANN, 'status' => 'delivered']], $status->recipients);
    }

    public function test_every_route_needs_the_permission_and_the_tenant(): void
    {
        $conversation = $this->conversation();
        $controller = app(GroupMessageController::class);

        $this->session(['domain_uuid' => self::DOMAIN, 'user_uuid' => (string) Str::uuid()]);
        $this->grant(['messages_view']);
        $this->assertStatus(403, fn () => $controller->list());

        $this->grant(['messages_view', 'messages_group']);
        $this->assertCount(1, $controller->list()->getData()->conversations);
        $this->assertSame($conversation->conversation_uuid, $controller->show($conversation->conversation_uuid)->getData()->conversation->id);

        session(['domain_uuid' => self::OTHER_DOMAIN]);
        $this->assertStatus(404, fn () => $controller->list());
        $this->assertStatus(404, fn () => $controller->show($conversation->conversation_uuid));
        $this->assertStatus(404, fn () => $controller->send(new Request(), $conversation->conversation_uuid, app(GroupConversationService::class)));
    }

    public function test_unread_is_per_user(): void
    {
        $conversation = $this->conversation();
        $this->inbound(self::ANN, 'Hi', [self::BOB], 'in-7');
        $this->grant(['messages_view', 'messages_group']);
        $controller = app(GroupMessageController::class);
        [$first, $second] = [(string) Str::uuid(), (string) Str::uuid()];

        session(['domain_uuid' => self::DOMAIN, 'user_uuid' => $first]);
        $controller->markRead(Request::create('/', 'POST', ['last_id' => 999]), $conversation->conversation_uuid);
        $this->assertSame(0, $controller->list()->getData()->conversations[0]->unread);

        session(['user_uuid' => $second]);
        $this->assertSame(1, $controller->list()->getData()->conversations[0]->unread);
    }

    private function conversation(array $recipients = [self::ANN, self::BOB]): MessageGroupConversation
    {
        return app(GroupConversationService::class)->create(
            self::DOMAIN, (string) Str::uuid(), self::LOCAL, $recipients, null, 'Existing customers who asked for this',
        );
    }

    private function send(MessageGroupConversation $conversation, string $text, ?string $key = null)
    {
        return app(GroupConversationService::class)->send($conversation, null, $text, $key ?? (string) Str::uuid());
    }

    private function inbound(string $from, string $text, array $cc, string $id): bool
    {
        return app(GroupWebhookService::class)->handleInbound(new InboundMessageEventData(
            provider: 'telnyx', providerReferenceId: $id, from: $from, to: [self::LOCAL], text: $text, cc: $cc,
        ));
    }

    private function report(string $to, string $status, string $group = 'group-1', string $from = self::LOCAL): bool
    {
        return app(GroupWebhookService::class)->handleStatus(new DeliveryStatusEventData(
            provider: 'telnyx', referenceId: 'record', status: 'delivered', groupReferenceId: $group,
            from: $from, recipients: [['phone_number' => $to, 'status' => $status]],
        ));
    }

    private function parse(string $type, array $payload): array
    {
        $call = new WebhookCall(['payload' => ['data' => ['event_type' => $type, 'payload' => $payload]]]);

        return iterator_to_array(app(TelnyxWebhookParser::class)->parse($call), false);
    }

    private function grant(array $permissions): void
    {
        session(['permissions' => collect($permissions)->map(fn ($name) => (object) ['permission_name' => $name])]);
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected a validation refusal');
    }

    private function assertStatus(int $status, callable $action): void
    {
        try {
            $action();
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());

            return;
        }

        $this->fail("Expected HTTP $status");
    }
}
