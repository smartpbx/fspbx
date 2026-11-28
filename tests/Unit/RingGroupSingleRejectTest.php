<?php

namespace Tests\Unit;

use App\Http\Requests\Api\V1\StoreRingGroupRequest as ApiStoreRingGroupRequest;
use App\Http\Requests\Api\V1\UpdateRingGroupRequest as ApiUpdateRingGroupRequest;
use App\Http\Requests\StoreRingGroupRequest;
use App\Http\Requests\UpdateRingGroupRequest;
use App\Models\RingGroups;
use App\Services\RingGroupService;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class RingGroupSingleRejectTest extends TestCase
{
    /** @dataProvider configuredValues */
    public function test_configured_value_renders_before_the_ring_group_lua_action(string $value): void
    {
        $xml = $this->renderDialplan($value);
        $setting = '<action application="set" data="ring_group_fail_on_single_reject='.$value.'"/>';

        $this->assertStringContainsString($setting, $xml);
        $this->assertLessThan(
            strpos($xml, '<action application="lua" data="app.lua ring_groups"/>'),
            strpos($xml, $setting),
        );
    }

    public function test_off_and_existing_ring_groups_render_no_single_reject_action(): void
    {
        $this->assertStringNotContainsString('ring_group_fail_on_single_reject=', $this->renderDialplan(null));
        $this->assertStringNotContainsString('ring_group_fail_on_single_reject=', $this->renderDialplan(''));
    }

    /** @dataProvider unsupportedStrategies */
    public function test_non_simultaneous_strategies_render_no_single_reject_action(string $strategy): void
    {
        $this->assertStringNotContainsString(
            'ring_group_fail_on_single_reject=',
            $this->renderDialplan('USER_BUSY,CALL_REJECTED', $strategy),
        );
    }

    /** @dataProvider configuredValues */
    public function test_all_ring_group_write_apis_accept_only_supported_values(string $value): void
    {
        foreach ($this->requestClasses() as $requestClass) {
            $request = new $requestClass();
            $rules = $request->rules()['ring_group_fail_on_single_reject'];

            $this->assertTrue(
                Validator::make(['ring_group_fail_on_single_reject' => $value], [
                    'ring_group_fail_on_single_reject' => $rules,
                ])->passes(),
                $requestClass,
            );
            $this->assertTrue(
                Validator::make(['ring_group_fail_on_single_reject' => null], [
                    'ring_group_fail_on_single_reject' => $rules,
                ])->passes(),
                $requestClass,
            );
            foreach (['CALL_REJECTED', 'true', true] as $invalidValue) {
                $this->assertFalse(
                    Validator::make(['ring_group_fail_on_single_reject' => $invalidValue], [
                        'ring_group_fail_on_single_reject' => $rules,
                    ])->passes(),
                    $requestClass.' accepted '.var_export($invalidValue, true),
                );
            }
        }
    }

    public function test_lua_scopes_the_freeswitch_variable_to_the_simultaneous_bridge(): void
    {
        $lua = file_get_contents(resource_path('freeswitch_scripts/app/ring_groups/index.lua'));
        $read = 'session:getVariable("ring_group_fail_on_single_reject")';
        $unset = 'session:execute("unset", "ring_group_fail_on_single_reject")';
        $bridge = '"{ignore_early_media=true,fail_on_single_reject=\'"..ring_group_fail_on_single_reject.."\'}"';

        $this->assertStringContainsString($read, $lua);
        $this->assertStringContainsString($unset, $lua);
        $this->assertStringContainsString($bridge, $lua);
        $this->assertLessThan(strpos($lua, $unset), strpos($lua, $read));
        $this->assertLessThan(strpos($lua, $bridge), strpos($lua, $unset));
    }

    /** @dataProvider storedValues */
    public function test_ring_group_update_payload_preserves_the_setting_for_mass_assignment(?string $value): void
    {
        $updateData = (new RingGroupService())->buildUpdateData([
            'ring_group_strategy' => 'simultaneous',
            'ring_group_fail_on_single_reject' => $value,
            'members' => [],
        ], 'example.test');

        $ringGroup = new RingGroups();
        $ringGroup->fill($updateData);

        $this->assertArrayHasKey('ring_group_fail_on_single_reject', $updateData);
        $this->assertSame($value, $ringGroup->ring_group_fail_on_single_reject);
    }

    public static function configuredValues(): array
    {
        return [
            'busy' => ['USER_BUSY'],
            'busy and rejected' => ['USER_BUSY,CALL_REJECTED'],
        ];
    }

    public static function storedValues(): array
    {
        return [
            ...self::configuredValues(),
            'off' => [null],
        ];
    }

    public static function unsupportedStrategies(): array
    {
        return [
            'enterprise' => ['enterprise'],
            'sequence' => ['sequence'],
            'random' => ['random'],
            'rollover' => ['rollover'],
        ];
    }

    /** @return array<int, class-string> */
    private function requestClasses(): array
    {
        return [
            StoreRingGroupRequest::class,
            UpdateRingGroupRequest::class,
            ApiStoreRingGroupRequest::class,
            ApiUpdateRingGroupRequest::class,
        ];
    }

    private function renderDialplan(?string $value, string $strategy = 'simultaneous'): string
    {
        return Blade::render(
            file_get_contents(resource_path('views/layouts/xml/ring-group-dial-plan-template.blade.php')),
            [
                'ring_group' => (object) [
                    'ring_group_name' => 'Sales',
                    'dialplan_uuid' => '11111111-1111-4111-8111-111111111111',
                    'ring_group_extension' => '9000',
                    'ring_group_uuid' => '22222222-2222-4222-8222-222222222222',
                    'ring_group_strategy' => $strategy,
                    'ring_group_fail_on_single_reject' => $value,
                ],
            ],
        );
    }
}
