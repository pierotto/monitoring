<?php

declare(strict_types=1);

match ($_SERVER['REQUEST_URI'] ?? null) {
    '/unauthorized' => \http_response_code(401),
    '/broken' => \http_response_code(500),
    '/redirect' => \header('Location: /ok', true, 302),
    '/slow' => \usleep(150_000),
    '/hanging' => \sleep(3),
    default => null,
};

echo 'page';
