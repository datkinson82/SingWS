<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache'); header('Expires: 0');

$tenant =
    $_GET['tenant']
    ?? $_GET['user']
    ?? 'test';

$tenant = preg_replace('/[^A-Za-z0-9_-]/', '', $tenant);
$f = __DIR__ . "/../../data/rotation_{$tenant}.json";
if (is_file($f)) { readfile($f); exit; }
echo json_encode(['rotation'=>[]]);
