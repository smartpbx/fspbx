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

        $settings = OpusProvisioning::yealinkSettings([
            'opus_mode' => 'opus-hd',
            'yealink_codec_pcmu_priority' => '1',
            'yealink_codec_pcma_enable' => '1',
            'yealink_codec_pcma_priority' => '1',
            'yealink_codec_g729_enable' => '1',
            'yealink_codec_g729_priority' => '2',
            'yealink_codec_g726_32_enable' => '1',
            'yealink_codec_g726_32_priority' => '5',
            'yealink_codec_g723_53_enable' => '0',
            'yealink_codec_g723_53_priority' => '1',
        ]);
        $this->assertSame('1', $settings['yealink_codec_opus_priority']);
        $this->assertSame('2', $settings['yealink_codec_g722_priority']);
        $this->assertSame('3', $settings['yealink_codec_pcmu_priority']);
        $this->assertSame('1', $settings['yealink_codec_opus_enable']);
        $this->assertSame('4', $settings['yealink_codec_pcma_priority']);
        $this->assertSame('5', $settings['yealink_codec_g729_priority']);
        $this->assertSame('5', $settings['yealink_codec_g726_32_priority']);
        $this->assertSame('1', $settings['yealink_codec_g723_53_priority']);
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

    public function test_w80_smarty_template_follows_opus_mode_and_omits_para_when_blank(): void
    {
        $template = file_get_contents(resource_path('provisioning/yealink/w80/{$mac}.cfg'));
        $this->assertIsString($template);
        $this->assertStringContainsString('{else}{0}{/if}', $template);

        $blank = $this->renderW80Codec($template, []);
        $this->assertStringNotContainsString('codec.opus.para', $blank);
        $this->assertStringContainsString('account.1.codec.g722.enable = 0', $blank);
        $this->assertStringContainsString('account.1.codec.g722.priority = 0', $blank);
        $this->assertStringContainsString('account.1.codec.pcmu.enable = 0', $blank);
        $this->assertStringContainsString('account.1.codec.pcmu.priority = 0', $blank);
        $this->assertStringContainsString('account.1.codec.opus.enable = 0', $blank);
        $this->assertStringContainsString('account.1.codec.opus.priority = 0', $blank);

        $legacy = $this->renderW80Codec($template, [
            'yealink_codec_g722_enable' => '1',
            'yealink_codec_g722_priority' => '4',
            'yealink_codec_pcmu_enable' => '0',
            'yealink_codec_pcmu_priority' => '2',
            'yealink_codec_opus_enable' => '1',
            'yealink_codec_opus_priority' => '5',
        ]);
        $this->assertStringNotContainsString('codec.opus.para', $legacy);
        $this->assertStringContainsString('account.1.codec.g722.enable = 1', $legacy);
        $this->assertStringContainsString('account.1.codec.g722.priority = 4', $legacy);
        $this->assertStringContainsString('account.1.codec.pcmu.enable = 0', $legacy);
        $this->assertStringContainsString('account.1.codec.pcmu.priority = 2', $legacy);
        $this->assertStringContainsString('account.1.codec.opus.enable = 1', $legacy);
        $this->assertStringContainsString('account.1.codec.opus.priority = 5', $legacy);

        $hd = $this->renderW80Codec($template, [
            'opus_mode' => 'opus-hd',
            'yealink_codec_opus_priority' => '9',
            'yealink_codec_g722_priority' => '9',
            'yealink_codec_pcmu_priority' => '9',
        ]);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-wb', $hd);
        $this->assertStringContainsString('account.1.codec.opus.enable = 1', $hd);
        $this->assertStringContainsString('account.1.codec.opus.priority = 1', $hd);
        $this->assertStringContainsString('account.1.codec.g722.enable = 1', $hd);
        $this->assertStringContainsString('account.1.codec.g722.priority = 2', $hd);
        $this->assertStringContainsString('account.1.codec.pcmu.enable = 1', $hd);
        $this->assertStringContainsString('account.1.codec.pcmu.priority = 3', $hd);

        $low = $this->renderW80Codec($template, ['opus_mode' => 'opus-lowbw']);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-nb', $low);

        $override = $this->renderW80Codec($template, [
            'opus_mode' => 'opus-hd',
            'yealink_codec_opus_samplerate' => '2',
        ]);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-swb', $override);

        $samplerateOnly = $this->renderW80Codec($template, ['yealink_codec_opus_samplerate' => 'opus-fb']);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-fb', $samplerateOnly);
        $this->assertStringContainsString('account.1.codec.opus.enable = 0', $samplerateOnly);
        $this->assertStringContainsString('account.1.codec.opus.priority = 0', $samplerateOnly);

        $invalid = $this->renderW80Codec($template, ['yealink_codec_opus_samplerate' => '<script>']);
        $this->assertStringNotContainsString('codec.opus.para', $invalid);
        $this->assertStringNotContainsString('<script>', $invalid);

        $invalidWithMode = $this->renderW80Codec($template, [
            'opus_mode' => 'opus-lowbw',
            'yealink_codec_opus_samplerate' => 'not-a-band',
        ]);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-nb', $invalidWithMode);

        $spaced = $this->renderW80Codec($template, [
            'opus_mode' => ' OPUS-HD ',
            'yealink_codec_g729_enable' => '1',
            'yealink_codec_g729_priority' => '1',
            'yealink_codec_pcma_enable' => '1',
            'yealink_codec_pcma_priority' => '3',
            'yealink_codec_g726_32_enable' => '1',
            'yealink_codec_g726_32_priority' => '5',
        ]);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-wb', $spaced);
        $this->assertStringContainsString('account.1.codec.opus.priority = 1', $spaced);
        $this->assertStringContainsString('account.1.codec.g722.priority = 2', $spaced);
        $this->assertStringContainsString('account.1.codec.pcmu.priority = 3', $spaced);
        $this->assertStringContainsString('account.1.codec.g729.priority = 4', $spaced);
        $this->assertStringContainsString('account.1.codec.pcma.priority = 6', $spaced);
        $this->assertStringContainsString('account.1.codec.g726_32.priority = 5', $spaced);

        $band = $this->renderW80Codec($template, ['yealink_codec_opus_samplerate' => ' OPUS-WB ']);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-wb', $band);
        $this->assertStringContainsString('account.1.codec.opus.priority = 0', $band);

        $kept = $this->renderW80Codec($template, [
            'yealink_codec_g729_enable' => '1',
            'yealink_codec_g729_priority' => '1',
        ]);
        $this->assertStringContainsString('account.1.codec.g729.priority = 1', $kept);
        $this->assertStringNotContainsString('codec.opus.para', $kept);
    }

    public function test_ax83h_and_w611w_normalize_opus_mode(): void
    {
        $ax83h = file_get_contents(resource_path('provisioning/yealink/ax83h/{$mac}.cfg'));
        $this->assertIsString($ax83h);
        $start = strpos($ax83h, '##                                    Codec');
        $end = strpos($ax83h, '#                      Account Register');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $scope = [
            'opus_mode' => ' OPUS-LOWBW ',
            'yealink_codec_pcma_enable' => '1',
            'yealink_codec_pcma_priority' => '1',
            'row' => ['line_number' => '1'],
        ];
        $rendered = $this->renderSmarty(substr($ax83h, $start, $end - $start), $scope);
        $this->assertStringContainsString('account.1.codec.opus.para = opus-nb', $rendered);
        $this->assertStringContainsString('account.1.codec.opus.priority = 1', $rendered);
        $this->assertStringContainsString('account.1.codec.g722.priority = 2', $rendered);
        $this->assertStringContainsString('account.1.codec.pcmu.priority = 3', $rendered);
        $this->assertStringContainsString('account.1.codec.pcma.priority = 4', $rendered);

        $blankScope = ['row' => ['line_number' => '1']];
        $blank = $this->renderSmarty(substr($ax83h, $start, $end - $start), $blankScope);
        $this->assertStringContainsString('account.1.codec.opus.para = 106', $blank);
        $this->assertStringContainsString('account.1.codec.opus.priority = 0', $blank);

        $w611w = file_get_contents(resource_path('provisioning/fanvil/w611w/{$mac}.xml'));
        $this->assertIsString($w611w);
        $rateStart = strpos($w611w, '{if isset($opus_mode)}{assign var="opus_mode_norm"');
        $rateEnd = strpos($w611w, '</OpusSampleRate>');
        $this->assertNotFalse($rateStart);
        $this->assertNotFalse($rateEnd);
        $hdScope = ['opus_mode' => ' OPUS-HD '];
        $hdRate = $this->renderSmarty(substr($w611w, $rateStart, $rateEnd - $rateStart), $hdScope);
        $this->assertStringContainsString('>1', $hdRate);
        $this->assertSame('opus-hd', $hdScope['opus_mode_norm']);

        preg_match('/<AudioCodecSets>.*<\\/AudioCodecSets>/', $w611w, $audio);
        $this->assertNotEmpty($audio);
        $audioOut = $this->renderSmarty($audio[0], $hdScope);
        $this->assertStringContainsString('>OPUS,G722,PCMU,PCMA,G729,iLBC<', $audioOut);

        $blankW611 = [];
        $blankRate = $this->renderSmarty(substr($w611w, $rateStart, $rateEnd - $rateStart), $blankW611);
        $this->assertStringContainsString('>0', $blankRate);
    }

    private function renderW80Codec(string $template, array $vars): string
    {
        $start = strpos($template, "##                                   Codec");
        $end = strpos($template, "##                                   NAT Settings");
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $this->assertGreaterThan($start, $end);

        $scope = $vars + ['row' => ['line_number' => '1']];

        return $this->renderSmarty(substr($template, $start, $end - $start), $scope);
    }

    private function renderSmarty(string $template, array &$vars): string
    {
        $out = '';
        $length = strlen($template);
        $i = 0;
        while ($i < $length) {
            if ($template[$i] !== '{') {
                $out .= $template[$i];
                $i++;
                continue;
            }

            $tagEnd = $this->smartyTagEnd($template, $i);
            $tag = substr($template, $i + 1, $tagEnd - $i - 1);
            $trim = ltrim($tag);
            if (str_starts_with($trim, 'assign ')) {
                $this->smartyAssign($trim, $vars);
                $i = $tagEnd + 1;
                continue;
            }
            if (preg_match('/^if\s+(.+)$/s', $trim, $matches) === 1) {
                $blockEnd = $this->smartyBlockEnd($template, $tagEnd + 1);
                $body = substr($template, $tagEnd + 1, $blockEnd - ($tagEnd + 1));
                $out .= $this->renderSmartyIf($matches[1], $body, $vars);
                $i = $blockEnd + strlen('{/if}');
                continue;
            }

            if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)(?:\.([A-Za-z_][A-Za-z0-9_]*))?$/', trim($tag), $matches) === 1) {
                $value = $vars[$matches[1]] ?? '';
                if (isset($matches[2]) && is_array($value)) {
                    $value = $value[$matches[2]] ?? '';
                }
                $out .= is_scalar($value) ? (string) $value : '';
                $i = $tagEnd + 1;
                continue;
            }

            if (preg_match('/^\d+$/', trim($tag)) === 1) {
                $out .= trim($tag);
                $i = $tagEnd + 1;
                continue;
            }

            $out .= substr($template, $i, $tagEnd - $i + 1);
            $i = $tagEnd + 1;
        }

        return $out;
    }

    private function renderSmartyIf(string $condition, string $body, array &$vars): string
    {
        $branches = [];
        $buffer = '';
        $depth = 0;
        $current = $condition;
        $length = strlen($body);
        $i = 0;
        while ($i < $length) {
            if ($body[$i] !== '{') {
                $buffer .= $body[$i];
                $i++;
                continue;
            }

            $tagEnd = $this->smartyTagEnd($body, $i);
            $trim = ltrim(substr($body, $i + 1, $tagEnd - $i - 1));
            if ($depth === 0 && preg_match('/^elseif\s+(.+)$/s', $trim, $matches) === 1) {
                $branches[] = [$current, $buffer];
                $buffer = '';
                $current = $matches[1];
                $i = $tagEnd + 1;
                continue;
            }
            if ($depth === 0 && ($trim === 'else' || str_starts_with($trim, 'else '))) {
                $branches[] = [$current, $buffer];
                $buffer = '';
                $current = null;
                $i = $tagEnd + 1;
                continue;
            }
            if (preg_match('/^if(\s|\()/', $trim) === 1) {
                $depth++;
            } elseif (str_starts_with($trim, '/if')) {
                $depth--;
            }
            $buffer .= substr($body, $i, $tagEnd - $i + 1);
            $i = $tagEnd + 1;
        }
        $branches[] = [$current, $buffer];

        foreach ($branches as [$branchCondition, $text]) {
            if ($branchCondition === null || $this->smartyCondition($branchCondition, $vars)) {
                return $this->renderSmarty($text, $vars);
            }
        }

        return '';
    }

    private function smartyBlockEnd(string $template, int $offset): int
    {
        $depth = 1;
        $length = strlen($template);
        $i = $offset;
        while ($i < $length) {
            $open = strpos($template, '{', $i);
            $this->assertNotFalse($open);
            $tagEnd = $this->smartyTagEnd($template, $open);
            $trim = ltrim(substr($template, $open + 1, $tagEnd - $open - 1));
            if (preg_match('/^if(\s|\()/', $trim) === 1) {
                $depth++;
            } elseif (str_starts_with($trim, '/if')) {
                $depth--;
                if ($depth === 0) {
                    return $open;
                }
            }
            $i = $tagEnd + 1;
        }

        $this->fail('Unclosed Smarty if in W80 template');
    }

    private function smartyTagEnd(string $template, int $open): int
    {
        $quote = null;
        $length = strlen($template);
        for ($i = $open + 1; $i < $length; $i++) {
            $character = $template[$i];
            if ($quote !== null) {
                if ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === '"' || $character === "'") {
                $quote = $character;
                continue;
            }
            if ($character === '}') {
                return $i;
            }
        }

        $this->fail('Unclosed Smarty tag in W80 template');
    }

    private function smartyCondition(string $expression, array $vars): bool
    {
        $index = 0;
        $value = $this->smartyParseOr($expression, $vars, $index);
        $this->skipSmartySpace($expression, $index);
        $this->assertSame(strlen($expression), $index, 'Unparsed Smarty condition: '.substr($expression, $index));

        return $value;
    }

    private function smartyParseOr(string $expression, array $vars, int &$index): bool
    {
        $left = $this->smartyParseAnd($expression, $vars, $index);
        while ($this->consumeSmarty($expression, $index, '||')) {
            $right = $this->smartyParseAnd($expression, $vars, $index);
            $left = $left || $right;
        }

        return $left;
    }

    private function smartyParseAnd(string $expression, array $vars, int &$index): bool
    {
        $left = $this->smartyParseComparison($expression, $vars, $index);
        while ($this->consumeSmarty($expression, $index, '&&')) {
            $right = $this->smartyParseComparison($expression, $vars, $index);
            $left = $left && $right;
        }

        return $left;
    }

    private function smartyParseComparison(string $expression, array $vars, int &$index): bool
    {
        $left = $this->smartyParsePrimary($expression, $vars, $index);
        if ($this->consumeSmarty($expression, $index, '!=')) {
            $right = $this->smartyParsePrimary($expression, $vars, $index);

            return (string) $left !== (string) $right;
        }
        if ($this->consumeSmarty($expression, $index, '==')) {
            $right = $this->smartyParsePrimary($expression, $vars, $index);

            return (string) $left === (string) $right;
        }

        return $this->smartyTruthy($left);
    }

    private function smartyParsePrimary(string $expression, array $vars, int &$index): mixed
    {
        $this->skipSmartySpace($expression, $index);
        if ($this->consumeSmarty($expression, $index, '(')) {
            $value = $this->smartyParseOr($expression, $vars, $index);
            $this->assertTrue($this->consumeSmarty($expression, $index, ')'), 'Missing ) in '.$expression);

            return $value;
        }

        if ($this->consumeSmarty($expression, $index, 'isset')) {
            $this->assertTrue($this->consumeSmarty($expression, $index, '('));
            $this->skipSmartySpace($expression, $index);
            $this->assertSame('$', $expression[$index] ?? '');
            $index++;
            $name = $this->smartyIdent($expression, $index);
            $this->assertTrue($this->consumeSmarty($expression, $index, ')'));

            return array_key_exists($name, $vars);
        }

        $this->skipSmartySpace($expression, $index);
        $character = $expression[$index] ?? '';
        if ($character === '"' || $character === "'") {
            $quote = $character;
            $index++;
            $end = strpos($expression, $quote, $index);
            $this->assertNotFalse($end);
            $value = substr($expression, $index, $end - $index);
            $index = $end + 1;

            return $value;
        }

        $this->assertSame('$', $character, 'Unexpected Smarty token in '.$expression);
        $index++;
        $name = $this->smartyIdent($expression, $index);
        if ($this->consumeSmarty($expression, $index, '.')) {
            $field = $this->smartyIdent($expression, $index);
            $value = $vars[$name] ?? null;

            return is_array($value) ? ($value[$field] ?? null) : null;
        }

        return $vars[$name] ?? null;
    }

    private function smartyIdent(string $expression, int &$index): string
    {
        $this->skipSmartySpace($expression, $index);
        if (preg_match('/[A-Za-z_][A-Za-z0-9_]*/', $expression, $matches, 0, $index) !== 1) {
            $this->fail('Expected Smarty identifier in '.$expression);
        }
        $index += strlen($matches[0]);

        return $matches[0];
    }

    private function consumeSmarty(string $expression, int &$index, string $token): bool
    {
        $this->skipSmartySpace($expression, $index);
        if (! str_starts_with(substr($expression, $index), $token)) {
            return false;
        }
        $index += strlen($token);

        return true;
    }

    private function skipSmartySpace(string $expression, int &$index): void
    {
        $length = strlen($expression);
        while ($index < $length && ctype_space($expression[$index])) {
            $index++;
        }
    }

    private function smartyAssign(string $tag, array &$vars): void
    {
        if (preg_match('/^assign\s+var="([A-Za-z_][A-Za-z0-9_]*)"\s+value=""$/', $tag, $matches) === 1) {
            $vars[$matches[1]] = '';

            return;
        }

        if (preg_match('/^assign\s+var="([A-Za-z_][A-Za-z0-9_]*)"\s+value=\$([A-Za-z_][A-Za-z0-9_]*)\|regex_replace:"\/\^\\\\s\+\|\\\\s\+\$\/":""\|lower$/', $tag, $matches) === 1) {
            $vars[$matches[1]] = strtolower(trim((string) ($vars[$matches[2]] ?? '')));

            return;
        }

        $this->fail('Unsupported Smarty assign: '.$tag);
    }

    private function smartyTruthy(mixed $value): bool
    {
        return $value !== null && $value !== false && $value !== '' && $value !== 0 && $value !== '0';
    }
}
