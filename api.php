
<?php

/* ==========================================
   RYANHAYS.TECH
   HostGator Portfolio Backend
   ========================================== */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/* PRIVATE STORAGE LOCATION */

$private = '/home1/dchays/ryan-private';

if (is_dir($private) && is_writable($private)) {
    ini_set('error_log', $private . '/php-errors.log');
}

/* RESPONSE HEADERS */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

/* RESPONSE FUNCTIONS */

function reply($body, $status = 200) {
    http_response_code($status);

    echo json_encode(
        $body,
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function fail($message, $status = 400) {
    reply(['error' => $message], $status);
}

/* ERROR HANDLING */

set_exception_handler(function ($error) {

    error_log($error->getMessage());

    fail(
        'Server error. Check the private PHP error log.',
        500
    );
});

register_shutdown_function(function () {

    $error = error_get_last();

    if ($error && in_array($error['type'], [
        E_ERROR,
        E_PARSE,
        E_CORE_ERROR,
        E_COMPILE_ERROR
    ])) {

        error_log($error['message']);

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }

        echo json_encode([
            'error' => 'PHP fatal error. Check php-errors.log.'
        ]);
    }
});

/* CHECK PHP VERSION */

if (version_compare(PHP_VERSION, '7.3.0', '<')) {
    fail('PHP 7.3 or newer is required.', 503);
}

/* CHECK PRIVATE STORAGE */

if (!is_dir($private)) {
    fail('Private storage folder does not exist.', 503);
}

if (!is_writable($private)) {
    fail('Private storage folder is not writable.', 503);
}

if (!is_file($private . '/config.php')) {
    fail('Private config.php file does not exist.', 503);
}

if (!is_readable($private . '/config.php')) {
    fail('Private config.php file is not readable.', 503);
}

/* LOAD PRIVATE ADMIN CREDENTIALS */

$config = require $private . '/config.php';

if (!is_array($config)) {
    fail('Invalid config.php configuration.', 503);
}

if (
    !isset($config['username']) ||
    !isset($config['password']) ||
    !is_string($config['username']) ||
    !is_string($config['password']) ||
    empty($config['username'])
) {
    fail('Missing administrator credentials.', 503);
}

if (
    strlen($config['password']) < 16 ||
    $config['password'] === 'CHANGE_TO_A_NEW_LONG_PASSWORD' ||
    $config['password'] === 'YOUR_NEW_ADMIN_PASSWORD'
) {
    fail('Configure a new administrator password.', 503);
}

/* STORAGE SETTINGS */

$path = $private . '/portfolio.json';

$action = $_GET['action'] ?? 'read';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* LOAD CURRENT PORTFOLIO */

function currentPortfolio($path) {

    if (is_file($path)) {

        $raw = file_get_contents($path);

        if ($raw === false) {
            fail('Unable to read saved portfolio.', 500);
        }

    } else {

        $htmlPath = __DIR__ . '/index.html';

        if (!is_readable($htmlPath)) {
            fail('index.html could not be located.', 500);
        }

        $html = file_get_contents($htmlPath);

        if ($html === false) {
            fail('Unable to read index.html.', 500);
        }

        if (!preg_match(
            '~<script\s+id="site-data"\s+type="application/json"\s*>(.*?)</script>~s',
            $html,
            $matches
        )) {
            fail(
                'The site-data JSON section is missing from index.html.',
                500
            );
        }

        $raw = trim($matches[1]);
    }

    $data = json_decode($raw, true);

    if (!is_array($data)) {
        fail(
            'Invalid portfolio JSON: ' . json_last_error_msg(),
            500
        );
    }

    return [
        'data' => $data,
        'revision' => hash('sha256', $raw)
    ];
}

/* PUBLIC WEBSITE DATA */

if ($action === 'read' && $method === 'GET') {

    $result = currentPortfolio($path);

    if (
        isset($_GET['revision']) &&
        is_string($_GET['revision']) &&
        hash_equals(
            $result['revision'],
            $_GET['revision']
        )
    ) {
        reply([
            'revision' => $result['revision']
        ]);
    }

    reply($result);
}

/* REQUIRE HTTPS FOR ADMIN OPERATIONS */

if (
    empty($_SERVER['HTTPS']) ||
    $_SERVER['HTTPS'] === 'off'
) {
    fail('Please access the website using HTTPS.', 403);
}

/* SESSION CONFIGURATION */

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');

session_name('RYANPORTFOLIO');

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Strict'
]);

/* PRIVATE SESSION STORAGE */

$sessionFolder = $private . '/sessions';

