<?php
require_once __DIR__ . '/stripe_http.inc';
require_once __DIR__ . '/../../../config.inc';
require_once __DIR__ . '/../../../stripe_config.inc';
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
  http_response_code(401);
  echo json_encode(['ok'=>0,'error'=>'not_logged_in']);
  exit;
}

$user_id = $_SESSION['user_id'];
$email = $_SESSION['email'] ?? '';

$db = new SQLite3(USERS_DB);
$db->busyTimeout(5000);
ensure_stripe_columns($db);

// Look up existing customer id (optional)
$customer_id = null;
$stmt = $db->prepare("SELECT stripe_customer_id FROM users WHERE user_id=:u LIMIT 1");
$stmt->bindValue(':u', $user_id, SQLITE3_TEXT);
$row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
if ($row && !empty($row['stripe_customer_id'])) $customer_id = $row['stripe_customer_id'];

// Create a Stripe customer if we don't have one yet
if (!$customer_id) {
  [$code, $cj, $raw] = stripe_api_request('POST', '/v1/customers', [
    'email' => $email,
    'name' => $user_id,
    'metadata[tenant]' => $user_id,
    'metadata[user_id]' => $user_id
  ]);
  if ($code < 200 || $code >= 300) {
    http_response_code(500);
    echo json_encode(['ok'=>0,'error'=>'stripe_customer', 'details'=>$cj ?: $raw]);
    exit;
  }
  $customer_id = $cj['id'] ?? null;

  if ($customer_id) {
    $up = $db->prepare("UPDATE users SET stripe_customer_id=:c WHERE user_id=:u");
    $up->bindValue(':c', $customer_id, SQLITE3_TEXT);
    $up->bindValue(':u', $user_id, SQLITE3_TEXT);
    $up->execute();
  }
}

$origin = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
        . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');

$success = $origin . '/account.php?stripe=success&session_id={CHECKOUT_SESSION_ID}#billing';
$cancel  = $origin . '/account.php?stripe=cancel#billing';

$params = [
  'mode' => 'subscription',
  'customer' => $customer_id,
  'client_reference_id' => $user_id,
  'success_url' => $success,
  'cancel_url' => $cancel,
  'line_items[0][price]' => stripe_price_id(),
  'line_items[0][quantity]' => 1,

  // Require a card up front even if trialing
  'payment_method_collection' => 'always',

  // 30-day free trial (bill after)
  'subscription_data[trial_period_days]' => (string)(defined('TRIAL_DAYS') ? TRIAL_DAYS : 30),

  'subscription_data[metadata][tenant]' => $user_id,
  'subscription_data[metadata][user_id]' => $user_id,
  'metadata[tenant]' => $user_id
];

// Allow promo codes (enable in Stripe dashboard too)
$params['allow_promotion_codes'] = 'true';

[$code, $sj, $raw] = stripe_api_request('POST', '/v1/checkout/sessions', $params);

if ($code < 200 || $code >= 300) {
  http_response_code(500);
  echo json_encode(['ok'=>0,'error'=>'stripe_session', 'details'=>$sj ?: $raw]);
  exit;
}

echo json_encode(['ok'=>1,'url'=>$sj['url'] ?? null,'id'=>$sj['id'] ?? null]);
