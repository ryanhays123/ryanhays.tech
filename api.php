<?php

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$private = dirname(__DIR__, 2) . '/ryan-private';

ini_set('error_log', $private . '/php-errors.log');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply($body, $status = 200) {
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail($message, $status = 400) {
    reply(['error' => $message], $status);
}

if (!is_readable($private . '/config.php')) {
    fail('Hosting setup incomplete. Check the private folder.', 503);
}

$config = require $private . '/config.php';

if (
    empty($config['username']) ||
    strlen($config['password'] ?? '') < 16 ||
    $config['password'] === 'CHANGE_TO_A_NEW_LONG_PASSWORD'
) {
    fail('Configure your administrator password.', 503);
}

$path = $private . '/portfolio.json';
$action = $_GET['action'] ?? 'read';

function currentPortfolio($path) {
    if (is_file($path)) {
        $raw = file_get_contents($path);
    } else {
        $html = file_get_contents(__DIR__ . '/index.html');

        if (!preg_match(
            '~<script id="site-data" type="application/json">(.*?)</script>~s',
            $html,
            $matches
        )) {
            fail('Original portfolio data could not be located.', 500);
        }

        $raw = trim($matches[1]);
    }

    $data = json_decode($raw, true);

    if (!is_array($data)) {
        fail('Invalid portfolio data.', 500);
    }

    return [
        'data' => $data,
        'revision' => hash('sha256', $raw)
    ];
}

if ($action === 'read' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $result = currentPortfolio($path);

    if (
        isset($_GET['revision']) &&
        is_string($_GET['revision']) &&
        hash_equals($result['revision'], $_GET['revision'])
    ) {
        reply(['revision' => $result['revision']]);
    }

    reply($result);
}

if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    fail('Please use the HTTPS website address.', 403);
}

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

session_name('RYANPORTFOLIO');

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Strict'
]);

session_start();

$authenticated =
    !empty($_SESSION['admin']) &&
    ($_SESSION['expires'] ?? 0) > time();

if ($action === 'session' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    reply([
        'authenticated' => $authenticated,
        'csrf' => $authenticated ? $_SESSION['csrf'] : ''
    ]);
}

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' ||
    strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0
) {
    fail('JSON POST required.', 405);
}

$limit = 20 * 1024 * 1024;

if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
    fail('Portfolio exceeds the 20 MB limit.', 413);
}

$raw = file_get_contents('php://input', false, null, 0, $limit + 1);

if (strlen($raw) > $limit) {
    fail('Portfolio is too large.', 413);
}

$body = json_decode($raw, true);

if (!is_array($body)) {
    fail('Invalid JSON.');
}

if ($action === 'login') {

    $lock = fopen($private . '/login-rate.json', 'c+');

    if (!$lock || !flock($lock, LOCK_EX)) {
        fail('Login temporarily unavailable.', 503);
    }

    $state = json_decode(stream_get_contents($lock), true)
        ?: ['count' => 0, 'until' => 0];

    if ($state['until'] <= time()) {
        $state = ['count' => 0, 'until' => time() + 300];
    }

    if ($state['count'] >= 10) {
        fclose($lock);
        fail('Too many attempts. Try again in five minutes.', 429);
    }

    $valid =
        is_string($body['username'] ?? null) &&
        is_string($body['password'] ?? null) &&
        hash_equals($config['username'], $body['username']) &&
        hash_equals($config['password'], $body['password']);

    if ($valid) {
        $state = ['count' => 0, 'until' => 0];
    } else {
        $state['count']++;
    }

    rewind($lock);
    ftruncate($lock, 0);
    fwrite($lock, json_encode($state));
    fflush($lock);
    fclose($lock);

    if (!$valid) {
        fail('Incorrect username or password.', 401);
    }

    session_regenerate_id(true);

    $_SESSION = [
        'admin' => true,
        'csrf' => bin2hex(random_bytes(32)),
        'expires' => time() + 28800
    ];

    reply(array_merge(
        currentPortfolio($path),
        ['csrf' => $_SESSION['csrf']]
    ));
}

if (
    !$authenticated ||
    !hash_equals(
        $_SESSION['csrf'],
        $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''
    )
) {
    fail('Please sign in again.', 403);
}

if ($action === 'logout') {
    $_SESSION = [];
    session_destroy();

    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    reply(['ok' => true]);
}

if ($action !== 'publish') {
    fail('Unknown action.', 404);
}

$data = $body['data'] ?? null;

if (!is_array($data)) {
    fail('Invalid portfolio.');
}

foreach (['name', 'tagline', 'about', 'email', 'contactNote'] as $key) {
    if (!is_string($data[$key] ?? null)) {
        fail('Invalid text field.');
    }
}

foreach (['skills', 'shows', 'pages'] as $key) {
    if (
        !isset($data[$key]) ||
        !is_array($data[$key]) ||
        array_values($data[$key]) !== $data[$key]
    ) {
        fail('Invalid portfolio list.');
    }
}

foreach ($data['skills'] as $group) {
    if (
        !is_array($group) ||
        !is_string($group['title'] ?? null) ||
        !is_string($group['items'] ?? null)
    ) {
        fail('Invalid skill group.');
    }
}

foreach (['shows', 'pages'] as $kind) {
    foreach ($data[$kind] as $item) {

        if (!is_array($item)) {
            fail('Invalid portfolio entry.');
        }

        $fields = $kind === 'shows'
            ? ['id', 'title', 'venue', 'year', 'role', 'category',
               'description', 'responsibilities']
            : ['id', 'title', 'body'];

        foreach ($fields as $key) {
            if (!is_string($item[$key] ?? null)) {
                fail('Invalid entry field.');
            }
        }

        $images = $item['images']
            ?? (isset($item['image']) ? [$item['image']] : []);

        if (!is_array($images)) {
            fail('Invalid image list.');
        }

        foreach ($images as $image) {
            if (
                !is_string($image) ||
                !preg_match(
                    '~^data:image/(jpeg|png|webp|gif);base64,[A-Za-z0-9+/=]+$~D',
                    $image
                )
            ) {
                fail('Invalid image format.');
            }
        }
    }
}

$encoded = json_encode(
    $data,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);

if ($encoded === false) {
    fail('Unable to encode portfolio.');
}

$lock = fopen($private . '/publish.lock', 'c');

if (!$lock || !flock($lock, LOCK_EX)) {
    fail('Storage temporarily unavailable.', 503);
}

$current = currentPortfolio($path);

if (
    !is_string($body['revision'] ?? null) ||
    !hash_equals($current['revision'], $body['revision'])
) {
    fail(
        'A newer version exists. Copy any unsaved edits, then discard and reload.',
        409
    );
}

$temp = tempnam($private, 'portfolio-');

if (!$temp) {
    fail('Unable to create storage file.', 500);
}

if (
    file_put_contents($temp, $encoded) !== strlen($encoded) ||
    !rename($temp, $path)
) {
    @unlink($temp);
    fail('Unable to save. Check HostGator permissions.', 500);
}

chmod($path, 0600);

flock($lock, LOCK_UN);
fclose($lock);

reply([
    'success' => true,
    'revision' => hash('sha256', $encoded)
]);
