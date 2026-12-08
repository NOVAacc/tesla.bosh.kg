<?php
declare(strict_types=1);
require_once __DIR__.'/apple-auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ev_response(405, ['error'=>'method_not_allowed']);
ev_session();
$input = ev_input();
ev_csrf($input);
$config = ev_apple_config(true);
if (!$config) ev_response(503, ['error'=>'apple_not_configured']);
if (isset($_SESSION['uid'])) ev_response(409, ['error'=>'already_signed_in']);

$action = $_GET['action'] ?? '';
if ($action === 'start') {
  $nonce = bin2hex(random_bytes(32));
  $_SESSION['apple_native'] = ['nonce'=>$nonce, 'expires'=>time()+300];
  ev_response(200, ['nonce'=>$nonce]);
}
if ($action !== 'finish') ev_response(404, ['error'=>'unknown_action']);

$pending = $_SESSION['apple_native'] ?? [];
unset($_SESSION['apple_native']);
if (($pending['expires'] ?? 0) <= time()) ev_response(410, ['error'=>'expired']);
$code = $input['code'] ?? null;
if (!is_string($code) || $code === '' || strlen($code) > 4096) {
  ev_response(400, ['error'=>'invalid_response']);
}

try {
  $tokens = ev_apple_request('/auth/token', [
    'client_id'=>$config['client_id'], 'client_secret'=>$config['client_secret'],
    'code'=>$code, 'grant_type'=>'authorization_code',
  ]);
  $keys = ev_apple_request('/auth/keys');
  $claims = ev_apple_verify($tokens['id_token'], $config['client_id'], $pending['nonce'], $keys['keys']);
  $refresh = $tokens['refresh_token'] ?? null;
  if (!is_string($refresh) || $refresh === '') throw new RuntimeException('Apple refresh token missing');
  ev_apple_sign_in($claims, $refresh, $config, true);
  ev_response(200, ['signedIn'=>true]);
} catch (DomainException $error) {
  ev_response(409, ['error'=>$error->getMessage()]);
} catch (Throwable $error) {
  error_log('Native Apple sign-in failed: '.get_class($error));
  ev_response(503, ['error'=>'apple_unavailable']);
}
