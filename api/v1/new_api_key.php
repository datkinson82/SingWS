<?php
require_once __DIR__ . '/_common.inc';
session_start();
if (!isset($_SESSION['user_id'])) {
  json_out(['ok'=>false,'error'=>'not_logged_in'], 401);
}
$user_id = $_SESSION['user_id'];
$plain = issue_api_key($user_id, true);
json_out(['ok'=>true,'api_key'=>$plain]);
?>
