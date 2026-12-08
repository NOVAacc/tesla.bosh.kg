<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ev_response(405,['error'=>'method_not_allowed']);
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
  ev_response(415,['error'=>'json_required']);
}
$data = ev_input();
foreach (['installation','session'] as $key) {
  if (!is_string($data[$key] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $data[$key])) {
    ev_response(422,['error'=>'invalid_identifier']);
  }
}
foreach (['appVersion','osVersion'] as $key) {
  if (!is_string($data[$key] ?? null) || !preg_match('/\A\d{1,6}(?:\.\d{1,6}){0,2}\z/', $data[$key])) {
    ev_response(422,['error'=>'invalid_version']);
  }
}
$model = $data['model'] ?? '';
$event = $data['event'] ?? '';
$push = $data['push'] ?? null;
if (!is_string($model) || !preg_match('/\A[A-Za-z0-9 .,()-]{1,40}\z/', $model)
    || !in_array($event, ['foreground','smart_search'], true) || ($push !== null && !is_bool($push))) {
  ev_response(422,['error'=>'invalid_payload']);
}
try {
  ev_session();
  $user = ev_user();
  session_write_close();
  $db = ev_db();
  $secret = (string)ev_config()['DB_PASSWORD'];
  $day = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bishkek')))->format('Y-m-d');
  $save = $db->prepare('INSERT INTO ios_analytics_sessions
    (day,installation_hash,session_hash,user_id,model,os_version,app_version,smart_search,push_allowed)
    VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
    user_id=COALESCE(VALUES(user_id),user_id), model=VALUES(model),
    os_version=VALUES(os_version), app_version=VALUES(app_version),
    smart_search=GREATEST(smart_search,VALUES(smart_search)), push_allowed=COALESCE(VALUES(push_allowed),push_allowed)');
  $save->execute([$day,hash_hmac('sha256',$data['installation'],$secret,true),
    hash_hmac('sha256',$data['session'],$secret,true),$user['id'] ?? null,$model,$data['osVersion'],
    $data['appVersion'],(int)($event === 'smart_search'),$push === null ? null : (int)$push]);
  ev_response(200,['ok'=>true]);
} catch (Throwable $e) {
  error_log('iOS analytics ingestion: '.$e->getCode());
  ev_response(503,['error'=>'analytics_unavailable']);
}