if (!is_dir($sessionFolder)) {

    if (!mkdir($sessionFolder, 0700) && !is_dir($sessionFolder)) {
        fail('Unable to create session storage.', 500);
    }
}

if (!is_writable($sessionFolder)) {
    fail('Session storage is not writable.', 500);
}

session_save_path($sessionFolder);

if (!session_start()) {
    fail('Unable to start administrator session.', 500);
}

/* CHECK AUTHENTICATION */

$authenticated =
    !empty($_SESSION['admin']) &&
    ($_SESSION['expires'] ?? 0) > time() &&
    !empty($_SESSION['csrf']);

/* SESSION STATUS */

if ($action === 'session' && $method === 'GET') {

    reply([
        'authenticated' => $authenticated,
        'csrf' => $authenticated
            ? $_SESSION['csrf']
            : ''
    ]);
}

/* REQUIRE JSON POST REQUESTS */

if ($method !== 'POST') {
    fail('POST request required.', 405);
}

if (
    strpos(
        $_SERVER['CONTENT_TYPE'] ?? '',
        'application/json'
    ) !== 0
) {
    fail('JSON content type required.', 415);
}

/* REQUEST SIZE LIMIT: 20 MB */

$limit = 20 * 1024 * 1024;

if (
    (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit
) {
    fail('Portfolio exceeds the 20 MB limit.', 413);
}

$raw = file_get_contents(
    'php://input',
    false,
    null,
    0,
    $limit + 1
);

if ($raw === false) {
    fail('Unable to read request.', 400);
}

if (strlen($raw) > $limit) {
    fail('Request exceeds the storage limit.', 413);
}

$body = json_decode($raw, true);

if (!is_array($body)) {
    fail('Invalid JSON request.', 400);
}

/* ==========================================
   ADMIN LOGIN
   ========================================== */

if ($action === 'login') {

    /* Login rate limiting */

    $lock = fopen(
        $private . '/login-rate.json',
        'c+'
    );

    if (!$lock) {
        fail('Unable to access login storage.', 503);
    }

    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        fail('Login temporarily unavailable.', 503);
    }

    $state = json_decode(
        stream_get_contents($lock),
        true
    );

    if (
        !is_array($state) ||
        !isset($state['count'], $state['until'])
    ) {
        $state = [
            'count' => 0,
            'until' => 0
        ];
    }

    if ($state['until'] <= time()) {

        $state = [
            'count' => 0,
            'until' => time() + 300
        ];
    }

    if ($state['count'] >= 10) {

        flock($lock, LOCK_UN);
        fclose($lock);

        fail(
            'Too many login attempts. Try again in five minutes.',
            429
        );
    }

    /* Verify username and password */

    $valid =
        is_string($body['username'] ?? null) &&
        is_string($body['password'] ?? null) &&
        hash_equals(
            $config['username'],
            $body['username']
        ) &&
        hash_equals(
            $config['password'],
            $body['password']
        );

    if ($valid) {

        $state = [
            'count' => 0,
            'until' => 0
        ];

    } else {

        $state['count']++;
    }

    rewind($lock);
    ftruncate($lock, 0);
    fwrite($lock, json_encode($state));
    fflush($lock);

    flock($lock, LOCK_UN);
    fclose($lock);

    if (!$valid) {
        fail('Incorrect username or password.', 401);
    }

    $portfolio = currentPortfolio($path);

    /* Create authenticated session */

    if (!session_regenerate_id(true)) {
        fail('Unable to initialize secure session.', 500);
    }

    $_SESSION = [
        'admin' => true,
        'csrf' => bin2hex(random_bytes(32)),
        'expires' => time() + 28800
    ];

    reply(array_merge(
        $portfolio,
        ['csrf' => $_SESSION['csrf']]
    ));
}

/* ==========================================
   PROTECT ALL ADMIN ACTIONS
   ========================================== */

if (!$authenticated) {
    fail('Please sign in again.', 403);
}

$providedToken =
    $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

if (!hash_equals(
    $_SESSION['csrf'],
    $providedToken
)) {
    fail('Invalid security token. Sign in again.', 403);
}

/* ==========================================
   ADMIN LOGOUT
   ========================================== */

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

    reply([
        'ok' => true
    ]);
}

/* ==========================================
   PUBLISH WEBSITE CHANGES
   ========================================== */

if ($action !== 'publish') {
    fail('Unknown API action.', 404);
}

$data = $body['data'] ?? null;

if (!is_array($data)) {
    fail('Invalid portfolio data.');
}

/* VALIDATE HOME PAGE TEXT */

foreach ([
    'name',
    'tagline',
    'about',
    'email',
    'contactNote'
] as $key) {

    if (!is_string($data[$key] ?? null)) {
        fail('Invalid portfolio field: ' . $key);
    }
}

