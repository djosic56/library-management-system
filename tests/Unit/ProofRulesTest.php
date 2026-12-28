<?php

use App\Services\ProofRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../autoload.php';

/** Rokovi iz docs/pracenje-verzija.md (poglavlje 6), s datumima iz primjera i kriterija K. */
class ProofRulesTest extends TestCase
{
    private const OPEN = ['closed_on' => null, 'downloaded_on' => null, 'reminder_days' => 7, 'snooze_until' => null];

    private static function sends(string ...$sends): array
    {
        return array_map(function ($send) {
            [$kind, $date, $method] = explode(' ', $send) + [2 => null];
            return ['kind' => $kind, 'sent_on' => $date, 'method' => $method];
        }, $sends);
    }

    public static function deadlines(): array
    {
        $sent = 'version 2027-01-01 link';
        return [
            'not downloaded: from the sending' => ['2027-01-08', [], [$sent]],
            'K02 downloaded: from the download' => ['2027-01-12', ['downloaded_on' => '2027-01-05'], [$sent]],
            'a reminder starts a new term' => ['2027-01-24', ['downloaded_on' => '2027-01-09'], [$sent, 'reminder 2027-01-08', 'reminder 2027-01-17']],
            'example A: download after a reminder' => ['2027-01-16', ['downloaded_on' => '2027-01-09'], [$sent, 'reminder 2027-01-08', 'renewal 2027-01-08 link']],
            'K21 renewal before the download starts a new wait' => ['2027-01-16', [], [$sent, 'renewal 2027-01-09 link']],
            'K21 renewal after the download changes nothing' => ['2027-01-12', ['downloaded_on' => '2027-01-05'], [$sent, 'renewal 2027-01-09 link']],
            'K14 snooze wins over the regular term' => ['2027-01-26', ['downloaded_on' => '2027-01-01', 'snooze_until' => '2027-01-26'], [$sent]],
            'own term for the round' => ['2027-01-15', ['reminder_days' => 14], [$sent]],
            'K04 over the change to summer time' => ['2027-03-31', [], ['version 2027-03-24 link']],
            'K28 a closed round has no term' => [null, ['closed_on' => '2027-01-04'], [$sent]],
        ];
    }

    #[DataProvider('deadlines')]
    public function testReminderDate(?string $expected, array $round, array $sends): void
    {
        $this->assertSame($expected, ProofRules::reminderOn($round + self::OPEN, self::sends(...$sends)));
    }

    public function testK04TheReminderShowsOnTheSeventhDayAndNotOnTheSixth(): void
    {
        $this->assertFalse(ProofRules::isDue('2027-01-08', '2027-01-07', 3));
        $this->assertTrue(ProofRules::isDue('2027-01-08', '2027-01-08', 3));
        $this->assertTrue(ProofRules::isDue('2027-01-08', '2027-02-01', 3));
        $this->assertFalse(ProofRules::isDue(null, '2027-02-01', 3));
    }

    public function testK29PausedAndFinishedBooksHaveNoReminderAndAPausedOneGetsItBack(): void
    {
        $this->assertFalse(ProofRules::isDue('2027-01-08', '2027-01-20', ProofRules::STATUS_PAUSED));
        $this->assertFalse(ProofRules::isDue('2027-01-08', '2027-01-20', ProofRules::STATUS_FINISHED));
        $this->assertTrue(ProofRules::isDue('2027-01-08', '2027-01-20', 2));
    }

    public function testK26TheTextNeverClaimsMoreThanIsKnown(): void
    {
        $kind = fn(array $round, string ...$sends) => ProofRules::reminderKind($round + self::OPEN, self::sends(...$sends));
        $this->assertSame('download', $kind([], 'version 2027-01-01 link'));
        $this->assertSame('unknown', $kind([], 'version 2027-01-01 other'));
        $this->assertSame('unknown', $kind([], 'version 2027-01-01 link', 'renewal 2027-01-03 other', 'reminder 2027-01-10'));
        $this->assertSame('download', $kind([], 'version 2027-01-01 other', 'renewal 2027-01-12 link', 'renewal 2027-01-05 other'), 'By date, not by order of entry');
        $this->assertSame('corrections', $kind(['downloaded_on' => '2027-01-02'], 'version 2027-01-01 other'));

        $text = fn(string $kind) => ProofRules::reminderText($kind, 'My Book', 'Ana Kovač', '2027-01-01');
        $this->assertStringContainsString('not been downloaded', $text('download')['body']);
        $this->assertStringNotContainsString('download', $text('unknown')['body']);
        foreach (['download', 'unknown', 'corrections'] as $each) {
            $this->assertStringContainsString('My Book', $text($each)['subject']);
            $this->assertStringContainsString('Dear Ana Kovač', $text($each)['body']);
            $this->assertStringNotContainsString('http', $text($each)['body'], 'K23: no link');
        }
    }

    public function testK23TheLinkLastsSevenDaysFromTheLastSendingWithALink(): void
    {
        $this->assertSame('2027-01-08', ProofRules::linkExpiresOn(self::sends('version 2027-01-01 link', 'reminder 2027-01-08')));
        $this->assertSame('2027-01-16', ProofRules::linkExpiresOn(self::sends('version 2027-01-01 link', 'renewal 2027-01-09 link')));
        $this->assertNull(ProofRules::linkExpiresOn(self::sends('version 2027-01-01 other')));
    }
}
