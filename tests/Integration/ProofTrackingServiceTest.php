<?php

use App\Database\Database;
use App\Exceptions\ProofTrackingException;
use App\Services\ProofTrackingService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../autoload.php';

/** Krugovi i događaji iz docs/pracenje-verzija.md na testnoj bazi. */
class ProofTrackingServiceTest extends TestCase
{
    private \PDO $pdo;
    private ProofTrackingService $service;
    private string $today = '2027-01-01';
    private int $book;
    private int $ana;
    private int $marko;

    protected function setUp(): void
    {
        try {
            $database = Database::getInstance(['host' => getenv('DB_HOST'), 'database' => getenv('DB_NAME'),
                'username' => getenv('DB_USER'), 'password' => getenv('DB_PASS')]);
            $this->pdo = $database->getConnection();
            $this->pdo->query('SELECT 1 FROM book_event LIMIT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('Testna baza ili tablice praćenja nisu dostupne: ' . $e->getMessage());
        }
        $this->service = new ProofTrackingService($database, fn() => $this->today);
        $this->ana = $this->insert("INSERT INTO author (fname, name, email) VALUES ('Ana', 'ProofTmp', 'ana@example.org')");
        $this->marko = $this->insert("INSERT INTO author (fname, name) VALUES ('Marko', 'ProofTmp')");
        $this->book = $this->insert("INSERT INTO book (title, id_status) VALUES ('ProofTmp', 3)");
        foreach ([$this->ana, $this->marko] as $person) {
            $this->pdo->exec("INSERT INTO book_author (id_book, id_author) VALUES ({$this->book}, $person)");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->book)) {
            $this->pdo->exec("DELETE FROM book WHERE id = {$this->book}");
            $this->pdo->exec("DELETE FROM author WHERE name = 'ProofTmp'");
        }
    }

    private function insert(string $sql): int
    {
        $this->pdo->exec($sql);
        return (int) $this->pdo->lastInsertId();
    }

    private function state(): array
    {
        return $this->service->state($this->book);
    }

    private function act(string $action, array $data = [], ?string $token = null, ?string $operation = null): void
    {
        if ($action !== 'start') {
            $data += ['round' => $this->state()['rounds'][0]['id']];
        }
        $this->service->apply($this->book, $action, $data, $token ?? $this->state()['token'], $operation ?? bin2hex(random_bytes(16)), null);
    }

    private function start(array $data = []): void
    {
        $this->act('start', $data + ['version' => '3', 'contact' => $this->ana, 'date' => $this->today, 'method' => 'link', 'editor_ok' => '1']);
    }

    /** @return int HTTP code of the refusal */
    private function refused(callable $act): int
    {
        try {
            $act();
        } catch (ProofTrackingException $e) {
            return $e->getCode();
        }
        $this->fail('The action should have been refused');
    }

