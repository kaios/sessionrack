<?php
// SessionRack. Copyright (C) 2026 kaios. SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);
require __DIR__ . '/../lib.php';

start_request();
$v = fn(string $file): string => $file . '?v=' . filemtime(__DIR__ . '/' . $file);
$h = fn(string $text): string => htmlspecialchars($text, ENT_QUOTES);
$view = 'login';
$error = null;
$user = null;

try {
    if (!run('SELECT 1 FROM users LIMIT 1')->fetchColumn()) {
        $view = 'setup';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!same_origin()) {
            http_response_code(403);
            $error = 'That request came from another website, so it was ignored.';
        } elseif (isset($_POST['logout'])) {
            log_out();
            header('Location: ./', true, 303);
            exit;
        } else {
            $name = $_POST['username'] ?? '';
            $password = $_POST['password'] ?? '';
            $error = is_string($name) && is_string($password) ? log_in($name, $password) : 'That username or password is not right.';
            if ($error === null) {
                header('Location: ./', true, 303);
                exit;
            }
        }
    } elseif ($user = current_user()) {
        $view = 'app';
    }
} catch (Throwable $e) {
    error_log('SessionRack: ' . $e->getMessage());
    http_response_code(500);
    $view = 'broken';
}

$unencrypted = !is_https() && !in_array(request_host(), ['localhost', '127.0.0.1', '[::1]'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>SessionRack</title>
<link rel="icon" href="<?= $v('icon.svg') ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= $v('style.css') ?>">
</head>
<body>
<header>
  <div class="intro">
    <h1>SessionRack</h1>
    <p>Every Claude Code session, ready to pick back up.</p>
<?php if ($view === 'app'): ?>
    <form id="search" role="search">
      <label for="q">Search</label>
      <input id="q" type="search" autocomplete="off" spellcheck="false" autofocus
             placeholder="Name, folder, session ID, date or time">
      <div class="under">
        <p id="status" role="status"></p>
        <fieldset id="whose" hidden>
          <legend class="offscreen">Show</legend>
          <label><input type="radio" name="whose" value="all" checked> Everything</label>
          <label><input type="radio" name="whose" value="mine"> Mine</label>
          <label><input type="radio" name="whose" value="shared"> Shared</label>
        </fieldset>
      </div>
    </form>
<?php elseif ($view === 'login'): ?>
    <form id="login" method="post" action="./">
      <label for="username">Username</label>
      <input id="username" name="username" maxlength="64" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
      <label for="password">Password (leave blank if you have none)</label>
      <div class="inline">
        <input id="password" name="password" type="password" autocomplete="current-password">
        <button class="primary">Log in</button>
      </div>
      <p role="alert"><?= $h((string) $error) ?></p>
<?php if ($unencrypted): ?>
      <p class="note">This connection is not encrypted, so others on the network could read your password. Use HTTPS.</p>
<?php endif ?>
    </form>
<?php elseif ($view === 'setup'): ?>
    <div class="note">
      <p>Almost ready. Make the first account from a terminal on the server, in the SessionRack folder, as the user your web server runs as:</p>
      <pre>sudo -u www-data php bin/sessionrack add yourname</pre>
      <p>Then reload this page.</p>
    </div>
<?php else: ?>
    <p class="note">SessionRack can't open its database. The web server's error log says why.</p>
<?php endif ?>
  </div>
  <?php readfile(__DIR__ . '/hero.svg') ?>
</header>
<?php if ($view === 'app'): ?>
<main>
  <form id="add">
    <div>
      <label for="title">Name</label>
      <input id="title" maxlength="200" required autocomplete="off">
    </div>
    <div>
      <label for="session">Session ID or resume command</label>
      <input id="session" class="mono" required autocomplete="off" spellcheck="false">
    </div>
    <div>
      <label for="folder">Project folder (optional)</label>
      <input id="folder" class="mono" maxlength="1000" autocomplete="off" spellcheck="false">
    </div>
    <button class="primary">Add session</button>
    <p id="add-error" role="alert"></p>
  </form>
  <div id="log"></div>
  <noscript>This page needs JavaScript turned on.</noscript>
</main>
<footer>
  <span>Signed in as <?= $h($user['name']) ?></span>
  <button id="open-account" type="button">Account</button>
<?php if (!open_user()): ?>
  <form method="post" action="./"><button name="logout" value="1">Log out</button></form>
<?php endif ?>
  <small>Free software under the GPL 3.0 or later. No warranty: use at your own risk.</small>
</footer>
<dialog id="account" aria-labelledby="account-heading">
  <h2 id="account-heading">Account</h2>
  <form id="password-form">
    <input type="text" name="username" autocomplete="username" hidden value="<?= $h($user['name']) ?>">
<?php if ($user['password_hash'] !== null): ?>
    <label for="old-password">Current password</label>
    <input id="old-password" type="password" autocomplete="current-password" required>
<?php endif ?>
    <label for="new-password">New password (12 characters or more)</label>
    <input id="new-password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
    <p id="password-error" role="alert"></p>
    <button>Change password</button>
  </form>
  <h3>Save sessions automatically</h3>
  <p>Claude Code can add each session here when it ends. Make a token, then follow "Save sessions automatically" in the README. A new token replaces the old one.</p>
  <button id="make-token" type="button">Make a token</button>
  <p id="token-error" role="alert"></p>
  <pre id="token" hidden></pre>
  <div class="actions"><button id="account-close" type="button">Close</button></div>
</dialog>
<dialog id="edit" aria-labelledby="edit-heading">
  <form id="edit-form">
    <h2 id="edit-heading">Edit session</h2>
    <div id="owner-only">
    <label for="edit-title">Name</label>
    <input id="edit-title" maxlength="200" required autocomplete="off">
    <label for="edit-session">Session ID or resume command</label>
    <input id="edit-session" class="mono" required autocomplete="off" spellcheck="false">
    <label for="edit-folder">Project folder (optional)</label>
    <input id="edit-folder" class="mono" maxlength="1000" autocomplete="off" spellcheck="false">
    </div>
    <label for="edit-notes">Handoff notes</label>
    <textarea id="edit-notes" rows="6" maxlength="20000" placeholder="What's done, what's left, and where the code is"></textarea>
    <p class="hint">Don't put passwords or keys here.</p>
    <label class="check" id="share-row"><input id="edit-shared" type="checkbox"> Share with everyone who has an account here</label>
    <p id="edit-error" role="alert"></p>
    <div class="actions">
      <button id="edit-cancel" type="button">Cancel</button>
      <button id="edit-save" class="primary">Save changes</button>
    </div>
  </form>
</dialog>
<dialog id="confirm" aria-labelledby="confirm-title">
  <form method="dialog">
    <h2 id="confirm-title"></h2>
    <p>This only removes it from SessionRack. The session itself stays on your computer.</p>
    <p id="delete-error" role="alert"></p>
    <div class="actions">
      <button value="cancel">Keep it</button>
      <button id="delete" type="button" class="danger">Delete</button>
    </div>
  </form>
</dialog>
<script src="<?= $v('app.js') ?>"></script>
<?php endif ?>
</body>
</html>
