<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__).'/public/api/fcm-push.php';

try {
  $input = json_decode(file_get_contents($argv[1]) ?: '',true,512,JSON_THROW_ON_ERROR);
  $file = dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.tesla-push-credentials.json';
  $stored = is_readable($file) ? json_decode(file_get_contents($file) ?: '',true,512,JSON_THROW_ON_ERROR) : [];
  $next = $stored;
  $apple = ['APNS_PRIVATE_KEY','APNS_KEY_ID','APNS_TEAM_ID'];
  $appleCount = count(array_filter(array_intersect_key($input,array_flip($apple))));
  if ($appleCount === count($apple)) {
    $input['APNS_PRIVATE_KEY'] = trim(preg_replace('/^\xEF\xBB\xBF/','',$input['APNS_PRIVATE_KEY']));
    $input['APNS_KEY_ID'] = strtoupper(trim($input['APNS_KEY_ID']));
    $input['APNS_TEAM_ID'] = strtoupper(trim($input['APNS_TEAM_ID']));
    $mode = strtolower(trim($input['APNS_ENVIRONMENT'] ?? ''));
    if (!preg_match('/^[A-Z0-9]{10}$/D',$input['APNS_KEY_ID'])) {
      throw new RuntimeException('APNS_KEY_ID must be the 10-character Apple Key ID.');
    }
    if (!preg_match('/^[A-Z0-9]{10}$/D',$input['APNS_TEAM_ID'])) {
      throw new RuntimeException('APNS_TEAM_ID must be the 10-character Apple Team ID.');
    }
    if (in_array($mode,['both','sandbox & production','sandbox and production'],true)) $mode = '';
    if (!in_array($mode,['','production','sandbox'],true)) {
      throw new RuntimeException('APNS_ENVIRONMENT must be production or sandbox, or omitted for both.');
    }
    $key = @openssl_pkey_get_private($input['APNS_PRIVATE_KEY']);
    $details = $key ? openssl_pkey_get_details($key) : [];
    if (($details['ec']['curve_name'] ?? '') !== 'prime256v1') {
      throw new RuntimeException('APNS_PRIVATE_KEY must contain the complete P-256 APNs .p8 file.');
    }
    $next = array_intersect_key($input,array_flip($apple)) + $next;
    $next['APNS_ENVIRONMENT'] = $mode;
    ev_apns_token($next);
    echo "APNs credentials validated locally.\n";
  } elseif ($appleCount > 0) {
    echo "APNs credentials incomplete. Existing configuration preserved.\n";
  }

  if (!empty($input['FCM_SERVICE_ACCOUNT_JSON'])) {
    $account = json_decode($input['FCM_SERVICE_ACCOUNT_JSON'],true);
    if (!is_array($account) || !preg_match('/^[a-z0-9-]+$/D',$account['project_id'] ?? '') ||
        !filter_var($account['client_email'] ?? '',FILTER_VALIDATE_EMAIL) ||
        empty($account['private_key']) || !@openssl_pkey_get_private($account['private_key'])) {
      throw new RuntimeException('Firebase service account JSON is invalid.');
    }
    ev_fcm_access_token($account);
    $next['FCM_SERVICE_ACCOUNT_JSON'] = $input['FCM_SERVICE_ACCOUNT_JSON'];
    echo "Firebase OAuth token exchange passed.\n";
  }

  $web = $input['FCM_WEB_CONFIG'] ?? '';
  $vapid = $input['FCM_WEB_VAPID_KEY'] ?? '';
  if ($web !== '' && $vapid !== '') {
    $browser = json_decode($web,true);
    $account = json_decode($next['FCM_SERVICE_ACCOUNT_JSON'] ?? '',true) ?: ev_fcm_config();
    if (!$account || !is_array($browser) || ($browser['projectId'] ?? '') !== $account['project_id'] ||
        empty($browser['apiKey']) || empty($browser['appId']) || empty($browser['messagingSenderId']) ||
        !preg_match('/^[A-Za-z0-9_-]{87}$/D',$vapid)) {
      throw new RuntimeException('Firebase web settings or VAPID public key are invalid.');
    }
    $next['FCM_WEB_CONFIG'] = $web;
    $next['FCM_WEB_VAPID_KEY'] = $vapid;
    echo "Firebase web settings validated locally.\n";
  } elseif ($web !== '' || $vapid !== '') {
    echo "Firebase web settings incomplete. Existing configuration preserved.\n";
  }

  if ($next !== $stored) {
    umask(0077);
    $tmp = tempnam(dirname($file),'.tesla-push-');
    if ($tmp === false) throw new RuntimeException('Could not stage push credentials.');
    try {
      if (file_put_contents($tmp,json_encode($next,JSON_THROW_ON_ERROR)) === false ||
          !chmod($tmp,0600) || !rename($tmp,$file)) {
        throw new RuntimeException('Could not save push credentials.');
      }
    } finally {
      if (is_file($tmp)) unlink($tmp);
    }
  }
} catch (Throwable $error) {
  // All expected validation messages are static. PHP parse and I/O errors may contain sensitive data.
  fwrite(STDERR,$error instanceof RuntimeException && !($error instanceof PDOException)
    ? $error->getMessage().PHP_EOL : "Push credential installation failed.\n");
  exit(1);
}