    private function history(): array
    {
        return $this->pdo->query("SELECT id_status FROM history WHERE id_book = {$this->book} ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function bookStatus(): int
    {
        return (int) $this->pdo->query("SELECT id_status FROM book WHERE id = {$this->book}")->fetchColumn();
    }

    public function testK19BookWithoutARoundHasNoReminderEvenInStatusCorrect(): void
    {
        $this->today = '2030-01-01';
        $this->assertSame([], $this->state()['rounds']);
        $this->assertSame([], $this->service->summaries([$this->book]));
        $this->assertNotContains($this->book, $this->service->dueBookIds());
    }

    public function testK07FirstRoundNeedsTheEditorsApproval(): void
    {
        $this->assertSame(422, $this->refused(fn() => $this->start(['editor_ok' => ''])));
        $this->assertSame([], $this->state()['rounds']);
        $this->start(['round' => '2']);
        $round = $this->state()['rounds'][0];
        $this->assertSame(['3', 2, 'Ana ProofTmp', '2027-01-08'],
            [$round['version'], $round['round_no'], $round['contact_name'], $round['reminder_on']]);
        $this->assertSame([], $this->history(), 'The book was already with the author');
    }

    public function testReminderIsDueOnTheSeventhDayAndPausedBookHasNone(): void
    {
        $this->start();
        $this->today = '2027-01-07';
        $this->assertNotContains($this->book, $this->service->dueBookIds());
        $this->today = '2027-01-08';
        $this->assertContains($this->book, $this->service->dueBookIds());
        $this->assertTrue($this->service->summaries([$this->book])[$this->book]['due']);
        $this->pdo->exec("UPDATE book SET id_status = 5 WHERE id = {$this->book}");
        $this->assertNotContains($this->book, $this->service->dueBookIds());
        $this->assertFalse($this->state()['rounds'][0]['due']);
        $this->pdo->exec("UPDATE book SET id_status = 3 WHERE id = {$this->book}");
        $this->assertContains($this->book, $this->service->dueBookIds(), 'Overdue again right after the pause');
    }

    public function testK03SecondDownloadDoesNotMoveTheTermAndACorrectedDateKeepsTheOldOneInTheLog(): void
    {
        $this->start();
        $this->today = '2027-01-10';
        $round = $this->state()['rounds'][0]['id'];
        $this->act('downloaded', ['round' => $round, 'date' => '2027-01-05']);
        $this->assertSame(422, $this->refused(fn() => $this->act('downloaded', ['round' => $round, 'date' => '2027-01-09'])));
        $this->assertSame('2027-01-12', $this->state()['rounds'][0]['reminder_on']);

        $this->act('download_date', ['round' => $round, 'date' => '2027-01-04']);
        $this->assertSame('2027-01-11', $this->state()['rounds'][0]['reminder_on']);
        $this->assertSame(['old' => '2027-01-05', 'new' => '2027-01-04'], $this->state()['events'][0]['details']);
        $this->act('download_date', ['round' => $round, 'date' => '']);
        $this->assertNull($this->state()['rounds'][0]['downloaded_on']);
    }

    public function testSentDateCanBeCorrected(): void
    {
        $this->today = '2027-01-10';
        $this->start();
        $this->act('sent_date', ['date' => '2027-01-02']);
        $this->assertSame(['2027-01-02', '2027-01-09'],
            [$this->state()['rounds'][0]['started_on'], $this->state()['rounds'][0]['reminder_on']]);
    }

    public function testK05K27K28CorrectionsCloseTheRoundAndANewVersionOpensTheNextOne(): void
    {
        $this->start();
        $this->today = '2027-01-18';
        $this->act('corrections', ['date' => '2027-01-18']);
        $this->assertSame(3, $this->bookStatus(), 'The status changes only when asked');
        $summary = $this->service->summaries([$this->book])[$this->book];
        $this->assertSame([false, 'corrections', false], [$summary['open'], $summary['outcome'], $summary['due']]);

        $this->today = '2027-01-22';
        $this->start(['version' => '4', 'editor_ok' => '']);
        [$new, $old] = $this->state()['rounds'];
        $this->assertSame(['4', 2, null], [$new['version'], $new['round_no'], $new['outcome']]);
        $this->assertSame(['corrections', '2027-01-18', null], [$old['outcome'], $old['closed_on'], $old['reminder_on']]);
        $this->assertSame([3], array_map('intval', $this->history()));
    }

    public function testStatusGoesToProcessWithTheCorrectionsAndBackWithTheNextVersion(): void
    {
        $this->start();
        $this->act('corrections', ['date' => $this->today, 'set_process' => '1']);
        $this->assertSame(2, $this->bookStatus());
        $this->start(['version' => '4']);
        $this->assertSame(3, $this->bookStatus());
        $this->assertSame([2, 3], array_map('intval', $this->history()));
    }

    public function testNewVersionBeforeTheAnswerSupersedesTheOpenRound(): void
    {
        $this->start();
        $this->assertSame(422, $this->refused(fn() => $this->start()), 'The same version is not a new round');
        $this->assertSame(422, $this->refused(fn() => $this->start(['version' => '2'])), 'Versions only go up');
        $this->start(['version' => '4']);
        $this->assertSame([null, 'superseded'], array_column($this->state()['rounds'], 'outcome'));
    }

    public function testK20AnotherContactMeansANewRoundWithTheSameVersion(): void
    {
        $this->start();
        $this->assertSame(422, $this->refused(fn() => $this->act('cancel', ['date' => $this->today, 'reason' => ' '])));
        $this->act('cancel', ['date' => $this->today, 'reason' => 'Marko takes over']);
        $this->start(['contact' => $this->marko]);
        $this->assertSame(['Marko ProofTmp', 'Ana ProofTmp'], array_column($this->state()['rounds'], 'contact_name'));
        $this->assertSame(['3', '3'], array_column($this->state()['rounds'], 'version'));
        $this->pdo->exec("DELETE FROM author WHERE id = {$this->ana}");
        $this->assertSame('Ana ProofTmp', $this->state()['rounds'][1]['contact_name'], 'The old round keeps the name');
    }

    public function testContactMustBeOnTheBook(): void
    {
        $stranger = $this->insert("INSERT INTO author (fname, name) VALUES ('X', 'ProofTmp')");
        $this->assertSame(422, $this->refused(fn() => $this->start(['contact' => $stranger])));
    }

    public function testK17LateDownloadIsKeptWithItsDateAndDoesNotReopenTheRound(): void
    {
        $this->start();
        $this->today = '2027-01-05';
        $this->act('corrections', ['date' => '2027-01-04']);
        $this->act('downloaded', ['round' => $this->state()['rounds'][0]['id'], 'date' => '2027-01-02']);
        $round = $this->state()['rounds'][0];
        $this->assertSame(['2027-01-02', 'corrections', '2027-01-04', null],
            [$round['downloaded_on'], $round['outcome'], $round['closed_on'], $round['reminder_on']]);
        $this->assertSame('2027-01-02', $this->state()['events'][0]['happened_on']);
    }

    public function testReminderRenewalSnoozeAndOwnTerm(): void
    {
        $this->start();
        $reminder = fn() => $this->state()['rounds'][0]['reminder_on'];
        $this->today = '2027-01-09';
        $this->act('renewal', ['date' => '2027-01-09', 'method' => 'link']);
        $this->assertSame('2027-01-16', $reminder());
        $this->assertSame(1, $this->state()['rounds'][0]['round_no']);
        $this->act('snooze', ['date' => '2027-01-26']);
        $this->assertSame('2027-01-26', $reminder());
        $this->assertSame(422, $this->refused(fn() => $this->act('snooze', ['date' => '2027-01-09'])), 'Only a later day');
        $this->today = '2027-01-26';
        $this->act('reminder', ['date' => '2027-01-26', 'body' => 'Dear Ana']);
        $this->assertSame('2027-02-02', $reminder(), 'The reminder ends the snooze');
        $this->act('days', ['days' => '10']);
        $this->assertSame('2027-02-05', $reminder());
        $this->assertSame(422, $this->refused(fn() => $this->act('days', ['days' => '0'])));
    }

    public function testClosedByMistakeCanBeReopened(): void
    {
        $this->start();
        $this->act('approved', ['date' => $this->today]);
        $this->assertSame(422, $this->refused(fn() => $this->act('reminder', ['date' => $this->today])), 'Closed');
        $this->act('reopen');
        $this->assertSame([null, '2027-01-08'], [$this->state()['rounds'][0]['outcome'], $this->state()['rounds'][0]['reminder_on']]);
        $this->assertSame(422, $this->refused(fn() => $this->act('reopen')));
    }

    public function testK12TheSameClickTwiceIsRecordedOnce(): void
    {
        $this->start();
        $token = $this->state()['token'];
        $operation = bin2hex(random_bytes(16));
        foreach ([1, 2] as $attempt) {
            $this->act('reminder', ['date' => $this->today], $token, $operation);
        }
        $this->assertSame(['reminder', 'started'], array_column($this->state()['events'], 'type'));
    }

    public function testAnotherTabWithAnOldStateIsRefused(): void
    {
        $this->start();
        $old = $this->state()['token'];
        $this->act('snooze', ['date' => '2027-01-20']);
        $this->assertSame(409, $this->refused(fn() => $this->act('corrections', ['date' => $this->today], $old)));
        $this->assertNull($this->state()['rounds'][0]['outcome']);
    }

    public function testDatesMustBeRealNotInTheFutureAndNotBeforeTheSending(): void
    {
        $this->start();
        foreach (['2027-02-30', '', 'x', '2027-01-02', '2026-12-31'] as $date) {
            $this->assertSame(422, $this->refused(fn() => $this->act('corrections', ['date' => $date])), $date);
        }
        $this->assertSame(422, $this->refused(fn() => $this->act('nonsense')));
        $this->assertSame(1, count($this->state()['events']));
    }

    public function testPT01AnActionForAnotherRoundIsRefusedEvenWithACurrentToken(): void
    {
        $this->start();
        $seen = $this->state()['rounds'][0]['id'];
        $this->start(['version' => '4']);
        foreach (['corrections', 'approved', 'cancel', 'reminder', 'renewal', 'snooze', 'days', 'sent_date'] as $action) {
            $data = ['round' => $seen, 'date' => $this->today, 'reason' => 'x', 'method' => 'link', 'days' => '9'];
            $this->assertSame(409, $this->refused(fn() => $this->act($action, $data)), $action);
        }
        $this->act('corrections', ['date' => $this->today]);
        $this->assertSame(409, $this->refused(fn() => $this->act('reopen', ['round' => $seen])));
    }

    public function testPT01TheStateIsReadFromOneMoment(): void
    {
        $this->start();
        $other = new \PDO('mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASS'));
        // Another device saves an event after the rounds were read ("today" is asked for between the two queries)
        $calls = 0;
        $service = new ProofTrackingService(Database::getInstance(), function () use ($other, &$calls) {
            if ($calls++ === 0) {
                $other->exec("INSERT INTO book_event (id_book, type, happened_on) VALUES ({$this->book}, 'days', '2027-01-01')");
            }
            return $this->today;
        });
        $state = $service->state($this->book);
        $this->assertSame(['started'], array_column($state['events'], 'type'));
        $this->assertSame(['days', 'started'], array_column($this->state()['events'], 'type'));
    }

    public function testPT02AStatusChangedMeanwhileIsNotOverwritten(): void
    {
        $this->start();
        $token = $this->state()['token'];
        $this->pdo->exec("UPDATE book SET id_status = 5 WHERE id = {$this->book}");
        $this->assertSame(409, $this->refused(fn() => $this->act('corrections', ['date' => $this->today, 'set_process' => '1'], $token)));
        $this->assertSame([5, null], [$this->bookStatus(), $this->state()['rounds'][0]['outcome']]);
        $this->act('corrections', ['date' => $this->today, 'set_process' => '1']);
        $this->assertSame(2, $this->bookStatus(), 'Confirmed again with the new status in view');
    }

    public function testPT03AnOlderReminderEnteredLaterKeepsTheSnooze(): void
    {
        $this->start();
        $this->today = '2027-01-10';
        $this->act('snooze', ['date' => '2027-01-26']);
        $this->today = '2027-01-12';
        $this->act('reminder', ['date' => '2027-01-08']);
        $this->assertSame('2027-01-26', $this->state()['rounds'][0]['reminder_on']);
        $this->act('reminder', ['date' => '2027-01-12']);
        $this->assertSame('2027-01-19', $this->state()['rounds'][0]['reminder_on']);
    }

    public function testPT04ADownloadOfAnOlderVersionDoesNotTouchTheNewOne(): void
    {
        $this->start();
        $old = $this->state()['rounds'][0]['id'];
        $this->today = '2027-01-10';
        $this->start(['version' => '4', 'date' => '2027-01-08']);
        $this->act('downloaded', ['round' => $old, 'date' => '2027-01-03']);
        $this->assertSame([null, '2027-01-03'], array_column($this->state()['rounds'], 'downloaded_on'));
        $this->assertSame('2027-01-15', $this->state()['rounds'][0]['reminder_on']);
    }

    public function testPT05ANewVersionCannotBeSentBeforeThePreviousRoundEnded(): void
    {
        $this->start();
        $this->today = '2027-01-20';
        $this->act('corrections', ['date' => '2027-01-18']);
        $this->assertSame(422, $this->refused(fn() => $this->start(['version' => '4', 'date' => '2027-01-12'])));
        $this->start(['version' => '4', 'date' => '2027-01-19']);
        $this->assertSame(422, $this->refused(fn() => $this->act('sent_date', ['date' => '2027-01-17'])));
        $this->act('sent_date', ['date' => '2027-01-18']);
        $this->assertSame('2027-01-18', $this->state()['rounds'][0]['started_on']);
    }

    public function testPT05CorrectingTheSendingDateAlsoMovesTheEndOfTheReplacedRound(): void
    {
        $this->start();
        $this->today = '2027-01-12';
        $this->start(['version' => '4']);
        $this->act('sent_date', ['date' => '2027-01-11']);
        $this->assertSame(['2027-01-11', '2027-01-11'], [$this->state()['rounds'][0]['started_on'], $this->state()['rounds'][1]['closed_on']]);
        $this->assertSame(422, $this->refused(fn() => $this->act('sent_date', ['date' => '2026-12-31'])));
    }

    public function testPT06TheTextNamesTheLastSendingOfThePdf(): void
    {
        $this->start(['method' => 'other']);
        $this->today = '2027-01-20';
        $this->act('renewal', ['date' => '2027-01-12', 'method' => 'link']);
        $this->assertStringContainsString('On 12 January 2027 I sent you a link', $this->state()['reminder']['body']);
        $this->act('renewal', ['date' => '2027-01-05', 'method' => 'other']);
        $this->assertStringContainsString('On 12 January 2027 I sent you a link', $this->state()['reminder']['body'], 'Entered later, sent earlier');
    }

    public function testDeletingTheBookDeletesItsTracking(): void
    {
        $this->start();
        $this->pdo->exec("DELETE FROM book WHERE id = {$this->book}");
        $this->assertNull($this->service->state($this->book));
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM book_event WHERE id_book = {$this->book}")->fetchColumn());
    }
}
