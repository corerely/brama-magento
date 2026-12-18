<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

/**
 * Times for the admin page, in the shop's timezone (Stores › Configuration › General › Locale
 * Options), as the admin reads them: "Today, 10:10:22" and "3 min ago". The engine writes UTC.
 */
final class LocalTime
{
    /** How the engine writes a time in its messages (Status::utc()). */
    private const ENGINE_UTC = '/\b(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) UTC\b/';

    public function __construct(private readonly \DateTimeZone $zone, private readonly int $now)
    {
    }

    public static function in(string $zone, int $now): self
    {
        try {
            return new self(new \DateTimeZone($zone), $now);
        } catch (\Exception) {
            return new self(new \DateTimeZone('UTC'), $now);
        }
    }

    public function zone(): string
    {
        return $this->zone->getName();
    }

    public function now(): int
    {
        return $this->now;
    }

    /** "Today, 10:10:22", "Yesterday, 23:59:01", "15 Dec, 10:10:22" or, another year, "15 Dec 2025, 10:10:22". */
    public function at(int $time, bool $seconds = true): string
    {
        return $this->format($time, $seconds, true);
    }

    /** "15 Dec, 10:10:22", for the middle of a sentence. */
    public function date(int $time): string
    {
        return $this->format($time, true, false);
    }

    private function format(int $time, bool $seconds, bool $nearby): string
    {
        $at = $this->local($time);
        $clock = $at->format($seconds ? 'H:i:s' : 'H:i');
        $today = $this->local($this->now)->setTime(0, 0);
        $day = $at->setTime(0, 0);

        return match (true) {
            !$nearby => $at->format($at->format('Y') === $today->format('Y') ? 'j M' : 'j M Y') . ", {$clock}",
            $day == $today => "Today, {$clock}",
            $day == $today->modify('-1 day') => "Yesterday, {$clock}",
            $day == $today->modify('+1 day') => "Tomorrow, {$clock}",
            $at->format('Y') === $today->format('Y') => $at->format('j M') . ", {$clock}",
            default => $at->format('j M Y') . ", {$clock}",
        };
    }

    /** "just now", "3 min ago", "in 2 min", "5 h ago", "2 days ago". */
    public function relative(int $time): string
    {
        $seconds = $time - $this->now;
        $span = abs($seconds);
        if ($span < 45) {
            return $seconds > 0 ? 'in under a minute' : 'just now';
        }
        $amount = match (true) {
            $span < 3600 => max(1, (int) round($span / 60)) . ' min',
            $span < 86400 => (int) floor($span / 3600) . ' h',
            default => ($days = (int) floor($span / 86400)) . ($days === 1 ? ' day' : ' days'),
        };

        return $seconds > 0 ? "in {$amount}" : "{$amount} ago";
    }

    /** For a <time datetime> attribute: ISO 8601 with the offset. */
    public function iso(int $time): string
    {
        return $this->local($time)->format(\DATE_ATOM);
    }

    /** For a tooltip: the same moment in UTC, as the engine and the CLI write it. */
    public static function utc(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time) . ' UTC';
    }

    /** An engine message with each UTC time in it rewritten as a local one. */
    public function localize(string $message): string
    {
        return (string) preg_replace_callback(self::ENGINE_UTC, function (array $m): string {
            $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $m[1], new \DateTimeZone('UTC'));

            return $time === false ? $m[0] : $this->date($time->getTimestamp());
        }, $message);
    }

    private function local(int $time): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone($this->zone);
    }
}
