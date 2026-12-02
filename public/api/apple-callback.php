<?php
declare(strict_types=1);
require_once __DIR__.'/apple-auth.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ev_response(405,['error'=>'method_not_allowed']);
foreach (['state'=>64,'code'=>4096,'error'=>128] as $key=>$limit) {
  if (isset($_POST[$key]) && (!is_string($_POST[$key]) || strlen($_POST[$key])>$limit)) {
    ev_response(400,['error'=>'invalid_response']);
  }
}
if (($_POST['resume'] ?? '') !== '1') {
  // Apple POSTs cross-site. Submit once from our own document so the Lax session cookie is sent.
  $nonce = bin2hex(random_bytes(16));
  header("Content-Security-Policy: default-src 'none'; script-src 'nonce-".$nonce."'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
  header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Вход с Apple</title>';
  echo '<form method="post" action="/api/apple-callback.php"><input type="hidden" name="resume" value="1">';
  foreach (['state','code','error'] as $key) {
    echo '<input type="hidden" name="'.$key.'" value="'.htmlspecialchars($_POST[$key]??'', ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8').'">';
  }
  echo '<button>Продолжить</button></form><script nonce="'.$nonce.'">document.forms[0].submit()</script></html>';
  exit;
}
ev_session();
$pending = $_SESSION['apple_oauth'] ?? [];
unset($_SESSION['apple_oauth']);
$return = ($pending['return'] ?? '') === '/drive-confirm' ? '/drive-confirm' : '/account.html';
$finish = static function (?string $error = null) use ($return): never {
  header('Location: '.$return.($error ? '?auth_error='.$error : ($return==='/drive-confirm'?'?apple_signed_in=1':'')), true, 303);
  exit;
};
if (($pending['expires'] ?? 0) < time() || !hash_equals($pending['state']??'', $_POST['state']??'')) $finish('expired');
if (isset($_POST['error']) && $_POST['error'] !== '') $finish('apple_cancelled');
$config = ev_apple_config();
if (!$config) $finish('apple_not_configured');
if (($_POST['code'] ?? '') === '') $finish('invalid_response');
try {
  $tokens = ev_apple_request('/auth/token',[
    'client_id'=>$config['APPLE_SERVICES_ID'], 'client_secret'=>$config['APPLE_CLIENT_SECRET'],
    'code'=>$_POST['code'], 'grant_type'=>'authorization_code', 'redirect_uri'=>EV_APPLE_CALLBACK,
  ]);
  $keys = ev_apple_request('/auth/keys');
  $claims = ev_apple_verify($tokens['id_token'], $config['APPLE_SERVICES_ID'], $pending['nonce'], $keys['keys']);
  $refresh = $tokens['refresh_token'] ?? '';
  if (!is_string($refresh) || $refresh === '') throw new RuntimeException('Apple refresh token missing');
  $db = ev_db();
  $db->beginTransaction();
  $query = $db->prepare('SELECT user_id FROM user_apple_identities WHERE apple_sub=? FOR UPDATE');
  $query->execute([$claims['sub']]);
  $id = $query->fetchColumn();
  if ($id) {
    $query = $db->prepare('UPDATE user_apple_identities SET refresh_token=? WHERE user_id=?');
    $query->execute([ev_apple_encrypt($refresh,$config),$id]);
  } else {
    $email = $claims['email'] ?? null;
    if (!is_string($email) || strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL)
        || !in_array($claims['email_verified']??false,[true,'true'],true)) {
      $db->rollBack();
      $finish('invalid_identity');
    }
    $email = strtolower($email);
    $query = $db->prepare('SELECT id FROM users WHERE email=? FOR UPDATE');
    $query->execute([$email]);
    if ($query->fetchColumn()) {
      $db->rollBack();
      $finish('existing_email');
    }
    $query = $db->prepare("INSERT INTO users(email,password_hash,display_name,role,email_verified_at) VALUES(?,?,?,'user',NOW())");
    $query->execute([$email,password_hash(bin2hex(random_bytes(48)), PASSWORD_DEFAULT),'']);
    $id = (int)$db->lastInsertId();
    $query = $db->prepare('INSERT INTO user_apple_identities(user_id,apple_sub,refresh_token) VALUES(?,?,?)');
    $query->execute([$id,$claims['sub'],ev_apple_encrypt($refresh,$config)]);
  }
  $db->commit();
  ev_sign_in((int)$id);
  $_SESSION['apple_sign_in'] = true;
  $finish();
} catch (Throwable $error) {
  if (isset($db) && $db->inTransaction()) $db->rollBack();
  error_log('Apple sign-in failed: '.get_class($error));
  $finish('apple_unavailable');
}
