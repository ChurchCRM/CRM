<?php

namespace ChurchCRM\Service;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The date window GET /api/events lists: ?start and ?end (Y-m-d, end inclusive).
 *
 * With neither, the window runs from 12 months before today to 12 months after. With one,
 * the other is 12 months from it, so every request is bounded. Church wall-clock time,
 * like the stored event times.
 */
final class EventListWindow
{
    private const MONTHS = 12;

    /**
     * @param array<string, mixed> $query The request's query parameters.
     * @return array{0: string, 1: string} Y-m-d H:i:s bounds: start of the first day, end of the last.
     * @throws InvalidArgumentException when a date is not Y-m-d or start is after end
     */
    public static function fromQuery(array $query, ?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable('today');
        $start = self::parse($query['start'] ?? '');
        $end = self::parse($query['end'] ?? '');

        if ($start === null && $end === null) {
            $start = $today->modify('-' . self::MONTHS . ' months');
            $end = $today->modify('+' . self::MONTHS . ' months');
        } elseif ($start === null) {
            $start = $end->modify('-' . self::MONTHS . ' months');
        } elseif ($end === null) {
            $end = $start->modify('+' . self::MONTHS . ' months');
        }

        if ($start > $end) {
            throw new InvalidArgumentException(gettext('The start date must not be after the end date.'));
        }

        return [$start->format('Y-m-d 00:00:00'), $end->format('Y-m-d 23:59:59')];
    }

    private static function parse(mixed $value): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }

        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException(gettext('Dates must be written as YYYY-MM-DD.'));
        }

        return $date;
    }
}
