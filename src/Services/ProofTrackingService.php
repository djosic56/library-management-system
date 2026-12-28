<?php

namespace App\Services;

use App\Database\Database;
use App\Exceptions\ProofTrackingException;
use PDO;

/**
 * Tracks the PDF versions sent to the author of a book: rounds, sendings, reminders and their history.
 * Everything is entered by hand; nothing here sends mail. Rules: docs/pracenje-verzija.md.
 */
class ProofTrackingService
{
    private PDO $db;
    /** @var callable(): string */
    private $today;

    /** @param callable|null $today returns the current day, for tests */
    public function __construct(private Database $database, ?callable $today = null)
    {
        $this->db = $database->getConnection();
        $this->today = $today ?? fn() => (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Zagreb')))->format('Y-m-d');
    }

    /** Everything the tracking popup shows; null when the book does not exist. Rounds and events are newest first. */
    public function state(int $bookId): ?array
    {
        // One snapshot for all queries, so that the token always belongs to the rounds shown with it
        $this->database->beginTransaction();
        try {
            return $this->readState($bookId);
        } finally {
            $this->database->rollback();
        }
    }

    private function readState(int $bookId): ?array
    {
        $book = $this->rows('SELECT id, title, id_status FROM book WHERE id = ?', [$bookId])[0] ?? null;
        if ($book === null) {
            return null;
        }
        $rounds = $this->rounds('r.id_book = ?', [$bookId]);
        $events = $this->rows('SELECT e.id, e.id_round, e.type, e.happened_on, e.details, e.inserted, u.username
            FROM book_event e LEFT JOIN users u ON u.id = e.user_id WHERE e.id_book = ? ORDER BY e.id DESC', [$bookId]);
        foreach ($events as &$event) {
            $event['details'] = json_decode((string) $event['details'], true) ?? [];
        }
        unset($event);

        $current = $rounds[0] ?? null;
        $reminder = null;
        if ($current && $current['closed_on'] === null) {
            $email = $this->rows('SELECT email FROM author WHERE id = ?', [$current['id_contact']])[0]['email'] ?? null;
            $reminder = ['email' => $email]
                + ProofRules::reminderText($current['reminder_kind'], $book['title'], $current['contact_name'], ProofRules::lastPdf($current['sends'])['sent_on']);
        }

        return [
            'book' => $book,
            'today' => ($this->today)(),
            'token' => self::token($events[0]['id'] ?? 0, $book),
            'contacts' => $this->rows("SELECT a.id, CONCAT_WS(' ', a.fname, a.name) AS name FROM author a
                JOIN book_author ba ON ba.id_author = a.id WHERE ba.id_book = ? ORDER BY a.name, a.fname", [$bookId]),
            'rounds' => $rounds,
            'events' => $events,
            'reminder' => $reminder,
        ];
    }

    /**
     * The latest round of each book, for the list of books. Books without tracking are left out.
     * @return array<int, array> by book ID
     */
    public function summaries(array $bookIds): array
    {
        if (!$bookIds) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($bookIds), '?'));
        $rounds = $this->rounds("r.id IN (SELECT MAX(id) FROM book_round WHERE id_book IN ($marks) GROUP BY id_book)", array_values($bookIds));
        return array_column($rounds, null, 'id_book');
    }

    /** @return int[] books whose reminder should be sent now */
    public function dueBookIds(): array
    {
        return array_column(array_filter($this->rounds('r.closed_on IS NULL', []), fn($round) => $round['due']), 'id_book');
    }

    /**
     * Records one action. The book is locked, so two actions cannot mix; either everything is saved or nothing.
     * @param string $token state()['token'] that the user was looking at
     * @param string $operationId 32 hex characters, the same when the same click is sent again
     */
    public function apply(int $bookId, string $action, array $data, string $token, string $operationId, ?int $userId): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $operationId)) {
            throw new ProofTrackingException('Invalid request. Nothing was saved.');
        }
        $this->database->beginTransaction();
        try {
            $book = $this->rows('SELECT id, id_status FROM book WHERE id = ? FOR UPDATE', [$bookId])[0] ?? null;
            if ($book === null) {
                throw new ProofTrackingException('This book no longer exists.', 409);
            }
            if (!$this->rows('SELECT 1 FROM book_event WHERE operation_id = ? AND id_book = ?', [$operationId, $bookId])) {
                $last = (int) $this->rows('SELECT COALESCE(MAX(id), 0) AS id FROM book_event WHERE id_book = ?', [$bookId])[0]['id'];
                if (self::token($last, $book) !== $token) {
                    throw new ProofTrackingException('The tracking or the book status was changed in the meantime. Nothing was saved; check the current state and try again.', 409);
                }
                $this->perform($book, $action, $data, $operationId, $userId);
            }
            $this->database->commit();
        } catch (\Throwable $e) {
            if ($this->database->inTransaction()) {
                $this->database->rollback();
            }
            throw $e;
        }
    }

    /** Changes with every event and with the status of the book, which can also change outside the tracking. */
    private static function token(int|string $lastEvent, array $book): string
    {
        return $lastEvent . ':' . $book['id_status'];
    }

    private function perform(array $book, string $action, array $data, string $operationId, ?int $userId): void
    {
        $rounds = $this->rounds('r.id_book = ?', [$book['id']]);
        $latest = $rounds[0] ?? null;
        $open = $latest && $latest['closed_on'] === null ? $latest : null;
        $round = $open;
        $details = [];
        $day = ($this->today)();

        if (!in_array($action, ['start', 'downloaded', 'download_date'], true) && (int) ($data['round'] ?? 0) !== (int) ($latest['id'] ?? 0)) {
            throw new ProofTrackingException('This is no longer the current round. Nothing was saved; check the current state and try again.', 409);
        }
        if (in_array($action, ['reminder', 'renewal', 'snooze', 'days', 'sent_date', 'corrections', 'approved', 'cancel'], true) && !$open) {
            throw new ProofTrackingException('No round is open for this book.');
        }

        switch ($action) {
            case 'start':
                $day = $this->pastDay($data, $latest['closed_on'] ?? $latest['started_on'] ?? null, 'the previous round');
                [$round, $details] = $this->startRound($book, $latest, $open, $data, $day, $userId);
                break;

            case 'downloaded':
            case 'download_date':
                // Also for a closed round: the date is kept, the round stays closed
                $round = array_column($rounds, null, 'id')[(int) ($data['round'] ?? 0)] ?? null;
                if (!$round) {
                    throw new ProofTrackingException('Unknown round.');
                }
                if ($action === 'downloaded' && $round['downloaded_on'] !== null) {
                    throw new ProofTrackingException('The first download is already recorded.');
                }
                $new = $action === 'download_date' && ($data['date'] ?? null) === '' ? null : $this->pastDay($data, $round['started_on']);
                if ($action === 'download_date') {
                    $details = ['old' => $round['downloaded_on'], 'new' => $new];
                }
                $day = $new ?? $day;
                $this->updateRound($round, ['downloaded_on' => $new]);
                break;

            case 'sent_date':
                // A replaced round ended because of this sending, so its end moves together with it
                $previous = $rounds[1] ?? null;
                $replaced = $previous && $previous['outcome'] === 'superseded';
                $day = $this->pastDay($data, $previous[$replaced ? 'started_on' : 'closed_on'] ?? null, 'the previous round');
                $others = array_filter([...array_slice(array_column($open['sends'], 'sent_on'), 1), $open['downloaded_on']]);
                if ($others && $day > min($others)) {
                    throw new ProofTrackingException('The PDF cannot be sent after it was downloaded, renewed or reminded about.');
                }
                $details = ['old' => $open['started_on'], 'new' => $day];
                $this->updateRound($open, ['started_on' => $day]);
                if ($replaced) {
                    $this->updateRound($previous, ['closed_on' => $day]);
                }
                $this->run('UPDATE book_send SET sent_on = ? WHERE id = ?', [$day, $open['sends'][0]['id']]);
                break;

            case 'reminder':
                $day = $this->pastDay($data, $open['started_on']);
                $this->addSend($open['id'], 'reminder', null, $day, trim((string) ($data['body'] ?? '')) ?: null);
                // A reminder from before the postponement, entered only now, must not undo it
                $snoozedOn = $this->rows("SELECT MAX(happened_on) AS day FROM book_event WHERE id_round = ? AND type = 'snooze'", [$open['id']])[0]['day'];
                if ($snoozedOn === null || $day > $snoozedOn) {
                    $this->updateRound($open, ['snooze_until' => null]);
                }
                break;

            case 'renewal':
                $day = $this->pastDay($data, $open['started_on']);
                $details = ['method' => $this->method($data)];
                $this->addSend($open['id'], 'renewal', $details['method'], $day);
                break;

            case 'snooze':
                $until = $this->day($data);
                if ($until <= $day) {
                    throw new ProofTrackingException('Choose a day after today.');
                }
                $details = ['until' => $until];
                $this->updateRound($open, ['snooze_until' => $until]);
                break;

            case 'days':
                $days = $this->number($data['days'] ?? null, 1, 365, 'The number of days');
                $details = ['old' => (int) $open['reminder_days'], 'new' => $days];
                $this->updateRound($open, ['reminder_days' => $days]);
                break;

            case 'corrections':
            case 'approved':
                $day = $this->pastDay($data, $open['started_on']);
                $this->close($open, $action, $day);
                if ($action === 'corrections' && ($data['set_process'] ?? '') === '1') {
                    $this->setStatus($book, ProofRules::STATUS_PROCESS);
                }
                break;

            case 'cancel':
                $day = $this->pastDay($data, $open['started_on']);
                $reason = trim((string) ($data['reason'] ?? ''));
                if ($reason === '' || mb_strlen($reason) > 500) {
                    throw new ProofTrackingException('Enter the reason (up to 500 characters).');
                }
                $details = ['reason' => $reason];
                $this->close($open, 'cancelled', $day);
                break;

            case 'reopen':
                if (!$latest || $open) {
                    throw new ProofTrackingException('There is no closed round to reopen.');
                }
                $round = $latest;
                $details = ['outcome' => $latest['outcome'], 'closed_on' => $latest['closed_on']];
                $this->updateRound($latest, ['closed_on' => null, 'outcome' => null, 'open_book' => $book['id']]);
                $this->setStatus($book, ProofRules::STATUS_CORRECT);
                break;

            default:
                throw new ProofTrackingException('Unknown action.');
        }

        $type = ['start' => 'started', 'cancel' => 'cancelled', 'reopen' => 'reopened'][$action] ?? $action;
        $this->addEvent($book['id'], $round['id'], $type, $day, $details, $userId, $operationId);
    }

    /** @return array{array, array} the new round (only its ID) and the details for the event */
    private function startRound(array $book, ?array $latest, ?array $open, array $data, string $day, ?int $userId): array
    {
        $version = $this->number($data['version'] ?? null, 1, 999, 'The version');
        if (!$latest && ($data['editor_ok'] ?? '') !== '1') {
            throw new ProofTrackingException('Author proofs can start only after the editor has approved the book.');
        }
        if ($latest && $version < (int) $latest['version']) {
            throw new ProofTrackingException("Version $version is older than version {$latest['version']}, which was already sent.");
        }
        if ($open && $version === (int) $open['version']) {
            throw new ProofTrackingException('This version is already with the author. For the same PDF record a new link.');
        }
        $contact = $this->rows("SELECT a.id, CONCAT_WS(' ', a.fname, a.name) AS name FROM author a
            JOIN book_author ba ON ba.id_author = a.id WHERE ba.id_book = ? AND a.id = ?", [$book['id'], (int) ($data['contact'] ?? 0)])[0] ?? null;
        if (!$contact) {
            throw new ProofTrackingException('Choose the main contact among the people on the book.');
        }
        $method = $this->method($data);
        $roundNo = $latest ? (int) $latest['round_no'] + 1 : $this->number($data['round'] ?? 1, 1, 99, 'The round');
        $days = $this->number($data['days'] ?? 7, 1, 365, 'The number of days');

        if ($open) {
            $this->close($open, 'superseded', $day);
            $this->addEvent($book['id'], $open['id'], 'superseded', $day, ['version' => $version], $userId);
        }
        $this->run('INSERT IGNORE INTO book_version (id_book, version_tag, created_by) VALUES (?, ?, ?)', [$book['id'], (string) $version, $userId]);
        $versionId = $this->rows('SELECT id FROM book_version WHERE id_book = ? AND version_tag = ?', [$book['id'], (string) $version])[0]['id'];
        $this->run('INSERT INTO book_round (id_book, id_version, round_no, open_book, id_contact, contact_name, started_on, reminder_days)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$book['id'], $versionId, $roundNo, $book['id'], $contact['id'], $contact['name'], $day, $days]);
        $roundId = (int) $this->db->lastInsertId();
        $this->addSend($roundId, 'version', $method, $day);

        // Every further version is one more "correct." in the history; the first one may find the book already there
        $this->setStatus($book, ProofRules::STATUS_CORRECT, $latest !== null);

        return [['id' => $roundId], ['version' => $version, 'contact' => $contact['name'], 'method' => $method]
            + ($latest ? [] : ['editor_ok' => true])];
    }

    /** Rounds with their version, sendings and deadline, newest first. */
    private function rounds(string $where, array $params): array
    {
        $rounds = $this->rows("SELECT r.*, v.version_tag AS version, b.id_status FROM book_round r
            JOIN book_version v ON v.id = r.id_version JOIN book b ON b.id = r.id_book WHERE $where ORDER BY r.id DESC", $params);
        if (!$rounds) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($rounds), '?'));
        $sends = [];
        foreach ($this->rows("SELECT * FROM book_send WHERE id_round IN ($marks) ORDER BY id", array_column($rounds, 'id')) as $send) {
            $sends[$send['id_round']][] = $send;
        }
        $today = ($this->today)();
        foreach ($rounds as &$round) {
            $round['sends'] = $sends[$round['id']] ?? [];
            $round['open'] = $round['closed_on'] === null;
            $round['reminder_on'] = ProofRules::reminderOn($round, $round['sends']);
            $round['reminder_kind'] = ProofRules::reminderKind($round, $round['sends']);
            $round['link_expires_on'] = ProofRules::linkExpiresOn($round['sends']);
            $round['due'] = ProofRules::isDue($round['reminder_on'], $today, $round['id_status'] === null ? null : (int) $round['id_status']);
        }
        return $rounds;
    }

    private function close(array $round, string $outcome, string $day): void
    {
        $this->updateRound($round, ['closed_on' => $day, 'outcome' => $outcome, 'open_book' => null]);
    }

    private function updateRound(array $round, array $fields): void
    {
        $set = implode(', ', array_map(fn($field) => "$field = ?", array_keys($fields)));
        $this->run("UPDATE book_round SET $set WHERE id = ?", [...array_values($fields), $round['id']]);
    }

    private function addSend(int $roundId, string $kind, ?string $method, string $day, ?string $body = null): void
    {
        $this->run('INSERT INTO book_send (id_round, kind, method, sent_on, body) VALUES (?, ?, ?, ?, ?)', [$roundId, $kind, $method, $day, $body]);
    }

    private function addEvent(int $bookId, int $roundId, string $type, string $day, array $details, ?int $userId, ?string $operationId = null): void
    {
        $this->run('INSERT INTO book_event (id_book, id_round, type, happened_on, details, user_id, operation_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$bookId, $roundId, $type, $day, $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null, $userId, $operationId]);
    }

    /** Sets the status and records it in the existing history, as saving the book does. */
    private function setStatus(array $book, int $status, bool $recordAnyway = false): void
    {
        if ((int) $book['id_status'] !== $status) {
            $this->run('UPDATE book SET id_status = ? WHERE id = ?', [$status, $book['id']]);
        } elseif (!$recordAnyway) {
            return;
        }
        $this->run('INSERT INTO history (id_book, id_status) VALUES (?, ?)', [$book['id'], $status]);
    }

    private function method(array $data): string
    {
        $method = $data['method'] ?? '';
        if (!in_array($method, ['link', 'other'], true)) {
            throw new ProofTrackingException('Choose how the PDF was sent.');
        }
        return $method;
    }

    private function number(mixed $value, int $min, int $max, string $what): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($number === false) {
            throw new ProofTrackingException("$what must be a whole number from $min to $max.");
        }
        return $number;
    }

    private function day(array $data): string
    {
        $value = $data['date'] ?? '';
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new ProofTrackingException('Enter a valid date.');
        }
        return $value;
    }

    private function pastDay(array $data, ?string $notBefore, string $what = 'the sending of the PDF'): string
    {
        $day = $this->day($data);
        if ($day > ($this->today)()) {
            throw new ProofTrackingException('The date cannot be in the future.');
        }
        if ($notBefore !== null && $day < $notBefore) {
            throw new ProofTrackingException("The date cannot be before $what ($notBefore).");
        }
        return $day;
    }

    private function rows(string $sql, array $params): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function run(string $sql, array $params): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
}
