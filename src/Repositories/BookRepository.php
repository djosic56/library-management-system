<?php

namespace App\Repositories;

use App\Models\Book;
use App\Contracts\BookRepositoryInterface;
use App\Helpers\ValidationHelper;
use PDO;

/**
 * Book Repository
 * Handles database operations for books
 */
class BookRepository extends Repository implements BookRepositoryInterface
{
    protected string $table = 'book';

    /**
     * Append the search/filter conditions shared by the list, count and export queries.
     * Title and author searches match any substring, case-insensitively.
     * The author search matches first name, last name or the full name in
     * either order, and uses EXISTS so the authors column still lists all
     * authors of a matching book.
     */
    private function applyFilters(
        string &$sql,
        array &$params,
        ?string $searchTitle,
        ?string $searchAuthor,
        ?int $filterStatus,
        ?int $filterInvoice
    ): void {
        $searchTitle = trim((string) $searchTitle);
        $searchAuthor = trim((string) $searchAuthor);

        if ($searchTitle !== '') {
            $sql .= " AND b.title LIKE ?";
            $params[] = ValidationHelper::likeContains($searchTitle);
        }

        if ($searchAuthor !== '') {
            $sql .= " AND EXISTS (
                        SELECT 1 FROM book_author fba
                        JOIN author fa ON fa.id = fba.id_author
                        WHERE fba.id_book = b.id
                          AND (CONCAT_WS(' ', fa.fname, fa.name) LIKE ?
                               OR CONCAT_WS(' ', fa.name, fa.fname) LIKE ?))";
            $pattern = ValidationHelper::likeContains($searchAuthor);
            $params[] = $pattern;
            $params[] = $pattern;
        }

        if ($filterStatus !== null) {
            $sql .= " AND b.id_status = ?";
            $params[] = $filterStatus;
        }

