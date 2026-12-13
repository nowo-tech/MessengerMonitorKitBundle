<?php

declare(strict_types=1);

namespace Nowo\MessengerMonitorKitBundle\Recording;

use Nowo\MessengerMonitorKitBundle\Payload\Redactor;
use Symfony\Component\Messenger\Envelope;
use Throwable;
use Zenstruck\Collection;
use Zenstruck\Messenger\Monitor\History\Model\Flow;
use Zenstruck\Messenger\Monitor\History\Model\ProcessedMessage;
use Zenstruck\Messenger\Monitor\History\Model\Results;
use Zenstruck\Messenger\Monitor\History\Specification;
use Zenstruck\Messenger\Monitor\History\Storage;

use function is_array;
use function method_exists;

/**
 * Decorates zenstruck's history storage (`zenstruck_messenger_monitor.history.storage`): skips writes while the
 * recording switch is off (no redeploy, no worker restart), skips `recording.optional_message_classes` unless their
 * switch is on, and minimises what is stored (handler results redacted, or dropped with `store_results: false`).
 * Reads and purges always delegate, so the UI keeps working while recording is off.
 *
 * 1.1 (rule 6): with a {@see DbalHistoryWriter} (wired for zenstruck's ORM storage) rows are inserted and deleted
 * with plain DBAL statements instead of zenstruck's `persist()` + `flush()`, so recording a handled or failed message
 * never flushes the host's entity manager.
 */
final readonly class ToggleableMonitorStorage implements Storage
{
    /**
     * @param list<string> $optionalClasses message classes / parents recorded only with the optional switch
     * @param bool $storeResults false = save no handler results
     * @param DbalHistoryWriter|null $writer DBAL writes (null: the decorated storage writes)
     */
    public function __construct(
        private Storage $inner,
        private RecordingSwitch $switch,
        private Redactor $redactor,
        private array $optionalClasses = [],
        private bool $storeResults = true,
        private ?DbalHistoryWriter $writer = null,
    ) {
    }

    /**
     * Saves the row unless recording (or optional recording) is off.
     */
    public function save(Envelope $envelope, Results $results, ?Throwable $exception = null): void
    {
        $settings = $this->switch->settings();
        if (!$settings->recording) {
            return;
        }
        if (!$settings->recordOptional && $this->isOptional($envelope->getMessage())) {
            return;
        }

        if ($this->writer instanceof DbalHistoryWriter) {
            $this->writer->save($envelope, $this->minimise($results), $exception);

            return;
        }

        $this->inner->save($envelope, $this->minimise($results), $exception);
    }

    /**
     * Delegates.
     */
    public function find(mixed $id): ?ProcessedMessage
    {
        return $this->inner->find($id);
    }

    /**
     * Delegates.
     *
     * @return Collection<ProcessedMessage, int>
     */
    public function filter(Specification $specification): Collection
    {
        return $this->inner->filter($specification);
    }

    /**
     * Delegates.
     */
    public function purge(Specification $specification): int
    {
        return $this->inner->purge($specification);
    }

    /**
     * Deletes through the DBAL writer when wired, else delegates.
     */
    public function delete(mixed $id): void
    {
        if ($this->writer instanceof DbalHistoryWriter) {
            $this->writer->delete($id);

            return;
        }

        $this->inner->delete($id);
    }

    /**
     * Delegates. zenstruck/messenger-monitor-bundle 0.8 replaced the three aggregate methods of its storage with
     * metrics(); this decorator offers both shapes so that 0.6, 0.7 and 0.8 all work.
     */
    public function averageWaitTime(Specification $specification): ?int
    {
        if (method_exists($this->inner, 'averageWaitTime')) {
            return $this->inner->averageWaitTime($specification);
        }

        // @codeCoverageIgnoreStart (the other zenstruck API generation; only one of the two exists per installed version)
        return $this->inner->metrics($specification)['average_wait_time']; // @phpstan-ignore method.notFound
        // @codeCoverageIgnoreEnd
    }

    /**
     * Delegates (see averageWaitTime()).
     */
    public function averageHandlingTime(Specification $specification): ?int
    {
        if (method_exists($this->inner, 'averageHandlingTime')) {
            return $this->inner->averageHandlingTime($specification);
        }

        // @codeCoverageIgnoreStart (the other zenstruck API generation; only one of the two exists per installed version)
        return $this->inner->metrics($specification)['average_handling_time']; // @phpstan-ignore method.notFound
        // @codeCoverageIgnoreEnd
    }

    /**
     * Delegates (see averageWaitTime()).
     */
    public function count(Specification $specification): int
    {
        if (method_exists($this->inner, 'count')) {
            return $this->inner->count($specification);
        }

        // @codeCoverageIgnoreStart (the other zenstruck API generation; only one of the two exists per installed version)
        $metrics = $this->inner->metrics($specification); // @phpstan-ignore method.notFound

        return $metrics['success_count'] + $metrics['failure_count'];
        // @codeCoverageIgnoreEnd
    }

    /**
     * Delegates (zenstruck 0.8 storage API).
     *
     * @return array{success_count: int, failure_count: int, average_wait_time: int, average_handling_time: int}
     */
    public function metrics(Specification $specification): array
    {
        if (method_exists($this->inner, 'metrics')) { // @phpstan-ignore function.alreadyNarrowedType
            return $this->inner->metrics($specification);
        }

        // @codeCoverageIgnoreStart (the other zenstruck API generation; only one of the two exists per installed version)
        return [
            'success_count'         => $this->count($specification),
            'failure_count'         => 0,
            'average_wait_time'     => (int) $this->averageWaitTime($specification),
            'average_handling_time' => (int) $this->averageHandlingTime($specification),
        ];
        // @codeCoverageIgnoreEnd
    }

    /**
     * Delegates (zenstruck 0.8 storage API).
     *
     * @codeCoverageIgnore The Flow model only exists from zenstruck 0.8, so it cannot be exercised on 0.6/0.7.
     */
    public function flow(string $correlationId): Flow
    {
        return $this->inner->flow($correlationId); // @phpstan-ignore method.notFound
    }

    /**
     * Delegates.
     */
    public function perMessageTypeMetrics(Specification $specification): Collection
    {
        return $this->inner->perMessageTypeMetrics($specification);
    }

    /**
     * Delegates.
     */
    public function availableMessageTypes(Specification $specification): Collection
    {
        return $this->inner->availableMessageTypes($specification);
    }

    private function isOptional(object $message): bool
    {
        foreach ($this->optionalClasses as $class) {
            if ($message instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function minimise(Results $results): Results
    {
        if (!$this->storeResults) {
            return new Results([]);
        }

        $redacted = [];
        foreach ($results->jsonSerialize() ?? [] as $result) {
            if (isset($result['data']) && is_array($result['data'])) {
                $result['data'] = $this->redactor->redact($result['data']);
            }
            if (isset($result['message'])) {
                $result['message'] = (string) $this->redactor->redactText($result['message']);
            }
            $redacted[] = $result;
        }

        return new Results($redacted);
    }
}
