<?php
require_once __DIR__ . '/_common.inc';

try {
  $db = db_users();
  $db->exec(file_get_contents(__DIR__ . '/../../schema.sql'));
  $db->close();
  echo "OK\n";
} catch (Exception $e) {
  http_response_code(500);
  echo "ERR: " . $e->getMessage();
}
?>
