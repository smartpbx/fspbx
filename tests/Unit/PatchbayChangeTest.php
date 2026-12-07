<?php

namespace Tests\Unit;

use App\Events\ExtensionUpdated;
use App\Models\FusionCache;
use App\Services\OpenAIService;
use App\Services\PatchbayChange\ChangeRunner;
use App\Services\PatchbayChange\Transcript;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PatchbayChangeTest extends TestCase
{
    private const DOMAIN = '11111111-1111-4111-8111-111111111111';
    private const OTHER = '22222222-2222-4222-8222-222222222222';
    private const NAME = '100999.pbx.example.test';
    private const DID_DIALPLAN = '33333333-3333-4333-8333-333333333333';
    private const HOURS = '44444444-4444-4444-8444-444444444444';
    private const HOURS_DIALPLAN = '55555555-5555-4555-8555-555555555555';
    private const IVR = '66666666-6666-4666-8666-666666666666';
    private const BOX = '77777777-7777-4777-8777-777777777777';

    private string $work;
    private int $requests = 0;
    /** @var string[] */
    private array $errors = [];
    private bool $failureExpected = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = sys_get_temp_dir() . '/patchbay-change-test-' . bin2hex(random_bytes(6));
        mkdir($this->work . '/cache', 0700, true);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'activitylog.enabled' => false,
            'patchbay.change_domains' => [self::DOMAIN],
            'patchbay.change_store' => $this->work . '/changes',
            'patchbay.fusion_config' => $this->work . '/config.conf',
            'patchbay.standby_wait_seconds' => 0,
            'patchbay.standby_file_wait_seconds' => 0,
        ]);
        DB::purge('sqlite');
        Event::fake([ExtensionUpdated::class]);
        $this->fusionCache('file', $this->work . '/cache');
        file_put_contents($this->work . '/config.conf', "cache.method = file\ncache.location = {$this->work}/cache\n");
        Storage::fake('recordings');
        Storage::fake('voicemail');
        Log::listen(function ($log) {
            if ($log->level === 'error') {
                $this->errors[] = json_encode($log->context);
            }
        });
        $this->throttle(true);
        $this->schema();
        $this->seedTenant();
    }

    protected function tearDown(): void
    {
        $this->fusionCache(null, null);
        File::deleteDirectory($this->work);
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_changes_are_off_until_the_tenant_is_listed(): void
    {
        config(['patchbay.change_domains' => []]);

        $this->assertRefused('writes_disabled', $this->did('1002', '1001'));
        $this->assertSame('1001', $this->didTarget());
    }

    public function test_bad_requests_are_refused(): void
    {
        $good = ['v' => 1, 'verb' => 'did_repoint', 'domain_uuid' => self::DOMAIN, 'request_id' => 'request-0001',
            'role' => 'active', 'dry_run' => true, 'args' => ['did' => '+16135550100', 'target_extension' => '1002']];

        $this->assertSame('planned', $this->raw($good)['outcome']);
        foreach ([
            ['extra' => 1], ['v' => 2], ['verb' => 'drop_tables'], ['request_id' => '../../etc/passwd'], ['dry_run' => 'yes'],
            ['role' => 'primary'], ['args' => ['sql' => 'x'] + $good['args']], ['args' => []], ['args' => 'x'],
        ] as $change) {
            $this->assertRefused('invalid_arguments', $this->raw($change + $good));
        }
        $this->assertRefused('invalid_arguments', app(ChangeRunner::class)->handle('not json'));
        // Only a dry run may leave the approved value out.
        $this->assertRefused('invalid_arguments', $this->raw(['dry_run' => false] + $good));

        config(['patchbay.change_domains' => [self::OTHER]]);
        $this->assertRefused('not_in_tenant', $this->raw(['domain_uuid' => self::OTHER] + $good));
    }

    public function test_did_dry_run_reads_the_live_target_and_changes_nothing(): void
    {
        $answer = $this->send('did_repoint', ['did' => '+16135550100', 'target_extension' => '1002'], dryRun: true);

        $this->assertSame('planned', $answer['outcome']);
        $this->assertSame(['target' => '1001'], $answer['before']);
        $this->assertNull($answer['after']);
        $this->assertSame(['target' => '1002'], $answer['plan']->new);
        $this->assertSame('1001', $this->didTarget());
        $this->assertFileDoesNotExist($this->work . '/changes');
    }

    public function test_did_repoint_rewrites_the_dialplan_clears_the_cache_and_can_be_undone(): void
    {
        $this->cacheDialplan('public', self::DID_DIALPLAN);

        $answer = $this->did('1002', '1001', 'change-0001');

        $this->assertSame('verified', $answer['outcome'], json_encode($answer));
        $this->assertSame(['target' => '1002'], $answer['after']);
        $this->assertSame(['contexts' => ['public'], 'stale_entries' => 0], $answer['cache']);
        $this->assertFileDoesNotExist($this->work . '/cache/dialplan.public');
        $row = DB::table('v_destinations')->where('destination_number', '+16135550100')->first();
        $this->assertStringContainsString('1002 XML ' . self::NAME, $row->destination_actions);
        $this->assertNull($row->destination_data);

        $backup = $this->work . '/changes/change-0001.json';
        $this->assertSame('0600', substr(sprintf('%o', fileperms($backup)), -4));
        $this->assertStringContainsString('1001 XML', file_get_contents($backup));

        $undo = $this->send('undo', ['change_request_id' => 'change-0001', 'expected_before' => ['target' => '1002']], 'undo-00001');
        $this->assertSame('verified', $undo['outcome'], json_encode($undo));
        $this->assertSame(['target' => '1001'], $undo['after']);
        $this->assertSame('1001 XML ' . self::NAME, DB::table('v_destinations')->where('destination_number', '+16135550100')->value('destination_data'));

        // A second undo finds that the value moved. The undo itself can be undone.
        $this->assertRefused('before_changed', $this->send('undo', ['change_request_id' => 'change-0001', 'expected_before' => ['target' => '1002']]));
        $again = $this->send('undo', ['change_request_id' => 'undo-00001', 'expected_before' => ['target' => '1001']]);
        $this->assertSame(['target' => '1002'], $again['after']);
    }

    public function test_a_repeated_request_id_never_applies_twice(): void
    {
        $this->assertSame('verified', $this->did('1002', '1001', 'change-0001')['outcome']);
        $this->assertSame('verified', $this->did('1002', '1001', 'change-0001')['outcome']);

        $this->assertSame('verified', $this->did('1001', '1002', 'change-0002')['outcome']);
        $replay = $this->did('1002', '1001', 'change-0001');
        $this->assertSame('verification_failed', $replay['outcome']);
        $this->assertSame(['target' => '1001'], $replay['after']);
        $this->assertSame('1001', $this->didTarget());

        $this->assertRefused('invalid_arguments', $this->did('6000', '1001', 'change-0001'));
    }

    public function test_no_change_starts_without_time_to_verify_it(): void
    {
        $request = ['v' => 1, 'verb' => 'did_repoint', 'domain_uuid' => self::DOMAIN, 'request_id' => 'late:1.a', 'role' => 'active', 'dry_run' => false,
            'args' => ['did' => '+16135550100', 'target_extension' => '1002', 'expected_before' => ['target' => '1001']]];

        $this->assertRefused('upstream_unavailable', app(ChangeRunner::class)->handle(json_encode($request), microtime(true) - 25));
        $this->assertSame('1001', $this->didTarget());
        $this->assertSame('verified', $this->raw($request)['outcome']);
    }

    public function test_a_noop_still_clears_an_old_cache_entry(): void
    {
        $this->assertSame('verified', $this->did('1002', '1001')['outcome']);
        file_put_contents($this->work . '/cache/dialplan.public', '<extension name="old"/>');

        $this->assertSame('noop', $this->did('1002', '1002')['outcome']);
        $this->assertFileDoesNotExist($this->work . '/cache/dialplan.public');
    }

    public function test_did_refusals_leave_everything_as_it_was(): void
    {
        $this->assertRefused('before_changed', $this->did('1002', '1003'));
        $this->assertRefused('target_not_found', $this->did('1999', '1001'));
        $this->assertRefused('target_not_found', $this->did('1004', '1001')); // disabled extension
        $this->assertRefused('target_ambiguous', $this->did('7000', '1001'));
        $this->assertRefused('not_in_tenant', $this->send('did_repoint', ['did' => '+16135550199', 'target_extension' => '1002', 'expected_before' => ['target' => '1001']]));
        $this->assertRefused('target_not_found', $this->send('did_repoint', ['did' => '+16135550177', 'target_extension' => '1002', 'expected_before' => ['target' => '1001']]));

        // The build job gives up quietly when its throttle is busy.
        $this->throttle(false);
        $this->failureExpected = true;
        $this->assertRefused('upstream_unavailable', $this->did('1002', '1001', 'change-0009'));
        $this->assertSame('1001', $this->didTarget());
        $this->assertStringContainsString('1001 XML', DB::table('v_destinations')->where('destination_number', '+16135550100')->value('destination_actions'));
        $this->assertFileDoesNotExist($this->work . '/changes/change-0009.json');
    }

    public function test_a_mailbox_is_used_only_when_nothing_else_has_the_number(): void
    {
        $this->assertSame(['target' => '1001'], $this->send('did_repoint', ['did' => '+16135550100', 'target_extension' => '1001'], dryRun: true)['plan']->new);
        $this->assertSame(['target' => '*993101'], $this->did('3101', '1001')['after']);
        $this->assertSame(['target' => '*991001'], $this->did('*991001', '*993101')['after']);
    }

    public function test_an_unreadable_or_stale_cache_is_not_verified(): void
    {
        file_put_contents($this->work . '/config.conf', "cache.method = file\ncache.location = /somewhere/else\n");
        $answer = $this->did('1002', '1001');
        $this->assertSame('verification_failed', $answer['outcome']);
        $this->assertNull($answer['cache']['stale_entries']);
        $this->assertSame(['target' => '1002'], $answer['after']);

        // FusionCache looking in the wrong place deletes nothing and says nothing.
        file_put_contents($this->work . '/config.conf', "cache.method = file\ncache.location = {$this->work}/cache\n");
        $this->cacheDialplan('public', self::DID_DIALPLAN);
        $this->cacheDialplan('public.16135550100', self::DID_DIALPLAN);
        file_put_contents($this->work . '/cache/dialplan.public.16135550111', '<extension name="other"/>');
        $this->fusionCache('file', $this->work . '/missing');
        $answer = $this->did('1001', '1002');
        $this->assertSame('verification_failed', $answer['outcome']);
        $this->assertSame(2, $answer['cache']['stale_entries']);
    }

    /** @dataProvider roles */
    public function test_a_dry_run_finds_an_old_cache_file_that_came_back(string $role): void
    {
        $file = $this->work . '/cache/dialplan.public';
        $this->cacheDialplan('public', self::DID_DIALPLAN);
        $old = file_get_contents($file);
        $this->assertSame('verified', $this->did('1002', '1001')['outcome']);
        $check = fn () => $this->send('did_repoint', ['did' => '+16135550100', 'target_extension' => '1002'], role: $role, dryRun: true);
        $this->assertSame(0, $check()['cache']['stale_entries']);

        // Copies that FreeSWITCH never reads. Syncthing puts its mark before the last dot.
        foreach (['dialplan.sync-conflict-20261207-193000-ABCDEFG.public', 'dialplan.public.sync-conflict-20261207-193000-ABCDEFG.16135550100',
            'dialplan.public.sync-conflict-20261207-193000-ABCDEFG', 'dialplan.public.0b5c.tmp', '.syncthing.dialplan.public.tmp'] as $copy) {
            file_put_contents($this->work . '/cache/' . $copy, $old);
        }
        $this->assertSame(0, $check()['cache']['stale_entries']);

        file_put_contents($file, $old);
        $answer = $check();
        $this->assertSame(['noop', ['target' => '1002'], 1], [$answer['outcome'], $answer['before'], $answer['cache']['stale_entries']]);
        $this->assertSame($old, file_get_contents($file));

        // An entry that matches the database is not stale.
        $this->cacheDialplan('public', self::DID_DIALPLAN);
        $this->assertSame(0, $check()['cache']['stale_entries']);
    }

    /** @dataProvider roles */
    public function test_every_verb_can_be_looked_at_again_without_expected_before(string $role): void
    {
        $off = ['enabled' => false, 'destination' => null];
        Storage::disk('recordings')->put(self::NAME . '/old.wav', 'old');
        $changes = [
            'did_repoint' => [['did' => '+16135550100', 'target_extension' => '3101'], ['target' => '1001']],
            'device_line_disable' => [['mac' => '00005e0053af', 'line_number' => 2, 'extension' => '1004'], ['enabled' => true]],
            'call_forward_bulk_set' => [['items' => [['extension' => '1001', 'destination' => '1002']]], ['items' => [['extension' => '1001'] + $off]]],
            'business_hours_set' => [['business_hours_extension' => '9200', 'periods' => [
                ['day' => 'sun', 'start' => '10:00', 'end' => '14:00', 'target_extension' => '*993101'],
                ['day' => 'mon', 'start' => '08:30', 'end' => '17:00'],
            ]], ['periods' => [['day' => 'mon', 'start' => '09:00', 'end' => '17:00', 'target_extension' => '1001']]]],
            'greeting_generate' => [['target_kind' => 'ivr', 'target_extension' => '9150', 'text' => 'Hello there.', 'voice' => 'nova'], ['greeting' => 'old.wav']],
        ];
        foreach ($changes as $verb => [$args, $before]) {
            $look = function (string $verb, array $args) use ($role): array {
                $this->speech(null, 0);
                $files = $this->files();
                $answer = $this->send($verb, $args, role: $role, dryRun: true);
                $this->assertSame($files, $this->files(), $verb);
                $this->assertTrue($answer['ok'], json_encode($answer));
                $this->assertSame(0, $answer['cache']['stale_entries'], $verb);

                return $answer;
            };
            $this->assertSame(['planned', $before], [$look($verb, $args)['outcome'], $look($verb, $args)['before']]);

            $this->speech('Hello there.');
            $apply = $args + ['expected_before' => $before];
            if ($verb === 'call_forward_bulk_set') {
                $apply = ['items' => [$args['items'][0] + ['expected_before' => $off]]];
            }
            $after = $this->send($verb, $apply, 'apply-' . $verb)['after'];
            $live = array_diff_key($after, ['transcript' => true]);
            $this->assertSame($live, $look($verb, $args)['before']);

            $undo = ['change_request_id' => 'apply-' . $verb];
            $this->assertSame(['planned', $live], [$look('undo', $undo)['outcome'], $look('undo', $undo)['before']]);
            $this->assertSame('verified', $this->send('undo', $undo + ['expected_before' => $after])['outcome']);
            $this->assertSame(['noop', $before], [$look('undo', $undo)['outcome'], $look('undo', $undo)['before']]);
        }
    }

    public static function roles(): array
    {
        return ['active' => ['active'], 'standby' => ['standby']];
    }

    public function test_standby_waits_for_the_row_and_never_writes_it(): void
    {
        $late = $this->did('1002', '1001', 'change-0001', 'standby');
        $this->assertSame('verification_failed', $late['outcome']);
        $this->assertSame('1001', $this->didTarget());

        // Stand in for replication, with an old cache file still on this node.
        $this->cacheDialplan('public', self::DID_DIALPLAN);
        $this->assertSame('verified', $this->did('1002', '1001', 'other-0001')['outcome']);
        file_put_contents($this->work . '/cache/dialplan.public', '<extension name="old"/>');
        $answer = $this->did('1002', '1001', 'change-0001', 'standby');
        $this->assertSame('verified', $answer['outcome'], json_encode($answer));
        $this->assertFileDoesNotExist($this->work . '/cache/dialplan.public');

        // The standby can check an undo, but it has no backup to run one from.
        $undo = ['change_request_id' => 'change-0001', 'expected_before' => ['target' => '1002']];
        $this->assertSame('verification_failed', $this->send('undo', $undo, role: 'standby')['outcome']);
        $this->assertRefused('undo_not_available', $this->send('undo', $undo));
        $this->assertSame('verified', $this->did('1001', '1002')['outcome']);
        $this->assertSame('verified', $this->send('undo', $undo, role: 'standby')['outcome']);
        $this->assertRefused('undo_not_available', $this->send('undo', ['change_request_id' => 'never-seen'] + $undo));
    }

    public function test_an_undo_dry_run_creates_nothing_on_a_node_without_backups(): void
    {
        $this->assertRefused('undo_not_available', $this->send('undo', ['change_request_id' => 'never-seen'], dryRun: true));
        $this->assertFileDoesNotExist($this->work . '/changes');
    }

    public function test_device_line_is_turned_off_only_for_a_dead_extension(): void
    {
        $args = ['mac' => '00:00:5E:00:53:AF', 'line_number' => 2, 'extension' => '1004', 'expected_before' => ['enabled' => true]];

        $this->assertRefused('invalid_arguments', $this->send('device_line_disable', ['line_number' => 1, 'extension' => '1001'] + $args));
        $this->assertRefused('target_not_found', $this->send('device_line_disable', ['line_number' => 1] + $args));
        $answer = $this->send('device_line_disable', $args, 'line-00001');

        $this->assertSame('verified', $answer['outcome'], json_encode($answer));
        $this->assertSame(['enabled' => false], $answer['after']);
        $this->assertSame(['contexts' => [], 'stale_entries' => 0], $answer['cache']);
        $this->assertSame(['true', 'false'], DB::table('v_device_lines')->orderBy('line_number')->pluck('enabled')->all());
        $this->assertStringNotContainsString('sip-secret', json_encode($answer) . file_get_contents($this->work . '/changes/line-00001.json'));
        $this->assertRefused('before_changed', $this->send('device_line_disable', $args));

        $undo = $this->send('undo', ['change_request_id' => 'line-00001', 'expected_before' => ['enabled' => false]]);
        $this->assertSame(['enabled' => true], $undo['after']);
    }

    public function test_call_forward_is_all_or_nothing_and_checks_the_directory_cache(): void
    {
        $off = ['enabled' => false, 'destination' => null];
        $items = [
            ['extension' => '1002', 'destination' => '+16135550123', 'expected_before' => $off],
            ['extension' => '1001', 'destination' => '*993101', 'expected_before' => $off],
        ];
        file_put_contents($this->work . '/cache/directory.1001@' . self::NAME, '<variable name="forward_all_enabled" value="false"/>');

        $wrong = $items;
        $wrong[1]['expected_before'] = ['enabled' => true, 'destination' => '1003'];
        $this->assertRefused('before_changed', $this->send('call_forward_bulk_set', ['items' => $wrong]));
        foreach ([['1001', '911'], ['1001', '1001'], ['1004', '+16135550123'], ['1001', '*72']] as [$extension, $destination]) {
            $refused = $this->send('call_forward_bulk_set', ['items' => [['extension' => $extension, 'destination' => $destination, 'expected_before' => $off]]]);
            $this->assertFalse($refused['ok'], $extension . ' to ' . $destination);
        }
        $this->assertSame(0, DB::table('v_extensions')->where('forward_all_enabled', 'true')->count());

        $answer = $this->send('call_forward_bulk_set', ['items' => $items], 'forward-01');
        $this->assertSame('verified', $answer['outcome'], json_encode($answer));
        $after = ['items' => [
            ['extension' => '1001', 'enabled' => true, 'destination' => '*993101'],
            ['extension' => '1002', 'enabled' => true, 'destination' => '+16135550123'],
        ]];
        $this->assertSame($after, $answer['after']);
        $this->assertSame(['directory:1001@' . self::NAME, 'directory:1002@' . self::NAME], $answer['cache']['contexts']);
        $this->assertFileDoesNotExist($this->work . '/cache/directory.1001@' . self::NAME);
        $this->assertStringNotContainsString('sip-secret', json_encode($answer) . file_get_contents($this->work . '/changes/forward-01.json'));

        $undo = $this->send('undo', ['change_request_id' => 'forward-01', 'expected_before' => $after]);
        $this->assertSame([false, false], array_column($undo['after']['items'], 'enabled'));
    }

    public function test_business_hours_replace_the_week_in_rows_and_dialplan(): void
    {
        $args = ['business_hours_extension' => '9200', 'periods' => [
            ['day' => 'sun', 'start' => '10:00', 'end' => '14:00', 'target_extension' => '*993101'],
            ['day' => 'mon', 'start' => '08:30', 'end' => '17:00'],
        ]];
        $before = $this->send('business_hours_set', $args, dryRun: true)['before'];
        $this->assertSame(['periods' => [['day' => 'mon', 'start' => '09:00', 'end' => '17:00', 'target_extension' => '1001']]], $before);
        $args['expected_before'] = $before;

        $overnight = ['periods' => [['day' => 'fri', 'start' => '22:00', 'end' => '02:00']]];
        $this->assertRefused('invalid_arguments', $this->send('business_hours_set', $overnight + $args));
        $self = ['periods' => [['day' => 'fri', 'start' => '09:00', 'end' => '12:00', 'target_extension' => '9200']]];
        $this->assertRefused('invalid_arguments', $this->send('business_hours_set', $self + $args));

        $answer = $this->send('business_hours_set', $args, 'hours-0001');
        $this->assertSame('verified', $answer['outcome'], json_encode($answer));
        $this->assertSame([
            ['day' => 'sun', 'start' => '10:00', 'end' => '14:00', 'target_extension' => '*993101'],
            ['day' => 'mon', 'start' => '08:30', 'end' => '17:00', 'target_extension' => '1001'],
        ], $answer['after']['periods']);
        $xml = DB::table('v_dialplans')->where('dialplan_uuid', self::HOURS_DIALPLAN)->value('dialplan_xml');
        $this->assertMatchesRegularExpression('/wday="1" time-of-day="10:00-14:00"/', $xml);
        $this->assertMatchesRegularExpression('/wday="2" time-of-day="08:30-17:00"/', $xml);
        $this->assertStringContainsString('1001 XML ' . self::NAME, $xml);

        $undo = $this->send('undo', ['change_request_id' => 'hours-0001', 'expected_before' => $answer['after']]);
        $this->assertSame('verified', $undo['outcome'], json_encode($undo));
        $this->assertSame($before, $undo['after']);
    }

    public function test_ivr_greeting_switches_only_after_the_transcript_matches(): void
    {
        $args = ['target_kind' => 'ivr', 'target_extension' => '9150', 'text' => 'Press one for sales.', 'voice' => 'nova',
            'expected_before' => ['greeting' => 'old.wav']];
        Storage::disk('recordings')->put(self::NAME . '/old.wav', 'old');
        $cache = $this->work . '/cache/configuration.ivr.conf.' . self::IVR;
        file_put_contents($cache, '<menu greet-long="/recordings/old.wav" />');

        $this->speech('Press two for sales.');
        $this->assertRefused('transcript_mismatch', $this->send('greeting_generate', $args));
        $this->speech(null);
        $this->assertRefused('upstream_unavailable', $this->send('greeting_generate', $args));
        $this->assertSame('old.wav', DB::table('v_ivr_menus')->value('ivr_menu_greet_long'));
        $this->assertCount(1, Storage::disk('recordings')->allFiles());

        $this->speech('Press 1 for sales');
        $answer = $this->send('greeting_generate', $args, 'greeting-1');
        $this->assertSame('verified', $answer['outcome'], json_encode($answer));
        $this->assertSame('Press 1 for sales', $answer['after']['transcript']);
        $file = $answer['after']['greeting'];
        Storage::disk('recordings')->assertExists([self::NAME . '/old.wav', self::NAME . '/' . $file]);
        $this->assertFileDoesNotExist($cache);

        // The standby has the row but not the file yet.
        Storage::disk('recordings')->move(self::NAME . '/' . $file, 'elsewhere.wav');
        $this->assertSame('verification_failed', $this->send('greeting_generate', $args, 'greeting-1', 'standby')['outcome']);
        Storage::disk('recordings')->move('elsewhere.wav', self::NAME . '/' . $file);
        $this->assertSame('verified', $this->send('greeting_generate', $args, 'greeting-1', 'standby')['outcome']);

        $undo = $this->send('undo', ['change_request_id' => 'greeting-1', 'expected_before' => $answer['after']]);
        $this->assertSame(['greeting' => 'old.wav'], $undo['after']);
        Storage::disk('recordings')->assertExists(self::NAME . '/' . $file);
    }

    public function test_voicemail_greeting_takes_a_free_number_and_undo_restores_the_default(): void
    {
        // A greeting file without a row must survive.
        Storage::disk('voicemail')->put(self::NAME . '/3101/greeting_1.wav', 'old');
        $this->speech('We are closed.');

        $answer = $this->send('greeting_generate', ['target_kind' => 'voicemail', 'target_extension' => '3101',
            'text' => 'We are closed.', 'voice' => 'nova', 'expected_before' => ['greeting' => '-1']], 'greeting-2');

        $this->assertSame('verified', $answer['outcome'], json_encode($answer));
        $this->assertSame('2', $answer['after']['greeting']);
        $this->assertSame('old', Storage::disk('voicemail')->get(self::NAME . '/3101/greeting_1.wav'));
        $this->assertStringNotContainsString('4321', json_encode($answer) . file_get_contents($this->work . '/changes/greeting-2.json'));

        $this->send('undo', ['change_request_id' => 'greeting-2', 'expected_before' => $answer['after']]);
        $this->assertNull(DB::table('v_voicemails')->where('voicemail_id', '3101')->value('greeting_id'));
    }

    public function test_transcript_match_is_strict_on_digits(): void
    {
        $text = 'Thank you for calling Acme. Our hours are 9:00 a.m. to five p.m. Call 613-555-0100, extension twenty-four.';

        $this->assertTrue(Transcript::matches($text, 'Thank you for calling Acmee. Our hours are 9 AM to 5 PM. Call 613-555-0100 extension 24.'));
        $this->assertFalse(Transcript::matches($text, 'Thank you for calling Acme. Our hours are 9 AM to 5 PM. Call 613-555-0101 extension 24.'));
        $this->assertFalse(Transcript::matches('We are closed today.', 'We are open today and every other day.'));
        $this->assertFalse(Transcript::matches('Hello', ''));
    }

    public function test_the_command_prints_exactly_one_json_object(): void
    {
        // As /usr/local/sbin/pbx-fspbx-change runs it.
        $process = new Process(['/usr/bin/env', '-i', 'PATH=/usr/bin:/bin', 'HOME=' . $this->work, 'LC_ALL=C.UTF-8',
            PHP_BINARY, '-d', 'display_errors=stderr', 'artisan', 'patchbay:change', '--no-interaction'], base_path());
        $process->setInput(json_encode(['v' => 1, 'verb' => 'undo', 'domain_uuid' => self::DOMAIN, 'request_id' => 'request-0001',
            'role' => 'active', 'dry_run' => false, 'args' => ['change_request_id' => 'change-0001']]));
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([
            'v' => 1, 'verb' => 'undo', 'request_id' => 'request-0001', 'ok' => false, 'refusal' => 'writes_disabled',
            'detail' => 'Patchbay changes are off for this tenant on this node.',
        ], json_decode($process->getOutput(), true), $process->getOutput());
    }

    private function did(string $target, string $before, ?string $id = null, string $role = 'active'): array
    {
        return $this->send('did_repoint', ['did' => '+16135550100', 'target_extension' => $target, 'expected_before' => ['target' => $before]], $id, $role);
    }

    private function send(string $verb, array $args, ?string $id = null, string $role = 'active', bool $dryRun = false): array
    {
        return $this->raw(['v' => 1, 'verb' => $verb, 'domain_uuid' => self::DOMAIN, 'request_id' => $id ?? sprintf('auto-%05d', ++$this->requests),
            'role' => $role, 'dry_run' => $dryRun, 'args' => $args]);
    }

    private function raw(array $request): array
    {
        $answer = app(ChangeRunner::class)->handle(json_encode($request));
        if ($this->errors !== [] && ! $this->failureExpected) {
            $this->fail(implode("\n", $this->errors) . "\n" . json_encode($answer));
        }

        $this->assertShape($answer, $request);

        return $answer;
    }

    /** pbx-diag drops an answer that is not exactly this (pbx_diag/config_change.py, parse_answer). */
    private function assertShape(array $answer, array $request): void
    {
        $json = json_decode(json_encode($answer, JSON_THROW_ON_ERROR));
        $keys = array_keys(get_object_vars($json));
        $this->assertSame(1, $json->v);
        if (! $json->ok) {
            $this->assertSame(['v', 'verb', 'request_id', 'ok', 'refusal', 'detail'], $keys);
            $this->assertContains($json->refusal, ['writes_disabled', 'not_in_tenant', 'before_changed', 'invalid_arguments', 'target_not_found',
                'target_ambiguous', 'transcript_mismatch', 'upstream_unavailable', 'role_mismatch', 'undo_not_available']);
            $this->assertIsString($json->detail);
            $this->assertLessThanOrEqual(300, mb_strlen($json->detail));

            return;
        }
        $this->assertSame(['v', 'verb', 'request_id', 'ok', 'outcome', 'before', 'after', 'cache', 'plan'], $keys);
        $this->assertSame([$request['verb'], $request['request_id']], [$json->verb, $json->request_id]);
        $this->assertContains($json->outcome, $request['dry_run'] ? ['planned', 'noop'] : ['verified', 'noop', 'verification_failed']);
        $this->assertIsObject($json->before);
        $this->assertIsObject($json->plan);
        $this->assertSame(['contexts', 'stale_entries'], array_keys(get_object_vars($json->cache)));
        $this->assertIsArray($json->cache->contexts);
        if (! $request['dry_run'] && $json->outcome !== 'verification_failed') {
            $this->assertIsObject($json->after);
            $this->assertSame(0, $json->cache->stale_entries);
        }
    }

    private function assertRefused(string $code, array $answer): void
    {
        $this->assertSame([false, $code], [$answer['ok'], $answer['refusal'] ?? null], json_encode($answer));
    }

    private function didTarget(): string
    {
        $xml = DB::table('v_dialplans')->where('dialplan_uuid', self::DID_DIALPLAN)->value('dialplan_xml');

        return preg_match('/application="transfer" data="(\S+) XML/', $xml, $match) ? $match[1] : $xml;
    }

    private function cacheDialplan(string $name, string $uuid): void
    {
        file_put_contents($this->work . '/cache/dialplan.' . $name, DB::table('v_dialplans')->where('dialplan_uuid', $uuid)->value('dialplan_xml'));
    }

    private function fusionCache(?string $type, ?string $location): void
    {
        (new ReflectionProperty(FusionCache::class, 'cacheType'))->setValue(null, $type);
        (new ReflectionProperty(FusionCache::class, 'cacheLocation'))->setValue(null, $location);
    }

    private function throttle(bool $free): void
    {
        $limiter = new class($free) {
            public function __construct(private bool $free) {}

            public function allow(int $jobs): self
            {
                return $this;
            }

            public function every(int $seconds): self
            {
                return $this;
            }

            public function then(callable $work, callable $busy): void
            {
                $this->free ? $work() : $busy();
            }
        };
        Redis::swap(new class($limiter) {
            public function __construct(private object $limiter) {}

            public function throttle(string $name): object
            {
                return $this->limiter;
            }
        });
    }

    /** Every file this test can see, with its content. */
    private function files(): array
    {
        $files = [];
        foreach (File::allFiles($this->work, true) as $file) {
            $files[$file->getPathname()] = $file->getContents();
        }
        foreach (['recordings', 'voicemail'] as $disk) {
            foreach (Storage::disk($disk)->allFiles() as $file) {
                $files[$disk . ':' . $file] = Storage::disk($disk)->get($file);
            }
        }
        ksort($files);

        return $files;
    }

    /** @param int $calls 0 = any speech call fails the test */
    private function speech(?string $heard, int $calls = 1): void
    {
        $this->app->bind(OpenAIService::class, fn () => new class($heard, $calls) extends OpenAIService {
            public function __construct(private ?string $heard, private int $calls) {}

            public function textToSpeech($model = '', $input = '', $voice = 'alloy', $response_format = 'wav', $speed = '1.0')
            {
                \PHPUnit\Framework\Assert::assertGreaterThan(0, $this->calls, 'A dry run called the speech service.');

                return $model === 'gpt-4o-mini-tts' ? 'RIFF' . $input : throw new \RuntimeException('Wrong model.');
            }

            public function transcribeAudio($filePath, $model = 'whisper-1', $language = null)
            {
                return $this->heard === null || ! is_file($filePath) ? null : ['message' => $this->heard];
            }
        });
    }

    private function schema(): void
    {
        $tables = [
            'v_domains' => 'domain_uuid domain_name',
            'v_domain_settings' => 'domain_setting_uuid domain_uuid domain_setting_subcategory domain_setting_value domain_setting_enabled',
            'v_default_settings' => 'default_setting_uuid default_setting_category default_setting_subcategory default_setting_value default_setting_enabled',
            'v_destinations' => 'destination_uuid domain_uuid dialplan_uuid fax_uuid destination_type destination_number destination_prefix '
                . 'destination_trunk_prefix destination_area_code destination_number_regex destination_actions destination_conditions '
                . 'destination_context destination_app destination_data destination_enabled destination_description update_date update_user',
            'v_dialplans' => 'dialplan_uuid domain_uuid app_uuid dialplan_name dialplan_number dialplan_context dialplan_xml dialplan_enabled '
                . 'dialplan_description update_date update_user',
            'v_dialplan_details' => 'dialplan_detail_uuid domain_uuid dialplan_uuid dialplan_detail_tag dialplan_detail_type dialplan_detail_data '
                . 'dialplan_detail_break dialplan_detail_inline dialplan_detail_group dialplan_detail_order dialplan_detail_enabled '
                . 'insert_date insert_user update_date update_user',
            'v_extensions' => 'extension_uuid domain_uuid extension number_alias user_context effective_caller_id_name enabled password '
                . 'forward_all_enabled forward_all_destination',
            'extension_advanced_settings' => 'extension_uuid suspended',
            'v_voicemails' => 'voicemail_uuid domain_uuid voicemail_id voicemail_password voicemail_enabled voicemail_mail_to greeting_id',
            'v_voicemail_greetings' => 'voicemail_greeting_uuid domain_uuid voicemail_id greeting_id greeting_name greeting_filename greeting_description',
            'v_recordings' => 'recording_uuid domain_uuid recording_filename recording_name recording_description insert_date insert_user',
            'v_devices' => 'device_uuid domain_uuid device_address',
            'v_device_lines' => 'device_line_uuid device_uuid domain_uuid line_number user_id auth_id password external_line enabled update_date update_user',
            'v_ring_groups' => 'ring_group_uuid domain_uuid ring_group_extension ring_group_enabled',
            'v_ivr_menus' => 'ivr_menu_uuid domain_uuid ivr_menu_extension ivr_menu_enabled ivr_menu_greet_long ivr_menu_greet_short',
            'v_call_center_queues' => 'call_center_queue_uuid domain_uuid queue_extension',
            'v_fax' => 'fax_uuid domain_uuid fax_extension',
            'v_call_flows' => 'call_flow_uuid domain_uuid call_flow_extension call_flow_enabled',
            'dynamic_routes' => 'dynamic_route_uuid domain_uuid extension enabled',
            'v_conferences' => 'conference_uuid domain_uuid conference_extension conference_enabled',
            'v_conference_centers' => 'conference_center_uuid domain_uuid conference_center_extension conference_center_enabled',
            'ai_agents' => 'ai_agent_uuid domain_uuid extension enabled provisioning_status',
            'business_hours' => 'uuid domain_uuid dialplan_uuid name extension timezone context description enabled after_hours_action '
                . 'after_hours_target_type after_hours_target_id created_at updated_at',
            'business_hour_periods' => 'uuid business_hour_uuid day_of_week start_time end_time action target_type target_id created_at updated_at',
            'business_hour_holidays' => 'uuid business_hour_uuid',
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                foreach (explode(' ', $columns) as $column) {
                    $table->string($column)->nullable();
                }
            });
        }
    }

    private function seedTenant(): void
    {
        $domain = ['domain_uuid' => self::DOMAIN];
        DB::table('v_domains')->insert($domain + ['domain_name' => self::NAME]);
        foreach (['method' => 'file', 'location' => $this->work . '/cache'] as $name => $value) {
            DB::table('v_default_settings')->insert(['default_setting_category' => 'cache', 'default_setting_subcategory' => $name,
                'default_setting_value' => $value, 'default_setting_enabled' => 1]);
        }
        DB::table('v_default_settings')->insert(['default_setting_category' => 'dialplan', 'default_setting_subcategory' => 'destination',
            'default_setting_value' => '${fspbx_inbound_did}', 'default_setting_enabled' => 'true']);

        foreach (['1001' => 'true', '1002' => 'true', '1003' => 'true', '1004' => 'false', '7000' => 'true'] as $extension => $enabled) {
            DB::table('v_extensions')->insert($domain + ['extension_uuid' => 'extension-' . $extension, 'extension' => $extension,
                'user_context' => self::NAME, 'enabled' => $enabled, 'password' => 'sip-secret']);
        }
        DB::table('v_ring_groups')->insert($domain + ['ring_group_uuid' => 'group-7000', 'ring_group_extension' => '7000', 'ring_group_enabled' => 'true']);
        DB::table('v_ivr_menus')->insert($domain + ['ivr_menu_uuid' => self::IVR, 'ivr_menu_extension' => '9150', 'ivr_menu_enabled' => 'true',
            'ivr_menu_greet_long' => 'old.wav']);
        foreach (['1001' => 'box-1001', '3101' => self::BOX] as $box => $uuid) {
            DB::table('v_voicemails')->insert($domain + ['voicemail_uuid' => $uuid, 'voicemail_id' => $box, 'voicemail_password' => '4321', 'voicemail_enabled' => 'true']);
        }

        $xml = fn (string $uuid) => '<extension name="+16135550100" continue="false" uuid="' . $uuid . '">'
            . '<condition field="destination_number" expression="^\+?16135550100$">'
            . '<action application="set" data="domain_name=' . self::NAME . '" inline="true"/>'
            . '<action application="transfer" data="1001 XML ' . self::NAME . '"/></condition></extension>';
        foreach ([[self::DOMAIN, '+16135550100', self::DID_DIALPLAN], [self::OTHER, '+16135550199', 'dialplan-other']] as [$owner, $number, $dialplan]) {
            DB::table('v_destinations')->insert(['destination_uuid' => 'did-' . $number, 'domain_uuid' => $owner, 'dialplan_uuid' => $dialplan,
                'destination_type' => 'inbound', 'destination_number' => $number, 'destination_context' => 'public', 'destination_enabled' => 'true',
                'destination_actions' => json_encode([['destination_app' => 'transfer', 'destination_data' => '1001 XML ' . self::NAME]]),
                'destination_app' => 'transfer', 'destination_data' => '1001 XML ' . self::NAME]);
            DB::table('v_dialplans')->insert(['dialplan_uuid' => $dialplan, 'domain_uuid' => $owner, 'dialplan_name' => $number,
                'dialplan_number' => $number, 'dialplan_context' => 'public', 'dialplan_enabled' => 'true', 'dialplan_xml' => $xml($dialplan)]);
        }

        DB::table('v_devices')->insert($domain + ['device_uuid' => 'device-1', 'device_address' => '00005e0053af']);
        foreach ([1 => '1001', 2 => '1004'] as $line => $extension) {
            DB::table('v_device_lines')->insert($domain + ['device_line_uuid' => 'line-' . $line, 'device_uuid' => 'device-1', 'line_number' => $line,
                'user_id' => $extension, 'auth_id' => $extension, 'password' => 'sip-secret', 'enabled' => 'true']);
        }

        DB::table('business_hours')->insert($domain + ['uuid' => self::HOURS, 'dialplan_uuid' => self::HOURS_DIALPLAN, 'name' => 'Main',
            'extension' => '9200', 'timezone' => 'America/Toronto', 'context' => self::NAME, 'enabled' => 1, 'after_hours_action' => 'hangup']);
        DB::table('business_hour_periods')->insert(['uuid' => 'period-1', 'business_hour_uuid' => self::HOURS, 'day_of_week' => 2,
            'start_time' => '09:00:00', 'end_time' => '17:00:00', 'action' => 'extensions', 'target_type' => \App\Models\Extensions::class, 'target_id' => 'extension-1001']);
        DB::table('v_dialplans')->insert($domain + ['dialplan_uuid' => self::HOURS_DIALPLAN, 'dialplan_name' => 'Main', 'dialplan_number' => '9200',
            'dialplan_context' => self::NAME, 'dialplan_enabled' => 'true', 'dialplan_xml' => '<extension name="Main"/>']);
    }
}
