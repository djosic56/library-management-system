<?php
// books.php - Refactored with services
require_once 'bootstrap.php';
require_once 'functions.php';

function books_json(int $code, array $body): never
{
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($body, JSON_UNESCAPED_UNICODE);
	exit;
}

// js/book_forms.js sends ajax=1; without JavaScript the forms still work with redirects
$is_ajax_save = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === '1';

// No redirect to login here: the page must stay open so that nothing typed is lost
if (!isset($_SESSION['user_id']) && ($is_ajax_save || isset($_GET['autocomplete']) || isset($_GET['session_check']))) {
	books_json(401, ['error' => 'Your session has expired - please log in again']);
}
require_login();

if (isset($_GET['session_check'])) {
	books_json(200, ['csrf_token' => generate_csrf_token(), 'user_id' => (int)$_SESSION['user_id']]);
}

/** What the form asks for, without the fields that differ on every attempt. */
function books_form_hash(): string
{
	return hash('sha256', serialize(array_diff_key($_POST, array_flip(['ajax', 'csrf_token', 'form_token', 'form_user', 'remove_all_authors']))));
}

const BOOKS_BAD_AUTHORS = 'The list of authors did not arrive complete. Nothing was saved. Copy your changes, reload the page and try again.';

/**
 * Reads the hidden field "author ID:role ID,…". Null when it is missing or any part of it is wrong,
 * so that a damaged form can never remove authors or turn their roles into something else.
 * @return array<int, int>|null role ID by author ID
 */
function books_posted_authors(array $roles): ?array
{
	$list = $_POST['selected-authors'] ?? null;
	if (!is_string($list)) {
		return null;
	}
	$authors = [];
	foreach ($list === '' ? [] : explode(',', $list) as $item) {
		if (!preg_match('/^([1-9]\d{0,8}):([1-9]\d{0,8})$/D', $item, $m)) {
			return null;
		}
		[$id, $role] = [(int)$m[1], (int)$m[2]];
		if (!isset($roles[$role]) || ($authors[$id] ?? $role) !== $role) {
			return null;
		}
		$authors[$id] = $role;
	}
	return $authors;
}

/** After a successful change: redirect, or tell js/book_forms.js where to go. */
function books_done(string $url, ?string $version = null): never
{
	global $is_ajax_save;
	if (!$is_ajax_save) {
		header('Location: ' . $url);
		exit;
	}
	// Remember the form, so that a repeated Save after a lost answer does not add it twice
	$token = $_POST['form_token'] ?? '';
	if (is_string($token) && $token !== '') {
		$_SESSION['saved_forms'] = array_slice(($_SESSION['saved_forms'] ?? []) + [$token => ['url' => $url, 'hash' => books_form_hash(), 'version' => $version]], -20, null, true);
	}
	books_json(200, ['redirect' => $url]);
}

// Handle change password action
if (isset($_GET['action']) && $_GET['action'] === 'change_password') {
	require_change_password();
}

// Services
$bookService = getBookService();
$authorService = getAuthorService();

// Handle autocomplete request
if (isset($_GET['autocomplete']) && $_GET['autocomplete'] == 1) {
	header('Content-Type: application/json');
	$query = trim($_GET['q'] ?? '');
	try {
		$results = $authorService->searchByName($query);
		echo json_encode($results);
	} catch (Exception $e) {
		error_log("Autocomplete error: " . $e->getMessage());
		echo json_encode([]);
	}
	exit;
}

// Prevent caching
header("Cache-Control: no-cache, must-revalidate");

$search_title = trim($_GET['search_title'] ?? '');
$search_author = trim($_GET['search_author'] ?? '');
$filter_status = trim($_GET['filter_status'] ?? '');
$filter_invoice = trim($_GET['filter_invoice'] ?? '');
$show_reminders = ($_GET['reminders'] ?? '') === '1'; // only books whose author should be reminded, on one page
$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 1]]) ?? 1;
$sort_by = trim($_GET['sort_by'] ?? 'id');
$sort_order = trim($_GET['sort_order'] ?? 'DESC');
$error = $_SESSION['flash_error'] ?? '';
$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

// The list must work even if tracking does not
$due_ids = [];
$tracking = [];
$tracking_available = true;
try {
	$due_ids = getProofTrackingService()->dueBookIds();
} catch (Exception $e) {
	$tracking_available = false;
	error_log("Proof tracking error in books.php: " . $e->getMessage());
}

try {
	$books = $show_reminders ? $bookService->getBooks(sortBy: $sort_by, sortOrder: $sort_order, limit: max(1, count($due_ids)), onlyIds: $due_ids) : $bookService->getBooks($search_title, $search_author, $filter_status !== '' ? (int)$filter_status : null, $filter_invoice !== '' ? (int)$filter_invoice : null, $page, $sort_by, $sort_order);
	$total_books = $show_reminders ? count($books) : $bookService->getBooksCount($search_title, $search_author, $filter_status !== '' ? (int)$filter_status : null, $filter_invoice !== '' ? (int)$filter_invoice : null);
	$statuses = get_statuses();
	$formatings = get_formatings();
	$author_roles = $bookService->getRoles();

	// Get recent authors
	$recent_authors = $authorService->getRecent(5);

	// Batch fetch authors for all books (avoids N+1 query problem)
	$bookIds = array_column($books, 'id');
	$authorsMap = $bookService->getAuthorsForBooks($bookIds);

	// Assign authors to each book
	foreach ($books as &$book) {
		$book['authors_list'] = $authorsMap[$book['id']] ?? [];
		$book['version'] = $bookService->bookVersion($book, $book['authors_list']);
		$book['authors'] = !empty($book['authors_list']) ? implode(', ', array_column($book['authors_list'], 'name')) : 'None';
		$book['note'] = $book['note'] ?? '';
	}
	try {
		$tracking = getProofTrackingService()->summaries($bookIds);
	} catch (Exception $e) {
		$tracking_available = false;
		error_log("Proof tracking error in books.php: " . $e->getMessage());
	}
	unset($book); // IMPORTANT: Unset reference to avoid duplicate rows in subsequent foreach
} catch (Exception $e) {
	$error = "Database error occurred.";
	error_log("Database error in books.php: " . $e->getMessage());
}

$total_pages = $show_reminders ? 1 : ceil($total_books / ITEMS_PER_PAGE);

// Pagination range
$max_pages_to_show = 5;
$half_range = floor($max_pages_to_show / 2);
$start_page = max(1, $page - $half_range);
$end_page = min($total_pages, $start_page + $max_pages_to_show - 1);
if ($end_page - $start_page + 1 < $max_pages_to_show) {
	$start_page = max(1, $end_page - $max_pages_to_show + 1);
}