/* VALIDATE CONTENT LISTS */

foreach ([
    'skills',
    'shows',
    'pages'
] as $key) {

    if (
        !isset($data[$key]) ||
        !is_array($data[$key]) ||
        array_values($data[$key]) !== $data[$key]
    ) {
        fail('Invalid portfolio list: ' . $key);
    }
}

/* VALIDATE SKILL GROUPS */

foreach ($data['skills'] as $group) {

    if (
        !is_array($group) ||
        !is_string($group['title'] ?? null) ||
        !is_string($group['items'] ?? null)
    ) {
        fail('Invalid skill group.');
    }
}

/* VALIDATE PRODUCTIONS AND EXTRA PAGES */

foreach (['shows', 'pages'] as $kind) {

    foreach ($data[$kind] as $item) {

        if (!is_array($item)) {
            fail('Invalid portfolio entry.');
        }

        $fields = $kind === 'shows'
            ? [
                'id',
                'title',
                'venue',
                'year',
                'role',
                'category',
                'description',
                'responsibilities'
            ]
            : [
                'id',
                'title',
                'body'
            ];

        foreach ($fields as $key) {

            if (!is_string($item[$key] ?? null)) {
                fail('Invalid entry field: ' . $key);
            }
        }

        /* VALIDATE PHOTOGRAPHS */

        $images = $item['images']
            ?? (
                isset($item['image'])
                    ? [$item['image']]
                    : []
            );

        if (!is_array($images)) {
            fail('Invalid image list.');
        }

        foreach ($images as $image) {

            if (!is_string($image)) {
                fail('Invalid photograph.');
            }

            $parts = explode(',', $image, 2);

            if (
                count($parts) !== 2 ||
                !in_array($parts[0], [
                    'data:image/jpeg;base64',
                    'data:image/png;base64',
                    'data:image/webp;base64',
                    'data:image/gif;base64'
                ], true) ||
                base64_decode($parts[1], true) === false
            ) {
                fail('Invalid image format.');
            }
        }
    }
}

/* CONVERT PORTFOLIO TO JSON */

$encoded = json_encode(
    $data,
    JSON_UNESCAPED_SLASHES |
    JSON_UNESCAPED_UNICODE |
    JSON_INVALID_UTF8_SUBSTITUTE
);

if ($encoded === false) {
    fail('Unable to encode portfolio.', 500);
}

if (strlen($encoded) > $limit) {
    fail('Portfolio exceeds the 20 MB limit.', 413);
}

/* PREVENT SIMULTANEOUS WRITES */

$lock = fopen(
    $private . '/publish.lock',
    'c'
);

if (!$lock) {
    fail('Unable to access publishing storage.', 503);
}

if (!flock($lock, LOCK_EX)) {
    fclose($lock);
    fail('Storage temporarily unavailable.', 503);
}

/* PREVENT OVERWRITING NEWER CHANGES */

$current = currentPortfolio($path);

if (
    !is_string($body['revision'] ?? null) ||
    !hash_equals(
        $current['revision'],
        $body['revision']
    )
) {

    flock($lock, LOCK_UN);
    fclose($lock);

    fail(
        'A newer published version exists. Copy your unsaved changes and reload.',
        409
    );
}

/* BACK UP THE PREVIOUS VERSION */

if (is_file($path)) {

    $backup = $private . '/portfolio-backup.json';

    if (!copy($path, $backup)) {

        flock($lock, LOCK_UN);
        fclose($lock);

        fail('Unable to create portfolio backup.', 500);
    }

    chmod($backup, 0600);
}

/* SAVE TO TEMPORARY FILE FIRST */

$temp = tempnam(
    $private,
    'portfolio-'
);

if (!$temp) {

    flock($lock, LOCK_UN);
    fclose($lock);

    fail('Unable to create storage file.', 500);
}

chmod($temp, 0600);

$written = file_put_contents(
    $temp,
    $encoded
);

if ($written !== strlen($encoded)) {

    @unlink($temp);

    flock($lock, LOCK_UN);
    fclose($lock);

    fail(
        'Unable to save portfolio. Check storage permissions.',
        500
    );
}

/* REPLACE PUBLISHED PORTFOLIO */

if (!rename($temp, $path)) {

    @unlink($temp);

    flock($lock, LOCK_UN);
    fclose($lock);

    fail('Unable to publish portfolio.', 500);
}

chmod($path, 0600);

/* RELEASE STORAGE LOCK */

flock($lock, LOCK_UN);
fclose($lock);

/* SUCCESS */

reply([
    'success' => true,
    'revision' => hash('sha256', $encoded)
]);
