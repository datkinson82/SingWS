<?php
require_once __DIR__ . '/../../../config.inc';
require_once __DIR__ . '/../../../stripe_config.inc';

function stripe_api_request($method, $path, $params = []) {
  $url = 'https://api.stripe.com' . $path;

  $ch = curl_init();
  $opts = [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_USERPWD => stripe_secret_key() . ':',
    CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']
  ];

  if ($method === 'GET') {
    if (!empty($params)) {
      $opts[CURLOPT_URL] = $url . '?' . http_build_query($params);
    }
  } else {
    $opts[CURLOPT_POSTFIELDS] = http_build_query($params);
  }

  curl_setopt_array($ch, $opts);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  $json = json_decode($body, true);
  return [$code, $json, $body];
}

function ensure_stripe_columns(SQLite3 $db) {
  $cols = [];
  $res = $db->query("PRAGMA table_info(users)");
  while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $cols[$row['name']] = true;
  }
  $to_add = [];
  if (!isset($cols['stripe_customer_id'])) $to_add[] = "ALTER TABLE users ADD COLUMN stripe_customer_id TEXT";
  if (!isset($cols['stripe_sub_id'])) $to_add[] = "ALTER TABLE users ADD COLUMN stripe_sub_id TEXT";
  if (!isset($cols['stripe_status'])) $to_add[] = "ALTER TABLE users ADD COLUMN stripe_status TEXT";
  if (!isset($cols['paypal_sub_id'])) $to_add[] = "ALTER TABLE users ADD COLUMN paypal_sub_id TEXT"; // tolerate older schema refs
  foreach ($to_add as $sql) { @$db->exec($sql); }
}

function stripe_verify_signature($payload, $sig_header, $secret, $tolerance = 300) {
  // Stripe-Signature: t=timestamp,v1=signature,...
  if (!$sig_header || !$secret) return false;
  $parts = [];
  foreach (explode(',', $sig_header) as $kv) {
    $kv = trim($kv);
    if (strpos($kv, '=') !== false) {
      [$k,$v] = explode('=', $kv, 2);
      $parts[$k][] = $v;
    }
  }
  $t = $parts['t'][0] ?? null;
  $v1s = $parts['v1'] ?? [];
  if (!$t || empty($v1s)) return false;

  if (abs(time() - intval($t)) > $tolerance) {
    // still allow in dev sometimes, but return false for safety
    return false;
  }

  $signed = $t . '.' . $payload;
  $expected = hash_hmac('sha256', $signed, $secret);
  foreach ($v1s as $v1) {
    if (hash_equals($expected, $v1)) return true;
  }
  return false;
}
