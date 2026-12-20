<?php

use App\Database\Database;
use App\Helpers\ValidationHelper;
use App\Repositories\AuthorRepository;
use App\Repositories\BookRepository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../autoload.php';

/**
 * Pretraga knjiga i autora: podniz, bez obzira na velika/mala slova,
 * puno ime u oba redoslijeda, doslovni % i _.
 */
class BookSearchTest extends TestCase
{
    private const PREFIX = 'Zzq7Search';

    private \PDO $pdo;
    private BookRepository $books;
    private AuthorRepository $authors;
    private array $bookIds = [];
    private array $authorIds = [];

    protected function setUp(): void
    {
        try {
            $database = Database::getInstance([
                'host' => getenv('DB_HOST'),
                'database' => getenv('DB_NAME'),
                'username' => getenv('DB_USER'),
                'password' => getenv('DB_PASS'),
            ]);
        } catch (\Throwable $e) {
            $this->markTestSkipped('Lokalni MySQL nije dostupan: ' . $e->getMessage());
        }
        $this->pdo = $database->getConnection();
        $this->books = new BookRepository($database);
        $this->authors = new AuthorRepository($database);

        $antonio = $this->addAuthor('Antonio', 'Rossiqx');
        $ana = $this->addAuthor('Ana', 'Kovačqx');

        $this->bookIds['moving'] = $this->addBook(self::PREFIX . ' Moving the Past', [$antonio, $ana]);
        $this->bookIds['percent'] = $this->addBook(self::PREFIX . ' 100% real', []);
        $this->bookIds['plain'] = $this->addBook(self::PREFIX . ' 1000 real', [$ana]);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        foreach ($this->bookIds as $id) {
            $this->pdo->prepare('DELETE FROM book WHERE id = ?')->execute([$id]);
        }
        foreach ($this->authorIds as $id) {
            $this->pdo->prepare('DELETE FROM author WHERE id = ?')->execute([$id]);
        }
    }

    private function addAuthor(string $fname, string $name): int
    {
        $this->pdo->prepare('INSERT INTO author (fname, name) VALUES (?, ?)')->execute([$fname, $name]);
        return $this->authorIds[] = (int) $this->pdo->lastInsertId();
    }

    private function addBook(string $title, array $authorIds): int
    {
        $this->pdo->prepare('INSERT INTO book (title) VALUES (?)')->execute([$title]);
        $id = (int) $this->pdo->lastInsertId();
        foreach ($authorIds as $authorId) {
            $this->pdo->prepare('INSERT INTO book_author (id_book, id_author) VALUES (?, ?)')->execute([$id, $authorId]);
        }
        return $id;
    }

    private function bookIdsFor(?string $title, ?string $author): array
    {
        $rows = $this->books->getBooks($title, $author, null, null, 1, 'id', 'ASC', 1000);
        $ids = array_map('intval', array_column($rows, 'id'));
        return array_values(array_intersect($ids, $this->bookIds));
    }

    public function testTitleMatchesAnySubstringCaseInsensitive(): void
    {
        $this->assertSame([$this->bookIds['moving']], $this->bookIdsFor('OVING THE', null));
    }

    public function testAuthorMatchesSubstringOfFirstName(): void
    {
        $this->assertSame([$this->bookIds['moving']], $this->bookIdsFor(null, 'toni'));
        $this->assertSame([$this->bookIds['moving']], $this->bookIdsFor(null, 'Antonio'));
    }

    public function testAuthorMatchesFullNameInEitherOrder(): void
    {
        $this->assertSame([$this->bookIds['moving']], $this->bookIdsFor(null, 'tonio  Rossi'));
        $this->assertSame([$this->bookIds['moving']], $this->bookIdsFor(null, 'rossiqx anto'));
    }

    public function testAuthorSearchIgnoresDiacritics(): void
    {
        $this->assertSame(
            [$this->bookIds['moving'], $this->bookIds['plain']],
            $this->bookIdsFor(null, 'kovacqx')
        );
    }

    public function testAuthorFilterStillListsAllAuthorsOfTheBook(): void
    {
        $rows = $this->books->getBooks(self::PREFIX, 'toni', null, null, 1, 'id', 'ASC', 1000);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('Antonio Rossiqx', $rows[0]['authors']);
        $this->assertStringContainsString('Ana Kovačqx', $rows[0]['authors']);
    }

    public function testLikeWildcardsInSearchAreLiteral(): void
    {
        $this->assertSame([$this->bookIds['percent']], $this->bookIdsFor('100%', null));
        $this->assertSame([], $this->bookIdsFor(self::PREFIX . '_', null));
    }

    public function testCountMatchesListWithAuthorFilter(): void
    {
        $this->assertSame(2, $this->books->getBooksCount(self::PREFIX, 'kovacqx'));
        $this->assertSame(1, $this->books->getBooksCount(self::PREFIX, 'toni'));
    }

    public function testExportUsesSameFiltersAndListsAllAuthors(): void
    {
        $rows = $this->books->getBooksForExport(self::PREFIX, 'toni');
        $this->assertSame([$this->bookIds['moving']], array_map('intval', array_column($rows, 'id')));
        $this->assertSame('Antonio Rossiqx, Ana Kovačqx', $rows[0]['authors']);
        $this->assertArrayHasKey('inserted', $rows[0]);
        $this->assertArrayHasKey('changed', $rows[0]);
    }

    public function testAuthorListAndAutocompleteMatchSubstringAndFullName(): void
    {
        $antonio = $this->authorIds[0];
        foreach (['toni', 'Antonio Rossiqx', 'rossiqx antonio'] as $term) {
            $listIds = array_map('intval', array_column($this->authors->getAuthors($term, 1, 'id', 'ASC', 1000), 'id'));
            $this->assertContains($antonio, $listIds, "getAuthors('$term')");
            $this->assertGreaterThanOrEqual(1, $this->authors->getAuthorsCount($term));
            $acIds = array_map('intval', array_column($this->authors->searchByName($term, 1000), 'id'));
            $this->assertContains($antonio, $acIds, "searchByName('$term')");
        }
    }

    public function testLikeContainsEscapesWildcards(): void
    {
        $this->assertSame('%100\%\_a\\\\b%', ValidationHelper::likeContains('  100%_a\\b '));
        $this->assertSame('%Antonio Rossi%', ValidationHelper::likeContains("Antonio \t Rossi"));
    }
}
