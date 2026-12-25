<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooPreOrders;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The pre-order settings of one product or variation (pure, WordPress-free). The public contract the importer
 * writes: change it only compatibly.
 *
 * - `releaseDate`: when it ships (UTC); null when the store gave none.
 * - `message`: shown instead of the stock text; `{date}` is replaced by the release date.
 * - `limit`: how many units may be pre-ordered in all; null for no limit.
 * - `payment`: paid at checkout, or on release.
 * - `endsOnRelease`: on the release date the product stops being a pre-order and sells normally; otherwise it
 *   stays a pre-order until someone turns it off.
 */
final readonly class PreOrder
{
    public const DATE_PLACEHOLDER = '{date}';
    private const STORED_DATE = 'Y-m-d\TH:i:s\Z';
    /** What WordPress on SQLite makes of a stored date. */
    private const SQLITE_DATE = 'Y-m-d H:i:s';

    public ?string $message;
    public ?DateTimeImmutable $releaseDate;

    public function __construct(
        ?DateTimeImmutable $releaseDate = null,
        ?string $message = null,
        public ?int $limit = null,
        public Payment $payment = Payment::Upfront,
        public bool $endsOnRelease = true,
    ) {
        $this->releaseDate = $releaseDate?->setTimezone(new DateTimeZone('UTC'));
        $message = $message === null ? '' : trim($message);
        $this->message = $message === '' ? null : $message;
        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('A pre-order limit is at least 1; use null for no limit.');
        }
        if ($endsOnRelease && $this->releaseDate === null && $payment === Payment::OnRelease) {
            throw new InvalidArgumentException('Payment on release needs a release date.');
        }
    }

    /** Whether it is still a pre-order at this moment (an ending pre-order stops at its release date). */
    public function activeAt(DateTimeImmutable $now): bool
    {
        return !$this->endsOnRelease || $this->releaseDate === null || $now < $this->releaseDate;
    }

    /** Units that may still be pre-ordered, given how many are already on orders; null for no limit. */
    public function remaining(int $ordered): ?int
    {
        return $this->limit === null ? null : max(0, $this->limit - $ordered);
    }

    /**
     * The message with its date filled in by the given formatter; null when there is no message.
     *
     * @param callable(DateTimeImmutable): string $formatDate
     */
    public function messageText(callable $formatDate): ?string
    {
        if ($this->message === null) {
            return null;
        }
        $date = $this->releaseDate === null ? '' : $formatDate($this->releaseDate);

        return trim(str_replace(self::DATE_PLACEHOLDER, $date, $this->message));
    }

    public function equals(self $other): bool
    {
        return $this->toMeta() === $other->toMeta();
    }

    /**
     * The stored form, meta key => value (all present while it is a pre-order).
     *
     * @return array<string, string|null>
     */
    public function toMeta(): array
    {
        return [
            MetaKeys::ENABLED => MetaKeys::YES,
            MetaKeys::RELEASE_DATE => $this->releaseDate?->format(self::STORED_DATE),
            MetaKeys::MESSAGE => $this->message,
            MetaKeys::LIMIT => $this->limit === null ? null : (string) $this->limit,
            MetaKeys::PAYMENT => $this->payment->value,
            MetaKeys::ENDS_ON_RELEASE => $this->endsOnRelease ? MetaKeys::YES : MetaKeys::NO,
        ];
    }

    /**
     * Reads the stored form back; null when the product isn't a pre-order. Unreadable values are their defaults.
     *
     * @param callable(string): mixed $meta meta key => stored value ('' when absent)
     */
    public static function fromMeta(callable $meta): ?self
    {
        if ($meta(MetaKeys::ENABLED) !== MetaKeys::YES) {
            return null;
        }
        $date = $meta(MetaKeys::RELEASE_DATE);
        $format = is_string($date) && str_contains($date, 'T') ? self::STORED_DATE : self::SQLITE_DATE;
        $release = is_string($date) ? DateTimeImmutable::createFromFormat($format, $date, new DateTimeZone('UTC')) : false;
        $limit = $meta(MetaKeys::LIMIT);
        $limit = is_string($limit) && ctype_digit($limit) && (int) $limit > 0 ? (int) $limit : null;
        $payment = $meta(MetaKeys::PAYMENT);
        $payment = (is_string($payment) ? Payment::tryFrom($payment) : null) ?? Payment::Upfront;
        $message = $meta(MetaKeys::MESSAGE);
        $release = $release === false ? null : $release;
        $endsOnRelease = $meta(MetaKeys::ENDS_ON_RELEASE) !== MetaKeys::NO;
        if ($release === null && $payment === Payment::OnRelease && $endsOnRelease) {
            $payment = Payment::Upfront;
        }

        return new self($release, is_string($message) ? $message : null, $limit, $payment, $endsOnRelease);
    }
}
