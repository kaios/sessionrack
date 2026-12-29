<?php
// SessionRack. Copyright (C) 2026 kaios. SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

const COOKIE = 'sessionrack';
const LOGIN_DAYS = 30;
const MAX_FAILURES = 10;          // per address...
const FAILURE_WINDOW = 15 * 60;   // ...in this many seconds
const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

ini_set('display_errors', PHP_SAPI === 'cli' ? '1' : '0');

function config(string $key): string
{
    static $config;
    $config ??= (is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [])
        + ['hostname' => '', 'data_dir' => __DIR__ . '/data', 'claude_options' => ''];
    return $config[$key];
}

function db(): PDO
{
    static $db;
    if ($db) {
        return $db;
    }
    $dir = realpath(config('data_dir'));
    if ($dir === false || !is_writable($dir)) {
        throw new RuntimeException('The data folder is missing or PHP cannot write to it: ' . config('data_dir'));
    }
    // Refuse to run if the web server could hand out the database as a download.
    $root = PHP_SAPI === 'cli' ? false : realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($root && str_starts_with($dir . '/', rtrim($root, '/') . '/')) {
        throw new RuntimeException("The data folder is inside the web root ($root). Point the web server at public/, or move data_dir in config.php.");
    }
    umask(0077);
    $db = new PDO("sqlite:$dir/sessionrack.sqlite", null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $db->exec("
        PRAGMA foreign_keys = ON;
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT,  -- NULL means no password
            token_hash TEXT      -- for the Claude Code hook
        );
        CREATE TABLE IF NOT EXISTS sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            title TEXT NOT NULL,
            session_id TEXT NOT NULL,
            folder TEXT NOT NULL DEFAULT '',
            created_at INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS sessions_user ON sessions (user_id, session_id);
        CREATE TABLE IF NOT EXISTS logins (
            token_hash TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            expires_at INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS failures (address TEXT NOT NULL, name TEXT NOT NULL, at INTEGER NOT NULL);
    ");
    upgrade($db);
    return $db;
}

/** Brings a database made by an earlier version up to date. */
function upgrade(PDO $db): void
{
    $version = fn(): int => (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($version() >= 1) {
        return;
    }
    $db->exec('BEGIN IMMEDIATE');
    if ($version() < 1) {   // another request may have got here first
        $db->exec("
            ALTER TABLE sessions ADD COLUMN shared INTEGER NOT NULL DEFAULT 0;
            ALTER TABLE sessions ADD COLUMN notes TEXT NOT NULL DEFAULT '';
            ALTER TABLE sessions ADD COLUMN notes_by TEXT NOT NULL DEFAULT '';
            ALTER TABLE sessions ADD COLUMN notes_at INTEGER NOT NULL DEFAULT 0;
            PRAGMA user_version = 1;
        ");
    }
    $db->exec('COMMIT');
}

function run(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

// ---- requests ----

/** Host header without the port. */
function request_host(): string
{
    return strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
}

/** Call first on every page: security headers, and the hostname check. */
function start_request(): void
{
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
    if (config('hostname') !== '' && request_host() !== strtolower(config('hostname'))) {
        http_response_code(421);
        header('Content-Type: text/plain; charset=utf-8');
        exit("SessionRack is not set up for this address. Check 'hostname' in config.php.\n");
    }
}

function reply(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

function is_https(): bool
{
    // The proxy header only ever makes the cookie stricter, so it is safe to believe.
    return !in_array($_SERVER['HTTPS'] ?? '', ['', 'off'], true)
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/** True unless the browser says another website sent this request. */
function same_origin(): bool
{
    if (isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
        return $_SERVER['HTTP_SEC_FETCH_SITE'] === 'same-origin';
    }
    if (isset($_SERVER['HTTP_ORIGIN'])) {
        return preg_replace('#^https?://#', '', $_SERVER['HTTP_ORIGIN']) === ($_SERVER['HTTP_HOST'] ?? '');
    }
    return true;
}

function json_body(): array
{
    if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        reply(415, ['error' => 'Send JSON.']);
    }
    $body = json_decode((string) file_get_contents('php://input', false, null, 0, 262144), true);
    return is_array($body) ? $body : [];
}

// ---- login ----

function cookie_options(int $expires): array
{
    return [
        'expires' => $expires,
        'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ];
}

function cookie_hash(): string
{
    $token = $_COOKIE[COOKIE] ?? '';
    return hash('sha256', is_string($token) ? $token : '');
}

/** The account making this request, or null if they need to log in. */
function current_user(): ?array
{
    $user = run('SELECT users.* FROM logins JOIN users ON users.id = user_id WHERE logins.token_hash = ? AND expires_at > ?',
        [cookie_hash(), time()])->fetch();
    return $user ?: open_user();
}

/** When the only account has no password, the site is open and skips the login page. */
function open_user(): ?array
{
    $users = run('SELECT * FROM users LIMIT 2')->fetchAll();
    return count($users) === 1 && $users[0]['password_hash'] === null ? $users[0] : null;
}

/** Checks a password with rate limiting. Returns [user, null] or [null, error]. */
function check_password(string $name, string $password): array
{
    // One IPv6 customer usually has a whole /64, so count that as one address.
    $ip = @inet_pton($_SERVER['REMOTE_ADDR'] ?? '') ?: '';
    $address = bin2hex(strlen($ip) === 16 ? substr($ip, 0, 8) : $ip);
    $name = strtolower(substr($name, 0, 64));

    // Count the attempt before checking it, so parallel guesses cannot slip past.
    run('DELETE FROM failures WHERE at < ?', [time() - FAILURE_WINDOW]);
    run('INSERT INTO failures (address, name, at) VALUES (?, ?, ?)', [$address, $name, time()]);
    if (run('SELECT COUNT(*) FROM failures WHERE address = ?', [$address])->fetchColumn() > MAX_FAILURES) {
        http_response_code(429);
        return [null, 'Too many attempts. Wait 15 minutes and try again.'];
    }
    $user = run('SELECT * FROM users WHERE name = ?', [$name])->fetch();
    if (!$user) {
        password_hash('unknown', PASSWORD_DEFAULT);   // same work, so timing doesn't reveal who has an account
        $ok = false;
    } elseif ($user['password_hash'] === null) {
        $ok = $password === '';
    } else {
        $ok = password_verify($password, $user['password_hash']);
    }
    if (!$ok) {
        http_response_code(403);
        return [null, 'That username or password is not right.'];
    }
    // Only this name's attempts: logging in to your own account must not
    // buy you more guesses at someone else's.
    run('DELETE FROM failures WHERE address = ? AND name = ?', [$address, $name]);
    return [$user, null];
}

/** Returns an error message, or null once logged in. */
function log_in(string $name, string $password): ?string
{
    [$user, $error] = check_password($name, $password);
    if ($user) {
        run('DELETE FROM logins WHERE expires_at < ?', [time()]);
        $token = bin2hex(random_bytes(32));
        $expires = time() + LOGIN_DAYS * 86400;
        run('INSERT INTO logins (token_hash, user_id, expires_at) VALUES (?, ?, ?)', [hash('sha256', $token), $user['id'], $expires]);
        setcookie(COOKIE, $token, cookie_options($expires));
    }
    return $error;
}

/** Why a new password is not acceptable, or null if it is fine. */
function password_problem(string $password): ?string
{
    return match (true) {
        strlen($password) < 12 => 'Use at least 12 characters.',
        strlen($password) > 72 => 'Use 72 characters or fewer.',
        str_contains($password, "\0") => 'That password has an invalid character.',
        default => null,
    };
}

/** Sets a password ('' for none) and logs the account out everywhere else. */
function set_password(int $user_id, string $password, string $keep_login = ''): void
{
    run('UPDATE users SET password_hash = ? WHERE id = ?',
        [$password === '' ? null : password_hash($password, PASSWORD_DEFAULT), $user_id]);
    run('DELETE FROM logins WHERE user_id = ? AND token_hash <> ?', [$user_id, $keep_login]);
}

function log_out(): void
{
    run('DELETE FROM logins WHERE token_hash = ?', [cookie_hash()]);
    setcookie(COOKIE, '', cookie_options(1));
}

// ---- sessions ----

/** One line of printable text, or '' if it is not valid. */
function clean(mixed $value, int $max): string
{
    $text = is_string($value) ? preg_replace('/[\s\p{C}]+/u', ' ', $value) : null;
    $text = trim($text ?? '');
    return strlen($text) <= $max ? $text : '';
}

/** Text that may have several lines, or null if it is not valid. */
function clean_notes(mixed $value): ?string
{
    $text = is_string($value) ? preg_replace(['/\r\n?/', '/[^\P{C}\n\t]+/u'], ["\n", ''], $value) : null;
    $text = $text === null ? null : trim($text);
    return $text !== null && strlen($text) <= 20000 ? $text : null;
}

/** Pulls the session ID out of whatever was pasted: an ID or a whole command. */
function find_session_id(mixed $value): ?string
{
    return is_string($value) && preg_match('/(?<![0-9a-z-])' . UUID . '(?![0-9a-z-])/i', $value, $m) ? strtolower($m[0]) : null;
}

/** An absolute path (Linux, macOS or Windows), ~ or ~/path. */
function valid_folder(string $folder): bool
{
    return $folder === '' || (bool) preg_match('#^(/|~$|~/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $folder);
}

/**
 * Builds the command to copy. It is never stored or accepted from a request,
 * so an entry cannot smuggle in some other command.
 */
function resume_command(string $session_id, string $folder): string
{
    $options = trim(config('claude_options'));
    $claude = 'claude ' . ($options === '' ? '' : "$options ") . "--resume $session_id";
    if ($folder === '' || $folder === '~') {
        return $folder === '' ? $claude : "cd ~ && $claude";
    }
    $quote = fn(string $s): string => "'" . str_replace("'", "'\\''", $s) . "'";
    $path = str_starts_with($folder, '~/') ? '~/' . $quote(substr($folder, 2)) : $quote($folder);
    return "cd $path && $claude";
}
