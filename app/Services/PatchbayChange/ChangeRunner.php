<?php

namespace App\Services\PatchbayChange;

use App\Models\Domain;
use App\Services\PatchbayChange\Verbs\BusinessHoursSet;
use App\Services\PatchbayChange\Verbs\CallForwardBulkSet;
use App\Services\PatchbayChange\Verbs\DeviceLineDisable;
use App\Services\PatchbayChange\Verbs\DidRepoint;
use App\Services\PatchbayChange\Verbs\GreetingGenerate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Runs one Patchbay change request (smartpbx/patchbay#4386).
 *
 * A refusal means nothing changed. Once the transaction may have committed, the answer is
 * always ok with an outcome, even when a later step fails.
 */
class ChangeRunner
{
    public const VERBS = [
        'device_line_disable' => DeviceLineDisable::class,
        'did_repoint' => DidRepoint::class,
        'call_forward_bulk_set' => CallForwardBulkSet::class,
        'business_hours_set' => BusinessHoursSet::class,
        'greeting_generate' => GreetingGenerate::class,
    ];

    /** 16 KiB of arguments can grow fourfold as ASCII JSON. Same cap as pbx-fspbx-change. */
    public const MAX_REQUEST = 65536;

    /** Seconds before pbx-fspbx-change kills PHP, boot included. */
    private const LIMIT = 33;
    private const GREETING_LIMIT = 113;

    /** Kept free for the last cache check and read-back. */
    private const RESERVE = 6;

    public function __construct(private ChangeStore $store, private CacheProbe $cache) {}

    /** @param ?float $started when PHP started */
    public function handle(string $json, ?float $started = null): array
    {
        $started ??= microtime(true);
        $echo = ['v' => 1, 'verb' => null, 'request_id' => null];
        try {
            $answer = $this->run($json, $started, $echo);
        } catch (Refusal $refusal) {
            $answer = ['ok' => false, 'refusal' => $refusal->refusal, 'detail' => mb_substr($refusal->getMessage(), 0, 300)];
        } catch (Throwable $error) {
            $this->report($error);
            $answer = ['ok' => false, 'refusal' => 'upstream_unavailable', 'detail' => 'FsPBX could not run the change. Nothing changed.'];
        }
        // Never the arguments: they can hold customer text.
        $this->log('info', 'patchbay:change', $echo + ['result' => $answer['outcome'] ?? $answer['refusal']]);

        return $echo + $answer;
    }

    private function run(string $json, float $started, array &$echo): array
    {
        $request = strlen($json) <= self::MAX_REQUEST ? json_decode($json, true, 16) : null;
        if (! is_array($request)) {
            throw Refusal::invalid('The request is not a JSON object, or it is too large.');
        }
        $verb = $request['verb'] ?? null;
        $echo['verb'] = $verb === 'undo' || (is_string($verb) && isset(self::VERBS[$verb])) ? $verb : null;
        $id = $request['request_id'] ?? null;
        $echo['request_id'] = is_string($id) && preg_match(ChangeStore::ID, $id) ? $id : null;

        Input::keys($request, ['v', 'verb', 'domain_uuid', 'request_id', 'role', 'dry_run', 'args'], [], 'request');
        if ($request['v'] !== 1 || $echo['verb'] === null || $echo['request_id'] === null) {
            throw Refusal::invalid('Unknown v, verb or request_id format.');
        }
        $domainUuid = strtolower(Input::match($request['domain_uuid'], '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', 'domain_uuid'));
        $role = Input::match($request['role'], '/^(active|standby)$/D', 'role');
        $dryRun = Input::bool($request['dry_run'], 'dry_run');
        if (! in_array($domainUuid, (array) config('patchbay.change_domains'), true)) {
            throw new Refusal('writes_disabled', 'Patchbay changes are off for this tenant on this node.');
        }

        $this->checkDatabase($role, $dryRun);
        $domainName = (string) Domain::query()->where('domain_uuid', $domainUuid)->value('domain_name');
        if ($domainName === '') {
            throw new Refusal('not_in_tenant', 'That tenant is not on this system.');
        }
        // The dialplan generators read these, and write broken transfers without them.
        session(['domain_uuid' => $domainUuid, 'domain_name' => $domainName]);

        $deadline = $started + ($verb === 'greeting_generate' ? self::GREETING_LIMIT : self::LIMIT);
        $ctx = new ChangeContext($domainUuid, $domainName, $id, $role, $dryRun, $deadline);
        $change = $verb === 'undo' ? $this->undo($ctx, $request['args']) : $this->change($ctx, $verb, $request['args']);

        return match (true) {
            $dryRun => $this->preview($change),
            $ctx->standby() => $this->standby($ctx, $change),
            default => $this->store->exclusively(fn () => $this->apply($ctx, $change)),
        };
    }

    /** A dry run and the standby node cannot write, whatever the code below does. */
    private function checkDatabase(string $role, bool $dryRun): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement("SET lock_timeout = '5s'");
        DB::statement("SET statement_timeout = '10s'");
        if ($role === 'standby' || $dryRun) {
            DB::statement('SET default_transaction_read_only = on');
        } elseif (DB::scalar('SELECT pg_is_in_recovery()')) {
            throw new Refusal('role_mismatch', 'This node has a read-only database.');
        }
    }

    /** @return array{name: string, args: array, verb: ChangeVerb, expected: ?array, undo: ?array, undo_of: ?string} */
    private function change(ChangeContext $ctx, string $name, mixed $args): array
    {
        $class = self::VERBS[$name];
        [$args, $expected] = $class::parse(is_array($args) ? $args : throw Refusal::invalid('args must be an object.'), $ctx->dryRun);

        return ['name' => $name, 'args' => $args, 'verb' => new $class($ctx, $args), 'expected' => $expected, 'undo' => null, 'undo_of' => null];
    }

    private function undo(ChangeContext $ctx, mixed $args): array
    {
        Input::keys($args, ['change_request_id'], ['expected_before'], 'args');
        $id = Input::match($args['change_request_id'], ChangeStore::ID, 'change_request_id');
        $record = $this->store->get($id);
        if ($record === null || $record['domain_uuid'] !== $ctx->domainUuid
            || (! $ctx->standby() && $record['role'] !== 'active')) {
            throw new Refusal('undo_not_available', 'This node has no backup for that change.');
        }
        if (! isset($args['expected_before']) && ! $ctx->dryRun) {
            throw Refusal::invalid('expected_before is missing.');
        }
        $class = self::VERBS[$record['verb']];

        return [
            'name' => $record['verb'],
            'args' => $record['args'],
            'verb' => new $class($ctx, $record['args']),
            'expected' => isset($args['expected_before']) ? $class::value($args['expected_before']) : null,
            'undo' => $record,
            'undo_of' => $id,
        ];
    }

    /**
     * A dry run. The Hub also uses it, without expected_before, to look at a finished change
     * again on each node: Syncthing can bring an old cache file back after the clear.
     * No model call, no file, no cache clear.
     */
    private function preview(array $change): array
    {
        $verb = $change['verb'];
        $verb->resolve();
        $live = $verb->read();
        if ($change['expected'] !== null) {
            $this->checkExpected($change, $live['value']);
        }
        $done = $this->done($change, $live);
        if (! $done && $change['undo'] === null) {
            $verb->guard();
        }
        $targets = $verb->cacheTargets();

        return $this->answer(
            $done ? 'noop' : 'planned',
            $live['value'],
            null,
            $targets,
            $this->cache->staleEntries($targets),
            $this->plan($change)
        );
    }

    private function apply(ChangeContext $ctx, array $change): array
    {
        $verb = $change['verb'];
        $record = $this->store->get($ctx->requestId);
        if ($record !== null) {
            if ($record['fingerprint'] !== $this->fingerprint($ctx, $change)) {
                throw Refusal::invalid('That request_id was used for another change.');
            }

            return $this->finish($ctx, $change, $record);
        }

        $verb->resolve();
        if ($change['undo'] === null) {
            $verb->guard();
        }
        $live = $verb->read();
        $this->checkExpected($change, $live['value']);
        if ($this->done($change, $live)) {
            $targets = $verb->cacheTargets();
            $stale = $this->cache->clear($targets);
            $ok = $stale === 0 && $this->filesOk($change, $verb);

            return $this->answer($ok ? 'noop' : 'verification_failed', $live['value'], $live['value'], $targets, $stale, $this->plan($change));
        }
        if ($change['undo'] === null) {
            $verb->prepare();
        } elseif (($change['undo']['files_present'] ?? false) && ! $verb->filesPresent($change['undo']['before'])) {
            throw new Refusal('undo_not_available', 'The old file is gone. Nothing changed.');
        }

        if ($ctx->secondsLeft() < 2 * self::RESERVE) {
            throw Refusal::unavailable('FsPBX was too slow to make the change safely. Nothing changed.');
        }

        $saved = $committing = false;
        try {
            DB::transaction(function () use ($ctx, $change, $verb, &$record, &$saved, &$committing) {
                $ctx->locking = true;
                $verb->resolve();
                if ($change['undo'] === null) {
                    $verb->guard();
                }
                $live = $verb->read();
                $this->checkExpected($change, $live['value']);

                $record = $this->record($ctx, $change, $live['value']) + [
                    'plan' => $this->plan($change),
                    'before_in_sync' => $live['in_sync'],
                    'files_present' => $verb->filesPresent(),
                    'snapshot' => $verb->snapshot(),
                ];
                $saved = true;
                $this->store->put($ctx->requestId, $record);

                $change['undo'] === null ? $verb->write() : $verb->restore($change['undo']['snapshot']);

                $verb->resolve();
                if (! $this->done($change, $verb->read())) {
                    throw new RuntimeException('The new value did not take.');
                }
                if ($ctx->secondsLeft() < self::RESERVE) {
                    throw new RuntimeException('No time left to verify the change.');
                }
                $committing = true;
            });
        } catch (Throwable $error) {
            if (! $committing) {
                if ($saved) {
                    $this->store->forget($ctx->requestId);
                }
                $verb->discard();
                if ($error instanceof Refusal) {
                    throw $error;
                }
                $this->report($error);
                throw Refusal::unavailable('FsPBX could not make the change, so it was rolled back. Nothing changed.');
            }
            // The commit itself failed or a listener did: only a read-back can tell.
            $this->report($error);
        }
        $ctx->locking = false;
        $record['extra'] = $change['undo'] === null ? $verb->extra() : [];

        return $this->finish($ctx, $change, $record);
    }

    /** Clear this node's cache and read everything back. Runs after the change, so it never refuses. */
    private function finish(ChangeContext $ctx, array $change, array $record): array
    {
        $verb = $change['verb'];
        $after = $stale = null;
        $targets = [];
        $ok = false;
        try {
            $verb->resolve();
            $targets = $verb->cacheTargets();
            $stale = $this->cache->clear($targets);
            $verb->resolve();
            $live = $verb->read();
            $after = $live['value'];
            $done = $this->done($change, $live);
            $ok = $done && $stale === 0 && $this->filesOk($change, $verb);
            if ($done && ! isset($record['after'])) {
                $this->store->put($ctx->requestId, ['after' => $after] + $record);
            }
        } catch (Throwable $error) {
            $ok = false;
            $this->report($error);
        }

        return $this->answer(
            $ok ? 'verified' : 'verification_failed',
            $record['before'],
            $after === null ? null : $after + ($record['extra'] ?? []),
            $targets,
            $stale,
            $record['plan'] ?? []
        );
    }

    /** No database write here: wait for the row, then clear and check this node's own cache. */
    private function standby(ChangeContext $ctx, array $change): array
    {
        $verb = $change['verb'];
        $live = $first = null;
        $arrived = $this->waitFor($ctx, (int) config('patchbay.standby_wait_seconds'), function () use ($change, $verb, &$live, &$first) {
            try {
                $verb->resolve();
                $live = $verb->read();
                $first ??= $live['value'];

                return $this->done($change, $live);
            } catch (Refusal) {
                return false;
            }
        });

        $stale = null;
        $targets = [];
        $ok = false;
        try {
            if ($live !== null) {
                $targets = $verb->cacheTargets();
                $stale = $this->cache->clear($targets);
            }
            $ok = $arrived && $stale === 0 && $this->waitFor(
                $ctx,
                (int) config('patchbay.standby_file_wait_seconds'),
                fn () => $this->filesOk($change, $verb)
            );
            // An undo has to know the old value here too, even when the row came late.
            // This node never has the full backup.
            if ($live !== null && $this->store->get($ctx->requestId) === null) {
                $this->store->put($ctx->requestId, $this->record($ctx, $change, $change['expected']) + [
                    'after' => $arrived ? $live['value'] : null,
                    'files_present' => $verb->filesPresent($change['expected']),
                ]);
            }
        } catch (Throwable $error) {
            $ok = false;
            $this->report($error);
        }
        $noop = $ok && $this->same($change['expected'], $live['value']);

        return $this->answer(
            $noop ? 'noop' : ($ok ? 'verified' : 'verification_failed'),
            $first ?? $change['expected'],
            $live['value'] ?? null,
            $targets,
            $stale,
            []
        );
    }

    private function waitFor(ChangeContext $ctx, int $seconds, callable $ready): bool
    {
        $deadline = min(microtime(true) + $seconds, $ctx->deadline - self::RESERVE);
        while (! $ready()) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(500000);
        }

        return true;
    }

    /** A change needs its files. An undo needs only the files that were there before. */
    private function filesOk(array $change, ChangeVerb $verb): bool
    {
        return ($change['undo'] !== null && ! ($change['undo']['files_present'] ?? false)) || $verb->filesPresent();
    }

    /** @param array{value: array, in_sync: bool} $live */
    private function done(array $change, array $live): bool
    {
        $desired = $change['undo'] === null ? $change['verb']->desired() : $change['undo']['before'];

        return $desired !== null && $this->same($desired, $live['value'])
            && ($live['in_sync'] || ! ($change['undo']['before_in_sync'] ?? true));
    }

    private function checkExpected(array $change, array $live): void
    {
        $moved = ($change['expected'] !== null && ! $this->same($change['expected'], $live))
            || (isset($change['undo']['after']) && ! $this->same($change['undo']['after'], $live));
        if ($moved) {
            throw new Refusal('before_changed', 'The live value is not the approved one any more. Nothing changed.');
        }
    }

    private function plan(array $change): array
    {
        return $change['undo'] === null
            ? ['new' => $change['verb']->desired()] + $change['verb']->plan()
            : ['new' => $change['undo']['before'], 'undo_of' => $change['undo_of'], 'change' => $change['name']];
    }

    private function record(ChangeContext $ctx, array $change, array $before): array
    {
        return [
            'v' => 1,
            'role' => $ctx->role,
            'verb' => $change['name'],
            'undo_of' => $change['undo_of'],
            'domain_uuid' => $ctx->domainUuid,
            'fingerprint' => $this->fingerprint($ctx, $change),
            'created_at' => gmdate('c'),
            'args' => $change['args'],
            'before' => $before,
        ];
    }

    private function fingerprint(ChangeContext $ctx, array $change): string
    {
        return hash('sha256', $this->canonical([$ctx->domainUuid, $change['name'], $change['undo_of'], $change['args']]));
    }

    private function same(array $a, array $b): bool
    {
        return $this->canonical($a) === $this->canonical($b);
    }

    private function canonical(array $value): string
    {
        $sort = function (array $value) use (&$sort): array {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(fn ($item) => is_array($item) ? $sort($item) : $item, $value);
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @param CacheTarget[] $targets */
    private function answer(string $outcome, ?array $before, ?array $after, array $targets, ?int $stale, array $plan): array
    {
        return [
            'ok' => true,
            'outcome' => $outcome,
            'before' => $before,
            'after' => $after,
            'cache' => [
                'contexts' => array_values(array_unique(array_map(fn (CacheTarget $target) => $target->context, $targets))),
                'stale_entries' => $stale,
            ],
            'plan' => (object) $plan,
        ];
    }

    /** Not the message: a database error carries its bindings, and an API error can carry a key. */
    private function report(Throwable $error): void
    {
        $this->log('error', 'patchbay:change failed', [
            'error' => $error::class,
            'code' => (string) $error->getCode(),
            'at' => basename($error->getFile()) . ':' . $error->getLine(),
            // Placeholders only, never the bindings.
            'sql' => $error instanceof QueryException ? $error->getSql() : null,
        ]);
    }

    /** A log that cannot be written must not turn a finished change into an error. */
    private function log(string $level, string $message, array $context): void
    {
        try {
            logger()->log($level, $message, $context);
        } catch (Throwable) {
        }
    }
}
