<?php

namespace App\Services\FreeSwitch;

/**
 * Sets the FreeSWITCH Opus cap used with the phone modes.
 * maxaveragebitrate=32000 and bitrate-negotiation=1: FreeSWITCH uses the lower of
 * this cap and the bitrate the phone asks for. The file is not reloaded here.
 */
class OpusConfigPatcher
{
    public const MAX_AVERAGE_BITRATE = '32000';

    public function patchContents(string $xml): ?string
    {
        if (! str_contains($xml, '<configuration') || ! str_contains($xml, 'opus.conf')) {
            return null;
        }

        $updated = $this->replaceActiveParam($xml, 'maxaveragebitrate', self::MAX_AVERAGE_BITRATE);
        if ($updated === null) {
            return null;
        }

        $updated = $this->enableBitrateNegotiation($updated);
        if ($updated === null || ! $this->isOpusConfiguration($updated)) {
            return null;
        }

        return $updated;
    }

    public function patchFile(string $path): string
    {
        if (! is_file($path)) {
            return "missing:{$path}";
        }

        $original = file_get_contents($path);
        if ($original === false) {
            return "unreadable:{$path}";
        }

        $updated = $this->patchContents($original);
        if ($updated === null) {
            return "invalid:{$path}";
        }

        if ($updated === $original) {
            return "unchanged:{$path}";
        }

        $backup = $path.'.fspbx-opus-cap.bak';
        if (! is_file($backup) && ! copy($path, $backup)) {
            return "backup-failed:{$path}";
        }

        if (file_put_contents($path, $updated) === false) {
            return "write-failed:{$path}";
        }

        return "updated:{$path}";
    }

    private function enableBitrateNegotiation(string $xml): ?string
    {
        $comment = '/<!--\s*<param\s+name=["\']bitrate-negotiation["\']\s+value=["\'][^"\']*["\']\s*\/>\s*-->/';
        $count = 0;
        $uncommented = preg_replace(
            $comment,
            '<param name="bitrate-negotiation" value="1"/>',
            $xml,
            1,
            $count
        );
        if ($count === 1 && is_string($uncommented)) {
            $xml = $uncommented;
        }

        if ($this->replaceActiveParam($xml, 'bitrate-negotiation', '1') !== null) {
            return $this->replaceActiveParam($xml, 'bitrate-negotiation', '1');
        }

        $count = 0;
        $updated = preg_replace(
            '/([ \t]*)<\/settings>/',
            "$1    <param name=\"bitrate-negotiation\" value=\"1\"/>\n$1</settings>",
            $xml,
            1,
            $count
        );

        return $count === 1 && is_string($updated) ? $updated : null;
    }

    private function replaceActiveParam(string $xml, string $name, string $value): ?string
    {
        $pattern = '/<param\s+name=["\']'.preg_quote($name, '/').'["\']\s+value=["\'][^"\']*["\']\s*\/>/';
        $parts = preg_split('/(<!--.*?-->)/s', $xml, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return null;
        }

        foreach ($parts as $index => $part) {
            if (str_starts_with($part, '<!--') || preg_match($pattern, $part) !== 1) {
                continue;
            }

            $parts[$index] = preg_replace(
                $pattern,
                '<param name="'.$name.'" value="'.$value.'"/>',
                $part,
                1
            );

            return implode('', $parts);
        }

        return null;
    }

    private function isOpusConfiguration(string $xml): bool
    {
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($document === false) {
            return false;
        }

        $bitrate = $document->xpath('//param[@name="maxaveragebitrate"]');
        $negotiation = $document->xpath('//param[@name="bitrate-negotiation"]');

        return isset($bitrate[0], $negotiation[0])
            && (string) $bitrate[0]['value'] === self::MAX_AVERAGE_BITRATE
            && (string) $negotiation[0]['value'] === '1';
    }
}