$next_sort_order_id = ($sort_by === 'id' && $sort_order === 'ASC') ? 'DESC' : 'ASC';
$next_sort_order_title = ($sort_by === 'title' && $sort_order === 'ASC') ? 'DESC' : 'ASC';

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
	if ($is_ajax_save) {
		$error = ''; // a message left from an earlier request is not about this save
		if (!validate_csrf_token((string)($_POST['csrf_token'] ?? ''))) {
			books_json(403, ['error' => 'Security token expired. Nothing was saved, please try again.']);
		}
		if (isset($_POST['form_user']) && (int)$_POST['form_user'] !== (int)$_SESSION['user_id']) {
			books_json(409, ['error' => 'You are now logged in as another user. Nothing was saved.']);
		}
		$form_token = $_POST['form_token'] ?? '';
		if (is_string($form_token) && isset($_SESSION['saved_forms'][$form_token])) {
			$saved = $_SESSION['saved_forms'][$form_token];
			if ($saved['hash'] === books_form_hash()) {
				books_json(200, ['redirect' => $saved['url']]);
			}
			// The first Save went through, its answer was lost, and the form was changed since
			books_json(409, ['conflict' => true, 'version' => $saved['version'] ?? null, 'error' => isset($_POST['add_book'])
				? 'This book was already added, but your later changes were not saved. Copy them, close this form, reload the page and edit the book.'
				: 'Your previous Save went through, but the changes you made after it were not saved. Click Save again to save them.']);
		}
	}
	verify_csrf();
	
	// Books/Authors su za ne-admine samo za pregled
	if (!is_admin()) {
		if ($is_ajax_save) {
			books_json(403, ['error' => 'Access denied']);
		}
		http_response_code(403);
		die('Access denied');
	}
	
	// ADD BOOK
	if (isset($_POST['add_book'])) {
		$bookData = [
			'title' => trim($_POST['title'] ?? ''),
			'pages' => trim($_POST['pages'] ?? ''),
			'date_start' => trim($_POST['date_start'] ?? ''),
			'date_finish' => trim($_POST['date_finish'] ?? ''),
			'id_status' => trim($_POST['id_status'] ?? ''),
			'id_formating' => trim($_POST['id_formating'] ?? ''),
			'invoice' => isset($_POST['invoice']) ? 1 : 0,
			'note' => trim($_POST['note'] ?? '')
		];

		$authors = books_posted_authors($author_roles);
		$book_id = $authors === null ? null : $bookService->createBook($bookData, $authors);

		if ($authors === null) {
			$error = BOOKS_BAD_AUTHORS;
		} elseif ($book_id) {
			log_action($_SESSION['user_id'], 'add_book', $_SERVER['REMOTE_ADDR'], "Added book ID: $book_id");
			books_done('books.php?page=' . $page . '&sort_by=' . $sort_by . '&sort_order=' . $sort_order);
		} else {
			$error = implode(', ', $bookService->getErrors()) ?: "Failed to add book.";
		}
	}
	
	// EDIT BOOK
	elseif (isset($_POST['edit_book'])) {
		$id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

		if (!$id) {
			$error = "Invalid book ID.";
		} else {
			$bookData = [
				'title' => trim($_POST['title'] ?? ''),
				'pages' => trim($_POST['pages'] ?? ''),
				'date_start' => trim($_POST['date_start'] ?? ''),
				'date_finish' => trim($_POST['date_finish'] ?? ''),
				'id_status' => trim($_POST['id_status'] ?? ''),
				'id_formating' => trim($_POST['id_formating'] ?? ''),
				'invoice' => isset($_POST['invoice']) ? 1 : 0,
				'note' => trim($_POST['note'] ?? '')
			];

			$authors = books_posted_authors($author_roles);
			$version = is_string($_POST['version'] ?? null) ? $_POST['version'] : '';
			$remove_all = ($_POST['remove_all_authors'] ?? '') === '1';
			$log_role_change = fn(int $author_id, int $old_role, int $new_role) => \App\Helpers\LogHelper::recordAction(
				(int)$_SESSION['user_id'], 'change_author_role', $_SERVER['REMOTE_ADDR'],
				"Book ID: $id, author ID: $author_id, role: {$author_roles[$old_role]} -> {$author_roles[$new_role]}");

			if ($authors === null) {
				$error = BOOKS_BAD_AUTHORS;
			} elseif ($bookService->updateBook($id, $bookData, $authors, $version, $remove_all, $log_role_change)) {
				log_action($_SESSION['user_id'], 'edit_book', $_SERVER['REMOTE_ADDR'], "Edited book ID: $id");
				books_done('books.php?page=' . $page . '&sort_by=' . $sort_by . '&sort_order=' . $sort_order, $bookService->getLastUpdate()['version']);
			} elseif ($bookService->getLastUpdate()['outdated']) {
				$error = 'This book was changed or deleted after you opened it. Nothing was saved. Copy your changes, reload the page and edit the book again.';
				if ($is_ajax_save) {
					books_json(409, ['error' => $error]);
				}
			} elseif ($bookService->getLastUpdate()['removes_all']) {
				$error = 'This would remove all authors from the book. Nothing was saved.';
				if ($is_ajax_save) {
					// js/book_forms.js asks this and, after Yes, sends the same form with remove_all_authors=1
					books_json(409, ['error' => $error, 'confirm' => 'Remove all authors from this book?']);
				}
			} else {
				$error = implode(', ', $bookService->getErrors()) ?: "Failed to update book.";
			}
		}
	}
	
	// ADD PROCESS AND CORRECT HISTORY
	elseif (isset($_POST['add_process_correct_history'])) {
		try {
			$id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

			if (!$id) {
				throw new Exception("Invalid book ID.");
			}

			// Get status IDs for 'process' and 'correct'
			$stmt = $pdo->query("SELECT id, name FROM status");
			$statuses_map = [];
			while ($row = $stmt->fetch()) {
				$statuses_map[strtolower($row['name'])] = $row['id'];
			}

			$process_id = null;
			$correct_id = null;

			// Find process and correct status IDs (check various possible names)
			foreach ($statuses_map as $name => $status_id) {
				if (strpos($name, 'process') !== false || strpos($name, 'editing') !== false) {
					$process_id = $status_id;
				}
				if (strpos($name, 'correct') !== false) {
					$correct_id = $status_id;
				}
			}

			if (!$process_id || !$correct_id) {
				throw new Exception("Could not find 'process' or 'correct' status.");
			}

			$pdo->beginTransaction();

			// Add process history record
			$stmt = $pdo->prepare("INSERT INTO history (id_book, id_status) VALUES (?, ?)");
			$stmt->execute([$id, $process_id]);

			// Add correct history record
			$stmt->execute([$id, $correct_id]);

			$pdo->commit();

			log_action($_SESSION['user_id'], 'add_process_correct_history', $_SERVER['REMOTE_ADDR'], "Added process/correct history for book ID: $id");

			$success = "Process and correct history records added successfully.";
		} catch (Exception $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			$error = $e->getMessage();
			error_log("Add process/correct history error: " . $e->getMessage());
		}

		if ($is_ajax_save && $error !== '') {
			books_json(422, ['error' => $error]);
		}

		// Preusmjeri na GET, da osvježavanje ne doda iste zapise povijesti još jednom
		$_SESSION['flash_error'] = $error;
		$_SESSION['flash_success'] = $success;
		$query = $_SERVER['QUERY_STRING'] ?? '';
		books_done('books.php' . ($query !== '' ? '?' . $query : ''));
	}

	// DELETE BOOK
	elseif (isset($_POST['delete_book'])) {
		$id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

		if (!$id) {
			$error = "Invalid book ID.";
		} elseif ($bookService->deleteBook($id)) {
			log_action($_SESSION['user_id'], 'delete_book', $_SERVER['REMOTE_ADDR'], "Deleted book ID: $id");
			books_done('books.php?page=' . $page . '&sort_by=' . $sort_by . '&sort_order=' . $sort_order);
		} else {
			$error = "Failed to delete book.";
		}
	}

	if ($is_ajax_save) {
		books_json(422, ['error' => $error ?: 'Nothing was saved.']);
	}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>Books - Library System</title>
	<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
	<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
	<link rel="stylesheet" href="https://code.jquery.com/ui/1.12.1/themes/base/jquery-ui.css">
	<link rel="stylesheet" href="css/style.css">
	<style>
		.modal-wide {
			max-width: 800px;
		}
		.form-control-short {
			width: 100%;
		}
		.author-chip {
			display: inline-block;
			margin: 2px;
			background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
			color: white;
			padding: 6px 12px;
			border-radius: 20px;
			font-size: 0.875rem;
			font-weight: 500;
			box-shadow: 0 2px 4px rgba(0,0,0,0.1);
			transition: all 0.3s;
		}
		.author-chip:hover {
			transform: translateY(-2px);
			box-shadow: 0 4px 8px rgba(0,0,0,0.15);
		}
		.author-chip .chip-remove {
			margin-left: 8px;
			cursor: pointer;
			font-weight: bold;
			opacity: 0.8;
			transition: opacity 0.2s;
		}
		/* View popup (user razina): zaključana polja moraju ostati čitljiva */
		fieldset[disabled] .form-control { background-color: #fff; color: #212529; }
		fieldset[disabled] .form-check-input,
		fieldset[disabled] .form-check-input ~ .form-check-label { opacity: 1; }
		fieldset[disabled] label .text-danger { display: none; }
		fieldset[disabled] .chip-remove { display: none; }
		.author-chip .chip-role {
			margin-left: 8px;
			padding: 1px 4px;
			border: 0;
			border-radius: 6px;
			background: #fff;
			color: #212529;
			font-size: 0.8125rem;
		}
		fieldset[disabled] .chip-role { appearance: none; opacity: 1; }
		fieldset[disabled] .author-chips-container:empty::before { content: "No authors"; }
		.author-chip .chip-remove:hover {
			opacity: 1;
		}
		.author-chips-container {
			border: 2px dashed #ccc;
			padding: 10px;
			border-radius: 8px;
			min-height: 50px;
			margin-bottom: 10px;
			background: #f8f9fa;
			transition: border-color 0.3s;
		}
		.author-chips-container.has-chips {
			border-style: solid;
			border-color: #667eea;
			background: white;
		}
		.author-chips-container:empty::before {
			content: "No authors selected. Search and add authors below.";
			color: #6c757d;
			font-style: italic;
			font-size: 0.9rem;
		}
		#author-search, #add-author-search, #recent-authors, #add-recent-authors {
			width: 100%;
		}
		.author-search-row {
			margin-top: 0;
		}
		.author-search-row .col-md-7,
		.author-search-row .col-md-5 {
			display: flex;
			align-items: stretch;
		}
		.author-search-row .form-control {
			height: 38px;
		}
		.ui-autocomplete {
			position: absolute;
			z-index: 1060 !important;
			background: white;
			border: 1px solid #ddd;
			max-height: 200px;
			overflow-y: auto;
			width: auto !important;
			box-shadow: 0 4px 12px rgba(0,0,0,0.15);
			border-radius: 6px;
		}
		.ui-autocomplete .ui-menu-item {
			padding: 10px 15px;
			cursor: pointer;
			font-size: 0.9rem;
			color: #333;
			border-bottom: 1px solid #f0f0f0;
		}
		.ui-autocomplete .ui-menu-item:last-child {
			border-bottom: none;
		}
		.ui-autocomplete .ui-menu-item:hover,
		.ui-autocomplete .ui-state-active {
			background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
			color: white;
		}
		.table-actions {
			white-space: nowrap;
		}
	
			/* ===== Mobilni prikaz (samo telefon, < 768px). Desktop ostaje netaknut. ===== */
			@media (max-width: 767.98px) {
				table.mobile-cards thead { display: none; }
				table.mobile-cards,
				table.mobile-cards tbody,
				table.mobile-cards tr,
				table.mobile-cards td { display: block; width: 100%; }
				table.mobile-cards tr {
					margin-bottom: 0.85rem;
					border: 1px solid #dee2e6;
					border-radius: 0.6rem;
					padding: 0.6rem 0.85rem;
					background: #fff;
					box-shadow: 0 1px 3px rgba(0,0,0,0.06);
				}
				table.mobile-cards.table-striped > tbody > tr > td {
					--bs-table-accent-bg: transparent;
					background-color: transparent;
				}
				table.mobile-cards td {
					text-align: right;
					padding: 0.4rem 0;
					border: none;
					border-bottom: 1px solid #f1f1f1;
				}
				table.mobile-cards td:last-child { border-bottom: none; }
				table.mobile-cards td::before {
					content: attr(data-label);
					float: left;
					font-weight: 600;
					color: #6c757d;
					margin-right: 1rem;
					text-align: left;
				}
				table.mobile-cards td[data-label="Title"] {
					text-align: left;
					font-size: 1.1rem;
					border-bottom: 2px solid #e9ecef;
					padding-bottom: 0.5rem;
					margin-bottom: 0.25rem;
				}
				table.mobile-cards td[data-label="Title"]::before { content: ""; margin: 0; }
				table.mobile-cards td.table-actions { text-align: left; white-space: normal; }
				table.mobile-cards td.table-actions::before {
					content: "Actions";
					display: block;
					float: none;
					margin-bottom: 0.35rem;
				}
				table.mobile-cards td.table-actions .btn,
				table.mobile-cards td.table-actions form { margin: 0.15rem 0.3rem 0.15rem 0; }
				table.mobile-cards td.table-actions .btn { padding: 0.4rem 0.7rem; min-width: 2.75rem; min-height: 2.75rem; }
				table.mobile-cards td[colspan]::before { content: ""; margin: 0; }
			}
		</style>
