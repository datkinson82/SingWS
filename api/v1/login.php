<?php
require_once __DIR__ . '/_common.inc';
session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  json_out(['ok'=>false,'error'=>'method_not_allowed'], 405);
}

// Support both FormData (multipart/form-data or application/x-www-form-urlencoded) and JSON body.
$email = '';
$password = '';
$next = '/dashboard.php';

if (!empty($_POST)) {
  $email = trim((string)($_POST['email'] ?? ''));
  $password = (string)($_POST['password'] ?? '');
  $next = (string)($_POST['next'] ?? $next);
} else {
  $raw = file_get_contents('php://input');
  $data = json_decode($raw, true) ?: [];
  $email = trim((string)($data['email'] ?? ''));
  $password = (string)($data['password'] ?? '');
  $next = (string)($data['next'] ?? $next);
}

if ($email === '' || $password === '') {
  json_out(['ok'=>false,'error'=>'missing_fields'], 400);
}

$db = users_db();
$st = $db->prepare("SELECT user_id, email, password_hash FROM users WHERE email=:e AND status='active' LIMIT 1");
$st->bindValue(":e", $email, SQLITE3_TEXT);
$rs = $st->execute();
$row = $rs->fetchArray(SQLITE3_ASSOC) ?: null;
$rs->finalize();
$st->close();
$db->close();

if (!$row || !password_verify($password, $row['password_hash'])) {
  json_out(['ok'=>false,'error'=>'invalid_login'], 401);
}

$_SESSION['user_id'] = $row['user_id'];
$_SESSION['email'] = $row['email'];

json_out(['ok'=>true,'next'=>$next]);
