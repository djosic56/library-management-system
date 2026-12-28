<?php
// proof_api.php - tracking of the PDF versions sent to authors (js/proof_tracking.js)
// GET ?book_id=N returns the state; POST records one action and returns the new state.
require_once 'bootstrap.php';
require_once 'functions.php';

use App\Exceptions\ProofTrackingException;

function proof_json(int $code, array $body): never
{
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($body, JSON_UNESCAPED_UNICODE);
	exit;
}

// No redirect to login: the popup must stay open so that nothing typed is lost
if (!isset($_SESSION['user_id'])) {
	proof_json(401, ['error' => 'Your session has expired - please log in again']);
}

$is_post = $_SERVER['REQUEST_METHOD'] === 'POST';
if (!$is_post && $_SERVER['REQUEST_METHOD'] !== 'GET') {
	proof_json(405, ['error' => 'Method not allowed']);
}
$book_id = filter_input($is_post ? INPUT_POST : INPUT_GET, 'book_id', FILTER_VALIDATE_INT);
if (!$book_id) {
	proof_json(422, ['error' => 'Invalid book ID']);
}

try {
	$tracking = getProofTrackingService();
	if ($is_post) {
		if (!validate_csrf_token((string)($_POST['csrf_token'] ?? ''))) {
			proof_json(403, ['error' => 'Security token expired. Nothing was saved, please try again.']);
		}
		if ((int)($_POST['form_user'] ?? 0) !== (int)$_SESSION['user_id']) {
			proof_json(409, ['error' => 'You are now logged in as another user. Nothing was saved.']);
		}
		if (!is_admin()) {
			proof_json(403, ['error' => 'Access denied']);
		}
		$data = array_filter($_POST, 'is_string');
		$tracking->apply($book_id, $data['action'] ?? '', $data, (int)($data['token'] ?? -1), $data['operation_id'] ?? '', (int)$_SESSION['user_id']);
	}
	$state = $tracking->state($book_id);
	proof_json($state ? 200 : 404, $state ?? ['error' => 'This book no longer exists.']);
} catch (ProofTrackingException $e) {
	proof_json($e->getCode(), ['error' => $e->getMessage()] + ($e->getCode() === 409 ? ['state' => $tracking->state($book_id)] : []));
} catch (Throwable $e) {
	error_log('Proof tracking error: ' . $e->getMessage());
	proof_json(500, ['error' => 'Server error. Please check whether the change was saved.']);
}
