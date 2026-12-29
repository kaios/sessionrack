<?php
// Optional. Copy to config.php and change what you need.
return [
    // Only answer to this hostname (no http://, no port). Blank answers to any.
    // Set it if you use an account without a password: it stops other websites
    // from reaching your list through your own browser (DNS rebinding).
    'hostname' => '',

    // Where the database lives. Must be writable by PHP and outside the web root.
    'data_dir' => __DIR__ . '/data',

    // Extra options added to every resume command the Copy button gives you,
    // for example '--model opus'. Anything here runs in your terminal, and
    // options that skip permission prompts are dangerous: leave them out
    // unless you know you want them.
    'claude_options' => '',
];
