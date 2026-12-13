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
     * @param bool|null $nativeMetrics forces the zenstruck 0.8 (true) or 0.6/0.7 (false) aggregate API; null detects it
     */
    public function __construct(
        private Storage $inner,
        private RecordingSwitch $switch,
        private Redactor $redactor,
        private array $optionalClasses = [],
        private bool $storeResults = true,
        private ?DbalHistoryWriter $writer = null,
        private ?bool $nativeMetrics = null,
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

        // Raw message payloads are never stored at rest (zenstruck 0.8 can keep them in `input`, opt-in).
        $envelope = StoredInput::strip($envelope);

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
     * Average wait time of the matching messages. Works on zenstruck 0.6/0.7 (`averageWaitTime()`) and 0.8
     * (`metrics()`); see {@see StorageApi}.
     */
    public function averageWaitTime(Specification $specification): ?int
    {
        return StorageApi::averageWaitTime($this->inner, $specification, $this->nativeMetrics);
    }

    /**
     * Average handling time of the matching messages, on both zenstruck API generations (see averageWaitTime()).
     */
    public function averageHandlingTime(Specification $specification): ?int
    {
        return StorageApi::averageHandlingTime($this->inner, $specification, $this->nativeMetrics);
    }

    /**
     * Number of matching messages, on both zenstruck API generations: the stored row count on 0.6/0.7 and
     * `success_count + failure_count` of `metrics()` on 0.8 (the same rows).
     */
    public function count(Specification $specification): int
    {
        return StorageApi::count($this->inner, $specification, $this->nativeMetrics);
    }

    /**
     * The zenstruck 0.8 metrics. On 0.6/0.7 (no `metrics()` on the inner storage) it is assembled from the old
     * aggregates: `failure_count` is then 0 (they never split failures out) and `success_count` is the whole count.
     *
     * @return array{success_count: int, failure_count: int, average_wait_time: int, average_handling_time: int}
     */
    public function metrics(Specification $specification): array
    {
        return StorageApi::metrics($this->inner, $specification, $this->nativeMetrics);
    }

    /**
     * Delegates (zenstruck 0.8 storage API; the Flow model does not exist on 0.6/0.7).
     */
    public function flow(string $correlationId): Flow
    {
        return StorageApi::call($this->inner, 'flow', $correlationId);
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
