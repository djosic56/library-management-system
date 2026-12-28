<?php
// export_books_csv.php - Export filtered books to CSV
require_once 'bootstrap.php';
require_once 'functions.php';
require_login();

// Get filter parameters
$search_title = trim($_GET['search_title'] ?? '');
$search_author = trim($_GET['search_author'] ?? '');
$filter_status = trim($_GET['filter_status'] ?? '');
$filter_invoice = trim($_GET['filter_invoice'] ?? '');

try {
	// Same filters as books.php, without pagination
	$books = getBookService()->getBooksForExport(
		$search_title,
		$search_author,
		$filter_status !== '' ? (int)$filter_status : null,
		$filter_invoice !== '' ? (int)$filter_invoice : null
	);
	if (($_GET['reminders'] ?? '') === '1') {
		$due_ids = getProofTrackingService()->dueBookIds();
		$books = array_filter($books, fn($book) => in_array($book['id'], $due_ids));
	}
	
	// Generate filename with timestamp
	$filename = 'books_export_' . date('Y-m-d_H-i-s') . '.csv';
	
	// Set headers for CSV download
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="' . $filename . '"');
	header('Pragma: no-cache');
	header('Expires: 0');
	
	// Create file pointer connected to output stream
	$output = fopen('php://output', 'w');
	
	// Add BOM for proper UTF-8 handling in Excel
	fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
	
	// Output column headers
	fputcsv($output, [
		'ID',
		'Title',
		'Authors',
		'Pages',
		'Start Date',
		'Finish Date',
		'Status',
		'Format',
		'Invoice',
		'Note',
		'Date Added',
		'Last Modified'
	]);
	
	// Output data rows
	foreach ($books as $book) {
		fputcsv($output, [
			$book['id'],
			$book['title'],
			$book['authors'] ?? '',
			$book['pages'] ?? '',
			$book['date_start'] ?? '',
			$book['date_finish'] ?? '',
			$book['status_name'] ?? '',
			$book['format_shortname'] ?? '',
			$book['invoice'] ? 'Yes' : 'No',
			$book['note'] ?? '',
			$book['inserted'] ?? '',
			$book['changed'] ?? ''
		]);
	}
	
	fclose($output);
	
	// Log export action
	$filter_desc = [];
	if ($search_title) $filter_desc[] = "title:$search_title";
	if ($search_author) $filter_desc[] = "author:$search_author";
	if ($filter_status !== '') $filter_desc[] = "status:$filter_status";
	if ($filter_invoice !== '') $filter_desc[] = "invoice:$filter_invoice";
	
	$details = count($books) . ' books exported';
	if (!empty($filter_desc)) {
		$details .= ' (filters: ' . implode(', ', $filter_desc) . ')';
	}
	
	log_action($_SESSION['user_id'], 'export_csv', $_SERVER['REMOTE_ADDR'], $details);
	
	exit;
	
} catch (PDOException $e) {
	error_log("CSV Export error: " . $e->getMessage());
	die("Error exporting data. Please try again.");
}
?>