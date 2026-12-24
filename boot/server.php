<?php

declare(strict_types=1);

use Garner\Support\ExactCase;

require_once dirname(__DIR__) . '/src/Support/ExactCase.php';

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$documentRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');

if (is_string($requestPath) && $requestPath !== '/' && $documentRoot !== '') {
    // rawurldecode() lets published media with spaces or non-ASCII names resolve to
    // its on-disk file, the way a real web server locates static files. Resolve the
    // request to a real path and require it to stay inside the document root, so the
    // decoding can't be abused for traversal (e.g. /%2e%2e/%2e%2e/config/app.php).
    $root = realpath($documentRoot);
    $file = realpath($documentRoot . rawurldecode($requestPath));

    if (
        $root !== false
        && $file !== false
        && is_file($file)
        && str_starts_with($file, $root . DIRECTORY_SEPARATOR)
    ) {
        if (ExactCase::matches($root, rawurldecode($requestPath))) {
            return false;
        }

        // Garner answers a wrong-case URL with a 404, as on Linux. PHP has named
        // the file it found as the running script, and the request's base path is
        // worked out from that, so point it back at the front controller.
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['PHP_SELF'] = '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = $documentRoot . '/index.php';
    }
}

if (!defined('GARNER_PROJECT_ROOT')) {
    // Set by `garner serve`, which knows the root. Inferring it from the document
    // root only works for a directory named public/ directly under the project.
    $projectPath = getenv('GARNER_PROJECT_ROOT');

    if (!is_string($projectPath) || $projectPath === '') {
        $cwd = getcwd();
        $projectPath = $cwd !== false ? $cwd : dirname(__DIR__);

        if ($documentRoot !== '') {
            $projectPath = basename($documentRoot) === 'public'
                ? dirname($documentRoot)
                : $documentRoot;
        }
    }

    define('GARNER_PROJECT_ROOT', $projectPath);
}

require __DIR__ . '/web.php';
