<?php
require_once __DIR__ . '/../../config.inc';

function json_out($arr, $code = 200) {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($arr);
  exit;
}

function _col_info(SQLite3 $db, $table) {
  $out = [];
  $q = $db->query("PRAGMA table_info(" . $db->escapeString($table) . ")");
  if (!$q) return $out;
  while ($r = $q->fetchArray(SQLITE3_ASSOC)) {
    $name = $r['name'] ?? '';
    if ($name !== '') $out[$name] = $r;
  }
  return $out;
}

function _has_col(SQLite3 $db, $table, $col) {
  $info = _col_info($db, $table);
  return array_key_exists($col, $info);
}

function _ensure_col(SQLite3 $db, $table, $col, $ddl) {
  if (!_has_col($db, $table, $col)) {
    $db->exec("ALTER TABLE $table ADD COLUMN $ddl");
  }
}

function users_db() {
  $db = new SQLite3(USERS_DB);
  $db->busyTimeout(5000);

  $schema = __DIR__ . '/../../schema.sql';
  if (file_exists($schema)) {
    $db->exec(file_get_contents($schema));
  }

  // Ensure api_keys exists at least minimally
  $db->exec("CREATE TABLE IF NOT EXISTS api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id TEXT NOT NULL
  )");

  // Legacy installs may use key_hash (NOT NULL). Newer use api_key_hash.
  $info = _col_info($db, 'api_keys');

  if (!isset($info['key_hash']) && !isset($info['api_key_hash'])) {
    _ensure_col($db, 'api_keys', 'api_key_hash', 'api_key_hash TEXT');
    $info = _col_info($db, 'api_keys');
  }

  // Make sure created_at + is_active exist (used everywhere)
  _ensure_col($db, 'api_keys', 'created_at', 'created_at INTEGER NOT NULL DEFAULT 0');
  _ensure_col($db, 'api_keys', 'is_active', 'is_active INTEGER NOT NULL DEFAULT 1');

  // Low-security plaintext table for display
  $db->exec("CREATE TABLE IF NOT EXISTS api_keys_plain (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id TEXT NOT NULL,
    api_key_plain TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
  )");
  $db->exec("CREATE INDEX IF NOT EXISTS idx_api_keys_plain_user_active ON api_keys_plain(user_id, is_active, created_at)");

  return $db;
}

