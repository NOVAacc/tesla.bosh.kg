<?php
declare(strict_types=1);
require_once __DIR__.'/notifications.php';

function ev_fcm_config(): ?array {
  static $account = false;
  if ($account !== false) return $account;
  $settings = ev_push_settings();
  $file = trim($settings['FCM_SERVICE_ACCOUNT_FILE'] ?? '');
  $account = null;
  if (!function_exists('curl_init')) return null;
  $json = trim($settings['FCM_SERVICE_ACCOUNT_JSON'] ?? '');
  $fallback = $file === '' && $json === '';
  if ($fallback) {
    $file = dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.bosh-firebase.json';
  }
  if ($json === '' && is_file($file) && is_readable($file)) $json = file_get_contents($file);
  $data = json_decode($json ?: '',true);
  if (!is_array($data) || !preg_match('/^[a-z0-9-]+$/D',$data['project_id'] ?? '') ||
      empty($data['client_email']) || empty($data['private_key'])) return null;
  if ($fallback && (($data['type'] ?? '') !== 'service_account' || $data['project_id'] !== 'bosh-charge')) return null;
  return $account = $data;
}

function ev_fcm_web_config(): ?array {
  $account = ev_fcm_config();
  $env = ev_push_settings();
  $client = json_decode($env['FCM_WEB_CONFIG'] ?? '',true);
  $vapid = $env['FCM_WEB_VAPID_KEY'] ?? '';
  if (!$account || !is_array($client) || ($client['projectId'] ?? '') !== $account['project_id'] ||
      empty($client['apiKey']) || empty($client['appId']) || empty($client['messagingSenderId']) ||
      !preg_match('/^[A-Za-z0-9_-]+$/D',$vapid)) return null;
  return ['config'=>array_intersect_key($client,array_flip(['apiKey','projectId','appId','messagingSenderId'])),'vapidKey'=>$vapid];
}

function ev_fcm_request(string $url, string $body, array $headers): array {
  $request = curl_init($url);
  curl_setopt_array($request, [
    CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body, CURLOPT_RETURNTRANSFER=>true,
    CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>8, CURLOPT_HTTPHEADER=>$headers,
  ]);
  $response = curl_exec($request);
  $status = curl_getinfo($request,CURLINFO_RESPONSE_CODE);
  curl_close($request);
  return [$status,is_string($response) ? json_decode($response,true) : null];
}

function ev_fcm_access_token(array $account): string {
  static $cached = '', $expires = 0;
  if ($expires > time()) return $cached;
  $base64 = static fn(string $value): string => rtrim(strtr(base64_encode($value),'+/','-_'),'=');
  $issued = time();
  $url = 'https://oauth2.googleapis.com/token';
  $jwt = $base64('{"alg":"RS256","typ":"JWT"}').'.'.$base64(json_encode([
    'iss'=>$account['client_email'], 'scope'=>'https://www.googleapis.com/auth/firebase.messaging',
    'aud'=>$url, 'iat'=>$issued, 'exp'=>$issued+3600,
  ],JSON_THROW_ON_ERROR));
  if (!openssl_sign($jwt,$signature,$account['private_key'],OPENSSL_ALGO_SHA256)) {
    throw new RuntimeException('Could not sign Firebase credentials');
  }
  [$status,$response] = ev_fcm_request($url,http_build_query([
    'grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt.'.'.$base64($signature),
  ]),['Content-Type: application/x-www-form-urlencoded']);
  if ($status !== 200 || empty($response['access_token'])) {
    throw new RuntimeException('Firebase authorization failed');
  }
  $expires = $issued + max(0,(int)($response['expires_in'] ?? 0)-60);
  return $cached = $response['access_token'];
}

function ev_send_fcm_push(array $account, array $delivery): bool {
  $message = [
    'token'=>$delivery['token'],
    'notification'=>['title'=>$delivery['title'],'body'=>$delivery['body']],
    'data'=>['inbox'=>'true'] + (isset($delivery['smart_id']) ? ['smart_id'=>(string) $delivery['smart_id']] : []),
  ];
  $ttl = isset($delivery['expires_at']) ? max(0, (int) $delivery['expires_at'] - time()) : 3600;
  if ($delivery['platform'] === 'web') {
    $message['webpush'] = ['headers'=>['TTL'=>(string) $ttl], 'fcm_options'=>['link'=>isset($delivery['smart_id']) ? 'https://tesla.bosh.kg/?smart='.(int) $delivery['smart_id'] : 'https://tesla.bosh.kg/account.html#notifications']];
  } else {
    $message['android'] = ['ttl'=>$ttl.'s'];
    if (isset($delivery['smart_id'])) $message['android']['notification'] = ['tag'=>'smart-'.$delivery['smart_id']];
  }
  [$status,$response] = ev_fcm_request(
    'https://fcm.googleapis.com/v1/projects/'.$account['project_id'].'/messages:send',
    json_encode(['message'=>$message],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
    ['Content-Type: application/json','Authorization: Bearer '.ev_fcm_access_token($account)]
  );
  if ($status === 200) return true;
  foreach ($response['error']['details'] ?? [] as $detail) {
    if (($detail['errorCode'] ?? '') !== 'UNREGISTERED') continue;
    ev_db()->prepare('DELETE FROM fcm_push_devices WHERE token=? AND user_id=?')
      ->execute([$delivery['token'],$delivery['user_id']]);
    break;
  }
  return false;
}
