<?php
require_once __DIR__ . '/stripe_http.inc';

$payload = file_get_contents('php://input');
$sig = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

if (!stripe_verify_signature($payload, $sig, stripe_webhook_secret())) {
  http_response_code(400);
  echo json_encode(['ok'=>0,'error'=>'bad_signature']);
  exit;
}

$event = json_decode($payload, true);
$type = $event['type'] ?? '';

$db = new SQLite3(USERS_DB);
$db->busyTimeout(5000);
ensure_stripe_columns($db);


// --- Tenant provisioning (copy tenants/_template -> tenants/<user_id>) ---
function _safe_slug($s) {
  $s = trim((string)$s);
  if ($s === '') return null;
  if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $s)) return null;
  return $s;
}
function _rcopy_dir($src, $dst) {
  if (!is_dir($src)) return false;
  if (!is_dir($dst)) @mkdir($dst, 0775, true);
  $it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
  );
  foreach ($it as $item) {
    $target = $dst . DIRECTORY_SEPARATOR . $it->getSubPathName();
    if ($item->isDir()) {
      if (!is_dir($target)) @mkdir($target, 0775, true);
    } else {
      if (!file_exists($target)) @copy($item->getPathname(), $target);
    }
  }
  return true;
}
function ensure_tenant_provisioned($user_id) {
  $slug = _safe_slug($user_id);
  if (!$slug) return false;

  $root = realpath(__DIR__ . '/../../../'); // htdocs
  if (!$root) return false;

  $tenantsDir = $root . DIRECTORY_SEPARATOR . 'tenants';
  $tenantDir  = $tenantsDir . DIRECTORY_SEPARATOR . $slug;
  $dbPath     = $tenantDir . DIRECTORY_SEPARATOR . 'okjweb.db';

  if (file_exists($dbPath)) return true;

  if (!is_dir($tenantDir)) @mkdir($tenantDir, 0775, true);

  $src1 = $tenantsDir . DIRECTORY_SEPARATOR . '_template';
  $src2 = $tenantsDir . DIRECTORY_SEPARATOR . 'template';
  $src3 = $tenantsDir . DIRECTORY_SEPARATOR . 'default';

  if (is_dir($src1)) _rcopy_dir($src1, $tenantDir);
  elseif (is_dir($src2)) _rcopy_dir($src2, $tenantDir);
  elseif (is_dir($src3)) _rcopy_dir($src3, $tenantDir);

  if (!file_exists($dbPath)) {
    $fallback = $root . DIRECTORY_SEPARATOR . 'okjweb.db';
    if (file_exists($fallback)) @copy($fallback, $dbPath);
  }

  return file_exists($dbPath);
}


// Helpers
function set_paid(SQLite3 $db, $user_id, $sub_id=null, $customer_id=null, $status=null) {
  // Treat 'trialing' as an active trial; everything else counts as paid/active.
  $plan = ($status === 'trialing') ? 'trial' : 'paid';
  $sql = "UPDATE users SET plan='{$plan}', status='active'";
  if ($sub_id !== null) $sql .= ", stripe_sub_id=:s";
  if ($customer_id !== null) $sql .= ", stripe_customer_id=:c";
  if ($status !== null) $sql .= ", stripe_status=:st";
  $sql .= " WHERE user_id=:u";

  $st = $db->prepare($sql);
  $st->bindValue(':u', $user_id, SQLITE3_TEXT);
  if ($sub_id !== null) $st->bindValue(':s', $sub_id, SQLITE3_TEXT);
  if ($customer_id !== null) $st->bindValue(':c', $customer_id, SQLITE3_TEXT);
  if ($status !== null) $st->bindValue(':st', $status, SQLITE3_TEXT);
  $st->execute();

  // Provision tenant folder + okjweb.db now that billing is active
  ensure_tenant_provisioned($user_id);
}

function set_not_paid(SQLite3 $db, $user_id, $status=null) {
  $sql = "UPDATE users SET plan='trial'";
  if ($status !== null) $sql .= ", stripe_status=:st";
  $sql .= " WHERE user_id=:u";
  $st = $db->prepare($sql);
  $st->bindValue(':u', $user_id, SQLITE3_TEXT);
  if ($status !== null) $st->bindValue(':st', $status, SQLITE3_TEXT);
  $st->execute();
}

if ($type === 'checkout.session.completed') {
  $obj = $event['data']['object'] ?? [];
  $user_id = $obj['client_reference_id'] ?? ($obj['metadata']['tenant'] ?? null);
  $customer_id = $obj['customer'] ?? null;
  $sub_id = $obj['subscription'] ?? null;
  if ($user_id) set_paid($db, $user_id, $sub_id, $customer_id, 'active');
}
elseif ($type === 'invoice.paid') {
  $obj = $event['data']['object'] ?? [];
  $sub_id = $obj['subscription'] ?? null;
  // If we stored sub_id earlier, we can mark paid on renewal.
  if ($sub_id) {
    $st = $db->prepare("SELECT user_id FROM users WHERE stripe_sub_id=:s LIMIT 1");
    $st->bindValue(':s', $sub_id, SQLITE3_TEXT);
    $row = $st->execute()->fetchArray(SQLITE3_ASSOC);
    if ($row && !empty($row['user_id'])) set_paid($db, $row['user_id'], $sub_id, null, 'active');
  }
}
elseif ($type === 'customer.subscription.deleted' || $type === 'customer.subscription.updated' || $type === 'customer.subscription.created') {
  $obj = $event['data']['object'] ?? [];
  $sub_id = $obj['id'] ?? null;
  $status = $obj['status'] ?? null; // canceled, unpaid, past_due, active
  if ($sub_id) {
    $st = $db->prepare("SELECT user_id FROM users WHERE stripe_sub_id=:s LIMIT 1");
    $st->bindValue(':s', $sub_id, SQLITE3_TEXT);
    $row = $st->execute()->fetchArray(SQLITE3_ASSOC);
    if ($row && !empty($row['user_id'])) {
      if ($status === 'active' || $status === 'trialing') {
        set_paid($db, $row['user_id'], $sub_id, null, $status);
      } else {
        set_not_paid($db, $row['user_id'], $status);
      }
    }
  }
}

echo json_encode(['ok'=>1]);
