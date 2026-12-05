<?php

declare(strict_types=1);

require __DIR__ . '/admin_auth.php';
requireAdmin();

$page = $_GET['page'] ?? '';
$allowedPages = [
    'activities.html',
    'calendar.html',
    'home.html',
    'welcome.html',
];
if (!is_string($page) || !in_array($page, $allowedPages, true)) {
    http_response_code(404);
    exit('Page not found.');
}

$sourcePath = __DIR__ . DIRECTORY_SEPARATOR . $page;
$content = file_get_contents($sourcePath);
if ($content === false) {
    error_log('McHouse admin preview could not read source page: ' . $page);
    http_response_code(503);
    exit('Page preview is temporarily unavailable.');
}

$previewStylesheet = '<link rel="stylesheet" href="Styles/admin_preview.css?v=1">';
$content = preg_replace('~</head\s*>~i', $previewStylesheet . '</head>', $content, 1, $headMatches);
if ($content === null || $headMatches !== 1) {
    error_log('McHouse admin preview could not add its toolbar stylesheet: ' . $page);
    http_response_code(500);
    exit('Page preview could not be prepared.');
}

$toolbar = '<div class="admin-preview-toolbar"><a href="admin_dashboard.php">Back to dashboard</a></div>';
$content = preg_replace('~<body\b[^>]*>~i', '$0' . $toolbar, $content, 1, $bodyMatches);
if ($content === null || $bodyMatches !== 1) {
    error_log('McHouse admin preview could not add its dashboard link: ' . $page);
    http_response_code(500);
    exit('Page preview could not be prepared.');
}

// Reload the shared script in previews so month-link fixes take effect
// immediately instead of relying on a browser's cached copy.
$content = preg_replace(
    '~Scripts/app\.js(?:\?[^"\']*)?~i',
    'Scripts/app.js?v=admin-preview-carousel-settings-1',
    $content
);

// Calendar month links use relative query strings. Keep the preview page in
// those URLs so navigating months does not escape the admin preview route.
$content = preg_replace_callback(
    '~href="(\?[^"]*)"~i',
    static function (array $matches) use ($page): string {
        $separator = str_contains($matches[1], '?') && str_contains($matches[1], '=') ? '&' : '?';
        return 'href="' . $matches[1] . $separator . 'page=' . rawurlencode($page) . '"';
    },
    $content
);

header('Content-Type: text/html; charset=utf-8');
echo $content;
