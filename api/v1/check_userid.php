<?php
require_once __DIR__ . '/_common.inc';

$user = norm_user_id($_GET['user'] ?? $_GET['user_id'] ?? '');
if ($user === '') json_out(['ok'=>false,'error'=>'missing_user'], 400);

if (!is_valid_user_id($user)) {
  json_out(['ok'=>true,'user_id'=>$user,'available'=>false,'reason'=>'invalid_format']);
}
if (is_reserved_user_id($user)) {
  json_out(['ok'=>true,'user_id'=>$user,'available'=>false,'reason'=>'reserved']);
}

$exists = user_exists($user) || tenant_folder_exists($user);
if ($exists) {
  $sugs = [];
  for ($i=2; $i<=6; $i++) $sugs[] = $user . $i;
  json_out(['ok'=>true,'user_id'=>$user,'available'=>false,'reason'=>'taken','suggestions'=>$sugs]);
}

json_out(['ok'=>true,'user_id'=>$user,'available'=>true]);
?>
