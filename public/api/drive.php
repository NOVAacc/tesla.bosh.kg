<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
try {
  ev_session();
  $action=$_GET['action']??'state';
  if ($action==='state' && $_SERVER['REQUEST_METHOD']==='GET') {
    $u=ev_user();
    ev_response(200,['signedIn'=>(bool)$u,'appleSignIn'=>($u && ($_SESSION['apple_sign_in']??false)===true),'csrf'=>$_SESSION['csrf'],'connectors'=>$u?ev_tesla_connector_read((int)$u['id']):[]]);
  }
  if ($_SERVER['REQUEST_METHOD']!=='POST') ev_response(405,['error'=>'method_not_allowed']);
  $in=ev_input(); ev_csrf($in);
  // Pairing records remain outside webroot; only the originating browser session can redeem.
  $dir=dirname(getenv('EV_SESSION_PATH') ?: '/home/g143326/.tesla-ev-sessions').'/.bosh-drive-pair';
  if (!is_dir($dir)&&!@mkdir($dir,0700)&&!is_dir($dir)) throw new RuntimeException('Pair storage unavailable');
  if ($action==='start') {
    if (ev_user()) ev_response(409,['error'=>'already_signed_in']);
    if (time()-(int)($_SESSION['drive_started']??0)<5) ev_response(429,['error'=>'wait']);
    if (random_int(1,10)===1) foreach (glob($dir.'/*.json')?:[] as $old) if (filemtime($old)<time()-600) @unlink($old);
    if (isset($_SESSION['drive_pair'])&&preg_match('/^[a-f0-9]{64}$/D',$_SESSION['drive_pair'])) @unlink($dir.'/'.$_SESSION['drive_pair'].'.json');
    $token=bin2hex(random_bytes(32)); $hash=hash('sha256',$token);
    $code=(string)random_int(100000,999999);
    $record=['expires'=>time()+300,'code'=>$code,'uid'=>null];
    $path=$dir.'/'.$hash.'.json';
    if (file_put_contents($path,json_encode($record),LOCK_EX)===false) throw new RuntimeException('Pair creation failed');
    chmod($path,0600);
    $_SESSION['drive_pair']=$hash; $_SESSION['drive_started']=time();
    ev_response(200,['token'=>$token,'code'=>$code,'expires'=>300]);
  }
  if ($action==='poll'||$action==='cancel') {
    $hash=$_SESSION['drive_pair']??'';
    if (!preg_match('/^[a-f0-9]{64}$/D',$hash)) ev_response(410,['error'=>'expired']);
  } elseif ($action==='inspect'||$action==='approve') {
    $token=$in['token']??null;
    if (!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)) ev_response(400,['error'=>'invalid_token']);
    $hash=hash('sha256',$token);
  } else ev_response(404,['error'=>'unknown_action']);
  $path=$dir.'/'.$hash.'.json';
  $f=@fopen($path,'r+');
  if (!$f) ev_response(410,['error'=>'expired']);
  if (!flock($f,LOCK_EX)) throw new RuntimeException('Pair lock unavailable');
  $record=json_decode(stream_get_contents($f),true);
  if (!is_array($record)||($record['expires']??0)<=time()) {flock($f,LOCK_UN);fclose($f);ev_response(410,['error'=>'expired']);}
  if ($action==='inspect') ev_response(200,['code'=>$record['code'],'approved'=>!empty($record['uid'])]);
  if ($action==='approve') {
    $u=ev_require_user();
    if (!empty($record['uid'])) ev_response(409,['error'=>'already_approved']);
    if (!is_string($in['code']??null)||!hash_equals($record['code'],$in['code'])) ev_response(403,['error'=>'code_mismatch']);
    $record['uid']=(int)$u['id'];
    rewind($f);ftruncate($f,0);if (fwrite($f,json_encode($record))===false) throw new RuntimeException('Pair write failed');fflush($f);
    ev_response(200,['ok'=>true]);
  }
  if ($action==='poll' && empty($record['uid'])) ev_response(200,['pending'=>true]);
  if ($action==='poll' && ev_user()) ev_response(409,['error'=>'already_signed_in']);
  // Consume while holding the lock, before issuing a new session.
  rewind($f);ftruncate($f,0);fflush($f);flock($f,LOCK_UN);fclose($f);@unlink($path);
  unset($_SESSION['drive_pair']);
  if ($action==='cancel') ev_response(200,['ok'=>true]);
  ev_sign_in((int)$record['uid']);
  ev_response(200,['signedIn'=>true]);
} catch (Throwable $e) {
  error_log('BOSH Drive pairing: '.$e->getMessage());
  ev_response(503,['error'=>'service_unavailable']);
}
