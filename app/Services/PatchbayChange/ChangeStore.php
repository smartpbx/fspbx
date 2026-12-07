<?php

namespace App\Services\PatchbayChange;

/** One 0600 JSON file per request id: the backup for undo, and the proof that the id was used. */
class ChangeStore
{
    /** Request ids become file names. No slash, so always a file in the store. Same rule as pbx-diag. */
    public const ID = '/^[A-Za-z0-9_.:-]{1,128}$/D';

    public function get(string $id): ?array
    {
        // A dry run reads here too, so this must not create the directory.
        $path = $this->path($id, false);
        clearstatcache(true, $path);

        return is_file($path) ? json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR) : null;
    }

    public function put(string $id, array $record): void
    {
        $path = $this->path($id);
        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $mask = umask(0077);
        try {
            $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $handle = fopen($temp, 'xb');
            if ($handle === false || fwrite($handle, $json) !== strlen($json) || ! fsync($handle)
                || ! fclose($handle) || ! rename($temp, $path)) {
                throw new \RuntimeException('Backup file not written.');
            }
        } finally {
            umask($mask);
        }
    }

    public function forget(string $id): void
    {
        @unlink($this->path($id));
    }

    /** One change at a time on this node. */
    public function exclusively(callable $work): mixed
    {
        $handle = fopen($this->directory() . '/.lock', 'cb');
        for ($try = 0; ! flock($handle, LOCK_EX | LOCK_NB); $try++) {
            if ($try >= 20) {
                fclose($handle);
                throw Refusal::unavailable('Another change is running on this node. Nothing changed.');
            }
            usleep(250000);
        }
        try {
            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function path(string $id, bool $create = true): string
    {
        return ($create ? $this->directory() : config('patchbay.change_store')) . '/' . Input::match($id, self::ID, 'request_id') . '.json';
    }

    private function directory(): string
    {
        $directory = (string) config('patchbay.change_store');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Backup directory missing.');
        }

        return $directory;
    }
}
