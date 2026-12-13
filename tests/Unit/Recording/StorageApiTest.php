<?php

declare(strict_types=1);

namespace Nowo\MessengerMonitorKitBundle\Tests\Unit\Recording;

use Nowo\MessengerMonitorKitBundle\Payload\Redactor;
use Nowo\MessengerMonitorKitBundle\Recording\RecordingSwitch;
use Nowo\MessengerMonitorKitBundle\Recording\StorageApi;
use Nowo\MessengerMonitorKitBundle\Recording\StoredInput;
use Nowo\MessengerMonitorKitBundle\Recording\ToggleableMonitorStorage;
use Nowo\MessengerMonitorKitBundle\Settings\CacheMonitorSettingsStore;
use Nowo\MessengerMonitorKitBundle\Settings\MonitorSettings;
use Nowo\MessengerMonitorKitBundle\Tests\Fixtures\BothApisStorage;
use Nowo\MessengerMonitorKitBundle\Tests\Fixtures\DemoMessage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Zenstruck\Messenger\Monitor\History\Model\Flow;
use Zenstruck\Messenger\Monitor\History\Model\Results;
use Zenstruck\Messenger\Monitor\History\Specification;
use Zenstruck\Messenger\Monitor\History\Storage;

final class StorageApiTest extends TestCase
{
    #[Test]
    public function theInstalledGenerationIsDetected(): void
    {
        self::assertSame((new ReflectionClass(Storage::class))->hasMethod('metrics'), StorageApi::nativeMetrics());
    }

    #[Test]
    public function theOldAggregatesAreUsedWhenMetricsIsNotNative(): void
    {
        $storage = new BothApisStorage();
        $spec    = Specification::new();

        self::assertSame(11, StorageApi::averageWaitTime($storage, $spec, false));
        self::assertSame(12, StorageApi::averageHandlingTime($storage, $spec, false));
        self::assertSame(13, StorageApi::count($storage, $spec, false));
        self::assertSame(
            ['success_count' => 13, 'failure_count' => 0, 'average_wait_time' => 11, 'average_handling_time' => 12],
            StorageApi::metrics($storage, $spec, false),
        );
    }

    #[Test]
    public function metricsAreUsedWhenNative(): void
    {
        $storage = new BothApisStorage();
        $spec    = Specification::new();

        self::assertSame(21, StorageApi::averageWaitTime($storage, $spec, true));
        self::assertSame(22, StorageApi::averageHandlingTime($storage, $spec, true));
        self::assertSame(7, StorageApi::count($storage, $spec, true));
        self::assertSame(
            ['success_count' => 3, 'failure_count' => 4, 'average_wait_time' => 21, 'average_handling_time' => 22],
            StorageApi::metrics($storage, $spec, true),
        );
    }

    #[Test]
    public function theDecoratorFollowsTheForcedGeneration(): void
    {
        $spec   = Specification::new();
        $legacy = $this->decorator(new BothApisStorage(), false);
        $native = $this->decorator(new BothApisStorage(), true);

        self::assertSame([11, 12, 13], [$legacy->averageWaitTime($spec), $legacy->averageHandlingTime($spec), $legacy->count($spec)]);
        self::assertSame(13, $legacy->metrics($spec)['success_count']);
        self::assertSame([21, 22, 7], [$native->averageWaitTime($spec), $native->averageHandlingTime($spec), $native->count($spec)]);
        self::assertSame(4, $native->metrics($spec)['failure_count']);
    }

    #[Test]
    public function flowDelegatesWhereTheModelExists(): void
    {
        if (!class_exists(Flow::class)) {
            self::markTestSkipped('The Flow model needs zenstruck/messenger-monitor-bundle 0.8.');
        }

        $this->decorator(new BothApisStorage(), true)->flow('abc');
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aStoredInputStampNeverReachesTheStorage(): void
    {
        $inner   = new BothApisStorage();
        $storage = $this->decorator($inner, false);
        $stamp   = $this->inputStamp();
        $storage->save(new Envelope(new DemoMessage(), [new DelayStamp(5), $stamp]), new Results([]));

        self::assertCount(1, $inner->envelopes);
        self::assertArrayNotHasKey(StoredInput::STAMP, $inner->envelopes[0]->all());
        self::assertNotNull($inner->envelopes[0]->last(DelayStamp::class), 'other stamps are kept');
    }

    #[Test]
    public function stripLeavesAnEnvelopeWithoutTheStampAlone(): void
    {
        $envelope = new Envelope(new DemoMessage(), [new DelayStamp(5)]);

        self::assertSame($envelope->all(), StoredInput::strip($envelope)->all());
    }

    private function decorator(BothApisStorage $inner, bool $nativeMetrics): ToggleableMonitorStorage
    {
        $switch = new RecordingSwitch(new CacheMonitorSettingsStore(new ArrayAdapter(), new MonitorSettings()), new MockClock());

        return new ToggleableMonitorStorage($inner, $switch, new Redactor(), [], true, null, $nativeMetrics);
    }

    /**
     * The real stamp (zenstruck 0.8 only: older versions cannot store the input at all).
     */
    private function inputStamp(): StampInterface
    {
        $class = $this->stampClass();
        if (!class_exists($class)) {
            self::markTestSkipped('StoredInputStamp needs zenstruck/messenger-monitor-bundle 0.8.');
        }

        /** @var StampInterface $stamp */
        $stamp = new $class(['secret' => 'payload']);

        return $stamp;
    }

    /**
     * @return class-string
     */
    private function stampClass(): string
    {
        /** @var class-string $class */
        $class = StoredInput::STAMP;

        return $class;
    }
}
