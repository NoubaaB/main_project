<?php

namespace App\Support;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use WeakMap;

/**
 * Transaction-aware after-commit callback dispatcher that works identically
 * in production AND inside Laravel RefreshDatabase/DatabaseTransactions tests.
 *
 * Unlike raw DB::afterCommit() (which waits for PDO level === 0 and therefore never
 * fires inside RefreshDatabase's level-1 wrapper transaction), this tracks explicit
 * application-level TransactionBeginning / TransactionCommitted / TransactionRolledBack
 * events per connection. RefreshDatabase intentionally suppresses TransactionBeginning
 * via unsetEventDispatcher(), so application transactions are isolated accurately.
 */
final class TransactionAfterCommit
{
    /**
     * Track each Illuminate Events Dispatcher instance that already has our listeners
     * attached so fresh Laravel test containers re-register cleanly while avoiding
     * duplicate listeners or memory leaks across Pest test cases.
     *
     * @var WeakMap<object, bool>|null
     */
    private static ?WeakMap $registeredDispatchers = null;

    /**
     * Active application transaction levels per connection (`[conn => [level => token]]`).
     *
     * @var array<string, array<int, string>>
     */
    private static array $activeLevels = [];

    /**
     * Deferred callbacks grouped by connection and active transaction level.
     *
     * @var array<string, array<int, array<int, callable>>>
     */
    private static array $pendingCallbacks = [];

    private static int $tokenCounter = 0;

    public static function registerListeners(): void
    {
        if (!app()->bound('events')) {
            return;
        }

        $dispatcher = app('events');
        self::$registeredDispatchers ??= new WeakMap();

        if (isset(self::$registeredDispatchers[$dispatcher])) {
            return;
        }

        self::$registeredDispatchers[$dispatcher] = true;
        self::reset();

        Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event): void {
            $conn = (string) ($event->connectionName ?: $event->connection->getName());
            $level = max(1, (int) $event->connection->transactionLevel());

            self::$activeLevels[$conn][$level] = $conn . ':' . $level . ':' . (++self::$tokenCounter);
        });

        Event::listen(TransactionCommitted::class, static function (TransactionCommitted $event): void {
            $conn = (string) ($event->connectionName ?: $event->connection->getName());
            $newLevel = max(0, (int) $event->connection->transactionLevel());
            $committedLevel = $newLevel + 1;

            unset(self::$activeLevels[$conn][$committedLevel]);
            foreach (array_keys(self::$activeLevels[$conn] ?? []) as $lvl) {
                if ($lvl > $newLevel) {
                    unset(self::$activeLevels[$conn][$lvl]);
                }
            }

            $callbacksToMerge = [];
            foreach (array_keys(self::$pendingCallbacks[$conn] ?? []) as $lvl) {
                if ($lvl >= $committedLevel) {
                    foreach (self::$pendingCallbacks[$conn][$lvl] as $cb) {
                        $callbacksToMerge[] = $cb;
                    }
                    unset(self::$pendingCallbacks[$conn][$lvl]);
                }
            }

            if (empty(self::$activeLevels[$conn])) {
                unset(self::$activeLevels[$conn], self::$pendingCallbacks[$conn]);
                foreach ($callbacksToMerge as $cb) {
                    $cb();
                }

                return;
            }

            if (!empty($callbacksToMerge)) {
                $parentLevel = (int) array_key_last(self::$activeLevels[$conn]);
                self::$pendingCallbacks[$conn][$parentLevel] = array_merge(
                    self::$pendingCallbacks[$conn][$parentLevel] ?? [],
                    $callbacksToMerge
                );
            }
        });

        Event::listen(TransactionRolledBack::class, static function (TransactionRolledBack $event): void {
            $conn = (string) ($event->connectionName ?: $event->connection->getName());
            $newLevel = max(0, (int) $event->connection->transactionLevel());

            foreach (array_keys(self::$activeLevels[$conn] ?? []) as $lvl) {
                if ($lvl > $newLevel) {
                    unset(self::$activeLevels[$conn][$lvl]);
                }
            }

            foreach (array_keys(self::$pendingCallbacks[$conn] ?? []) as $lvl) {
                if ($lvl > $newLevel) {
                    unset(self::$pendingCallbacks[$conn][$lvl]);
                }
            }

            if (empty(self::$activeLevels[$conn])) {
                unset(self::$activeLevels[$conn], self::$pendingCallbacks[$conn]);
            }
        });
    }

    /**
     * Execute $callback immediately when no application transaction is active,
     * or defer until the outermost active application transaction commits (discarding on rollback).
     */
    public static function run(?string $connectionName, callable $callback): void
    {
        $conn = $connectionName ?: (string) config('database.default');

        if (!empty(self::$activeLevels[$conn])) {
            $topLevel = (int) array_key_last(self::$activeLevels[$conn]);
            self::$pendingCallbacks[$conn][$topLevel][] = $callback;

            return;
        }

        $callback();
    }

    /**
     * Return a unique token identifying the outermost active application transaction
     * on the given connection, or null if outside any tracked application transaction.
     */
    public static function currentRootTransactionToken(?string $connectionName = null): ?string
    {
        $conn = $connectionName ?: (string) config('database.default');
        $levels = self::$activeLevels[$conn] ?? [];
        if (empty($levels)) {
            return null;
        }

        $firstKey = array_key_first($levels);

        return $firstKey !== null ? ($levels[$firstKey] ?? null) : null;
    }

    public static function reset(): void
    {
        self::$activeLevels = [];
        self::$pendingCallbacks = [];
    }
}
