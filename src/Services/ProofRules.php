<?php

namespace App\Services;

/**
 * Deadlines of a review round, without a database. All dates are calendar days (Y-m-d) in Europe/Zagreb.
 * $sends are the rows of book_send for the round, oldest first.
 */
class ProofRules
{
    public const STATUS_PROCESS = 2;
    public const STATUS_CORRECT = 3;
    public const STATUS_FINISHED = 4;
    public const STATUS_PAUSED = 5;

    public const LINK_DAYS = 7;

    public static function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date . ' UTC'))->modify("+$days days")->format('Y-m-d');
    }

    /** The day on which the reminder appears; null for a closed round. */
    public static function reminderOn(array $round, array $sends): ?string
    {
        if ($round['closed_on'] !== null) {
            return null;
        }
        if ($round['snooze_until'] !== null) {
            return $round['snooze_until'];
        }
        // Waiting for corrections counts from the download; a new link matters only before it
        $starts = [(string) $round['downloaded_on']];
        foreach ($sends as $send) {
            if ($send['kind'] === 'reminder' || $round['downloaded_on'] === null) {
                $starts[] = $send['sent_on'];
            }
        }
        return self::addDays(max($starts), (int) $round['reminder_days']);
    }

    public static function isDue(?string $reminderOn, string $today, ?int $bookStatus): bool
    {
        return $reminderOn !== null && $today >= $reminderOn
            && !in_array($bookStatus, [self::STATUS_PAUSED, self::STATUS_FINISHED], true);
    }

    /** What is known about the download: "corrections" (downloaded), "download" (not yet) or "unknown". */
    public static function reminderKind(array $round, array $sends): string
    {
        if ($round['downloaded_on'] !== null) {
            return 'corrections';
        }
        return self::lastPdf($sends)['method'] === 'link' ? 'download' : 'unknown';
    }

    /** The last sending of the PDF by its date; it may have been entered later than a newer one. */
    public static function lastPdf(array $sends): array
    {
        $last = null;
        foreach ($sends as $send) {
            if ($send['kind'] !== 'reminder' && ($last === null || $send['sent_on'] >= $last['sent_on'])) {
                $last = $send;
            }
        }
        return $last;
    }

    public static function linkExpiresOn(array $sends): ?string
    {
        $links = array_column(array_filter($sends, fn($send) => $send['method'] === 'link'), 'sent_on');
        return $links ? self::addDays(max($links), self::LINK_DAYS) : null;
    }

    /** @return array{subject: string, body: string} */
    public static function reminderText(string $kind, string $title, string $name, string $sentOn): array
    {
        $date = (new \DateTimeImmutable($sentOn))->format('j F Y');
        $middle = [
            'download' => "On $date I sent you a link to the PDF of your book '$title' for review. It seems that the file has not been downloaded yet.\n\n"
                . "Could you please let me know whether you received my message, and whether you need a new link?",
            'unknown' => "On $date I sent you the PDF of your book '$title' for review.\n\n"
                . "Could you please let me know whether it reached you, and when I could expect your corrections?",
            'corrections' => "I hope that the review of the PDF of your book '$title', which I sent you on $date, is going well.\n\n"
                . "Could you please let me know when I could expect your corrections, or whether you approve the book as it is?",
        ][$kind];

        return [
            'subject' => $title . ' - PDF for review',
            'body' => "Dear $name,\n\n$middle\n\nYours sincerely,\nDanko",
        ];
    }
}
