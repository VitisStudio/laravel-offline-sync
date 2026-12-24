<?php

// A fake server for `php -S`. It answers the seeding routes and serves the protocol example named by
// STUB_PULL_EXAMPLE (default `pull-response.no-changes`) to every pull, whatever the cursor.

$example = basename(getenv('STUB_PULL_EXAMPLE') ?: 'pull-response.no-changes');
$route = $_SERVER['REQUEST_METHOD'].' '.parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

switch ($route) {
	case 'POST /_sync-test/reset':
		http_response_code(204);
		break;

	case 'POST /_sync-test/seed':
		$users = [];
		foreach (json_decode(file_get_contents('php://input'), true)['users'] as $user) {
			$users[$user['key']] = ['id' => $user['key'], 'token' => "stub-{$user['key']}"];
		}
		header('Content-Type: application/json');
		echo json_encode(['users' => (object) $users, 'version' => 0]);
		break;

	case 'GET /sync/pull':
		header('Content-Type: application/json');
		readfile(dirname(__DIR__, 2)."/protocol/examples/{$example}.json");
		break;

	default:
		http_response_code(404);
		header('Content-Type: application/json');
		echo '{"message":"Not found."}';
}
