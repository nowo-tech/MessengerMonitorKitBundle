<?php

declare(strict_types=1);

namespace Nowo\MessengerMonitorKitBundle\Recording;

use ReflectionClass;
use Zenstruck\Messenger\Monitor\History\Specification;
use Zenstruck\Messenger\Monitor\History\Storage;

/**
 * Reads the aggregate numbers of zenstruck's history storage across its two API generations.
 *
 * zenstruck/messenger-monitor-bundle 0.6/0.7 expose `averageWaitTime()`, `averageHandlingTime()` and `count()`;
 * 0.8 replaced them with `metrics()` (and added `flow()`). Every method takes `$nativeMetrics` (null: detect from the
 * installed `Storage` interface) so both generations can be exercised on any installed version.
 *
 * Methods are called by name on purpose: only one generation exists per installed version, so a literal call would
 * be a static-analysis error on the other one.
 */
final class StorageApi
{
    /**
     * Whether the installed zenstruck `Storage` has `metrics()` (0.8+).
     */
    public static function nativeMetrics(): bool
    {
        return (new ReflectionClass(Storage::class))->hasMethod('metrics');
    }

    /**
     * Average wait time in seconds (null when nothing was recorded).
     */
    public static function averageWaitTime(Storage $storage, Specification $specification, ?bool $nativeMetrics = null): ?int
    {
        if ($nativeMetrics ?? self::nativeMetrics()) {
            return self::metrics($storage, $specification, true)['average_wait_time'];
        }

        /** @var int|null $value */
        $value = self::call($storage, 'averageWaitTime', $specification);

        return $value;
    }

    /**
     * Average handling time in seconds (null when nothing was recorded).
     */
    public static function averageHandlingTime(Storage $storage, Specification $specification, ?bool $nativeMetrics = null): ?int
    {
        if ($nativeMetrics ?? self::nativeMetrics()) {
            return self::metrics($storage, $specification, true)['average_handling_time'];
        }

        /** @var int|null $value */
        $value = self::call($storage, 'averageHandlingTime', $specification);

        return $value;
    }

    /**
     * Number of recorded messages matching the specification: `count()` on 0.6/0.7 (every stored row), the sum of
     * `success_count` and `failure_count` on 0.8 (the same rows, split by outcome). On 0.8 it ignores the specification's status filter
     * (success and failure are always both counted).
     */
    public static function count(Storage $storage, Specification $specification, ?bool $nativeMetrics = null): int
    {
        if ($nativeMetrics ?? self::nativeMetrics()) {
            $metrics = self::metrics($storage, $specification, true);

            return $metrics['success_count'] + $metrics['failure_count'];
        }

        /** @var int $value */
        $value = self::call($storage, 'count', $specification);

        return $value;
    }

    /**
     * The 0.8 metrics shape. On 0.6/0.7 it is assembled from the old aggregates; those never split failures out, so
     * `failure_count` is 0 there and `success_count` holds the whole count.
     *
     * @return array{success_count: int, failure_count: int, average_wait_time: int, average_handling_time: int}
     */
    public static function metrics(Storage $storage, Specification $specification, ?bool $nativeMetrics = null): array
    {
        if ($nativeMetrics ?? self::nativeMetrics()) {
            /** @var array{success_count: int, failure_count: int, average_wait_time: int, average_handling_time: int} $metrics */
            $metrics = self::call($storage, 'metrics', $specification);

            return $metrics;
        }

        return [
            'success_count'         => self::count($storage, $specification, false),
            'failure_count'         => 0,
            'average_wait_time'     => (int) self::averageWaitTime($storage, $specification, false),
            'average_handling_time' => (int) self::averageHandlingTime($storage, $specification, false),
        ];
    }

    /**
     * Calls a storage method by name (see the class comment: the method may not exist on the installed version).
     */
    public static function call(Storage $storage, string $method, mixed ...$arguments): mixed
    {
        return $storage->{$method}(...$arguments);
    }
}
