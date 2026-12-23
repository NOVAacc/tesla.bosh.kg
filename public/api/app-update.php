<?php
declare(strict_types=1);
require_once __DIR__.'/app-update-storage.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {header('Allow: GET');http_response_code(405);exit;}
try {
  $data=app_update_read();
  if (($_GET['channel']??'')==='apk') $data=['apk'=>$data['apk']];
  else unset($data['apk']);
  echo json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
catch(Throwable $e){http_response_code(503);echo '{"error":"unavailable"}';}