function _rand_token($bytes = 24) {
  return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function _api_hash_columns(SQLite3 $db) {
  // Return which hash columns exist and whether key_hash is NOT NULL (legacy)
  $info = _col_info($db, 'api_keys');
  $has_key_hash = isset($info['key_hash']);
  $has_api_key_hash = isset($info['api_key_hash']);
  $key_hash_notnull = $has_key_hash ? ((int)($info['key_hash']['notnull'] ?? 0) === 1) : false;
  return [$has_key_hash, $has_api_key_hash, $key_hash_notnull];
}

function issue_api_key($user_id, $revoke_old = false) {
  $db = users_db();
  $now = time();
  $plain = _rand_token(24);
  $hash = hash('sha256', $plain);

  [$has_key_hash, $has_api_key_hash, $key_hash_notnull] = _api_hash_columns($db);

  if ($revoke_old) {
    $st0 = $db->prepare("UPDATE api_keys SET is_active=0 WHERE user_id=:u");
    $st0->bindValue(":u", $user_id, SQLITE3_TEXT);
    $st0->execute();
    $st0->close();

    $st0b = $db->prepare("UPDATE api_keys_plain SET is_active=0 WHERE user_id=:u");
    $st0b->bindValue(":u", $user_id, SQLITE3_TEXT);
    $st0b->execute();
    $st0b->close();
  }

  // Build INSERT that satisfies legacy NOT NULL key_hash if present.
  $cols = ["user_id", "created_at", "is_active"];
  $vals = [":u", ":t", "1"];
  if ($has_api_key_hash) {
    $cols[] = "api_key_hash";
    $vals[] = ":h";
  }
  if ($has_key_hash) {
    // Always set key_hash too if it exists (prevents NOT NULL failures)
    $cols[] = "key_hash";
    $vals[] = ":h";
  }

  $sql = "INSERT INTO api_keys(" . implode(",", $cols) . ") VALUES(" . implode(",", $vals) . ")";
  $st = $db->prepare($sql);
  $st->bindValue(":u", $user_id, SQLITE3_TEXT);
  $st->bindValue(":t", $now, SQLITE3_INTEGER);
  $st->bindValue(":h", $hash, SQLITE3_TEXT);
  $st->execute();
  $st->close();

  $stp = $db->prepare("INSERT INTO api_keys_plain(user_id, api_key_plain, created_at, is_active) VALUES(:u,:p,:t,1)");
  $stp->bindValue(":u", $user_id, SQLITE3_TEXT);
  $stp->bindValue(":p", $plain, SQLITE3_TEXT);
  $stp->bindValue(":t", $now, SQLITE3_INTEGER);
  $stp->execute();
  $stp->close();

  $db->close();
  return $plain;
}

function get_active_api_key_plain($user_id) {
  $db = users_db();
  $st = $db->prepare("SELECT api_key_plain FROM api_keys_plain WHERE user_id=:u AND is_active=1 ORDER BY created_at DESC, id DESC LIMIT 1");
  $st->bindValue(":u", $user_id, SQLITE3_TEXT);
  $rs = $st->execute();
  $row = $rs->fetchArray(SQLITE3_ASSOC) ?: [];
  $rs->finalize();
  $st->close();
  $db->close();
  return $row['api_key_plain'] ?? null;
}

function validate_api_key($user_id, $plain_key) {
  if (!$plain_key) return false;
  $hash = hash('sha256', $plain_key);
  $db = users_db();

  [$has_key_hash, $has_api_key_hash, $key_hash_notnull] = _api_hash_columns($db);
  $hash_col = $has_key_hash ? "key_hash" : "api_key_hash"; // prefer legacy if present

  $st = $db->prepare("SELECT 1 FROM api_keys WHERE user_id=:u AND $hash_col=:h AND is_active=1 LIMIT 1");
  $st->bindValue(":u", $user_id, SQLITE3_TEXT);
  $st->bindValue(":h", $hash, SQLITE3_TEXT);
  $rs = $st->execute();
  $ok = (bool)$rs->fetchArray(SQLITE3_NUM);
  $rs->finalize();
  $st->close();
  $db->close();
  return $ok;
}

// --- added: user existence helper (required by check_userid.php / signup) ---
if (!function_exists('user_exists')) {
  function user_exists(string $user_id): bool {
    $u = function_exists('norm_user_id') ? norm_user_id($user_id) : strtolower(trim($user_id));
    if ($u === '') return false;

    // Prefer existing helper if present
    if (function_exists('users_db')) {
      $db = users_db();
    } elseif (function_exists('db_users')) {
      $db = db_users();
    } else {
      // fallback
      $db = new SQLite3(USERS_DB);
      $db->busyTimeout(5000);
    }

    $st = $db->prepare("SELECT 1 FROM users WHERE user_id=:u LIMIT 1");
    $st->bindValue(':u', $u, SQLITE3_TEXT);
    $rs = $st->execute();

    $ok = false;
    if ($rs) {
      $ok = (bool)$rs->fetchArray(SQLITE3_NUM);
      $rs->finalize();
    }
    $st->close();
    $db->close();
    return $ok;
  }
}

// --- added: tenant folder existence helper (required by check_userid.php) ---
if (!function_exists('tenant_folder_exists')) {
  function tenant_folder_exists(string $user_id): bool {
    $u = function_exists('norm_user_id') ? norm_user_id($user_id) : strtolower(trim($user_id));
    if ($u === '') return false;

    // TENANTS_DIR should be defined in config.inc
    $base = defined('TENANTS_DIR') ? rtrim(TENANTS_DIR, "/\\") : rtrim(__DIR__ . '/../../tenants', "/\\");
    $path = $base . DIRECTORY_SEPARATOR . $u;
    return is_dir($path);
  }
}

// Compatibility alias: some endpoints call db_users()
if (!function_exists('db_users')) {
  function db_users() {
    return users_db();
  }
}

// Compatibility: promo system not enabled yet
if (!function_exists('check_promo')) {
  function check_promo($code, $email = '', $user_id = '') {
    // Return a consistent "no promo" result
    return [
      'ok' => true,
      'applied' => false,
      'code' => '',
      'plan' => '',
      'days' => 0,
      'error' => null,
    ];
  }
}

// Compatibility: recursive directory copy used by signup
if (!function_exists('copy_dir_recursive')) {
  function copy_dir_recursive(string $src, string $dst): bool {
    if (!is_dir($src)) return false;

    if (!is_dir($dst)) {
      if (!mkdir($dst, 0775, true)) return false;
    }

    $items = scandir($src);
    if ($items === false) return false;

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') continue;

      $from = $src . DIRECTORY_SEPARATOR . $item;
      $to   = $dst . DIRECTORY_SEPARATOR . $item;

      // Skip OS junk
      if ($item === '.DS_Store' || str_starts_with($item, '._')) continue;

      if (is_dir($from)) {
        if (!copy_dir_recursive($from, $to)) return false;
      } else {
        if (!copy($from, $to)) return false;
        @chmod($to, 0664);
      }
    }

    // Ensure dir perms are reasonable
    @chmod($dst, 0775);
    return true;
  }
}
?>
