<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit;
}
try {
    StorageInitializer::ensure();
} catch (JobError $e) {
    http_response_code($e->httpStatus);
    header('Content-Type: text/plain; charset=UTF-8');
    exit(t($e->getMessage()));
}
define('DOWNLOAD_DIR', realpath(FILMBAZ['download_dir']) ?: FILMBAZ['download_dir']);
require_once __DIR__ . '/lib/functions.php';
