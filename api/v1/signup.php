<?php
require_once __DIR__ . '/../../config.inc';
require_once __DIR__ . '/../../stripe_config.inc';
require_once __DIR__ . '/stripe/stripe_http.inc';
session_start();

header('Content-Type: application/json');

function fail($msg, $code=400) {
  http_response_code($code);
  echo json_encode(['ok'=>0,'error'=>$msg]);
  exit;
}

$user_id = norm_user_id($_POST['user_id'] ?? '');
$email = trim((string)($_POST['email'] ?? ''));
$pw = (string)($_POST['password'] ?? '');

if (!is_valid_user_id($user_id)) fail('invalid_user_id');
if (is_reserved_user_id($user_id)) fail('reserved_user_id');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('invalid_email');
if (strlen($pw) < 8) fail('password_too_short');

ensure_data_dir();

$db = new SQLite3(USERS_DB);
$db->busyTimeout(5000);
if (file_exists(__DIR__ . '/../../schema.sql')) {
  $db->exec(file_get_contents(__DIR__ . '/../../schema.sql'));
}
ensure_stripe_columns($db);

// Check availability
$st = $db->prepare("SELECT user_id FROM users WHERE user_id=:u OR email=:e LIMIT 1");
$st->bindValue(':u', $user_id, SQLITE3_TEXT);
$st->bindValue(':e', $email, SQLITE3_TEXT);
$exists = $st->execute()->fetchArray(SQLITE3_ASSOC);
if ($exists) fail('user_or_email_taken', 409);

$hash = password_hash($pw, PASSWORD_DEFAULT);
$now = time();

// Create user as pending (no API key until billing completes)
$ins = $db->prepare("INSERT INTO users(user_id,email,password_hash,display_name,created_at,trial_ends_at,plan,status) VALUES(:u,:e,:p,:d,:t,:te,:pl,:st)");
$ins->bindValue(':u', $user_id, SQLITE3_TEXT);
$ins->bindValue(':e', $email, SQLITE3_TEXT);
$ins->bindValue(':p', $hash, SQLITE3_TEXT);
$ins->bindValue(':d', $user_id, SQLITE3_TEXT);
$ins->bindValue(':t', $now, SQLITE3_INTEGER);
$ins->bindValue(':te', 0, SQLITE3_INTEGER);
$ins->bindValue(':pl', 'pending', SQLITE3_TEXT);
$ins->bindValue(':st', 'pending', SQLITE3_TEXT);
$ok = @$ins->execute();
if (!$ok) fail('db_insert_failed', 500);

// Log them in so checkout session ties to their tenant
$_SESSION['user_id'] = $user_id;
$_SESSION['email'] = $email;

// Create Stripe customer
[$code, $cj, $raw] = stripe_api_request('POST', '/v1/customers', [
  'email' => $email,
  'name' => $user_id,
  'metadata[tenant]' => $user_id,
  'metadata[user_id]' => $user_id
]);
if ($code < 200 || $code >= 300) fail('stripe_customer', 500);
$customer_id = $cj['id'] ?? null;
if ($customer_id) {
  $up = $db->prepare("UPDATE users SET stripe_customer_id=:c WHERE user_id=:u");
  $up->bindValue(':c', $customer_id, SQLITE3_TEXT);
  $up->bindValue(':u', $user_id, SQLITE3_TEXT);
  $up->execute();
}

$origin = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
        . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');

$success = $origin . '/account.php?welcome=1#billing';
$cancel  = $origin . '/signup.php?stripe=cancel';

$params = [
  'mode' => 'subscription',
  'customer' => $customer_id,
  'client_reference_id' => $user_id,
  'success_url' => $success,
  'cancel_url' => $cancel,
  'line_items[0][price]' => stripe_price_id(),
  'line_items[0][quantity]' => 1,
  'payment_method_collection' => 'always',
  'subscription_data[trial_period_days]' => (string)(defined('TRIAL_DAYS') ? TRIAL_DAYS : 30),
  'subscription_data[metadata][tenant]' => $user_id,
  'subscription_data[metadata][user_id]' => $user_id,
  'metadata[tenant]' => $user_id,
  'allow_promotion_codes' => 'true'
];

[$code, $sj, $raw] = stripe_api_request('POST', '/v1/checkout/sessions', $params);
if ($code < 200 || $code >= 300) fail('stripe_session', 500);

echo json_encode(['ok'=>1,'url'=>$sj['url'] ?? null]);
