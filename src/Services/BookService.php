<?php

namespace App\Services;

use App\Database\Database;
use App\Models\Book;
use App\Repositories\BookRepository;
use App\Validators\Validator;
use App\Contracts\BookServiceInterface;

/**
 * Book Service
 * Handles business logic for book operations
 */
class BookService implements BookServiceInterface
{
    private BookRepository $bookRepository;
    private Validator $validator;
    private Database $database;

    /** What the last updateBook() found or did */
    private array $lastUpdate = [];

    public function __construct(Database $database)
    {
        $this->database = $database;
        $this->bookRepository = new BookRepository($database);
        $this->validator = new Validator();
    }

    /**
     * Get books with filters and pagination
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
        return $this->bookRepository->getBooks(
            $searchTitle,
            $searchAuthor,
            $filterStatus,
            $filterInvoice,
            $page,
            $sortBy,
            $sortOrder,
            $limit,
            $onlyIds
        );
    }

    /**
     * Get books count
     */
    public function getBooksCount(
        ?string $searchTitle = null,
        ?string $searchAuthor = null,
        ?int $filterStatus = null,
        ?int $filterInvoice = null
    ): int {
        return $this->bookRepository->getBooksCount(
            $searchTitle,
            $searchAuthor,
            $filterStatus,
            $filterInvoice
        );
    }

    /**
     * Get all books matching the filters, for CSV export
     */
    public function getBooksForExport(
        ?string $searchTitle = null,
        ?string $searchAuthor = null,
        ?int $filterStatus = null,
        ?int $filterInvoice = null
    ): array {
        return $this->bookRepository->getBooksForExport(
            $searchTitle,
            $searchAuthor,
            $filterStatus,
            $filterInvoice
        );
    }

    /**
     * Get book by ID
     */
    public function getBook(int $bookId): ?array
    {
        return $this->bookRepository->findWithAuthors($bookId);
    }

    /**
     * Get book authors
     */
    public function getBookAuthors(int $bookId): array
    {
        return $this->bookRepository->getBookAuthors($bookId);
    }

    /**
     * Get authors for multiple books (batch query to avoid N+1)
     */
    public function getAuthorsForBooks(array $bookIds): array
    {
        return $this->bookRepository->getAuthorsForBooks($bookIds);
    }

    /**
     * Validate book data
     */
    public function validateBook(array $data, bool $isEdit = false): bool
    {
        $this->validator->clearErrors();

        // Validate title
        if (!$this->validator->required($data['title'] ?? '', 'Title')) {
            return false;
        }

        if (!empty($data['title']) && !$this->validator->length($data['title'], 1, 255, 'Title')) {
            return false;
        }

        // Validate pages (optional, but must be >= 0 if provided)
        if (isset($data['pages']) && $data['pages'] !== '' && $data['pages'] !== null) {
            if (!$this->validator->numeric($data['pages'], 'Pages')) {
                return false;
            }
            if (!$this->validator->min($data['pages'], 0, 'Pages')) {
                return false;
            }
        }

        // Validate dates
        if (!empty($data['date_start']) && !$this->validator->date($data['date_start'], 'Y-m-d', 'Start date')) {
            return false;
        }

        if (!empty($data['date_finish']) && !$this->validator->date($data['date_finish'], 'Y-m-d', 'Finish date')) {
            return false;
        }

        // Validate date range
        if (!$this->validator->dateRange($data['date_start'] ?? null, $data['date_finish'] ?? null)) {
            return false;
        }

        return $this->validator->passes();
    }

    /**
     * Get the roles a person can have on a book
     * @return array<int, string> name by role ID
     */
    public function getRoles(): array
    {
        return $this->bookRepository->getRoles();
    }

    /**
     * Fingerprint of everything the edit form can change. If it differs, someone changed the book.
     * @param array $authors rows with id and id_tip
     */
    public function bookVersion(array $book, array $authors): string
    {
        $fields = [];
        foreach (['id', 'title', 'pages', 'date_start', 'date_finish', 'id_status', 'id_formating', 'invoice', 'note'] as $field) {
            $fields[] = (string) ($book[$field] ?? '');
        }
        $roles = array_map('intval', array_column($authors, 'id_tip', 'id'));
        ksort($roles);

        return hash('sha256', serialize([$fields, $roles]));
    }

    /**
     * @return array{outdated: bool, removes_all: bool, version: ?string}
     *         removes_all: refused, because it would remove every author and nobody confirmed that
     */
    public function getLastUpdate(): array
    {
        return $this->lastUpdate + ['outdated' => false, 'removes_all' => false, 'version' => null];
    }

