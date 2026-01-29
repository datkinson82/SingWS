<?php
require_once __DIR__ . '/_common.inc';
session_start(); // not required, but harmless

// Accept user in GET or POST
$user = $_GET['user'] ?? $_POST['user'] ?? '';
$user = preg_replace('/[^A-Za-z0-9_-]/', '', $user);

if ($user === '') {
  json_out(['ok'=>false,'error'=>'missing_user'], 400);
}

// API key from header or params
$key = '';
$hdr = $_SERVER['HTTP_X_API_KEY'] ?? '';
if ($hdr) $key = $hdr;
if (!$key) $key = $_GET['key'] ?? $_POST['key'] ?? $_GET['apikey'] ?? $_POST['apikey'] ?? '';

if (!validate_api_key($user, $key)) {
  json_out(['ok'=>false,'error'=>'unauthorized'], 401);
}

$accepting = $_POST['accepting'] ?? $_GET['accepting'] ?? '';
$accepting = ($accepting === '1' || $accepting === 1 || $accepting === true || $accepting === 'true') ? '1' : '0';

$dir = __DIR__ . '/../../tenants/' . $user;
if (!is_dir($dir)) {
  json_out(['ok'=>false,'error'=>'user_not_found'], 404);
}

$path = $dir . '/accepting.txt';
if (@file_put_contents($path, $accepting) === false) {
  json_out(['ok'=>false,'error'=>'write_failed'], 500);
}

json_out(['ok'=>true,'user'=>$user,'accepting'=>$accepting==='1']);
