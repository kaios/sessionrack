<?php
// SessionRack. Copyright (C) 2026 kaios. SPDX-License-Identifier: GPL-3.0-or-later
//
// Receives Claude Code's SessionEnd hook. The token can only add sessions:
// it cannot read, change or delete anything.
declare(strict_types=1);
require __DIR__ . '/../lib.php';

start_request();
set_exception_handler(function (Throwable $e): void {
    error_log('SessionRack: ' . $e->getMessage());
    reply(500, ['error' => 'The server hit a problem.']);
});

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reply(405, ['error' => 'Method not allowed.']);
}
$sent = $_SERVER['HTTP_X_SESSIONRACK_TOKEN'] ?? '';
$user_id = run('SELECT id FROM users WHERE token_hash = ?', [hash('sha256', $sent)])->fetchColumn();
if ($user_id === false) {
    reply(401, ['error' => 'Wrong token.']);
}

$in = json_body();
$id = find_session_id($in['session_id'] ?? '');
$folder = clean($in['cwd'] ?? '', 4000);
if ($id === null || !valid_folder($folder)) {
    reply(422, ['error' => 'No usable session ID or folder.']);
}
$title = preg_replace('#^.*[/\\\\](?=[^/\\\\])#', '', $folder) ?: $id;

// One statement, so two hooks at once cannot both insert. Names you edited are kept.
$st = run('INSERT INTO sessions (user_id, title, session_id, folder, created_at)
           SELECT ?, ?, ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM sessions WHERE user_id = ? AND session_id = ?)',
    [$user_id, $title, $id, $folder, time(), $user_id, $id]);
reply(200, ['added' => $st->rowCount() === 1]);
