<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';

function ev_push_config(): ?array {
  static $config = false;
  if ($config !== false) return $config;
  $settings = ev_config();
  $config = null;
  if (empty($settings['APNS_CERT_FILE']) || empty($settings['APNS_KEY_FILE'])) return null;
  if (!function_exists('curl_version') || !(curl_version()['features'] & CURL_VERSION_HTTP2)) return null;
  if (!is_readable($settings['APNS_CERT_FILE']) || !is_readable($settings['APNS_KEY_FILE'])) return null;
  return $config = $settings;
}

function ev_push_session_key(): string {
  return hash('sha256', session_id());
}

function ev_send_ios_push(array $config, string $token, string $title = 'T.Bosh', string $body = 'У вас новое уведомление'): bool {
  // Keep account and order details inside the authenticated inbox.
  $payload = json_encode([
    'aps'=>['alert'=>['title'=>$title,'body'=>$body], 'sound'=>'default'],
    'inbox'=>true,
  ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
  foreach (['api.push.apple.com', 'api.sandbox.push.apple.com'] as $host) {
    $request = curl_init('https://'.$host.'/3/device/'.$token);
    curl_setopt_array($request, [
      CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$payload, CURLOPT_RETURNTRANSFER=>true,
      CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_2_0, CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>3,
      CURLOPT_SSLCERT=>$config['APNS_CERT_FILE'], CURLOPT_SSLKEY=>$config['APNS_KEY_FILE'],
      CURLOPT_KEYPASSWD=>$config['APNS_KEY_PASSWORD'] ?? '',
      CURLOPT_HTTPHEADER=>['content-type: application/json','apns-topic: kg.bosh.tesla','apns-push-type: alert','apns-expiration: '.(time()+3600)],
    ]);
    $response = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    curl_close($request);
    if ($status === 200) return true;
    $reason = is_string($response) ? (json_decode($response,true)['reason'] ?? '') : '';
    if ($host === 'api.push.apple.com' && $reason === 'BadDeviceToken') continue;
    if (in_array($reason, ['BadDeviceToken','Unregistered'], true)) return false;
    error_log('APNs delivery failed with HTTP status '.$status);
    return false;
  }
  return false;
}

function ev_notify_order_status(array $row, int $revision, string $status): void {
  $userId = (int)($row['user_id'] ?? 0);
  if ($userId < 1) return;
  try {
    $db = ev_db();
    $insert = $db->prepare('INSERT INTO user_notifications (user_id,event_key,title,body) VALUES (?,?,?,?)
      ON DUPLICATE KEY UPDATE id=id');
    $insert->execute([$userId,'order:'.$row['id'].':'.$revision,'Статус заказа обновлён','Новый статус заказа: '.$status.'.']);
    if (!$insert->rowCount() || !($config = ev_push_config())) return;

    $query = $db->prepare('SELECT token FROM ios_push_devices WHERE user_id=? AND expires_at>?');
    $query->execute([$userId,time()]);
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $token) ev_send_ios_push($config,$token);
  } catch (Throwable $error) {
    error_log('Could not create or send an order status notification');
  }
}
