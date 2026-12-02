<?php
declare(strict_types=1);
require_once __DIR__.'/apple-auth.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') ev_response(405,['error'=>'method_not_allowed']);
$return = ($_GET['return'] ?? '') === 'drive-confirm' ? '/drive-confirm' : '/account.html';
$config = ev_apple_config();
if (!$config) {
  header('Location: '.$return.'?auth_error=apple_not_configured', true, 303);
  exit;
}
ev_session();
$state = bin2hex(random_bytes(32));
$nonce = bin2hex(random_bytes(32));
$_SESSION['apple_oauth'] = ['state'=>$state,'nonce'=>$nonce,'expires'=>time()+600,'return'=>$return];
header('Location: '.EV_APPLE_ISSUER.'/auth/authorize?'.http_build_query([
  'client_id'=>$config['APPLE_SERVICES_ID'], 'redirect_uri'=>EV_APPLE_CALLBACK,
  'response_type'=>'code', 'response_mode'=>'form_post', 'scope'=>'email', 'state'=>$state, 'nonce'=>$nonce,
], '', '&', PHP_QUERY_RFC3986), true, 303);
