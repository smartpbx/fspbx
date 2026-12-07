<?php

namespace App\Services\PatchbayChange\Verbs;

use App\Models\IvrMenus;
use App\Models\Recordings;
use App\Models\VoicemailGreetings;
use App\Models\Voicemails;
use App\Services\OpenAIService;
use App\Services\PatchbayChange\CacheProbe;
use App\Services\PatchbayChange\ChangeVerb;
use App\Services\PatchbayChange\Input;
use App\Services\PatchbayChange\Refusal;
use App\Services\PatchbayChange\Transcript;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;

/**
 * Records a new greeting with text to speech, checks what it says, then switches to it.
 * Same steps as GreetingsController / VoicemailController. Old recordings are never touched.
 */
final class GreetingGenerate extends ChangeVerb
{
    /** The alias. The pinned 2025-12-15 snapshot hangs. */
    private const SPEECH_MODEL = 'gpt-4o-mini-tts';
    private const TRANSCRIBE_MODEL = 'gpt-4o-mini-transcribe';

    private IvrMenus|Voicemails $target;
    private ?string $audio = null;
    private ?string $transcript = null;
    private ?string $newFile = null;

    public static function parse(array $args, bool $dryRun): array
    {
        Input::keys($args, ['target_kind', 'target_extension', 'text', 'voice'], ['expected_before'], 'args');

        return [[
            'target_kind' => Input::match($args['target_kind'], '/^(ivr|voicemail)$/D', 'target_kind'),
            'target_extension' => Input::match($args['target_extension'], '/^\d{2,10}$/D', 'target_extension'),
            'text' => trim(Input::match($args['text'], '/^(?=.*[\pL\pN])[^\x00-\x08\x0b\x0c\x0e-\x1f\x7f]{1,1000}$/Dsu', 'text')),
            'voice' => Input::match(
                $args['voice'],
                '/^(' . implode('|', array_column(app(OpenAIService::class)->getVoices(), 'value')) . ')$/D',
                'voice'
            ),
        ], self::expected($args, $dryRun)];
    }

    /** An undo sends the whole `after`, transcript included. Only the pointer can be compared. */
    public static function value(mixed $value): array
    {
        Input::keys($value, ['greeting'], ['transcript'], 'expected_before');

        return ['greeting' => Input::match($value['greeting'], '/^.{0,255}$/Du', 'expected_before.greeting')];
    }

    public function resolve(): void
    {
        $number = $this->args['target_extension'];
        // The mailbox PIN is never loaded.
        $rows = $this->ivr()
            ? $this->locked(IvrMenus::query())->where('domain_uuid', $this->ctx->domainUuid)->where('ivr_menu_extension', $number)
                ->get(['ivr_menu_uuid', 'domain_uuid', 'ivr_menu_extension', 'ivr_menu_greet_long', 'ivr_menu_greet_short'])
            : $this->locked(Voicemails::query())->where('domain_uuid', $this->ctx->domainUuid)->where('voicemail_id', $number)
                ->get(['voicemail_uuid', 'domain_uuid', 'voicemail_id', 'greeting_id']);
        if ($rows->count() > 1) {
            throw Refusal::ambiguous('More than one match for that number.');
        }
        $this->target = $rows->first()
            ?? throw Refusal::notFound('No ' . $this->args['target_kind'] . ' has that number in this tenant.');
    }

    /** The new row's key comes from the request id, so the standby node can find it too. */
    public function desired(): ?array
    {
        $greeting = $this->ivr()
            ? Recordings::query()->where('recording_uuid', $this->rowUuid())->value('recording_filename')
            : VoicemailGreetings::query()->where('voicemail_greeting_uuid', $this->rowUuid())->value('greeting_id');

        return $greeting === null ? null : ['greeting' => (string) $greeting];
    }

    public function read(): array
    {
        return ['value' => ['greeting' => $this->ivr()
            ? (string) $this->target->ivr_menu_greet_long
            : (string) $this->target->greeting_id], 'in_sync' => true];
    }

    public function snapshot(): array
    {
        return $this->read()['value'];
    }

    public function prepare(): void
    {
        // One attempt each, so the whole change fits the 120 s watchdog.
        config(['services.openai.speech_max_attempts' => 1, 'services.openai.speech_timeout' => 60]);
        $path = sys_get_temp_dir() . '/patchbay_' . bin2hex(random_bytes(8)) . '.wav';
        try {
            $openai = app(OpenAIService::class);
            $audio = (string) $openai->textToSpeech(self::SPEECH_MODEL, $this->args['text'], $this->args['voice'], 'wav', '1.0');
            if (! str_starts_with($audio, 'RIFF') || file_put_contents($path, $audio) !== strlen($audio)) {
                throw new \RuntimeException('No usable audio.');
            }
            $heard = $openai->transcribeAudio($path, self::TRANSCRIBE_MODEL)['message'] ?? null;
        } catch (\Throwable) {
            $heard = null;
        } finally {
            @unlink($path);
        }
        if (! is_string($heard)) {
            throw Refusal::unavailable('The speech service did not answer. Nothing changed.');
        }
        if (! Transcript::matches($this->args['text'], $heard)) {
            throw new Refusal('transcript_mismatch', 'The recording does not say the requested text. Nothing changed. Heard: ' . mb_substr($heard, 0, 180));
        }
        $this->audio = $audio;
        $this->transcript = $heard;
    }