        if ($filterInvoice !== null) {
            $sql .= " AND b.invoice = ?";
            $params[] = $filterInvoice;
        }
    }

    /**
     * Get books with filters and pagination
     * @param int[]|null $onlyIds leave out all other books
     */
    public function getBooks(
        ?string $searchTitle = null,
        ?string $searchAuthor = null,
        ?int $filterStatus = null,
        ?int $filterInvoice = null,
        int $page = 1,
        string $sortBy = 'id',
        string $sortOrder = 'DESC',
        int $limit = 20,
        ?array $onlyIds = null
    ): array {
        $offset = ($page - 1) * $limit;
        $params = [];

        $sql = "SELECT b.id, b.title, b.pages, b.date_start, b.date_finish,
                       b.id_status, b.id_formating, b.invoice, b.note,
                       s.name as status_name,
                       f.shortname as format_shortname,
                       COALESCE(GROUP_CONCAT(CONCAT(a.fname, ' ', a.name) SEPARATOR ', '), '') as authors
                FROM book b
                LEFT JOIN status s ON b.id_status = s.id
                LEFT JOIN formating f ON b.id_formating = f.id
                LEFT JOIN book_author ba ON b.id = ba.id_book
                LEFT JOIN author a ON ba.id_author = a.id
                WHERE 1=1";

        $this->applyFilters($sql, $params, $searchTitle, $searchAuthor, $filterStatus, $filterInvoice);
        if ($onlyIds !== null) {
            $sql .= $onlyIds ? ' AND b.id IN (' . implode(',', array_map('intval', $onlyIds)) . ')' : ' AND 1=0';
        }

        $sql .= " GROUP BY b.id";

        // Validate and sanitize sort parameters
        $validSortColumns = ['id', 'title', 'date_start', 'date_finish'];
        $sortBy = in_array($sortBy, $validSortColumns) ? $sortBy : 'id';
        $sortOrder = strtoupper($sortOrder) === 'ASC' ? 'ASC' : 'DESC';

        $sql .= " ORDER BY b.$sortBy $sortOrder LIMIT ? OFFSET ?";

        $stmt = $this->db->prepare($sql);

        // Bind parameters
        $paramIndex = 1;
        foreach ($params as $value) {
            $stmt->bindValue($paramIndex++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue($paramIndex++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($paramIndex++, $offset, PDO::PARAM_INT);

        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Get books count with filters
     */
    public function getBooksCount(
        ?string $searchTitle = null,
        ?string $searchAuthor = null,
        ?int $filterStatus = null,
        ?int $filterInvoice = null
    ): int {
        $params = [];

        $sql = "SELECT COUNT(*) FROM book b WHERE 1=1";

        $this->applyFilters($sql, $params, $searchTitle, $searchAuthor, $filterStatus, $filterInvoice);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Get all books matching the filters, for CSV export (no pagination)
     */
    public function getBooksForExport(
        ?string $searchTitle = null,
        ?string $searchAuthor = null,
        ?int $filterStatus = null,
        ?int $filterInvoice = null
    ): array {
        $params = [];

        $sql = "SELECT b.id, b.title, b.pages, b.date_start, b.date_finish,
                       s.name as status_name,
                       f.shortname as format_shortname,
                       b.invoice, b.note, b.inserted, b.changed,
                       COALESCE(GROUP_CONCAT(CONCAT(a.fname, ' ', a.name) ORDER BY ba.id_author SEPARATOR ', '), '') as authors
                FROM book b
                LEFT JOIN status s ON b.id_status = s.id
                LEFT JOIN formating f ON b.id_formating = f.id
                LEFT JOIN book_author ba ON b.id = ba.id_book
                LEFT JOIN author a ON ba.id_author = a.id
                WHERE 1=1";

        $this->applyFilters($sql, $params, $searchTitle, $searchAuthor, $filterStatus, $filterInvoice);

        $sql .= " GROUP BY b.id ORDER BY b.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Get book with authors
     */
    public function findWithAuthors(int $bookId): ?array
    {
        $sql = "SELECT b.*,
                       s.name as status_name,
                       f.name as format_name,
                       f.shortname as format_shortname,
                       COALESCE(GROUP_CONCAT(CONCAT(a.fname, ' ', a.name) SEPARATOR ', '), '') as authors
                FROM book b
                LEFT JOIN status s ON b.id_status = s.id
                LEFT JOIN formating f ON b.id_formating = f.id
                LEFT JOIN book_author ba ON b.id = ba.id_book
                LEFT JOIN author a ON ba.id_author = a.id
                WHERE b.id = ?
                GROUP BY b.id";

        return $this->queryOne($sql, [$bookId]);
    }

    /**
     * Get book authors
     */
    public function getBookAuthors(int $bookId): array
    {
        $sql = "SELECT a.id, a.email, CONCAT(a.fname, ' ', a.name) as name, ba.id_tip
                FROM author a
                JOIN book_author ba ON a.id = ba.id_author
                WHERE ba.id_book = ?";

        return $this->query($sql, [$bookId]);
    }

    /**
     * Get authors for multiple books (batch query to avoid N+1)
     * @param array $bookIds Array of book IDs
     * @return array Associative array keyed by book_id
     */
    public function getAuthorsForBooks(array $bookIds): array
    {
        if (empty($bookIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));
        $sql = "SELECT ba.id_book, a.id, a.email, CONCAT(a.fname, ' ', a.name) as name, ba.id_tip
                FROM author a
                JOIN book_author ba ON a.id = ba.id_author
                WHERE ba.id_book IN ($placeholders)
                ORDER BY ba.id_book, a.name";

        $results = $this->query($sql, $bookIds);

        // Group by book_id
        $grouped = [];
        foreach ($results as $row) {
            $bookId = $row['id_book'];
            unset($row['id_book']);
            $grouped[$bookId][] = $row;
        }

        return $grouped;
    }

    /**
     * Add author to book
     */
    public function addAuthor(int $bookId, int $authorId, int $tipId = 1): bool
    {
        $sql = "INSERT INTO book_author (id_book, id_author, id_tip) VALUES (?, ?, ?)";
        return $this->execute($sql, [$bookId, $authorId, $tipId]);
    }

    /**
     * Change the role of one author of a book
     */
    public function setAuthorRole(int $bookId, int $authorId, int $tipId): bool
    {
        $sql = "UPDATE book_author SET id_tip = ? WHERE id_book = ? AND id_author = ?";
        return $this->execute($sql, [$tipId, $bookId, $authorId]);
    }

    /**
     * Get the roles a person can have on a book
     * @return array<int, string> name by role ID
     */
    public function getRoles(): array
    {
        return array_map('trim', array_column($this->query("SELECT id, name FROM tip ORDER BY id"), 'name', 'id'));
    }

    /**
     * Get a book and keep others from changing it until the transaction ends
     */
    public function findForUpdate(int $bookId): ?array
    {
        return $this->query("SELECT * FROM book WHERE id = ? FOR UPDATE", [$bookId])[0] ?? null;
    }

    /**
     * Remove one author from book
     */
    public function removeAuthor(int $bookId, int $authorId): bool
    {
        $sql = "DELETE FROM book_author WHERE id_book = ? AND id_author = ?";
        return $this->execute($sql, [$bookId, $authorId]);
    }

    /**
     * Get books by status
     */
    public function getBooksByStatus(int $statusId, ?string $fromDate = null): array
    {
        $sql = "SELECT b.id, b.title, b.pages,
                       COALESCE(GROUP_CONCAT(CONCAT(a.fname, ' ', a.name) SEPARATOR ', '), '') as authors,
                       (SELECT h.inserted
                        FROM history h
                        WHERE h.id_book = b.id
                        ORDER BY h.inserted DESC
                        LIMIT 1) as last_status_change
                FROM book b
                LEFT JOIN book_author ba ON b.id = ba.id_book
                LEFT JOIN author a ON ba.id_author = a.id
                WHERE b.id_status = ?";

        $params = [$statusId];

        if ($fromDate) {
            $sql .= " AND b.changed >= ?";
            $params[] = $fromDate;
        }

        $sql .= " GROUP BY b.id ORDER BY b.title";

        return $this->query($sql, $params);
    }

    /**
     * Get books by status without invoice
     */
    public function getBooksByStatusWithoutInvoice(int $statusId, ?string $fromDate = null): array
    {
        $sql = "SELECT b.id, b.title, b.pages,
                       COALESCE(GROUP_CONCAT(CONCAT(a.fname, ' ', a.name) SEPARATOR ', '), '') as authors,
                       (SELECT h.inserted
                        FROM history h
                        WHERE h.id_book = b.id
                        ORDER BY h.inserted DESC
                        LIMIT 1) as last_status_change
                FROM book b
                LEFT JOIN book_author ba ON b.id = ba.id_book
                LEFT JOIN author a ON ba.id_author = a.id
                WHERE b.id_status = ? AND b.invoice = 0";

        $params = [$statusId];

        if ($fromDate) {
            $sql .= " AND b.changed >= ?";
            $params[] = $fromDate;
        }

        $sql .= " GROUP BY b.id ORDER BY b.title";

        return $this->query($sql, $params);
    }

    /**
     * Get total pages by status
     */
    public function getTotalPagesByStatus(int $statusId, ?string $fromDate = null): int
    {
        $sql = "SELECT COALESCE(SUM(pages), 0) FROM book WHERE id_status = ?";
        $params = [$statusId];

        if ($fromDate) {
            $sql .= " AND changed >= ?";
            $params[] = $fromDate;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }
}
