<?php

// Test server: /redirect answers 307 to /target, every other path is recorded in HITS_FILE.
if ($_SERVER['REQUEST_URI'] === '/redirect') {
    header('Location: http://' . $_SERVER['HTTP_HOST'] . '/target', true, 307);
    exit;
}

file_put_contents(getenv('HITS_FILE'), $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);
echo 'ok';
