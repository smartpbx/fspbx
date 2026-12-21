<?php

namespace Tests\Unit;

use App\Services\FreeSwitch\OpusConfigPatcher;
use App\Services\Provisioning\OpusProvisioning;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class OpusProvisioningTest extends TestCase
{
    public function test_blank_mode_keeps_today_codec_lists_and_payload_type(): void
    {
        $fanvil = OpusProvisioning::fanvil(
            [],
            'OPUS,PCMU,PCMA,G722',
            'OPUS,PCMU,PCMA,G722'
        );

        $this->assertNull($fanvil['sample_rate']);
        $this->assertSame('OPUS,PCMU,PCMA,G722', $fanvil['audio_codec_sets']);
        $this->assertSame('OPUS,PCMU,PCMA,G722', $fanvil['voice_codec_map']);
        $this->assertSame([], OpusProvisioning::yealinkSettings([]));
        $this->assertSame('106', OpusProvisioning::yealinkPara([]));
        $this->assertSame('106', OpusProvisioning::yealinkPara(['yealink_codec_opus_pt' => 'opus-wb']));
    }

    public function test_named_modes_set_bandwidth_and_codec_order(): void
    {
        $low = OpusProvisioning::fanvil(
            ['opus_mode' => 'opus-lowbw'],
            'OPUS,PCMU,PCMA,G726-32,G729,G722',
            'OPUS,PCMU,PCMA,G722'
        );
        $hd = OpusProvisioning::fanvil(
            ['opus_mode' => ' OPUS-HD '],
            'G722,PCMU,PCMA,G729,opus,iLBC',
            'G722,PCMU,PCMA,G729,opus,iLBC'
        );

        $this->assertSame('0', $low['sample_rate']);
        $this->assertSame('OPUS,G722,PCMU,PCMA,G726-32,G729', $low['audio_codec_sets']);
        $this->assertSame('1', $hd['sample_rate']);
        $this->assertSame('OPUS,G722,PCMU,PCMA,G729,iLBC', $hd['voice_codec_map']);
        $this->assertSame('opus-nb', OpusProvisioning::yealinkPara(['opus_mode' => 'opus-lowbw']));
        $this->assertSame('opus-wb', OpusProvisioning::yealinkPara(['opus_mode' => 'opus-hd']));

        $settings = OpusProvisioning::yealinkSettings(['opus_mode' => 'opus-hd', 'yealink_codec_pcmu_priority' => '1']);
        $this->assertSame('1', $settings['yealink_codec_opus_priority']);
        $this->assertSame('2', $settings['yealink_codec_g722_priority']);
        $this->assertSame('3', $settings['yealink_codec_pcmu_priority']);
        $this->assertSame('1', $settings['yealink_codec_opus_enable']);
    }

    public function test_explicit_overrides_win_and_invalid_values_are_ignored(): void
    {
        $fanvil = OpusProvisioning::fanvil(
            [
                'opus_mode' => 'opus-hd',
                'fanvil_opus_sample_rate' => '0',
                'fanvil_audio_codec_sets' => 'PCMU,OPUS',
                'fanvil_voice_codec_map' => 'OPUS,<script>',
            ],
            'OPUS,PCMU,G722',
            'OPUS,PCMU,G722'
        );

        $this->assertSame('0', $fanvil['sample_rate']);
        $this->assertSame('PCMU,OPUS', $fanvil['audio_codec_sets']);
        $this->assertSame('OPUS,G722,PCMU', $fanvil['voice_codec_map']);
        $this->assertSame('opus-swb', OpusProvisioning::yealinkPara([
            'opus_mode' => 'opus-hd',
            'yealink_codec_opus_samplerate' => '2',
        ]));
        $this->assertSame('opus-wb', OpusProvisioning::yealinkPara([
            'yealink_codec_opus_samplerate' => 'not-a-band',
            'opus_mode' => 'opus-hd',
        ]));
        $this->assertNull(OpusProvisioning::mode(['opus_mode' => 'wide']));
    }

    public function test_fanvil_and_yealink_templates_render_both_modes(): void
    {
        $line = ['line_number' => 1, 'auth_id' => '101', 'display_name' => 'Test', 'password' => 'secret'];
        $safeSettings = [
            'yealink_srtp_encryption' => '0',
            'yealink_session_timer' => '0',
            'yealink_missed_calllog' => '1',
            'yealink_transfer_via_new_linekey' => '1',
        ];
        $base = [
            'flavor' => 'mac.cfg',
            'lines' => [$line],
            'main_keys' => [],
            'expansion_keys' => [],
            'side_keys' => [],
            'domain_name' => 'example.test',
        ];

        $fanvil = file_get_contents(resource_path('provisioning/fanvil/XU Series/template.blade.php'));
        $yealink = file_get_contents(resource_path('provisioning/yealink/T4/template.blade.php'));

        $unchangedFanvil = Blade::render($fanvil, $base + ['settings' => $safeSettings]);
        $this->assertStringNotContainsString('<OpusSampleRate>', $unchangedFanvil);
        $this->assertStringContainsString('<AudioCodecSets>OPUS,PCMU,PCMA,G726-16,G726-24,G726-32,G726-40,G729,G723,iLBC,G722</AudioCodecSets>', $unchangedFanvil);
        $this->assertStringContainsString('<VoiceCodecMap>OPUS,PCMU,PCMA,G726-32,G729,G723,iLBC,G722</VoiceCodecMap>', $unchangedFanvil);

        $hdFanvil = Blade::render($fanvil, $base + ['settings' => $safeSettings + ['opus_mode' => 'opus-hd']]);
        $this->assertStringContainsString('<OpusSampleRate>1</OpusSampleRate>', $hdFanvil);
        $this->assertStringContainsString('<VoiceCodecMap>OPUS,G722,PCMU,PCMA,G726-32,G729,G723,iLBC</VoiceCodecMap>', $hdFanvil);

        $lowFanvil = Blade::render($fanvil, $base + ['settings' => $safeSettings + ['opus_mode' => 'opus-lowbw']]);
        $this->assertStringContainsString('<OpusSampleRate>0</OpusSampleRate>', $lowFanvil);

        $unchangedYealink = Blade::render($yealink, $base + ['settings' => $safeSettings]);
        $this->assertStringContainsString('account.1.codec.opus.para = 106', $unchangedYealink);

        $hdYealink = Blade::render($yealink, $base + ['settings' => $safeSettings + ['opus_mode' => 'opus-hd']]);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-wb', $hdYealink);
        $this->assertStringContainsString('account.1.codec.opus.enable = 1', $hdYealink);
        $this->assertStringContainsString('account.1.codec.opus.priority = 1', $hdYealink);
        $this->assertStringContainsString('account.1.codec.g722.priority = 2', $hdYealink);
        $this->assertStringContainsString('account.1.codec.pcmu.priority = 3', $hdYealink);

        $lowYealink = Blade::render($yealink, $base + ['settings' => $safeSettings + ['opus_mode' => 'opus-lowbw']]);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-nb', $lowYealink);
    }

    public function test_opus_conf_cap_uncomments_negotiation_and_preserves_other_comments(): void
    {
        $original = <<<'XML'
<configuration name="opus.conf">
    <settings>
        <!--<param name="bitrate-negotiation" value="1"/>-->
        <!-- Keep FEC Enabled -->
        <param name="keep-fec-enabled" value="1"/>
        <param name="maxaveragebitrate" value="0"/>
        <param name="maxplaybackrate" value="0"/>
    </settings>
</configuration>
XML;

        $patcher = new OpusConfigPatcher();
        $patched = $patcher->patchContents($original);

        $this->assertIsString($patched);
        $this->assertStringContainsString('<param name="bitrate-negotiation" value="1"/>', $patched);
        $this->assertStringNotContainsString('<!--<param name="bitrate-negotiation"', $patched);
        $this->assertStringContainsString('<!-- Keep FEC Enabled -->', $patched);
        $this->assertStringContainsString('<param name="maxaveragebitrate" value="32000"/>', $patched);
        $this->assertStringContainsString('<param name="maxplaybackrate" value="0"/>', $patched);
        $this->assertSame($patched, $patcher->patchContents($patched));

        $directory = sys_get_temp_dir().'/opus-conf-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $path = $directory.'/opus.conf.xml';
        file_put_contents($path, $original);

        $this->assertSame("updated:{$path}", $patcher->patchFile($path));
        $this->assertFileExists($path.'.fspbx-opus-cap.bak');
        $this->assertSame("unchanged:{$path}", $patcher->patchFile($path));
    }
}
