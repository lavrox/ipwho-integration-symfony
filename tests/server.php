<?php

// The stand-in API for TransportTest.
file_put_contents(getenv('IPWHO_SERVER_LOG'), json_encode([
    'uri' => $_SERVER['REQUEST_URI'],
    'key' => $_SERVER['HTTP_X_API_KEY'] ?? null,
    'agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);

if (str_starts_with($_SERVER['REQUEST_URI'], '/ip/91.0.0.2')) {
    header('Location: /elsewhere', true, 302);

    return;
}

if (str_starts_with($_SERVER['REQUEST_URI'], '/ip/91.0.0.3')) {
    sleep(3);
}

header('Content-Type: application/json');
readfile(__DIR__.'/reply-91.0.0.1.json');
