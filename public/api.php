<?php
// SessionRack. Copyright (C) 2026 kaios. SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);
require __DIR__ . '/../lib.php';

start_request();
set_exception_handler(function (Throwable $e): void {
    error_log('SessionRack: ' . $e->getMessage());
    reply(500, ['error' => "The server hit a problem. Its error log says why."]);
});

$user = current_user();
if (!$user) {
    reply(401, ['error' => 'You have been logged out. Reload the page to log in.']);
}
$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && !same_origin()) {
    reply(403, ['error' => 'That request came from another website.']);
}

/** Validated [title, session_id, folder]. */
function session_fields(array $in): array
{
    $title = clean($in['title'] ?? '', 800);
    $id = find_session_id($in['session'] ?? '');
    $folder = clean($in['folder'] ?? '', 4000);
    if ($title === '') {
        reply(422, ['error' => 'Enter a name.']);
    }
    if ($id === null) {
        reply(422, ['error' => 'No session ID found. It looks like 1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed.']);
    }
    if (!valid_folder($folder)) {
        reply(422, ['error' => 'Enter the full folder path, like /home/you/project or ~/project.']);
    }
    return [$title, $id, $folder];
}

// ---- account actions ----
$action = $_GET['action'] ?? '';
if ($action !== '') {
    if ($method !== 'POST') {
        reply(405, ['error' => 'Method not allowed.']);
    }
    $in = json_body();
    if ($action === 'password') {
        $old = is_string($in['old'] ?? null) ? $in['old'] : '';
        $new = is_string($in['new'] ?? null) ? $in['new'] : '';
        if ($problem = password_problem($new)) {
            reply(422, ['error' => $problem]);
        }
        [$checked, $error] = check_password($user['name'], $old);
        if (!$checked) {
            reply(http_response_code(), ['error' => $error]);
        }
        set_password($user['id'], $new, cookie_hash());
        reply(200, ['changed' => true]);
    }
    if ($action === 'token') {
        $token = bin2hex(random_bytes(32));
        run('UPDATE users SET token_hash = ? WHERE id = ?', [hash('sha256', $token), $user['id']]);
        reply(200, ['token' => $token]);
    }
    reply(404, ['error' => 'Unknown action.']);
}

// ---- sessions: every query is limited to the user's own and shared ones ----
$id = (int) ($_GET['id'] ?? 0);
switch ($method) {
    case 'GET':
        $rows = run('SELECT sessions.id, title, session_id, folder, created_at, shared, notes, notes_by, notes_at,
                            users.name AS owner, user_id = ? AS mine
                     FROM sessions JOIN users ON users.id = user_id
                     WHERE user_id = ? OR shared = 1
                     ORDER BY created_at DESC, sessions.id DESC', [$user['id'], $user['id']])->fetchAll();
        foreach ($rows as &$row) {
            $row['command'] = resume_command($row['session_id'], $row['folder']);
        }
        reply(200, ['sessions' => $rows]);

    case 'POST':
        run('INSERT INTO sessions (title, session_id, folder, created_at, user_id) VALUES (?, ?, ?, ?, ?)', [...session_fields(json_body()), time(), $user['id']]);
        reply(201, ['id' => (int) db()->lastInsertId()]);

    case 'PUT':
        $in = json_body();
        $row = run('SELECT * FROM sessions WHERE id = ? AND (user_id = ? OR shared = 1)', [$id, $user['id']])->fetch();
        if (!$row) {
            reply(404, ['error' => 'That session is no longer here, or is no longer shared.']);
        }
        // Anyone can update the notes on a shared session. The rest is up to its owner.
        [$title, $session, $folder, $shared] = $row['user_id'] === $user['id']
            ? [...session_fields($in), (int) (($in['shared'] ?? false) === true)]
            : [$row['title'], $row['session_id'], $row['folder'], $row['shared']];

        $notes = clean_notes($in['notes'] ?? '');
        if ($notes === null) {
            reply(422, ['error' => 'The notes are too long. Keep them under 20,000 characters.']);
        }
        [$by, $at] = [$row['notes_by'], $row['notes_at']];
        $conflict = 'Someone else changed these notes while you were editing. Copy your text, reload the page and add it again.';
        if ($notes !== $row['notes']) {
            if (($in['old_notes'] ?? null) !== $row['notes']) {
                reply(409, ['error' => $conflict]);
            }
            [$by, $at] = [$user['name'], time()];
        }
        // The last conditions catch a change made since the row was read.
        $st = run('UPDATE sessions SET title = ?, session_id = ?, folder = ?, shared = ?, notes = ?, notes_by = ?, notes_at = ?
                   WHERE id = ? AND notes = ? AND (user_id = ? OR shared = 1)',
            [$title, $session, $folder, $shared, $notes, $by, $at, $id, $row['notes'], $user['id']]);
        $st->rowCount() ? reply(200, ['id' => $id]) : reply(409, ['error' => $conflict]);

    case 'DELETE':
        $st = run('DELETE FROM sessions WHERE id = ? AND user_id = ?', [$id, $user['id']]);
        $st->rowCount() ? reply(200, ['deleted' => true]) : reply(404, ['error' => 'That session was already deleted.']);

    default:
        header('Allow: GET, POST, PUT, DELETE');
        reply(405, ['error' => 'Method not allowed.']);
}
