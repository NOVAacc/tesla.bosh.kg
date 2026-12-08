<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';

function ev_push_settings(): array {
  $file = dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.tesla-push-credentials.json';
  $remote = is_readable($file) ? json_decode(file_get_contents($file) ?: '',true) : null;
  return (is_array($remote) ? $remote : []) + ev_config();
}

function ev_push_base64(string $bytes): string {
  return rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');
}

function ev_apns_token(array $settings): string {
  static $token = '', $generated = 0;
  if ($generated > time()-3000) return $token;
  $now = time();
  $jwt = ev_push_base64(json_encode(['alg'=>'ES256','kid'=>$settings['APNS_KEY_ID']],JSON_THROW_ON_ERROR))
    .'.'.ev_push_base64(json_encode(['iss'=>$settings['APNS_TEAM_ID'],'iat'=>$now],JSON_THROW_ON_ERROR));
  if (!openssl_sign($jwt,$signature,$settings['APNS_PRIVATE_KEY'],OPENSSL_ALGO_SHA256)) {
    throw new RuntimeException('APNs signing failed');
  }
  if (strlen($signature) < 8 || $signature[0] !== "\x30" || ord($signature[1]) !== strlen($signature)-2) {
    throw new RuntimeException('Unexpected APNs signature format');
  }
  $offset = 2;
  $pair = '';
  for ($i = 0; $i < 2; $i++) {
    if (($signature[$offset] ?? '') !== "\x02" || !isset($signature[$offset+1])) {
      throw new RuntimeException('Unexpected APNs signature integer');
    }
    $length = ord($signature[$offset+1]);
    $integer = ltrim(substr($signature,$offset+2,$length),"\0");
    $offset += 2+$length;
    if ($length < 1 || $length > 33 || strlen($integer) > 32 || $offset > strlen($signature)) {
      throw new RuntimeException('Unexpected APNs signature size');
    }
    $pair .= str_pad($integer,32,"\0",STR_PAD_LEFT);
  }
  if ($offset !== strlen($signature)) throw new RuntimeException('Unexpected APNs signature length');
  $token = $jwt.'.'.ev_push_base64($pair);
  $generated = $now;
  return $token;
}

function ev_push_config(): ?array {
  static $config = false;
  if ($config !== false) return $config;
  $settings = ev_push_settings();
  $config = null;
  if (!function_exists('curl_version') || !(curl_version()['features'] & CURL_VERSION_HTTP2)) return null;
  if (!empty($settings['APNS_PRIVATE_KEY']) && !empty($settings['APNS_KEY_ID']) && !empty($settings['APNS_TEAM_ID'])) {
    return $config = $settings;
  }
  if (empty($settings['APNS_CERT_FILE']) || empty($settings['APNS_KEY_FILE'])) return null;
  if (!is_readable($settings['APNS_CERT_FILE']) || !is_readable($settings['APNS_KEY_FILE'])) return null;
  return $config = $settings;
}

function ev_push_session_key(): string {
  return hash('sha256', session_id());
}

function ev_send_ios_push(array $config, string $token, string $title = 'T.Bosh', string $body = 'У вас новое уведомление', ?string &$failure = null, ?int $expiresAt = null, ?string $smartId = null): bool {
  // Keep account and order details inside the authenticated inbox.
  $payload = json_encode([
    'aps'=>['alert'=>['title'=>$title,'body'=>$body], 'sound'=>'default'],
    'inbox'=>true,
  ] + ($smartId !== null ? ['smart_id'=>$smartId] : []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
  $headers = ['content-type: application/json','apns-topic: kg.bosh.tesla','apns-push-type: alert',
    'apns-priority: 10','apns-expiration: '.($expiresAt ?? time()+3600)];
  if ($smartId !== null) $headers[] = 'apns-collapse-id: smart-'.$smartId;
  return ev_send_apns_payload($config, $token, $payload, $headers, $failure);
}

function ev_send_apns_payload(array $config, string $token, string $payload, array $headers, ?string &$failure = null): bool {
  $hosts = match ($config['APNS_ENVIRONMENT'] ?? '') {
    'sandbox' => ['api.sandbox.push.apple.com'],
    'production' => ['api.push.apple.com'],
    default => ['api.push.apple.com','api.sandbox.push.apple.com'],
  };
  $tls = [];
  if (!empty($config['APNS_PRIVATE_KEY'])) {
    $headers[] = 'authorization: bearer '.ev_apns_token($config);
  } else {
    $tls = [CURLOPT_SSLCERT=>$config['APNS_CERT_FILE'],CURLOPT_SSLKEY=>$config['APNS_KEY_FILE'],
      CURLOPT_KEYPASSWD=>$config['APNS_KEY_PASSWORD'] ?? ''];
  }
  foreach ($hosts as $host) {
    $request = curl_init('https://'.$host.'/3/device/'.$token);
    curl_setopt_array($request, [
      CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$payload, CURLOPT_RETURNTRANSFER=>true,
      CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_2_0, CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>3,
      CURLOPT_HTTPHEADER=>$headers,
    ] + $tls);
    $response = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    $transport = curl_errno($request);
    curl_close($request);
    if ($status === 200) {
      $failure = null;
      return true;
    }
    $reason = is_string($response) ? (json_decode($response,true)['reason'] ?? '') : '';
    $environment = $host === 'api.push.apple.com' ? 'production' : 'sandbox';
    $failure = $environment.' '.($transport ? 'cURL '.$transport : 'HTTP '.$status);
    if (is_string($reason) && preg_match('/^[A-Za-z0-9]{1,50}$/D',$reason)) $failure .= ' '.$reason;
    if ($environment === 'production' && in_array($reason,['BadDeviceToken','BadEnvironmentKeyId'],true)) continue;
    break;
  }
  error_log('APNs delivery failed: '.$failure);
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
