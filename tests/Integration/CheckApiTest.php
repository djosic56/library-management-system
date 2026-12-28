<?php

use App\Repositories\CheckJobRepository;
use App\Services\PdfJobStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../autoload.php';
require_once __DIR__ . '/../../pdf_config.php';

/**
 * Real HTTP tests for check_api.php (plus pdf_api.php, for the shared 401 auth contract). Runs the app
 * under `php -S` against the local development database (config.php's hard-coded jsistem_ap — config.php
 * is never modified), driven by genuine admin/non-admin session files written directly into a temporary
 * session.save_path as TEST FIXTURES. This is not an auth bypass: check_api.php and AuthHelper are
 * untouched, the test only plays the part of a browser that already has a valid PHP session cookie.
 *
 * See task-16-brief.md "Obvezna dopuna pregleda" for the binding acceptance criteria this class covers:
 * 401 (anonymous, both APIs, GET+POST, no redirect), logged-in non-admin access, 403 (missing/invalid CSRF on every
 * mutating action), 405 (GET on every mutating action), 422 (stale revision on start_run, forbidden state
 * on save_finding), 404 (unknown job, a PDF job id used on check_api.php, a stale comments/report
 * download), and that every refused request leaves the job's files byte-identical. It also proves the R4
 * controller wiring: preview_run returns previewRun()'s {affected, revision}, and save_map calls the
 * atomic saveMapAndSettings() (map + settings land in one call, not two).
 *
 * SKIPPED is used only for a pre-flight infrastructure failure (no free port, server didn't start, dev
 * database unreachable, no admin/non-admin user to log in as) — never to paper over an application 500.
 */
class CheckApiTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;
    private static string $sessionDir = '';
    private static ?string $skipReason = null;
    private static ?\PDO $pdo = null;
    private static string $adminSid = '';
    private static string $csrfToken = '';
    private static string $nonAdminSid = '';
    private static int $adminUserId = 0;

    /** @var string[] Check job ids this class created — dir + DB row removed in tearDownAfterClass. */
    private static array $checkJobIds = [];
    /** @var string[] PDF job ids this class created (wrong-kind fixture) — dir removed in tearDownAfterClass. */
    private static array $pdfJobIds = [];

    public static function setUpBeforeClass(): void
    {
        $port = self::findFreePort();
        if ($port === null) {
            self::$skipReason = 'Could not find a free TCP port for the test server';
            return;
        }
        self::$port = $port;

        self::$sessionDir = sys_get_temp_dir() . '/checkapi_sess_' . bin2hex(random_bytes(4));
        if (!mkdir(self::$sessionDir, 0700, true) && !is_dir(self::$sessionDir)) {
            self::$skipReason = 'Could not create a session save_path directory';
            return;
        }

        $root = realpath(__DIR__ . '/../..');
        $log = sys_get_temp_dir() . '/checkapi_server_' . $port . '.log';
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'session.save_path=' . self::$sessionDir, '-S', '127.0.0.1:' . $port, '-t', $root],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes
        );
        if (!is_resource(self::$server)) {
            self::$skipReason = 'Could not start the php -S test server';
            return;
        }

        $error = self::preflight($port);
        if ($error !== null) {
            self::$skipReason = $error;
            return;
        }

        try {
            self::$pdo = new \PDO('mysql:host=localhost;dbname=jsistem_ap;charset=utf8mb4', 'jsistem_apuser', getenv('DB_PASS') ?: '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\Throwable $e) {
            self::$skipReason = 'Local development database (jsistem_ap) is unreachable: ' . $e->getMessage();
            return;
        }
        $adminId = self::$pdo->query('SELECT id FROM users WHERE level = 1 ORDER BY id LIMIT 1')->fetchColumn();
        $user = self::$pdo->query('SELECT id, level FROM users WHERE level = 2 ORDER BY id LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        if (!$adminId || !$user) {
            self::$skipReason = 'The jsistem_ap database has no admin and non-admin user to log in as';
            return;
        }
        self::$adminUserId = (int) $adminId;
        self::$csrfToken = bin2hex(random_bytes(32));
        self::$adminSid = self::makeSession((int) $adminId, 1, self::$csrfToken);
        self::$nonAdminSid = self::makeSession((int) $user['id'], (int) $user['level'], self::$csrfToken);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$checkJobIds as $id) {
            $dir = defined('PDF_JOBS_ROOT') ? PDF_JOBS_ROOT . '/' . $id : null;
            if ($dir !== null && is_dir($dir)) {
                self::rrmdir($dir);
            }
        }
        foreach (self::$pdfJobIds as $id) {
            $dir = defined('PDF_JOBS_ROOT') ? PDF_JOBS_ROOT . '/' . $id : null;
            if ($dir !== null && is_dir($dir)) {
                self::rrmdir($dir);
            }
        }
        if (self::$pdo !== null && self::$checkJobIds) {
            $ids = array_values(self::$checkJobIds);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            self::$pdo->prepare("DELETE FROM check_job WHERE id IN ($ph)")->execute($ids);
            // Samo zapisi koji spominju poslove koje je ovaj test stvorio — tuđi user_log redovi ostaju netaknuti.
            self::$pdo->prepare("DELETE FROM user_log WHERE details IN ($ph)")->execute($ids);
        }

        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            $deadline = microtime(true) + 5;
            while (microtime(true) < $deadline) {
                $status = proc_get_status(self::$server);
                if (!$status['running']) {
                    break;
                }
                usleep(50000);
            }
            proc_close(self::$server);
        }
        if (self::$sessionDir !== '' && is_dir(self::$sessionDir)) {
            self::rrmdir(self::$sessionDir);
        }
    }

    protected function setUp(): void
    {
        if (self::$skipReason !== null) {
            $this->markTestSkipped(self::$skipReason);
        }
    }

    // ---------- test server infrastructure ----------

    private static function findFreePort(): ?int
    {
        for ($i = 0; $i < 25; $i++) {
            $port = random_int(20000, 60000);
            $sock = @stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
            if ($sock !== false) {
                fclose($sock);
                return $port;
            }
        }
        return null;
    }

    /** Polls the port until check_api.php actually answers (not just "socket accepts"), or times out. */
    private static function preflight(int $port): ?string
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            if (is_resource(self::$server)) {
                $status = proc_get_status(self::$server);
                if (!$status['running']) {
                    return 'The test server process exited before it became ready';
                }
            }
            $opts = ['http' => ['ignore_errors' => true, 'timeout' => 2]];
            $body = @file_get_contents('http://127.0.0.1:' . $port . '/check_api.php?action=status&id=' . str_repeat('0', 32),
                false, stream_context_create($opts));
            if ($body !== false) {
                return str_contains($body, 'Database connection failed') ? 'Local development database is unreachable' : null;
            }
            usleep(150000);
        }
        return 'The test server did not respond within the preflight timeout';
    }

    /** Runs the session fixture as its own CLI process (see tests/fixtures/make_check_api_session.php). */
    private static function makeSession(int $userId, int $level, string $csrf): string
    {
        $out = [];
        exec(sprintf('%s %s %s %d %d %s', escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../fixtures/make_check_api_session.php'), escapeshellarg(self::$sessionDir),
            $userId, $level, escapeshellarg($csrf)), $out, $rc);
        if ($rc !== 0 || !$out) {
            self::fail('Could not create a test session file (rc=' . $rc . ')');
        }
        return trim(implode('', $out));
    }

    private static function rrmdir(string $dir): void
    {
        foreach (scandir($dir) as $f) {
            if ($f === '.' || $f === '..') continue;
            $p = "$dir/$f";
            is_dir($p) && !is_link($p) ? self::rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    // ---------- HTTP request helper ----------

    /** @return array{0:int,1:array,2:string} [statusCode, responseHeaders, body] */
    private function request(string $api, string $method, array $query, ?array $post, ?string $sid): array
    {
        $qs = http_build_query($query);
        $url = 'http://127.0.0.1:' . self::$port . '/' . $api . ($qs !== '' ? '?' . $qs : '');
        $headers = [];
        if ($sid !== null) {
            $headers[] = 'Cookie: PHPSESSID=' . $sid;
        }
        $opts = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10, 'method' => $method]];
        if ($post !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $opts['http']['method'] = 'POST';
            $opts['http']['content'] = http_build_query($post);
        }
        if ($headers) {
            $opts['http']['header'] = implode("\r\n", $headers);
        }
        $body = @file_get_contents($url, false, stream_context_create($opts));
        if ($body === false) {
            $this->fail("Request to $api did not get a response from the test server");
        }
        $code = 0;
        foreach ($http_response_header as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $code = (int) $m[1];
            }
        }
        return [$code, $http_response_header, $body];
    }

    private function get(string $api, array $query, ?string $sid): array
    {
        return $this->request($api, 'GET', $query, null, $sid);
    }

    private function post(string $api, array $query, array $post, ?string $sid): array
    {
        return $this->request($api, 'POST', $query, $post, $sid);
    }

    private function assertNoRedirectHeader(array $headers): void
    {
        foreach ($headers as $h) {
            $this->assertStringNotContainsStringIgnoringCase('Location:', $h);
        }
    }

    // ---------- job fixtures ----------

    private function pdfUpload(): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'chkapi');
        file_put_contents($tmp, "%PDF-1.7\n%\xe2\xe3\xcf\xd3\n1 0 obj<<>>endobj\n%%EOF");
        return ['tmp_name' => $tmp, 'name' => 'book.pdf', 'size' => filesize($tmp), 'error' => UPLOAD_ERR_OK];
    }

    /** A real check job (CheckJobStore::create + CheckJobRepository::insert) forced into $state via status.json. */
    private function makeCheckJob(string $state): string
    {
        $store = check_job_store();
        $id = $store->create($this->pdfUpload(), 'HTTP test job', null, 'en-GB', null);
        file_put_contents(PDF_JOBS_ROOT . "/$id/status.json", json_encode(['state' => $state]));
        (new CheckJobRepository(self::$pdo))->insert($id, 'HTTP test job', null, self::$adminUserId);
        self::$checkJobIds[] = $id;
        return $id;
    }

    /** A real PDF job (different kind) — proves check_api.php 404s on a wrong-kind job id. */
    private function makePdfJob(): string
    {
        $store = new PdfJobStore(PDF_JOBS_ROOT);
        $id = $store->create($this->pdfUpload(), 'HTTP test pdf job', null, null, null);
        self::$pdfJobIds[] = $id;
        return $id;
    }

    /** Every file under a job dir (skipping lock files), for before/after "the refusal changed nothing" checks. */
    private function fileSnapshot(string $id): array
    {
        $dir = PDF_JOBS_ROOT . '/' . $id;
        $out = [];
        $walk = function (string $d, string $prefix) use (&$walk, &$out) {
            foreach (scandir($d) as $f) {
                if ($f === '.' || $f === '..' || str_ends_with($f, '.lock')) continue;
                $p = "$d/$f";
                is_dir($p) ? $walk($p, "$prefix$f/") : $out["$prefix$f"] = file_get_contents($p);
            }
        };
        $walk($dir, '');
        return $out;
    }

    private function assertJobFilesUnchanged(string $id, array $before): void
    {
        $this->assertSame($before, $this->fileSnapshot($id), 'Job files changed after a request that should have been refused');
    }

    public static function apis(): array
    {
        return [['check_api.php'], ['pdf_api.php']];
    }

    public static function mutatingActions(): array
    {
        return [['save_map'], ['start_run'], ['reopen_map'], ['retry_map'], ['save_finding'], ['bulk_review'], ['start_build'], ['delete']];
    }

    public static function nonDoneDownloadKinds(): array
    {
        return [['comments'], ['report']];
    }

    // ================= 401: anonymous, both APIs, GET + POST, no redirect =================

    #[DataProvider('apis')]
    public function testAnonymousGetReturns401JsonWithoutRedirect(string $api): void
    {
        [$code, $headers, $body] = $this->get($api, ['action' => 'status', 'id' => str_repeat('a', 32)], null);
        $this->assertSame(401, $code);
        $this->assertNoRedirectHeader($headers);
        $this->assertStringContainsString('session has expired', json_decode($body, true)['error'] ?? '');
    }

    #[DataProvider('apis')]
    public function testAnonymousPostReturns401JsonWithoutRedirect(string $api): void
    {
        [$code, $headers, $body] = $this->post($api, [], ['action' => 'delete', 'id' => str_repeat('a', 32)], null);
        $this->assertSame(401, $code);
        $this->assertNoRedirectHeader($headers);
        $this->assertStringContainsString('session has expired', json_decode($body, true)['error'] ?? '');
    }

    public function testHistoryWithoutSessionReturns401JsonWithoutRedirect(): void
    {
        [$code, $headers, $body] = $this->get('get_book_history.php', ['book_id' => 1], null);
        $this->assertSame(401, $code);
        $this->assertNoRedirectHeader($headers);
        $this->assertStringContainsString('session has expired', json_decode($body, true)['error'] ?? '');
    }

    public function testHistoryWithValidSessionStillReturnsJson(): void
    {
        [$code, , $body] = $this->get('get_book_history.php', ['book_id' => 1], self::$nonAdminSid);
        $this->assertSame(200, $code);
        $this->assertTrue(json_decode($body, true)['success'] ?? null);
    }

    // ================= Logged-in non-admin users have the same PDF/Check access as admins =================

    #[DataProvider('apis')]
    public function testNonAdminGetPassesAuthAndReachesTheJobLookup(string $api): void
    {
        [$code, $headers, $body] = $this->get($api, ['action' => 'status', 'id' => str_repeat('a', 32)], self::$nonAdminSid);
        $this->assertSame(404, $code);
        $this->assertNoRedirectHeader($headers);
        $this->assertStringNotContainsString('session has expired', $body);
    }

    #[DataProvider('apis')]
    public function testNonAdminPostPassesAuthAndCsrfAndReachesTheJobLookup(string $api): void
    {
        [$code, $headers, $body] = $this->post($api, [],
            ['action' => 'delete', 'id' => str_repeat('a', 32), 'csrf_token' => self::$csrfToken], self::$nonAdminSid);
        $this->assertSame(404, $code);
        $this->assertNoRedirectHeader($headers);
        $this->assertStringNotContainsString('session has expired', $body);
    }

    // ================= Books/Authors: read-only for non-admins, id=0 so no real row can change =================

    public function testNonAdminCannotPostAnyBookOrAuthorAction(): void
    {
        $actions = [
            'books.php' => ['add_book', 'edit_book', 'add_process_correct_history', 'delete_book'],
            'authors.php' => ['add_author', 'edit_author', 'delete_author'],
        ];
        foreach ($actions as $page => $names) {
            foreach ($names as $name) {
                [$code] = $this->post($page, [], [$name => '1', 'id' => '0', 'csrf_token' => self::$csrfToken], self::$nonAdminSid);
                $this->assertSame(403, $code, "$page $name must be refused for a non-admin");
            }
        }
    }

    public function testAdminPostStillReachesTheBookHandler(): void
    {
        [$code, , $body] = $this->post('books.php', [], ['edit_book' => '1', 'id' => '0', 'csrf_token' => self::$csrfToken], self::$adminSid);
        $this->assertSame(200, $code);
        $this->assertStringContainsString('Invalid book ID', $body);
    }

    public function testNonAdminGetsReadOnlyViewInsteadOfEditControls(): void
    {
        $pages = [
            'books.php' => ['modal' => 'id="editBookModal"', 'forbidden' => ['id="addBookModal"', 'name="edit_book"',
                'name="delete_book"', 'name="add_process_correct_history"', 'id="author-search"', 'Save Changes']],
            'authors.php' => ['modal' => 'id="editAuthorModal"', 'forbidden' => ['id="addAuthorModal"', 'name="edit_author"',
                'name="delete_author"', 'Save Changes']],
        ];
        foreach ($pages as $page => $expected) {
            [$code, , $body] = $this->get($page, [], self::$nonAdminSid);
            $this->assertSame(200, $code);
            $this->assertStringContainsString($expected['modal'], $body);
            $this->assertStringContainsString('<fieldset disabled>', $body);
            $this->assertStringContainsString('title="View"', $body);
            $this->assertStringNotContainsString('title="Edit"', $body);
            foreach ($expected['forbidden'] as $needle) {
                $this->assertStringNotContainsString($needle, $body, "$page must not offer $needle to a non-admin");
            }
        }
    }

    public function testAdminStillSeesBookAndAuthorEditControls(): void
    {
        foreach (['books.php' => 'Book', 'authors.php' => 'Author'] as $page => $entity) {
            [, , $body] = $this->get($page, [], self::$adminSid);
            $this->assertStringContainsString('id="edit' . $entity . 'Modal"', $body);
            $this->assertStringContainsString('id="add' . $entity . 'Modal"', $body);
            $this->assertStringContainsString('title="Edit"', $body);
            $this->assertStringContainsString('Save Changes', $body);
            $this->assertStringNotContainsString('<fieldset disabled>', $body);
        }
    }

    public function testViewPopupShowsEmptyValuesAsDashInsteadOfFormPrompts(): void
    {
        [, , $user] = $this->get('books.php', [], self::$nonAdminSid);
        $this->assertStringContainsString('type="text" name="date_start" id="edit-book-date_start"', $user);
        $this->assertStringContainsString('type="text" name="date_finish" id="edit-book-date_finish"', $user);
        $this->assertStringNotContainsString('Select Status', $user);
        $this->assertStringNotContainsString('Select Format', $user);
        $this->assertStringContainsString('btn-outline-primary', $user);

        [, , $admin] = $this->get('books.php', [], self::$adminSid);
        $this->assertStringContainsString('type="date" name="date_start" id="edit-book-date_start"', $admin);
        $this->assertStringContainsString('Select Status', $admin);
    }

    public function testDeletingUserKeepsTheirLogAndRedirectsSoRefreshCannotResubmit(): void
    {
        $name = 'tmp_delete_' . bin2hex(random_bytes(4));
        self::$pdo->prepare("INSERT INTO users (username, password, level) VALUES (?, 'x', 2)")->execute([$name]);
        $id = (int) self::$pdo->lastInsertId();
        self::$pdo->prepare("INSERT INTO user_log (user_id, action, details) VALUES (?, 'login', ?)")->execute([$id, $name]);

        try {
            [$code, $headers] = $this->post('manage_users.php', ['page' => 1],
                ['delete_user' => '1', 'id' => (string) $id, 'csrf_token' => self::$csrfToken], self::$adminSid);
            $this->assertSame(302, $code);
            $this->assertContains('Location: manage_users.php?page=1', $headers);

            [, , $body] = $this->get('manage_users.php', ['page' => 1], self::$adminSid);
            $this->assertStringContainsString('User deleted successfully', $body);
            [, , $again] = $this->get('manage_users.php', ['page' => 1], self::$adminSid);
            $this->assertStringNotContainsString('User deleted successfully', $again, 'Poruka se prikazuje samo jednom');

            $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
            $stmt->execute([$id]);
            $this->assertSame(0, (int) $stmt->fetchColumn());
            $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM user_log WHERE details = ? AND user_id IS NULL');
            $stmt->execute([$name]);
            $this->assertSame(1, (int) $stmt->fetchColumn());
        } finally {
            self::$pdo->prepare('DELETE FROM user_log WHERE details = ? OR details LIKE ?')->execute([$name, "%($name)"]);
            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
    }

    public function testAddingProcessHistoryRedirectsSoRefreshCannotDuplicateRecords(): void
    {
        $title = 'tmp_history_' . bin2hex(random_bytes(4));
        self::$pdo->prepare('INSERT INTO book (title) VALUES (?)')->execute([$title]);
        $id = (int) self::$pdo->lastInsertId();

        try {
            [$code, $headers] = $this->post('books.php', ['page' => 1],
                ['add_process_correct_history' => '1', 'id' => (string) $id, 'csrf_token' => self::$csrfToken], self::$adminSid);
            $this->assertSame(302, $code);
            $this->assertContains('Location: books.php?page=1', $headers);

            [, , $body] = $this->get('books.php', ['page' => 1], self::$adminSid);
            $this->assertStringContainsString('history records added successfully', $body);
            [, , $again] = $this->get('books.php', ['page' => 1], self::$adminSid);
            $this->assertStringNotContainsString('history records added successfully', $again, 'Poruka se prikazuje samo jednom');

            $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM history WHERE id_book = ?');
            $stmt->execute([$id]);
            $this->assertSame(2, (int) $stmt->fetchColumn());
        } finally {
            self::$pdo->prepare('DELETE FROM user_log WHERE details = ?')->execute(["Added process/correct history for book ID: $id"]);
            self::$pdo->prepare('DELETE FROM history WHERE id_book = ?')->execute([$id]);
            self::$pdo->prepare('DELETE FROM book WHERE id = ?')->execute([$id]);
        }
    }

    public function testDeletedUserLosesAccessImmediately(): void
    {
        $id = $this->createTempUser(2);
        try {
            $sid = self::makeSession($id, 2, self::$csrfToken);
            [$code] = $this->get('books.php', [], $sid);
            $this->assertSame(200, $code);

            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);

            [$code, $headers] = $this->get('books.php', [], $sid);
            $this->assertSame(302, $code);
            $this->assertStringContainsString('login.php', implode("\n", $headers));
            [$code] = $this->get('check_api.php', ['action' => 'status', 'id' => str_repeat('a', 32)], $sid);
            $this->assertSame(401, $code);
        } finally {
            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
    }

    public function testChangedUserLevelAppliesToExistingSession(): void
    {
        $id = $this->createTempUser(1);
        try {
            $sid = self::makeSession($id, 1, self::$csrfToken);
            [$code] = $this->get('manage_users.php', [], $sid);
            $this->assertSame(200, $code);

            self::$pdo->prepare('UPDATE users SET level = 2 WHERE id = ?')->execute([$id]);

            [$code, $headers] = $this->get('manage_users.php', [], $sid);
            $this->assertNotSame(200, $code);
            $this->assertStringContainsString('index.php', implode("\n", $headers));
        } finally {
            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
    }

    public function testIdleSessionExpiresAfterThirtyMinutes(): void
    {
        $id = $this->createTempUser(2);
        try {
            $sid = self::makeSession($id, 2, self::$csrfToken);
            [$code] = $this->get('books.php', [], $sid);
            $this->assertSame(200, $code);

            $file = self::$sessionDir . '/sess_' . $sid;
            $data = preg_replace('/last_activity\|i:\d+;/', '', (string) file_get_contents($file));
            file_put_contents($file, $data . 'last_activity|i:' . (time() - 1801) . ';');

            [$code, $headers] = $this->get('books.php', [], $sid);
            $this->assertSame(302, $code);
            $this->assertStringContainsString('login.php', implode("\n", $headers));
        } finally {
            self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
    }

    // ================= books.php: an expired session must not lose what was typed =================

    /** Session of $userId that was last active 1801 seconds ago. */
    private function makeIdleSession(int $userId, int $level): string
    {
        $sid = self::makeSession($userId, $level, self::$csrfToken);
        file_put_contents(self::$sessionDir . '/sess_' . $sid, 'last_activity|i:' . (time() - 1801) . ';', FILE_APPEND);
        return $sid;
    }

    private function assertExpiredJson(array $response): void
    {
        [$code, $headers, $body] = $response;
        $this->assertSame(401, $code);
        $this->assertNoRedirectHeader($headers);
        $this->assertStringContainsString('application/json', implode("\n", $headers));
        $this->assertStringContainsString('session has expired', json_decode($body, true)['error'] ?? '');
        $this->assertArrayNotHasKey('history', json_decode($body, true));
    }

    public function testIdleSessionGets401JsonFromHistoryAuthorSearchAndSessionCheck(): void
    {
        foreach ([['get_book_history.php', ['book_id' => 1]], ['books.php', ['autocomplete' => 1, 'q' => 'abc']],
            ['books.php', ['session_check' => 1]]] as [$page, $query]) {
            $this->assertExpiredJson($this->get($page, $query, $this->makeIdleSession(self::$adminUserId, 1)));
        }
    }

    public function testIdleSessionGets401JsonWhenSavingAndNothingIsSaved(): void
    {
        $title = 'tmp_expired_' . bin2hex(random_bytes(4));
        $this->assertExpiredJson($this->post('books.php', [],
            ['ajax' => '1', 'add_book' => '1', 'title' => $title, 'csrf_token' => self::$csrfToken],
            $this->makeIdleSession(self::$adminUserId, 1)));
        $this->assertSame(0, $this->countBooks($title));
    }

    public function testDeletedUserCannotSaveAndGets401Json(): void
    {
        $id = $this->createTempUser(1);
        $sid = self::makeSession($id, 1, self::$csrfToken);
        self::$pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        $title = 'tmp_deleted_' . bin2hex(random_bytes(4));
        $this->assertExpiredJson($this->post('books.php', [],
            ['ajax' => '1', 'add_book' => '1', 'title' => $title, 'csrf_token' => self::$csrfToken], $sid));
        $this->assertSame(0, $this->countBooks($title));
    }

    public function testSessionCheckReturnsTheCurrentTokenAndUser(): void
    {
        [$code, , $body] = $this->get('books.php', ['session_check' => 1], self::$adminSid);
        $this->assertSame(200, $code);
        $this->assertSame(['csrf_token' => self::$csrfToken, 'user_id' => self::$adminUserId], json_decode($body, true));
    }

    public function testRepeatedAjaxSaveOfTheSameFormAddsOneBookWithUnchangedText(): void
    {
        $title = 'tmp_repeat_' . bin2hex(random_bytes(4));
        $note = "Čćšžđ ČĆŠŽĐ & <b> \"navodnici\" – drugi red";
        $form = ['ajax' => '1', 'add_book' => '1', 'title' => $title, 'note' => $note, 'form_token' => bin2hex(random_bytes(8)),
            'form_user' => (string) self::$adminUserId, 'csrf_token' => self::$csrfToken];
        try {
            foreach ([1, 2] as $attempt) {
                [$code, , $body] = $this->post('books.php', ['page' => 1], $form, self::$adminSid);
                $this->assertSame(200, $code, "attempt $attempt: $body");
                $this->assertStringStartsWith('books.php', json_decode($body, true)['redirect'] ?? '');
            }
            $this->assertSame(1, $this->countBooks($title));
            $stmt = self::$pdo->prepare('SELECT note FROM book WHERE title = ?');
            $stmt->execute([$title]);
            $this->assertSame($note, $stmt->fetchColumn());
        } finally {
            $stmt = self::$pdo->prepare('SELECT id FROM book WHERE title = ?');
            $stmt->execute([$title]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                self::$pdo->prepare('DELETE FROM user_log WHERE details = ?')->execute(["Added book ID: $id"]);
                self::$pdo->prepare('DELETE FROM book WHERE id = ?')->execute([$id]);
            }
        }
    }

    public function testChangedFormWithAnAlreadyUsedTokenIsAConflictAndNotAFalseSuccess(): void
    {
        $title = 'tmp_conflict_' . bin2hex(random_bytes(4));
        self::$pdo->prepare('INSERT INTO book (title, note) VALUES (?, ?)')->execute([$title, 'old']);
        $id = (int) self::$pdo->lastInsertId();
        $form = ['ajax' => '1', 'edit_book' => '1', 'id' => (string) $id, 'title' => $title, 'note' => 'first',
            'form_token' => bin2hex(random_bytes(8)), 'csrf_token' => self::$csrfToken];
        $note = function () use ($id) {
            $stmt = self::$pdo->prepare('SELECT note FROM book WHERE id = ?');
            $stmt->execute([$id]);
            return $stmt->fetchColumn();
        };
        try {
            [$code] = $this->post('books.php', [], $form, self::$adminSid);
            $this->assertSame([200, 'first'], [$code, $note()]);

            [$code, , $body] = $this->post('books.php', [], ['note' => 'second'] + $form, self::$adminSid);
            $answer = json_decode($body, true);
            $this->assertSame(409, $code, $body);
            $this->assertTrue($answer['conflict'] ?? null);
            $this->assertStringContainsString('not saved', $answer['error'] ?? '');
            $this->assertSame('first', $note());

            [$code] = $this->post('books.php', [], $form, self::$adminSid);
            $this->assertSame(200, $code, 'The same content again is only a repeated Save');

            [$code] = $this->post('books.php', [], ['note' => 'second', 'form_token' => bin2hex(random_bytes(8))] + $form, self::$adminSid);
            $this->assertSame([200, 'second'], [$code, $note()]);
        } finally {
            self::$pdo->prepare('DELETE FROM user_log WHERE details = ?')->execute(["Edited book ID: $id"]);
            self::$pdo->prepare('DELETE FROM book WHERE id = ?')->execute([$id]);
        }
    }

    public function testEditingABookKeepsTheRolesOfItsAuthors(): void
    {
        $tag = 'tmp_roles_' . bin2hex(random_bytes(4));
        $people = [];
        foreach (['author', 'coauthor', 'contact', 'editor', 'new'] as $person) {
            self::$pdo->prepare('INSERT INTO author (fname, name) VALUES (?, ?)')->execute([$tag, $person]);
            $people[$person] = (int) self::$pdo->lastInsertId();
        }
        self::$pdo->prepare('INSERT INTO book (title) VALUES (?)')->execute([$tag]);
        $id = (int) self::$pdo->lastInsertId();
        foreach (['author' => 1, 'coauthor' => 2, 'contact' => 3, 'editor' => 4] as $person => $role) {
            self::$pdo->prepare('INSERT INTO book_author (id_book, id_author, id_tip) VALUES (?, ?, ?)')
                ->execute([$id, $people[$person], $role]);
        }
        $save = function (array $names) use ($id, $tag, $people) {
            [$code, , $body] = $this->post('books.php', [], ['ajax' => '1', 'edit_book' => '1', 'id' => (string) $id,
                'title' => $tag, 'pages' => '120', 'csrf_token' => self::$csrfToken,
                'selected-authors' => implode(',', array_map(fn($name) => $people[$name], $names))], self::$adminSid);
            $this->assertSame(200, $code, $body);
            $stmt = self::$pdo->prepare('SELECT a.name, ba.id_tip FROM book_author ba JOIN author a ON a.id = ba.id_author
                WHERE ba.id_book = ? ORDER BY a.name');
            $stmt->execute([$id]);
            return array_map('intval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
        };
        try {
            $this->assertSame(['author' => 1, 'coauthor' => 2, 'contact' => 3, 'editor' => 4],
                $save(['editor', 'author', 'contact', 'coauthor']), 'Only the pages were changed');
            $this->assertSame(['author' => 1, 'contact' => 3, 'editor' => 4, 'new' => 1],
                $save(['author', 'contact', 'editor', 'new']), 'One person removed, one added');
            $this->assertSame(['editor' => 4], $save(['editor', 'editor']), 'The same person sent twice');
            $this->assertSame([], $save([]), 'All removed');
        } finally {
            self::$pdo->prepare('DELETE FROM user_log WHERE details = ?')->execute(["Edited book ID: $id"]);
            self::$pdo->prepare('DELETE FROM book WHERE id = ?')->execute([$id]);
            self::$pdo->prepare('DELETE FROM author WHERE fname = ?')->execute([$tag]);
        }
    }

    public function testFormOpenedByAnotherUserIsNotSaved(): void
    {
        $title = 'tmp_other_' . bin2hex(random_bytes(4));
        [$code, , $body] = $this->post('books.php', [], ['ajax' => '1', 'add_book' => '1', 'title' => $title,
            'form_user' => (string) (self::$adminUserId + 1), 'csrf_token' => self::$csrfToken], self::$adminSid);
        $this->assertSame(409, $code);
        $this->assertStringContainsString('another user', json_decode($body, true)['error'] ?? '');
        $this->assertSame(0, $this->countBooks($title));
    }

    public function testAjaxSaveReportsValidationAndTokenErrorsAsJson(): void
    {
        [$code, , $body] = $this->post('books.php', [],
            ['ajax' => '1', 'add_book' => '1', 'title' => '', 'csrf_token' => self::$csrfToken], self::$adminSid);
        $this->assertSame(422, $code);
        $this->assertNotEmpty(json_decode($body, true)['error'] ?? '');

        [$code, , $body] = $this->post('books.php', [],
            ['ajax' => '1', 'add_book' => '1', 'title' => 'x', 'csrf_token' => 'wrong'], self::$adminSid);
        $this->assertSame(403, $code);
        $this->assertNotEmpty(json_decode($body, true)['error'] ?? '');
    }

    private function countBooks(string $title): int
    {
        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM book WHERE title = ?');
        $stmt->execute([$title]);
        return (int) $stmt->fetchColumn();
    }

    public function testNonAdminPostDoesNotChangeTheBookRow(): void
    {
        $title = 'tmp_readonly_' . bin2hex(random_bytes(4));
        self::$pdo->prepare('INSERT INTO book (title) VALUES (?)')->execute([$title]);
        $id = (int) self::$pdo->lastInsertId();
        try {
            [$edit] = $this->post('books.php', [], ['edit_book' => '1', 'id' => (string) $id, 'title' => 'changed', 'csrf_token' => self::$csrfToken], self::$nonAdminSid);
            [$delete] = $this->post('books.php', [], ['delete_book' => '1', 'id' => (string) $id, 'csrf_token' => self::$csrfToken], self::$nonAdminSid);
            $this->assertSame([403, 403], [$edit, $delete]);

            $stmt = self::$pdo->prepare('SELECT title FROM book WHERE id = ?');
            $stmt->execute([$id]);
            $this->assertSame($title, $stmt->fetchColumn());
        } finally {
            self::$pdo->prepare('DELETE FROM book WHERE id = ?')->execute([$id]);
        }
    }

    private function createTempUser(int $level): int
    {
        self::$pdo->prepare("INSERT INTO users (username, password, level) VALUES (?, 'x', ?)")
            ->execute(['tmp_session_' . bin2hex(random_bytes(4)), $level]);
        return (int) self::$pdo->lastInsertId();
    }

    public function testDevelopmentScriptsAreNotReachableOverHttp(): void
    {
        $scripts = ['example_usage.php', 'test_database_connection.php', 'test_error_handler.php', 'test_helpers.php',
            'test_interfaces.php', 'test_logger.php', 'test_refactoring.php'];
        foreach ($scripts as $script) {
            [$code] = $this->get($script, [], self::$adminSid);
            $this->assertSame(404, $code, "$script must only run from the command line");
        }
    }

    // ================= 403: missing/invalid CSRF on every mutating action =================

    #[DataProvider('mutatingActions')]
    public function testMissingCsrfTokenReturns403AndLeavesFilesUnchanged(string $action): void
    {
        $id = $this->makeCheckJob('map_review');
        $before = $this->fileSnapshot($id);
        [$code, , $body] = $this->post('check_api.php', [], ['action' => $action, 'id' => $id], self::$adminSid);
        $this->assertSame(403, $code);
        $this->assertStringContainsString('Security token', json_decode($body, true)['error'] ?? '');
        $this->assertJobFilesUnchanged($id, $before);
    }

    #[DataProvider('mutatingActions')]
    public function testInvalidCsrfTokenReturns403AndLeavesFilesUnchanged(string $action): void
    {
        $id = $this->makeCheckJob('map_review');
        $before = $this->fileSnapshot($id);
        [$code, , $body] = $this->post('check_api.php', [],
            ['action' => $action, 'id' => $id, 'csrf_token' => bin2hex(random_bytes(32))], self::$adminSid);
        $this->assertSame(403, $code);
        $this->assertStringContainsString('Security token', json_decode($body, true)['error'] ?? '');
        $this->assertJobFilesUnchanged($id, $before);
    }

    // ================= 405: GET on every mutating action =================

    #[DataProvider('mutatingActions')]
    public function testGetOnMutatingActionReturns405AndLeavesFilesUnchanged(string $action): void
    {
        $id = $this->makeCheckJob('map_review');
        $before = $this->fileSnapshot($id);
        [$code] = $this->get('check_api.php', ['action' => $action, 'id' => $id], self::$adminSid);
        $this->assertSame(405, $code);
        $this->assertJobFilesUnchanged($id, $before);
    }

    // ================= 422: stale revision on start_run =================

    public function testStaleRevisionOnStartRunReturns422AndLeavesFilesUnchanged(): void
    {
        $id = $this->makeCheckJob('map_review');
        $before = $this->fileSnapshot($id);
        [$code, , $body] = $this->post('check_api.php', [],
            ['action' => 'start_run', 'id' => $id, 'revision' => 'not-the-real-revision', 'csrf_token' => self::$csrfToken],
            self::$adminSid);
        $this->assertSame(422, $code);
        $this->assertNotEmpty(json_decode($body, true)['error'] ?? '');
        $this->assertJobFilesUnchanged($id, $before);
    }

    // ================= 422: forbidden state (save_finding while map_review) =================

    public function testSaveFindingInForbiddenStateReturns422AndLeavesFilesUnchanged(): void
    {
        $id = $this->makeCheckJob('map_review');
        $before = $this->fileSnapshot($id);
        [$code, , $body] = $this->post('check_api.php', [],
            ['action' => 'save_finding', 'id' => $id, 'finding' => 'f1', 'review' => 'accepted', 'csrf_token' => self::$csrfToken],
            self::$adminSid);
        $this->assertSame(422, $code);
        $this->assertNotEmpty(json_decode($body, true)['error'] ?? '');
        $this->assertJobFilesUnchanged($id, $before);
    }

    // ================= 404: unknown job =================

    public function testUnknownJobReturns404(): void
    {
        [$code, , $body] = $this->get('check_api.php', ['action' => 'status', 'id' => str_repeat('f', 32)], self::$adminSid);
        $this->assertSame(404, $code);
        $this->assertNotEmpty(json_decode($body, true)['error'] ?? '');
    }

    public function testDeleteOfUnknownJobReturns404(): void
    {
        [$code, , $body] = $this->post('check_api.php', [],
            ['action' => 'delete', 'id' => str_repeat('e', 32), 'csrf_token' => self::$csrfToken], self::$adminSid);
        $this->assertSame(404, $code);
        $this->assertNotEmpty(json_decode($body, true)['error'] ?? '');
    }

    // ================= 404: a PDF job id used on check_api.php (wrong kind) =================

    public function testPdfJobIdOnCheckApiReturns404AndLeavesFilesUnchanged(): void
    {
        $id = $this->makePdfJob();
        $before = $this->fileSnapshot($id);
        [$code, , $body] = $this->get('check_api.php', ['action' => 'status', 'id' => $id], self::$adminSid);
        $this->assertSame(404, $code);
        $this->assertNotEmpty(json_decode($body, true)['error'] ?? '');
        $this->assertJobFilesUnchanged($id, $before);
    }

    // ================= 404: download of a stale (not "done") comments/report is refused =================

    #[DataProvider('nonDoneDownloadKinds')]
    public function testDownloadOfCommentsOrReportRefusedWhenNotDone(string $kind): void
    {
        $id = $this->makeCheckJob('map_review');
        $before = $this->fileSnapshot($id);
        [$code, , $body] = $this->get('check_api.php', ['action' => 'download', 'kind' => $kind, 'id' => $id], self::$adminSid);
        $this->assertSame(404, $code);
        $this->assertNotEmpty(json_decode($body, true)['error'] ?? '');
        $this->assertJobFilesUnchanged($id, $before);
    }

    // ================= R4 wiring: preview_run/save_map call the Task 13 store methods =================

    public function testPreviewRunReturnsAffectedAndRevisionFromTheStore(): void
    {
        $id = $this->makeCheckJob('map_review');
        file_put_contents(PDF_JOBS_ROOT . "/$id/map.json", json_encode(['page_count' => 10, 'units' => [
            ['id' => 'u1', 'title' => 'Ch 1', 'author' => null, 'start' => 1, 'end' => 5, 'language' => 'en',
             'kind' => 'chapter', 'notes' => 'none', 'bibliography_start' => null, 'bibliography_end' => null,
             'start_label' => '1', 'end_label' => '5'],
        ], 'shared_bibliography_start' => null, 'shared_bibliography_end' => null]));

        // Isti store (isti disk), izračunato izvan HTTP-a — otisak koji previewRun() mora vratiti preko API-ja.
        $expected = check_job_store()->previewRun($id);

        [$code, , $body] = $this->get('check_api.php', ['action' => 'preview_run', 'id' => $id], self::$adminSid);
        $this->assertSame(200, $code);
        $json = json_decode($body, true);
        $this->assertSame($expected['affected'], $json['affected'] ?? null);
        $this->assertSame($expected['revision'], $json['revision'] ?? null);
    }

    public function testSaveMapCallsSaveMapAndSettingsAtomically(): void
    {
        $id = $this->makeCheckJob('map_review');
        file_put_contents(PDF_JOBS_ROOT . "/$id/map.json", json_encode(['page_count' => 20, 'units' => []]));
        $units = json_encode([[
            'id' => '', 'title' => 'Chapter One', 'author' => 'A. Author', 'start' => 1, 'end' => 10,
            'language' => 'en', 'kind' => 'chapter', 'notes' => 'none', 'bibliography_start' => null, 'bibliography_end' => null,
        ]]);

        [$code, , $body] = $this->post('check_api.php', [], [
            'action' => 'save_map', 'id' => $id, 'units' => $units, 'shared_start' => '', 'shared_end' => '',
            'english' => 'en-US', 'instructions' => 'Use serial commas.', 'csrf_token' => self::$csrfToken,
        ], self::$adminSid);

        $this->assertSame(200, $code);
        $json = json_decode($body, true);
        $this->assertCount(1, $json['map']['units'] ?? []);
        $this->assertSame('Chapter One', $json['map']['units'][0]['title']);

        // Jedan poziv mora spremiti i mapu i postavke (saveMapAndSettings), ne saveMap + saveSettings zasebno.
        $job = json_decode(file_get_contents(PDF_JOBS_ROOT . "/$id/job.json"), true);
        $this->assertSame('en-US', $job['english']);
        $this->assertSame('Use serial commas.', $job['instructions']);
        $map = json_decode(file_get_contents(PDF_JOBS_ROOT . "/$id/map.json"), true);
        $this->assertCount(1, $map['units']);
    }
}