</head>
<body>
	<?php include 'header.php'; ?>
	<div class="container mt-4" data-form-user="<?php echo (int)$_SESSION['user_id']; ?>">
		<h1><i class="bi bi-book"></i> Books</h1>
		
		<?php if ($error) { ?>
			<div class="alert alert-danger alert-dismissible fade show">
				<i class="bi bi-exclamation-triangle"></i>
				<?php echo htmlspecialchars($error); ?>
				<button type="button" class="btn-close" data-bs-dismiss="alert"></button>
			</div>
		<?php } ?>
		
		<?php if ($success) { ?>
			<div class="alert alert-success alert-dismissible fade show">
				<i class="bi bi-check-circle"></i>
				<?php echo htmlspecialchars($success); ?>
				<button type="button" class="btn-close" data-bs-dismiss="alert"></button>
			</div>
		<?php } ?>
		
		<!-- Search and Filter Form -->
		<form method="GET" class="mb-3">
			<div class="row g-3">
				<?php if (is_admin()) { ?>
				<div class="col-12 col-md-auto">
					<button type="button" class="btn btn-success w-100" data-bs-toggle="modal" data-bs-target="#addBookModal">
						<i class="bi bi-plus-circle"></i> Add Book
					</button>
				</div>
				<?php } ?>
				<div class="col-12 col-md">
					<input type="text" name="search_title" value="<?php echo htmlspecialchars($search_title); ?>" 
						   class="form-control" placeholder="Search by title">
				</div>
				<div class="col-12 col-md">
					<input type="text" name="search_author" value="<?php echo htmlspecialchars($search_author); ?>" 
						   class="form-control" placeholder="Search by author">
				</div>
				<div class="col-6 col-md-auto">
					<select name="filter_status" class="form-control">
						<option value="">All Statuses</option>
						<?php foreach ($statuses as $status) { ?>
							<option value="<?php echo $status['id']; ?>" <?php echo $filter_status == $status['id'] ? 'selected' : ''; ?>>
								<?php echo htmlspecialchars($status['name']); ?>
							</option>
						<?php } ?>
					</select>
				</div>
				<div class="col-6 col-md-auto">
					<select name="filter_invoice" class="form-control">
						<option value="">All Invoices</option>
						<option value="1" <?php echo $filter_invoice === '1' ? 'selected' : ''; ?>>Yes</option>
						<option value="0" <?php echo $filter_invoice === '0' ? 'selected' : ''; ?>>No</option>
					</select>
				</div>
				<div class="col-12 col-md-auto">
					<button type="submit" class="btn btn-primary w-100">
						<i class="bi bi-search"></i> Search
					</button>
				</div>
				<div class="col-12 col-md-auto">
					<a href="books.php" class="btn btn-secondary w-100">
						<i class="bi bi-x-circle"></i> Clear
					</a>
				</div>
				<div class="col-12 col-md-auto">
					<button type="button" class="btn btn-success w-100" id="exportCsvBtn">
						<i class="bi bi-file-earmark-spreadsheet"></i> CSV
					</button>
				</div>
			</div>
			<input type="hidden" name="page" value="1">
			<input type="hidden" name="sort_by" value="<?php echo htmlspecialchars($sort_by); ?>">
			<input type="hidden" name="sort_order" value="<?php echo htmlspecialchars($sort_order); ?>">
		</form>
		
		<?php if (!$tracking_available) { ?>
			<div class="alert alert-warning alert-keep">
				Author proofs are not available now, so reminders cannot be checked.<?php if ($show_reminders) { ?> <a href="books.php" class="alert-link">Show all books</a><?php } ?>
			</div>
		<?php } elseif ($show_reminders) { ?>
			<div class="alert alert-info alert-keep">
				Books whose author should be reminded: <?php echo count($books); ?>. <a href="books.php" class="alert-link">Show all books</a>
			</div>
		<?php } elseif ($due_ids) { ?>
			<p><a href="books.php?reminders=1" class="btn btn-sm btn-warning"><i class="bi bi-alarm"></i> Reminders to send: <?php echo count($due_ids); ?></a></p>
		<?php } ?>

		<!-- Pagination -->
		<nav aria-label="Page navigation" class="mb-3"<?php echo $show_reminders ? ' hidden' : ''; ?>>
			<ul class="pagination pagination-sm flex-wrap">
				<li class="page-item <?php if ($page <= 1) echo 'disabled'; ?>">
					<a class="page-link" href="?search_title=<?php echo urlencode($search_title); ?>&search_author=<?php echo urlencode($search_author); ?>&filter_status=<?php echo urlencode($filter_status); ?>&filter_invoice=<?php echo urlencode($filter_invoice); ?>&sort_by=<?php echo urlencode($sort_by); ?>&sort_order=<?php echo urlencode($sort_order); ?>&page=1">First</a>
				</li>
				<li class="page-item <?php if ($page <= 1) echo 'disabled'; ?>">
					<a class="page-link" href="?search_title=<?php echo urlencode($search_title); ?>&search_author=<?php echo urlencode($search_author); ?>&filter_status=<?php echo urlencode($filter_status); ?>&filter_invoice=<?php echo urlencode($filter_invoice); ?>&sort_by=<?php echo urlencode($sort_by); ?>&sort_order=<?php echo urlencode($sort_order); ?>&page=<?php echo $page - 1; ?>">Previous</a>
				</li>
				<?php for ($i = $start_page; $i <= $end_page; $i++) { ?>
					<li class="page-item <?php if ($i == $page) echo 'active'; ?>">
						<a class="page-link" href="?search_title=<?php echo urlencode($search_title); ?>&search_author=<?php echo urlencode($search_author); ?>&filter_status=<?php echo urlencode($filter_status); ?>&filter_invoice=<?php echo urlencode($filter_invoice); ?>&sort_by=<?php echo urlencode($sort_by); ?>&sort_order=<?php echo urlencode($sort_order); ?>&page=<?php echo $i; ?>"><?php echo $i; ?></a>
					</li>
				<?php } ?>
				<li class="page-item <?php if ($page >= $total_pages) echo 'disabled'; ?>">
					<a class="page-link" href="?search_title=<?php echo urlencode($search_title); ?>&search_author=<?php echo urlencode($search_author); ?>&filter_status=<?php echo urlencode($filter_status); ?>&filter_invoice=<?php echo urlencode($filter_invoice); ?>&sort_by=<?php echo urlencode($sort_by); ?>&sort_order=<?php echo urlencode($sort_order); ?>&page=<?php echo $page + 1; ?>">Next</a>
				</li>
				<li class="page-item <?php if ($page >= $total_pages) echo 'disabled'; ?>">
					<a class="page-link" href="?search_title=<?php echo urlencode($search_title); ?>&search_author=<?php echo urlencode($search_author); ?>&filter_status=<?php echo urlencode($filter_status); ?>&filter_invoice=<?php echo urlencode($filter_invoice); ?>&sort_by=<?php echo urlencode($sort_by); ?>&sort_order=<?php echo urlencode($sort_order); ?>&page=<?php echo $total_pages; ?>">Last</a>
				</li>
			</ul>
		</nav>
		
		<!-- Books Table -->
		<div class="table-responsive">
			<table class="table table-striped table-hover mobile-cards">
				<thead class="table-dark">
					<tr>
						<th style="width: 60px">
							<a class="text-white text-decoration-none" href="?search_title=<?php echo urlencode($search_title); ?>&search_author=<?php echo urlencode($search_author); ?>&filter_status=<?php echo urlencode($filter_status); ?>&filter_invoice=<?php echo urlencode($filter_invoice); ?>&sort_by=id&sort_order=<?php echo $sort_by === 'id' ? $next_sort_order_id : 'ASC'; ?>&page=1<?php echo $show_reminders ? '&reminders=1' : ''; ?>">
								ID <?php echo $sort_by === 'id' ? ($sort_order === 'ASC' ? '↑' : '↓') : ''; ?>
							</a>
						</th>
						<th>
							<a class="text-white text-decoration-none" href="?search_title=<?php echo urlencode($search_title); ?>&search_author=<?php echo urlencode($search_author); ?>&filter_status=<?php echo urlencode($filter_status); ?>&filter_invoice=<?php echo urlencode($filter_invoice); ?>&sort_by=title&sort_order=<?php echo $sort_by === 'title' ? $next_sort_order_title : 'ASC'; ?>&page=1<?php echo $show_reminders ? '&reminders=1' : ''; ?>">
								Title <?php echo $sort_by === 'title' ? ($sort_order === 'ASC' ? '↑' : '↓') : ''; ?>
							</a>
						</th>
						<th>Authors</th>
						<th style="width: 80px">Pages</th>
						<th style="width: 110px">Start</th>
						<th style="width: 110px">Finish</th>
						<th style="width: 100px">Status</th>
						<th style="width: 100px">Format</th>
						<th style="width: 80px">Invoice</th>
						<th style="width: 140px" class="table-actions">Actions</th>
					</tr>
				</thead>
				<tbody>
					<?php if (empty($books)) { ?>
						<tr>
							<td colspan="10" class="text-center text-muted">
								<i class="bi bi-inbox"></i> No books found
							</td>
						</tr>
					<?php } else { ?>
						<?php foreach ($books as $book) { ?>
						<tr>
							<td data-label="ID"><?php echo $book['id']; ?></td>
							<td data-label="Title"><strong><?php echo htmlspecialchars($book['title']); ?></strong></td>
							<td data-label="Authors">
								<small class="text-muted">
									<?php if (!empty($book['authors_list'])) { 
										$author_links = [];
										foreach ($book['authors_list'] as $author) {
											if ($author['email']) {
												// Create email body
												$email_subject = $book['title'];
												$email_body = "Dear Mr. " . $author['name'] . ",\n\n";
												$email_body .= "I have been hired by Archaeopress to prepare your forthcoming book '" . $book['title'] . "' for publication. I have posted a PDF file of the formatted book on Smash, and you will soon receive a notification from them with instructions on how to download the file.\n\n";
												$email_body .= "Please review the PDF to ensure everything is in order and kindly provide any corrections. If you feel that any images need to be enlarged or reduced in size please let me know. Also if you are not satisfied with the image quality, feel free to send me new scans, and I will make the necessary replacements.\n\n";
												$email_body .= "For any corrections, please add your comments directly in the PDF using Adobe Acrobat Reader.\n\n";
												$email_body .= "I would appreciate it if you could get back to me as soon as possible.\n\n";
												$email_body .= "Yours sincerely,\nDanko";
												
												// Replace + with space in both subject and body
												$mailto = "mailto:" . urlencode($author['email']) . 
													"?subject=" . str_replace('+', '%20', urlencode($email_subject)) . 
													"&body=" . str_replace('+', '%20', urlencode($email_body));
												$author_links[] = '<a href="' . $mailto . '" title="Email ' . htmlspecialchars($author['name']) . '">' . htmlspecialchars($author['name']) . '</a>';
											} else {
												$author_links[] = htmlspecialchars($author['name']);
											}
										}
										echo implode(', ', $author_links);
									} else {
										echo 'None';
									} ?>
								</small>
							</td>
							<td data-label="Pages"><?php echo ($book['pages'] ?? '') !== '' ? $book['pages'] : '-'; ?></td>
							<td data-label="Start"><?php echo $book['date_start'] ?: '-'; ?></td>
							<td data-label="Finish"><?php echo $book['date_finish'] ?: '-'; ?></td>
							<td data-label="Status">
								<?php echo htmlspecialchars($book['status_name'] ?? '-'); ?>
								<?php if ($round = $tracking[$book['id']] ?? null) {
									[$badge, $label] = match (true) {
										$round['due'] => ['bg-warning text-dark', 'Remind author'],
										$round['open'] => ['bg-info text-dark', 'With author'],
										default => ['bg-secondary', ['corrections' => 'Corrections in', 'approved' => 'Approved'][$round['outcome']] ?? 'Cancelled'],
									}; ?>
									<span class="badge <?php echo $badge; ?>">v<?php echo htmlspecialchars($round['version']); ?> <?php echo $label; ?></span>
								<?php } ?>
							</td>
							<td data-label="Format"><?php echo htmlspecialchars($book['format_shortname'] ?? '-'); ?></td>
							<td data-label="Invoice">
								<?php if ($book['invoice']) { ?>
									<span class="badge bg-success">Yes</span>
								<?php } else { ?>
									<span class="badge bg-secondary">No</span>
								<?php } ?>
							</td>
							<td class="table-actions">
								<button type="button" class="btn btn-sm btn-info" data-bs-toggle="modal" data-bs-target="#historyModal"
										data-book-id="<?php echo $book['id']; ?>"
										data-book-title="<?php echo htmlspecialchars($book['title']); ?>"
										title="View History" aria-label="View History">
									<i class="bi bi-clock-history"></i>
								</button>
								<button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#proofModal"
										data-book-id="<?php echo $book['id']; ?>"
										title="Author proofs" aria-label="Author proofs"<?php echo $tracking_available ? '' : ' disabled'; ?>>
									<i class="bi bi-send"></i>
								</button>
								<button type="button" class="btn btn-sm <?php echo is_admin() ? 'btn-primary' : 'btn-outline-primary'; ?>" data-bs-toggle="modal" data-bs-target="#editBookModal"
										data-id="<?php echo $book['id']; ?>"
										data-version="<?php echo $book['version']; ?>"
										data-title="<?php echo htmlspecialchars($book['title']); ?>"
										data-pages="<?php echo $book['pages']; ?>"
										data-date_start="<?php echo $book['date_start']; ?>"
										data-date_finish="<?php echo $book['date_finish']; ?>"
										data-id_status="<?php echo $book['id_status']; ?>"
										data-id_formating="<?php echo $book['id_formating']; ?>"
										data-invoice="<?php echo $book['invoice']; ?>"
										data-note="<?php echo htmlspecialchars($book['note']); ?>"
										data-authors='<?php echo htmlspecialchars(json_encode($book['authors_list'] ?? [], JSON_HEX_APOS | JSON_HEX_QUOT)); ?>'
										title="<?php echo is_admin() ? 'Edit' : 'View'; ?>" aria-label="<?php echo is_admin() ? 'Edit' : 'View'; ?>">
									<i class="bi <?php echo is_admin() ? 'bi-pencil' : 'bi-eye'; ?>"></i>
								</button>
								<?php if (is_admin()) { ?>
								<form method="POST" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete this book?');">
									<?php echo csrf_field(); ?>
									<input type="hidden" name="delete_book" value="1">
									<input type="hidden" name="id" value="<?php echo $book['id']; ?>">
									<button type="submit" class="btn btn-sm btn-danger" title="Delete" aria-label="Delete">
										<i class="bi bi-trash"></i>
									</button>
								</form>
								<?php } ?>
								<?php
								// Show "Add Process/Correct History" button only for books with status "correct"
								$status_name_lower = strtolower($book['status_name'] ?? '');
								if (is_admin() && strpos($status_name_lower, 'correct') !== false) {
								?>
								<form method="POST" style="display:inline;" onsubmit="return confirm('Add process and correct history records for this book?');">
									<?php echo csrf_field(); ?>
									<input type="hidden" name="add_process_correct_history" value="1">
									<input type="hidden" name="id" value="<?php echo $book['id']; ?>">
									<button type="submit" class="btn btn-sm btn-warning" title="Add Process &amp; Correct History" aria-label="Add Process &amp; Correct History">
										<i class="bi bi-plus-circle"></i>
									</button>
								</form>
								<?php } ?>
							</td>
						</tr>
						<?php } ?>
					<?php } ?>
				</tbody>
			</table>
		</div>
		
		<a href="index.php" class="btn btn-secondary">
			<i class="bi bi-arrow-left"></i> Back to Home
		</a>
	</div>

	<?php if (is_admin()) { ?>
	<!-- Add Book Modal -->
	<div class="modal fade" id="addBookModal" tabindex="-1">
		<div class="modal-dialog modal-wide modal-dialog-scrollable">
			<div class="modal-content">
				<div class="modal-header bg-success text-white">
					<h5 class="modal-title">
						<i class="bi bi-plus-circle"></i> Add New Book
					</h5>
					<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
				</div>
				<form method="POST" id="addBookForm">
					<?php echo csrf_field(); ?>
					<div class="modal-body">
						<input type="hidden" name="add_book" value="1">
						
						<div class="mb-3">
							<label class="form-label">Title <span class="text-danger">*</span></label>
							<input type="text" name="title" class="form-control" required maxlength="100">
						</div>
						
						<div class="row mb-3">
							<div class="col-md-4">
								<label class="form-label">Pages</label>
								<input type="number" name="pages" class="form-control" min="0" value="0">
							</div>
							<div class="col-md-4">
								<label class="form-label">Start Date</label>
								<input type="date" name="date_start" class="form-control" value="<?php echo date('Y-m-d'); ?>">
							</div>
							<div class="col-md-4">
								<label class="form-label">Finish Date</label>
								<input type="date" name="date_finish" class="form-control">
							</div>
						</div>

						<div class="row mb-3">
							<div class="col-md-4">
								<label class="form-label">Status</label>
								<select name="id_status" class="form-control">
									<option value="">Select Status</option>
									<?php foreach ($statuses as $status) {
										// Default to "received" status
										$selected = (strtolower($status['name']) === 'received') ? 'selected' : '';
									?>
										<option value="<?php echo $status['id']; ?>" <?php echo $selected; ?>><?php echo htmlspecialchars($status['name']); ?></option>
									<?php } ?>
								</select>
							</div>
							<div class="col-md-4">
								<label class="form-label">Format</label>
								<select name="id_formating" class="form-control">
									<option value="">Select Format</option>
									<?php foreach ($formatings as $format) {
										// Default to "A4" format
										$selected = (strtoupper($format['name']) === 'A4' || strtoupper($format['shortname']) === 'A4') ? 'selected' : '';
									?>
										<option value="<?php echo $format['id']; ?>" <?php echo $selected; ?>><?php echo htmlspecialchars($format['name']); ?></option>
									<?php } ?>
								</select>
							</div>
							<div class="col-md-4">
								<label class="form-label d-block">Invoice</label>
								<div class="form-check form-switch mt-2">
									<input type="checkbox" name="invoice" class="form-check-input" id="add-invoice" value="1">
									<label class="form-check-label" for="add-invoice">Has Invoice</label>
								</div>
							</div>
						</div>
						
						<div class="mb-3">
							<label class="form-label">
								<i class="bi bi-people"></i> Authors
							</label>
							<div id="add-author-chips" class="author-chips-container"></div>
							<div class="row author-search-row">
								<div class="col-md-7">
									<input type="text" id="add-author-search" class="form-control" placeholder="Search authors (min 3 chars)...">
								</div>
								<div class="col-md-5">
									<select id="add-recent-authors" class="form-control">
										<option value="">Recent authors...</option>
										<?php foreach ($recent_authors as $author) { ?>
											<option value="<?php echo $author['id']; ?>" data-name="<?php echo htmlspecialchars($author['name']); ?>">
												<?php echo htmlspecialchars($author['name']); ?>
											</option>
										<?php } ?>
									</select>
								</div>
							</div>
							<input type="hidden" name="selected-authors" id="add-selected-authors">
							<small class="form-text text-muted">
								<i class="bi bi-info-circle"></i> Search or select from recent authors to add them.
							</small>
						</div>
						
						<div class="mb-3">
							<label class="form-label">Note</label>
							<textarea name="note" class="form-control" rows="3" placeholder="Add any additional notes about this book..."></textarea>
						</div>
					</div>
					<div class="modal-footer">
						<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
							<i class="bi bi-x-circle"></i> Cancel
						</button>
						<button type="submit" class="btn btn-success">
							<i class="bi bi-save"></i> Add Book
						</button>
					</div>
				</form>
			</div>
		</div>
	</div>

	<?php } ?>

	<!-- Edit/View Book Modal -->
	<div class="modal fade" id="editBookModal" tabindex="-1">
		<div class="modal-dialog modal-wide modal-dialog-scrollable">
			<div class="modal-content">
				<div class="modal-header bg-primary text-white">
					<h5 class="modal-title">
						<?php if (is_admin()) { ?><i class="bi bi-pencil"></i> Edit Book<?php } else { ?><i class="bi bi-eye"></i> View Book<?php } ?>
					</h5>
					<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
				</div>
				<form method="POST" id="editBookForm">
					<?php if (is_admin()) { echo csrf_field(); } ?>
					<div class="modal-body">
						<fieldset<?php echo is_admin() ? '' : ' disabled'; ?>>
						<?php if (is_admin()) { ?><input type="hidden" name="edit_book" value="1"><?php } ?>
						<input type="hidden" name="id" id="edit-book-id">
						<input type="hidden" name="version" id="edit-book-version">
						
						<div class="mb-3">
							<label class="form-label">Title <span class="text-danger">*</span></label>
							<input type="text" name="title" id="edit-book-title" class="form-control" required maxlength="100">
						</div>
						
						<div class="row mb-3">
							<div class="col-md-4">
								<label class="form-label">Pages</label>
								<input type="number" name="pages" id="edit-book-pages" class="form-control" min="0"<?php echo is_admin() ? '' : ' placeholder="—"'; ?>>
							</div>
							<div class="col-md-4">
								<label class="form-label">Start Date</label>
								<input type="<?php echo is_admin() ? 'date' : 'text'; ?>" name="date_start" id="edit-book-date_start" class="form-control" placeholder="—">
							</div>
							<div class="col-md-4">
								<label class="form-label">Finish Date</label>
								<input type="<?php echo is_admin() ? 'date' : 'text'; ?>" name="date_finish" id="edit-book-date_finish" class="form-control" placeholder="—">
							</div>
						</div>
						
						<div class="row mb-3">
							<div class="col-md-4">
								<label class="form-label">Status</label>
								<select name="id_status" id="edit-book-id_status" class="form-control">
									<option value=""><?php echo is_admin() ? 'Select Status' : '—'; ?></option>
									<?php foreach ($statuses as $status) { ?>
										<option value="<?php echo $status['id']; ?>"><?php echo htmlspecialchars($status['name']); ?></option>
									<?php } ?>
								</select>
							</div>
							<div class="col-md-4">
								<label class="form-label">Format</label>
								<select name="id_formating" id="edit-book-id_formating" class="form-control">
									<option value=""><?php echo is_admin() ? 'Select Format' : '—'; ?></option>
									<?php foreach ($formatings as $format) { ?>
										<option value="<?php echo $format['id']; ?>"><?php echo htmlspecialchars($format['name']); ?></option>
									<?php } ?>
								</select>
							</div>
							<div class="col-md-4">
								<label class="form-label d-block">Invoice</label>
								<div class="form-check form-switch mt-2">
									<input type="checkbox" name="invoice" class="form-check-input" id="edit-book-invoice" value="1">
									<label class="form-check-label" for="edit-book-invoice">Has Invoice</label>
								</div>
							</div>
						</div>
						
						<div class="mb-3">
							<label class="form-label">
								<i class="bi bi-people"></i> Authors
							</label>
							<div id="author-chips" class="author-chips-container"></div>
							<?php if (is_admin()) { ?>
							<div class="row author-search-row">
								<div class="col-md-7">
									<input type="text" id="author-search" class="form-control" placeholder="Search authors (min 3 chars)...">
								</div>
								<div class="col-md-5">
									<select id="recent-authors" class="form-control">
										<option value="">Recent authors...</option>
										<?php foreach ($recent_authors as $author) { ?>
											<option value="<?php echo $author['id']; ?>" data-name="<?php echo htmlspecialchars($author['name']); ?>">
												<?php echo htmlspecialchars($author['name']); ?>
											</option>
										<?php } ?>
									</select>
								</div>
							</div>
							<small class="form-text text-muted">
								<i class="bi bi-info-circle"></i> Search or select from recent authors to add them.
							</small>
							<?php } ?>
							<input type="hidden" name="selected-authors" id="selected-authors">
						</div>
						
						<div class="mb-3">
							<label class="form-label">Note</label>
							<textarea name="note" id="edit-book-note" class="form-control" rows="3" placeholder="<?php echo is_admin() ? 'Add any additional notes about this book...' : '—'; ?>"></textarea>
						</div>
						</fieldset>
					</div>
					<div class="modal-footer">
						<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
							<i class="bi bi-x-circle"></i> <?php echo is_admin() ? 'Cancel' : 'Close'; ?>
						</button>
						<?php if (is_admin()) { ?>
						<button type="submit" class="btn btn-primary">
							<i class="bi bi-save"></i> Save Changes
						</button>
						<?php } ?>
					</div>
				</form>
			</div>
		</div>
	</div>

	<!-- Author proofs: filled by js/proof_tracking.js -->
	<div class="modal fade" id="proofModal" tabindex="-1" aria-labelledby="proof-modal-title" data-admin="<?php echo is_admin() ? '1' : '0'; ?>">
		<div class="modal-dialog modal-lg modal-dialog-scrollable">
			<div class="modal-content">
				<div class="modal-header bg-success text-white">
					<h5 class="modal-title" id="proof-modal-title"><i class="bi bi-send"></i> Author proofs</h5>
					<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
				</div>
				<div class="modal-body"></div>
				<div class="modal-footer">
					<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
				</div>
			</div>
		</div>
	</div>

	<!-- History Modal -->
	<div class="modal fade" id="historyModal" tabindex="-1">
		<div class="modal-dialog modal-lg">
			<div class="modal-content">
				<div class="modal-header bg-info text-white">
					<h5 class="modal-title">
						<i class="bi bi-clock-history"></i> Book History
					</h5>
					<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
				</div>
				<div class="modal-body">
					<h6 id="history-book-title" class="mb-3"></h6>
					<div id="history-content">
						<div class="text-center">
							<div class="spinner-border" role="status">
								<span class="visually-hidden">Loading...</span>
							</div>
						</div>
					</div>
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
				</div>
			</div>
		</div>
	</div>

	<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
	<script src="https://code.jquery.com/ui/1.12.1/jquery-ui.min.js"></script>
	<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
	<script src="js/book_forms.js?v=<?php echo filemtime(__DIR__ . '/js/book_forms.js'); ?>"></script>
	<script src="js/proof_tracking.js?v=<?php echo filemtime(__DIR__ . '/js/proof_tracking.js'); ?>"></script>
	<script>
	$(document).ready(function() {
		// Auto-dismiss alerts
		setTimeout(function() {
			$('.alert').not('.alert-keep').fadeOut('slow');
		}, 5000);
		
		const authorRoles = <?php echo json_encode($author_roles ?? [], JSON_HEX_TAG | JSON_FORCE_OBJECT); ?>;
		const DEFAULT_ROLE = 1; // author

		/**
		 * Add author chip to container
		 */
		function addAuthorChip(modalPrefix, authorId, authorName, roleId = DEFAULT_ROLE) {
			// Validate inputs
			if (!authorId || !authorName || !Number.isInteger(parseInt(authorId))) {
				console.error(`Invalid author data: ID=${authorId}, Name=${authorName}`);
				return false;
			}
			
			// Check if already added
			if ($(`#${modalPrefix}author-chips .author-chip[data-author-id="${authorId}"]`).length) {
				console.log(`Author ${authorId} already added, ignoring.`);
				return false;
			}
			
			const role = $('<select class="chip-role"></select>').attr('aria-label', 'Role of ' + authorName)
				.append(Object.entries(authorRoles).map(([id, name]) => new Option(name, id)))
				.val(roleId);

			// Create chip
			const chip = $('<span class="author-chip"></span>').attr('data-author-id', authorId)
				.append('<i class="bi bi-person-fill"></i> ')
				.append(document.createTextNode(authorName + ' '))
				.append(role)
				.append($('<span class="chip-remove">&times;</span>').attr('data-author-id', authorId));
			
			$(`#${modalPrefix}author-chips`).append(chip);
			$(`#${modalPrefix}author-chips`).addClass('has-chips');
			console.log(`Added chip: ID=${authorId}, Name=${authorName}`);
			
			updateHiddenAuthors(modalPrefix);
			return true;
		}

		/**
		 * Update hidden input with "author ID:role ID,…"
		 */
		function updateHiddenAuthors(modalPrefix) {
			const authorIds = $(`#${modalPrefix}author-chips .author-chip`)
				.map(function() {
					return $(this).data('author-id') + ':' + $(this).find('.chip-role').val();
				})
				.get()
				.join(',');
			
			$(`#${modalPrefix}selected-authors`).val(authorIds);
			console.log(`Updated ${modalPrefix}selected-authors: ${authorIds}`);
			
			// Update container styling
			if (authorIds) {
				$(`#${modalPrefix}author-chips`).addClass('has-chips');
			} else {
				$(`#${modalPrefix}author-chips`).removeClass('has-chips');
			}
			
			return authorIds;
		}

		/**
		 * Clear all author chips
		 */
		function clearAuthorChips(modalPrefix) {
			$(`#${modalPrefix}author-chips`).empty().removeClass('has-chips');
			$(`#${modalPrefix}selected-authors`).val('');
			$(`#${modalPrefix}author-search`).val('');
			console.log(`Cleared ${modalPrefix} author chips`);
		}

		/**
		 * Initialize autocomplete for author search
		 */
		function initAutocomplete(modalPrefix) {
			const searchField = $(`#${modalPrefix}author-search`);

			// Destroy existing autocomplete if it exists
			if (searchField.hasClass('ui-autocomplete-input')) {
				searchField.autocomplete('destroy');
				console.log(`Destroyed existing autocomplete for ${modalPrefix}author-search`);
			}

			searchField.autocomplete({
				source: function(request, response) {
					console.log(`Autocomplete search: term=${request.term}`);

					if (request.term.length < 3) {
						response([]);
						return;
					}

					$.ajax({
						url: 'books.php?autocomplete=1',
						dataType: 'json',
						data: { q: request.term },
						success: function(data) {
							console.log('Autocomplete response:', data);
							response(data.map(item => ({
								label: item.label,
								value: item.id
							})));
						},
						error: function(xhr, status, error) {
							console.error(`Autocomplete AJAX error: ${status}, ${error}`);
							const form = searchField.closest('form')[0];
							if (xhr.status === 401) {
								showBookFormMessage(form, 'Your session has expired. What you typed is still here.', true);
							} else {
								showBookFormMessage(form, 'Author search failed. Please try again.', false);
							}
							response([]);
						}
					});
				},
				minLength: 3,
				select: function(event, ui) {
					console.log(`Selected author: ID=${ui.item.value}, Label=${ui.item.label}`);

					if (addAuthorChip(modalPrefix, ui.item.value, ui.item.label)) {
						$(this).val('');
					}

					return false;
				},
				open: function() {
					$('.ui-autocomplete').css('z-index', 1060);
					console.log('Autocomplete dropdown opened');
				},
				position: {
					my: "left top",
					at: "left bottom",
					collision: "none"
				}
			});

			console.log(`Initialized autocomplete for ${modalPrefix}author-search`);
		}

		// Initialize autocomplete for both modals
		initAutocomplete('');      // Edit modal
		initAutocomplete('add-');  // Add modal

		/**
		 * Handle recent authors dropdown selection - Edit modal
		 */
		$('#recent-authors').on('change', function() {
			const selectedOption = $(this).find('option:selected');
			const authorId = selectedOption.val();
			const authorName = selectedOption.data('name');

			if (authorId && authorName) {
				console.log(`Recent author selected (Edit): ID=${authorId}, Name=${authorName}`);
				addAuthorChip('', authorId, authorName);
				$(this).val(''); // Reset dropdown
			}
		});

		/**
		 * Handle recent authors dropdown selection - Add modal
		 */
		$('#add-recent-authors').on('change', function() {
			const selectedOption = $(this).find('option:selected');
			const authorId = selectedOption.val();
			const authorName = selectedOption.data('name');

			if (authorId && authorName) {
				console.log(`Recent author selected (Add): ID=${authorId}, Name=${authorName}`);
				addAuthorChip('add-', authorId, authorName);
				$(this).val(''); // Reset dropdown
			}
		});

		/**
		 * Remove author chip on click
		 */
		$(document).on('click', '.chip-remove', function() {
			const authorId = $(this).data('author-id');
			const modalPrefix = $(this).closest('.modal').find('input[name="add_book"]').length ? 'add-' : '';

			console.log(`Removing author chip: ${authorId}`);
			// At once: a Save right after the click must not still include this person
			$(this).parent('.author-chip').remove();
			updateHiddenAuthors(modalPrefix);
		});

		$(document).on('change', '.chip-role', function() {
			updateHiddenAuthors($(this).closest('.author-chips-container').attr('id') === 'add-author-chips' ? 'add-' : '');
		});

		/**
		 * Handle History Modal
		 */
		$('#historyModal').on('show.bs.modal', function(event) {
			const button = $(event.relatedTarget);
			const bookId = button.data('book-id');
			const bookTitle = button.data('book-title');
			
			$('#history-book-title').text(bookTitle);
			$('#history-content').html('<div class="text-center"><div class="spinner-border" role="status"></div></div>');
			
			// Fetch history via AJAX
			$.ajax({
				url: 'get_book_history.php',
				type: 'GET',
				data: { book_id: bookId },
				dataType: 'json',
				success: function(response) {
					if (response.success && response.history.length > 0) {
						const rows = $('<tbody></tbody>');
						response.history.forEach(function(item) {
							rows.append($('<tr></tr>')
								.append($('<td></td>').text(item.inserted))
								.append($('<td></td>').append($('<span class="badge bg-primary"></span>').text(item.status_name))));
						});
						const table = $('<table class="table table-striped"><thead><tr><th>Date</th><th>Status</th></tr></thead></table>').append(rows);
						$('#history-content').empty().append($('<div class="table-responsive"></div>').append(table));
					} else {
						$('#history-content').html('<div class="alert alert-info">No history found for this book.</div>');
					}
				},
				error: function(xhr) {
					if (xhr.status === 401) {
						$('#history-book-title').text('');
						const loginUrl = 'login.php?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
						$('#history-content').empty().append(
							$('<div class="alert alert-warning alert-keep">Your session has expired. </div>')
								.append($('<a class="alert-link">Please log in again</a>').attr('href', loginUrl)));
						return;
					}
					$('#history-content').html('<div class="alert alert-danger">Error loading history.</div>');
				}
			});
		});

		/**
		 * Handle Edit Book Modal
		 */
		$('#editBookModal').on('show.bs.modal', function(event) {
			const button = $(event.relatedTarget);
			const modal = $(this);
			
			// Populate form fields
			modal.find('#edit-book-id').val(button.data('id'));
			modal.find('#edit-book-version').val(button.attr('data-version'));
			modal.find('#edit-book-title').val(button.data('title'));
			modal.find('#edit-book-pages').val(button.data('pages'));
			modal.find('#edit-book-date_start').val(button.data('date_start'));
			modal.find('#edit-book-date_finish').val(button.data('date_finish'));
			modal.find('#edit-book-id_status').val(button.data('id_status'));
			modal.find('#edit-book-id_formating').val(button.data('id_formating'));
			modal.find('#edit-book-invoice').prop('checked', button.data('invoice') == 1);
			modal.find('#edit-book-note').val(button.data('note'));
			
			// Clear existing author chips
			clearAuthorChips('');
			
			// Load authors
			const authorsData = button.data('authors');
			console.log('Loading authors for edit:', authorsData);
			
			if (authorsData && Array.isArray(authorsData)) {
				authorsData.forEach(function(author) {
					if (author.id && author.name) {
						addAuthorChip('', author.id, author.name, author.id_tip);
					} else {
						console.warn(`Invalid author data: ID=${author.id}, Name=${author.name}`);
					}
				});
			} else {
				console.warn('No authors or invalid authors data:', authorsData);
			}
			
			// Re-initialize autocomplete
			initAutocomplete('');

			// Reset recent authors dropdown
			$('#recent-authors').val('');

			console.log('Edit modal loaded, current authors:', $('#selected-authors').val());
		});

		/**
		 * Handle Add Book Modal
		 */
		$('#addBookModal').on('show.bs.modal', function() {
			// Clear form
			$('#addBookForm')[0].reset();
			clearAuthorChips('add-');

			// Re-initialize autocomplete
			initAutocomplete('add-');

			// Reset recent authors dropdown
			$('#add-recent-authors').val('');
			
			console.log('Add book modal opened');
		});

		/**
		 * Form submission logging
		 */
		$('#editBookForm').on('submit', function() {
			const authorIds = $('#selected-authors').val();
			console.log('Submitting edit form, selected-authors:', authorIds || 'none');
		});

		$('#addBookForm').on('submit', function(e) {
			const authorIds = $('#add-selected-authors').val();
			console.log('Submitting add form, selected-authors:', authorIds || 'none');
			
			if (!authorIds) {
				console.warn('No authors selected for submission');
			}
		});
		
		// Check if we should open add modal (from hash)
		if (window.location.hash === '#openAddModal' && document.getElementById('addBookModal')) {
			console.log('Hash detected, opening Add Book modal');
			var addModal = new bootstrap.Modal(document.getElementById('addBookModal'));
			addModal.show();
			// Remove hash from URL after modal opens
			setTimeout(function() {
				history.replaceState(null, null, window.location.pathname + window.location.search);
			}, 100);
		}
		
		/**
		 * CSV Export
		 */
		$('#exportCsvBtn').on('click', function() {
			// Get current filter values
			var searchTitle = $('input[name="search_title"]').val();
			var searchAuthor = $('input[name="search_author"]').val();
			var filterStatus = $('select[name="filter_status"]').val();
			var filterInvoice = $('select[name="filter_invoice"]').val();
			
			// Build URL with current filters
			var exportUrl = 'export_books_csv.php?';
			var params = [];
			
			if (searchTitle) params.push('search_title=' + encodeURIComponent(searchTitle));
			if (searchAuthor) params.push('search_author=' + encodeURIComponent(searchAuthor));
			if (filterStatus) params.push('filter_status=' + encodeURIComponent(filterStatus));
			if (filterInvoice !== '') params.push('filter_invoice=' + encodeURIComponent(filterInvoice));
			
			if (<?php echo $show_reminders ? 'true' : 'false'; ?>) params.push('reminders=1');

			exportUrl += params.join('&');
			
			console.log('Exporting CSV with URL:', exportUrl);
			
			// Trigger download
			window.location.href = exportUrl;
		});
	});
	</script>
<?php include 'footer.php'; ?>	
</body>
</html>