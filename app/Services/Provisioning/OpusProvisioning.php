<?php

namespace App\Services\Provisioning;

/**
 * Per-tenant Opus modes for phone provisioning.
 *
 * opus-lowbw is Opus narrowband for poor internet. opus-hd is Opus wideband.
 * FreeSWITCH opus.conf caps the result at 32 kbps and honors the phone's lower ask.
 * A blank mode leaves the rendered codec list and sample rate as they are today.
 *
 * Fanvil OpusSampleRate 0 is the factory narrowband value (measured on an X4U
 * with the tag omitted: sprop-maxcapturerate=8000). 1 is the wideband choice
 * that follows it in the phone UI (opus-nb, then opus-wb). Confirm 1 on a bench
 * phone before a tenant is switched.
 *
 * Yealink account.X.codec.opus.para is the bandwidth name (opus-nb, opus-wb,
 * opus-swb, opus-fb). No separate Opus payload-type key is written; the old
 * yealink_codec_opus_pt value stays on para only while no mode or bandwidth is set.
 */
class OpusProvisioning
{
    public const LOW = 'opus-lowbw';

    public const HD = 'opus-hd';

    private const YEALINK_BANDS = [
        '0' => 'opus-nb',
        '1' => 'opus-wb',
        '2' => 'opus-swb',
        '3' => 'opus-fb',
        'opus-nb' => 'opus-nb',
        'opus-wb' => 'opus-wb',
        'opus-swb' => 'opus-swb',
        'opus-fb' => 'opus-fb',
    ];

    public static function mode(array $settings): ?string
    {
        $mode = strtolower(trim((string) ($settings['opus_mode'] ?? '')));

        return in_array($mode, [self::LOW, self::HD], true) ? $mode : null;
    }

    /**
     * @return array{sample_rate: ?string, audio_codec_sets: string, voice_codec_map: string}
     */
    public static function fanvil(array $settings, string $defaultAudio, string $defaultVoice): array
    {
        $mode = self::mode($settings);
        $sampleRate = self::fanvilSampleRate($settings['fanvil_opus_sample_rate'] ?? null);
        if ($sampleRate === null && $mode === self::LOW) {
            $sampleRate = '0';
        }
        if ($sampleRate === null && $mode === self::HD) {
            $sampleRate = '1';
        }

        $audio = self::codecList($settings['fanvil_audio_codec_sets'] ?? null);
        $voice = self::codecList($settings['fanvil_voice_codec_map'] ?? null);

        return [
            'sample_rate' => $sampleRate,
            'audio_codec_sets' => $audio ?? ($mode ? self::promote($defaultAudio) : $defaultAudio),
            'voice_codec_map' => $voice ?? ($mode ? self::promote($defaultVoice) : $defaultVoice),
        ];
    }

    public static function yealinkSettings(array $settings): array
    {
        if (self::mode($settings) === null) {
            return $settings;
        }

        $settings['yealink_codec_opus_enable'] = '1';
        $settings['yealink_codec_opus_priority'] = '1';
        $settings['yealink_codec_g722_enable'] = '1';
        $settings['yealink_codec_g722_priority'] = '2';
        $settings['yealink_codec_pcmu_enable'] = '1';
        $settings['yealink_codec_pcmu_priority'] = '3';

        // Yealink treats 1 as the highest enabled priority. Other enabled
        // codecs that already use 1, 2, or 3 would tie the mode order, so
        // shift those three ranks to 4, 5, and 6. Higher ranks stay put.
        foreach (['ilbc_15_2', 'iLBC', 'ilbc', 'pcma', 'g726_40', 'g726_32', 'g726_24', 'g726_16', 'g723_63', 'g723_53', 'g729'] as $codec) {
            $enableKey = 'yealink_codec_'.$codec.'_enable';
            $priorityKey = 'yealink_codec_'.$codec.'_priority';
            if (! self::enabled($settings[$enableKey] ?? null)) {
                continue;
            }
            $priority = trim((string) ($settings[$priorityKey] ?? ''));
            $shifted = ['1' => '4', '2' => '5', '3' => '6'][$priority] ?? null;
            if ($shifted !== null) {
                $settings[$priorityKey] = $shifted;
            }
        }

        return $settings;
    }

    public static function yealinkPara(array $settings): string
    {
        $band = self::yealinkBand($settings['yealink_codec_opus_samplerate'] ?? null);
        if ($band !== null) {
            return $band;
        }

        return match (self::mode($settings)) {
            self::LOW => 'opus-nb',
            self::HD => 'opus-wb',
            default => self::legacyPayloadType($settings),
        };
    }

    public static function promote(string $list): string
    {
        $wanted = ['OPUS', 'G722', 'PCMU'];
        $rest = [];
        foreach (explode(',', $list) as $part) {
            $part = trim($part);
            if ($part === '' || in_array(strtoupper($part), $wanted, true)) {
                continue;
            }
            $rest[] = $part;
        }

        return implode(',', array_merge($wanted, $rest));
    }

    private static function fanvilSampleRate(mixed $value): ?string
    {
        if (! self::filled($value)) {
            return null;
        }

        $value = trim((string) $value);

        return in_array($value, ['0', '1'], true) ? $value : null;
    }

    private static function yealinkBand(mixed $value): ?string
    {
        if (! self::filled($value)) {
            return null;
        }

        return self::YEALINK_BANDS[strtolower(trim((string) $value))] ?? null;
    }

    private static function legacyPayloadType(array $settings): string
    {
        $payloadType = $settings['yealink_codec_opus_pt'] ?? null;
        if (! self::filled($payloadType)) {
            return '106';
        }

        $payloadType = trim((string) $payloadType);
        if (preg_match('/^[0-9]{2,3}$/', $payloadType) !== 1) {
            return '106';
        }

        return $payloadType;
    }

    private static function codecList(mixed $value): ?string
    {
        if (! self::filled($value)) {
            return null;
        }

        $value = trim((string) $value);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*(?:,[A-Za-z0-9][A-Za-z0-9._+-]*)*$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private static function filled(mixed $value): bool
    {
        return $value !== null && trim((string) $value) !== '';
    }

    private static function enabled(mixed $value): bool
    {
        if (! self::filled($value)) {
            return false;
        }

        $value = strtolower(trim((string) $value));

        return ! in_array($value, ['0', 'false', 'no', 'off'], true);
    }
}
