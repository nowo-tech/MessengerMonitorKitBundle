<?php

declare(strict_types=1);

namespace Nowo\MessengerMonitorKitBundle\Recording;

use Symfony\Component\Messenger\Envelope;

/**
 * Keeps raw message payloads out of the history table.
 *
 * zenstruck/messenger-monitor-bundle 0.8 can store the serialised message in the `input` column (opt-in through
 * `storage.store_input` or `EnableInputStoreStamp`) by adding a `StoredInputStamp` to the envelope. This bundle records
 * redacted, minimised rows only, so it removes that stamp before anything is written (RGPD: no raw personal data at
 * rest). The stamp class is named as a string because it does not exist on zenstruck 0.6/0.7.
 */
final class StoredInput
{
    public const STAMP = 'Zenstruck\Messenger\Monitor\Stamp\StoredInputStamp';

    /**
     * The envelope without the stored-input stamp (the same instance when it had none).
     */
    public static function strip(Envelope $envelope): Envelope
    {
        return $envelope->withoutAll(self::STAMP);
    }
}
