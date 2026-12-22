<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
require_once __DIR__.'/push-campaigns.php';

$db = ev_db();
if (in_array('--check',$argv,true)) {
  foreach (['user_notifications','ios_push_devices','fcm_push_devices','push_campaigns','push_campaign_deliveries','smart_searches'] as $table) {
    $db->query('SELECT 1 FROM '.$table.' LIMIT 0');
  }
  $db->query('SELECT provider_reason FROM push_campaign_deliveries LIMIT 0');
  $apns = ev_push_config();
  if ($apns) echo 'APNs environment: '.(($apns['APNS_ENVIRONMENT'] ?? '') ?: 'production + sandbox').PHP_EOL;
  foreach (array_keys(EV_PUSH_PLATFORMS) as $platform) {
    echo $platform.': '.(isset(ev_push_platforms_available()[$platform]) ? 'configured' : 'credentials missing').PHP_EOL;
  }
  // Check credentials and send permission without delivering a notification.
  if ($account = ev_fcm_config()) {
    try {
      [$status] = ev_fcm_request(
        'https://fcm.googleapis.com/v1/projects/'.$account['project_id'].'/messages:send',
        json_encode(['validate_only'=>true,'message'=>[
          'topic'=>'bosh-config-check','data'=>['check'=>'1']
        ]], JSON_THROW_ON_ERROR),
        ['Content-Type: application/json','Authorization: Bearer '.ev_fcm_access_token($account)]
      );
      echo 'FCM validation HTTP '.(int)$status.PHP_EOL;
    } catch (Throwable $error) {
      echo 'FCM authorization check failed'.PHP_EOL;
    }
  }
  $devices = $db->prepare("SELECT COUNT(*) FROM fcm_push_devices WHERE platform='android' AND expires_at>?");
  $devices->execute([time()]);
  echo 'Active Android registrations: '.(int)$devices->fetchColumn().PHP_EOL;
  exit;
}
if ((int)$db->query("SELECT GET_LOCK('tesla_bosh_push_dispatch',0)")->fetchColumn() !== 1) exit;
try {
  $deadline = microtime(true)+45;
  $rows = $db->query("SELECT d.*,s.id AS smart_id,c.title,c.body,c.expires_at,UNIX_TIMESTAMP(c.created_at) AS created
    FROM push_campaign_deliveries d JOIN push_campaigns c ON c.id=d.campaign_id
    LEFT JOIN smart_searches s ON s.campaign_id=c.id
    WHERE d.status='queued' ORDER BY d.id LIMIT 50")->fetchAll();
  $finish = $db->prepare("UPDATE push_campaign_deliveries SET status=?,provider_reason=?,token='' WHERE id=?");
  foreach ($rows as $row) {
    if (microtime(true) >= $deadline) break;
    $ios = $row['platform'] === 'ios';
    $table = $ios ? 'ios_push_devices' : 'fcm_push_devices';
    $device = $db->prepare("SELECT 1 FROM ".$table." WHERE token=? AND user_id=? AND expires_at>?"
      .($ios ? '' : ' AND platform=?'));
    $args = [$row['token'],$row['user_id'],time()];
    if (!$ios) $args[] = $row['platform'];
    $device->execute($args);
    $expiry = (int) ($row['expires_at'] ?? 0);
    if (($expiry && $expiry <= time()) || (int)$row['created'] < time()-86400 || !$device->fetchColumn()) {
      $finish->execute(['skipped',null,$row['id']]);
      continue;
    }
    try {
      $config = $ios ? ev_push_config() : ev_fcm_config();
      $failure = $config ? null : 'Provider configuration unavailable';
      $accepted = $config && ($ios
        ? ev_send_ios_push($config,$row['token'],$row['title'],$row['body'],$failure,$expiry ?: null, isset($row['smart_id']) ? (string) $row['smart_id'] : null)
        : ev_send_fcm_push($config,$row));
      $finish->execute([$accepted ? 'accepted' : 'failed',$failure,$row['id']]);
    } catch (Throwable $error) {
      error_log('Push dispatch failed for delivery '.$row['id']);
      $finish->execute(['failed','Provider request failed',$row['id']]);
    }
  }
} finally {
  $db->query("SELECT RELEASE_LOCK('tesla_bosh_push_dispatch')");
}
