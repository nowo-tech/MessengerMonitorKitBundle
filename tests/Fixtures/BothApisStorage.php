<?php

declare(strict_types=1);

namespace Nowo\MessengerMonitorKitBundle\Tests\Fixtures;

use Symfony\Component\Messenger\Envelope;
use Throwable;
use Zenstruck\Collection;
use Zenstruck\Collection\ArrayCollection;
use Zenstruck\Messenger\Monitor\History\Model\Flow;
use Zenstruck\Messenger\Monitor\History\Model\ProcessedMessage;
use Zenstruck\Messenger\Monitor\History\Model\Results;
use Zenstruck\Messenger\Monitor\History\Specification;
use Zenstruck\Messenger\Monitor\History\Storage;

/**
 * A zenstruck history storage that offers both API generations (0.6/0.7 aggregates and 0.8 metrics()/flow()) with
 * different numbers per generation, so a test can tell which one was called, whatever version is installed.
 * Extra methods are allowed on any version, so this loads on 0.6, 0.7 and 0.8.
 */
final class BothApisStorage implements Storage
{
    /** @var list<Envelope> */
    public array $envelopes = [];

    public function find(mixed $id): ?ProcessedMessage
    {
        return null;
    }

    public function filter(Specification $specification): Collection
    {
        return new ArrayCollection([]);
    }

    public function purge(Specification $specification): int
    {
        return 0;
    }

    public function save(Envelope $envelope, Results $results, ?Throwable $exception = null): void
    {
        $this->envelopes[] = $envelope;
    }

    public function delete(mixed $id): void
    {
    }

    public function perMessageTypeMetrics(Specification $specification): Collection
    {
        return new ArrayCollection([]);
    }

    public function availableMessageTypes(Specification $specification): Collection
    {
        return new ArrayCollection([]);
    }

    /** 0.6/0.7 API. */
    public function averageWaitTime(Specification $specification): int
    {
        return 11;
    }

    /** 0.6/0.7 API. */
    public function averageHandlingTime(Specification $specification): int
    {
        return 12;
    }

    /** 0.6/0.7 API. */
    public function count(Specification $specification): int
    {
        return 13;
    }

    /**
     * 0.8 API.
     *
     * @return array{success_count: int, failure_count: int, average_wait_time: int, average_handling_time: int}
     */
    public function metrics(Specification $specification): array
    {
        return ['success_count' => 3, 'failure_count' => 4, 'average_wait_time' => 21, 'average_handling_time' => 22];
    }

    /** 0.8 API. */
    public function flow(string $correlationId): Flow
    {
        return new Flow();
    }
}