    /**
     * Create new book
     * @param array<int, int> $authorRoles role ID by author ID
     */
    public function createBook(array $data, array $authorRoles = []): ?int
    {
        if (!$this->validateBook($data)) {
            return null;
        }

        try {
            $this->database->beginTransaction();

            // Prepare book data
            $bookData = [
                'title' => $data['title'],
                'pages' => $data['pages'] ?: null,
                'date_start' => $data['date_start'] ?: null,
                'date_finish' => $data['date_finish'] ?: null,
                'id_status' => $data['id_status'] ?: null,
                'id_formating' => $data['id_formating'] ?: null,
                'invoice' => $data['invoice'] ?? 0,
                'note' => $data['note'] ?: null,
            ];

            // Insert book
            $bookId = $this->bookRepository->insert($bookData);

            // Add authors
            foreach ($authorRoles as $authorId => $roleId) {
                $this->bookRepository->addAuthor($bookId, $authorId, $roleId);
            }

            // Add history if status is set
            if (!empty($data['id_status'])) {
                $this->addHistory($bookId, $data['id_status']);
            }

            $this->database->commit();

            return $bookId;
        } catch (\Exception $e) {
            if ($this->database->inTransaction()) {
                $this->database->rollback();
            }
            error_log("Book creation failed: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Update book, unless it was changed since $version was read
     * @param array<int, int> $authorRoles role ID by author ID; anyone who is not listed is removed
     * @param string $version bookVersion() of the book that the changes were made on
     * @param bool $removeAll the user confirmed that every author may be removed
     * @param callable|null $logRoleChange called with (author ID, old role ID, new role ID) for each changed role;
     *        if it throws, nothing is saved
     */
    public function updateBook(
        int $bookId,
        array $data,
        array $authorRoles,
        string $version,
        bool $removeAll = false,
        ?callable $logRoleChange = null
    ): bool
    {
        $this->lastUpdate = [];
        if (!$this->validateBook($data, true)) {
            return false;
        }

        try {
            $this->database->beginTransaction();

            // Locked first, so that of two saves at the same moment the second one sees the first
            $oldBook = $this->bookRepository->findForUpdate($bookId);
            $oldAuthors = $this->bookRepository->getBookAuthors($bookId);
            if ($oldBook === null || !hash_equals($this->bookVersion($oldBook, $oldAuthors), $version)) {
                $this->database->rollback();
                $this->lastUpdate = ['outdated' => true];
                return false;
            }
            if ($oldAuthors && !$authorRoles && !$removeAll) {
                $this->database->rollback();
                $this->lastUpdate = ['removes_all' => true];
                return false;
            }

            // Get old status for history tracking
            $oldStatus = $oldBook['id_status'] ?? null;

            // Prepare book data
            $bookData = [
                'title' => $data['title'],
                'pages' => $data['pages'] ?: null,
                'date_start' => $data['date_start'] ?: null,
                'date_finish' => $data['date_finish'] ?: null,
                'id_status' => $data['id_status'] ?: null,
                'id_formating' => $data['id_formating'] ?: null,
                'invoice' => $data['invoice'] ?? 0,
                'note' => $data['note'] ?: null,
            ];

            // Update book
            $this->bookRepository->update($bookId, $bookData);

            // Update authors: only the differences, so that everyone else stays as they were
            $oldRoles = array_map('intval', array_column($oldAuthors, 'id_tip', 'id'));
            foreach (array_diff_key($oldRoles, $authorRoles) as $authorId => $roleId) {
                $this->bookRepository->removeAuthor($bookId, $authorId);
            }
            foreach ($authorRoles as $authorId => $roleId) {
                if (!isset($oldRoles[$authorId])) {
                    $this->bookRepository->addAuthor($bookId, $authorId, $roleId);
                } elseif ($oldRoles[$authorId] !== $roleId) {
                    $this->bookRepository->setAuthorRole($bookId, $authorId, $roleId);
                    if ($logRoleChange) {
                        $logRoleChange($authorId, $oldRoles[$authorId], $roleId);
                    }
                }
            }

            // Add history if status changed
            $newStatus = $data['id_status'] ?? null;
            if ($newStatus && $oldStatus != $newStatus) {
                $this->addHistory($bookId, $newStatus);
            }

            $newVersion = $this->bookVersion($this->bookRepository->find($bookId), $this->bookRepository->getBookAuthors($bookId));

            $this->database->commit();
            $this->lastUpdate = ['version' => $newVersion];

            return true;
        } catch (\Exception $e) {
            if ($this->database->inTransaction()) {
                $this->database->rollback();
            }
            error_log("Book update failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Delete book
     */
    public function deleteBook(int $bookId): bool
    {
        try {
            return $this->bookRepository->delete($bookId);
        } catch (\Exception $e) {
            error_log("Book deletion failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Add book history record
     */
    private function addHistory(int $bookId, int $statusId): void
    {
        $pdo = $this->database->getConnection();
        $stmt = $pdo->prepare("INSERT INTO history (id_book, id_status) VALUES (?, ?)");
        $stmt->execute([$bookId, $statusId]);
    }

    /**
     * Get books by status
     */
    public function getBooksByStatus(int $statusId, ?string $fromDate = null): array
    {
        return $this->bookRepository->getBooksByStatus($statusId, $fromDate);
    }

    /**
     * Get books by status without invoice
     */
    public function getBooksByStatusWithoutInvoice(int $statusId, ?string $fromDate = null): array
    {
        return $this->bookRepository->getBooksByStatusWithoutInvoice($statusId, $fromDate);
    }

    /**
     * Get total pages by status
     */
    public function getTotalPagesByStatus(int $statusId, ?string $fromDate = null): int
    {
        return $this->bookRepository->getTotalPagesByStatus($statusId, $fromDate);
    }

    /**
     * Get validation errors
     */
    public function getErrors(): array
    {
        return $this->validator->getErrors();
    }

    /**
     * Get first validation error
     */
    public function getFirstError(): ?string
    {
        return $this->validator->getFirstError();
    }
}