    public function write(): void
    {
        $stamp = date('Ymd_His');
        $description = preg_replace('/\s+/', ' ', htmlspecialchars(strip_tags($this->args['text']), ENT_QUOTES, 'UTF-8'));

        if ($this->ivr()) {
            $file = 'ai_generated_' . $stamp . '_' . substr($this->rowUuid(), 0, 8) . '.wav';
            $this->store($file);
            $recording = new Recordings();
            $recording->recording_uuid = $this->rowUuid();
            $recording->domain_uuid = $this->ctx->domainUuid;
            $recording->fill([
                'recording_filename' => $file,
                'recording_name' => 'AI Greeting ' . $stamp,
                'recording_description' => $description,
            ])->save();
            $this->point($file);

            return;
        }

        $taken = $this->target->greetings($this->ctx->domainUuid)->pluck('greeting_id')->map(fn ($id) => (int) $id)->all();
        // A greeting file can exist without a row. It must not be overwritten either.
        for ($id = 1; in_array($id, $taken, true) || $this->exists("greeting_{$id}.wav") || $this->exists("greeting_{$id}.mp3"); $id++);
        $this->store("greeting_{$id}.wav");
        $greeting = new VoicemailGreetings();
        $greeting->voicemail_greeting_uuid = $this->rowUuid();
        $greeting->fill([
            'domain_uuid' => $this->ctx->domainUuid,
            'voicemail_id' => $this->target->voicemail_id,
            'greeting_id' => $id,
            'greeting_name' => 'AI Greeting ' . $stamp,
            'greeting_filename' => "greeting_{$id}.wav",
            'greeting_description' => $description,
        ])->save();
        $this->point((string) $id);
    }

    public function restore(array $snapshot): void
    {
        $this->point($snapshot['greeting']);
    }

    public function discard(): void
    {
        if ($this->newFile !== null) {
            $this->disk()->delete($this->newFile);
        }
    }

    public function cacheTargets(): array
    {
        if (! $this->ivr()) {
            return []; // the voicemail script reads the database on every call
        }
        $greeting = $this->read()['value']['greeting'];

        return [CacheProbe::entry('configuration:ivr.conf:' . $this->target->ivr_menu_uuid, function (string $xml) use ($greeting) {
            $cached = preg_match('/\sgreet-long="([^"]*)"/', $xml, $match) ? html_entity_decode($match[1], ENT_QUOTES) : '';

            return $greeting === '' ? $cached !== '' : ! str_ends_with($cached, $greeting);
        })];
    }

    public function filesPresent(?array $value = null): bool
    {
        $greeting = ($value ?? $this->read()['value'])['greeting'];
        if ($this->ivr()) {
            return $greeting !== '' && $this->exists($greeting);
        }

        return (int) $greeting <= 0 // -1 = system default, 0 = none
            || $this->exists("greeting_{$greeting}.wav") || $this->exists("greeting_{$greeting}.mp3");
    }

    public function extra(): array
    {
        return ['transcript' => $this->transcript];
    }

    public function plan(): array
    {
        $plan = ['characters' => mb_strlen($this->args['text']), 'voice' => $this->args['voice']];
        if ($this->ivr() && filled($this->target->ivr_menu_greet_short)) {
            $plan['short_greeting_kept'] = (string) $this->target->ivr_menu_greet_short;
        }

        return $plan;
    }

    private function ivr(): bool
    {
        return $this->args['target_kind'] === 'ivr';
    }

    private function rowUuid(): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'patchbay-change:' . $this->ctx->requestId)->toString();
    }

    private function point(string $greeting): void
    {
        if ($this->ivr()) {
            $this->target->ivr_menu_greet_long = $greeting;
        } else {
            $this->target->greeting_id = $greeting; // the model turns "-1" into null
        }
        $this->target->save();
    }

    private function disk()
    {
        return Storage::disk($this->ivr() ? 'recordings' : 'voicemail');
    }

    private function path(string $file): string
    {
        return $this->ctx->domainName . '/' . ($this->ivr() ? '' : $this->target->voicemail_id . '/') . $file;
    }

    private function exists(string $file): bool
    {
        // ".." or an absolute path is a sound that lives elsewhere, not one of ours.
        return ! str_contains($file, '..') && ! str_starts_with($file, '/') && $this->disk()->exists($this->path($file));
    }

    private function store(string $file): void
    {
        if ($this->exists($file)) {
            throw Refusal::unavailable('The new greeting file name is taken. Nothing changed.');
        }
        $this->newFile = $this->path($file);
        if ($this->audio === null || ! $this->disk()->put($this->newFile, $this->audio)) {
            throw Refusal::unavailable('The new greeting file could not be saved. Nothing changed.');
        }
    }
}
