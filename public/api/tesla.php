<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
const TESLA_CALLBACK = 'https://tesla.bosh.kg/auth/tesla/callback';
const TESLA_AUDIENCE = 'https://fleet-api.prd.na.vn.cloud.tesla.com';
function tesla_secret_config(): array {
  $c=ev_config();
  foreach (['TESLA_CLIENT_ID','TESLA_CLIENT_SECRET','TESLA_TOKEN_KEY'] as $k) {
    if (empty($c[$k])) ev_response(503,['error'=>'tesla_not_configured']);
  }
  if (!preg_match('/^[0-9a-fA-F]{64}$/D',$c['TESLA_TOKEN_KEY'])) ev_response(503,['error'=>'tesla_key_invalid']);
  return $c;
}
function tesla_path(int $user): string {
  $dir='/home/g143326/.tesla-oauth-tokens';
  if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) throw new RuntimeException('Tesla token directory unavailable');
  if (!is_writable($dir)) throw new RuntimeException('Tesla token directory unwritable');
  return $dir.'/user-'.$user.'.json';
}
function tesla_store(int $user,array $value,array $cfg): void {
  $key=hex2bin($cfg['TESLA_TOKEN_KEY']);
  $iv=random_bytes(12); $tag='';
  $json=json_encode($value,JSON_THROW_ON_ERROR);
  $encrypted=openssl_encrypt($json,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'tesla-oauth-v1');
  if (!is_string($encrypted)) throw new RuntimeException('Tesla token encryption failed');
  $payload=json_encode(['iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'data'=>base64_encode($encrypted)],JSON_THROW_ON_ERROR);
  $dest=tesla_path($user); $temp=$dest.'.'.bin2hex(random_bytes(8)).'.tmp';
  if (file_put_contents($temp,$payload,LOCK_EX)===false) throw new RuntimeException('Tesla token write failed');
  chmod($temp,0600);
  if (!rename($temp,$dest)) { @unlink($temp);throw new RuntimeException('Tesla token move failed'); }
}
function tesla_load(int $user,array $cfg): ?array {
  $path=tesla_path($user);
  if (!is_file($path)) return null;
  $s=file_get_contents($path);
  $item=json_decode($s?:'',true);
  if (!is_array($item)) throw new RuntimeException('Invalid Tesla token storage');
  $iv=base64_decode($item['iv']??'',true);
  $tag=base64_decode($item['tag']??'',true);
  $data=base64_decode($item['data']??'',true);
  if ($iv===false || $tag===false || $data===false) throw new RuntimeException('Invalid Tesla token data');
  $plain=openssl_decrypt($data,'aes-256-gcm',hex2bin($cfg['TESLA_TOKEN_KEY']),OPENSSL_RAW_DATA,$iv,$tag,'tesla-oauth-v1');
  if (!is_string($plain)) throw new RuntimeException('Tesla token decrypt failed');
  $value=json_decode($plain,true,512,JSON_THROW_ON_ERROR);
  return is_array($value)?$value:null;
}
function tesla_request(string $url,array $fields,?string $bearer=null): array {
  $ch=curl_init($url);
  $headers=['Accept: application/json'];
  if ($bearer!==null) $headers[]='Authorization: Bearer '.$bearer;
  if ($fields!==[]) $headers[]='Content-Type: application/x-www-form-urlencoded';
  curl_setopt_array($ch,[
    CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>18,
    CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
    CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false
  ]);
  if ($fields!==[]) {
    curl_setopt($ch,CURLOPT_POST,true);
    curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($fields,'','&',PHP_QUERY_RFC3986));
  }
  $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
  if (!is_string($body) || strlen($body)>200000) throw new RuntimeException('Tesla API unavailable');
  $json=json_decode($body,true);
  return [$status,is_array($json)?$json:[]];
}
// OAuth scope metadata comes only from Tesla's server response / stored access token.
// This is a UI capability hint: Fleet API itself enforces permissions for every command.
function tesla_granted_scopes(array $tokens): ?array {
  $normalize=static function($raw): ?array {
    if (is_string($raw)) return preg_split('/\\s+/',trim($raw),-1,PREG_SPLIT_NO_EMPTY)?:[];
    if (is_array($raw)) return array_values(array_filter($raw,'is_string'));
    return null;
  };
  if (array_key_exists('scope',$tokens)) return $normalize($tokens['scope']);
  $parts=explode('.',(string)($tokens['access_token']??''));
  if (count($parts)===3) {
    $encoded=strtr($parts[1],'-_','+/');
    $decoded=base64_decode($encoded.str_repeat('=',(4-strlen($encoded)%4)%4),true);
    $claims=is_string($decoded)?json_decode($decoded,true):null;
    if (is_array($claims)) {
      foreach (['scp','scope'] as $key) if (array_key_exists($key,$claims)) return $normalize($claims[$key]);
    }
  }
  return null;
}
function tesla_drive_authorized(array $tokens): bool {
  $scopes=tesla_granted_scopes($tokens);
  return $scopes!==null?in_array('vehicle_cmds',$scopes,true):($tokens['drive_authorized']??false)===true;
}
function tesla_merge_refresh(array $tokens,array $next): array {
  $previous=tesla_drive_authorized($tokens);
  $granted=tesla_granted_scopes($next);
  $merged=array_merge($tokens,$next);
  if ($granted!==null) $merged['scope']=implode(' ',$granted);
  $merged['drive_authorized']=$granted!==null?in_array('vehicle_cmds',$granted,true):$previous;
  return $merged;
}
function tesla_redirect(string $code): never {
  $path=!empty($GLOBALS['tesla_drive_return'])?'/drive/':'/account.html';
  header('Location: '.$path.'?tesla_result='.rawurlencode($code),true,303); exit;
}
try {
  $method=$_SERVER['REQUEST_METHOD']??'';
  $incoming=$_GET['action']??'status';
  if (!(($method==='GET' && $incoming!=='disconnect') || ($method==='POST' && in_array($incoming,['disconnect','connectors','drive_navigate'],true)))) ev_response(405,['error'=>'method_not_allowed']);
  ev_session();
  $u=ev_user();
  if (!$u) {
    if (($_GET['action']??'')==='start') {header('Location: /account.html',true,303);exit;}
    ev_response(401,['error'=>'unauthorized']);
  }
  $action=$_GET['action']??'status';
  $cfg=tesla_secret_config();
  if ($action==='connectors') {
    $tokens=tesla_load((int)$u['id'],$cfg);
    if (!$tokens) ev_response(409,['error'=>'tesla_not_connected','message'=>'Сначала подключите Tesla.']);
    if ($method==='GET') ev_response(200,['connectors'=>ev_tesla_connector_read((int)$u['id'])]);
    $input=ev_input();
    ev_csrf($input);
    $chosen=$input['connectors']??null;
    $allowed=['CCS2','GB/T','NACS','Type2','CHAdeMO'];
    if (!is_array($chosen) || count($chosen)>count($allowed) || array_values(array_unique($chosen))!==array_values($chosen)) {
      ev_response(422,['error'=>'invalid_connectors']);
    }
    foreach ($chosen as $item) {
      if (!is_string($item) || !in_array($item,$allowed,true)) ev_response(422,['error'=>'invalid_connectors']);
    }
    $chosen=array_values(array_intersect($allowed,$chosen));
    ev_tesla_connector_write((int)$u['id'],$chosen);
    ev_response(200,['ok'=>true,'connectors'=>$chosen]);
  }
  if ($action==='disconnect') {
    // Only the signed-in owner can unlink their own Tesla tokens and data.
    ev_csrf(ev_input());
    $userId=(int)$u['id'];
    $cacheDir='/home/g143326/.tesla-vehicle-cache';
    $cacheFile=$cacheDir.'/user-'.$userId.'.json';
    $lockFile=$cacheFile.'.lock';
    if (!is_dir($cacheDir) && !@mkdir($cacheDir,0700) && !is_dir($cacheDir)) {
      throw new RuntimeException('Tesla cache directory unavailable');
    }
    $lock=fopen($lockFile,'c');
    if ($lock===false || !flock($lock,LOCK_EX)) throw new RuntimeException('Tesla disconnect lock unavailable');
    $tokenFile=tesla_path($userId);
    // Keep the local connection intact if token deletion fails.
    if (is_file($tokenFile) && !unlink($tokenFile)) {
      flock($lock,LOCK_UN); fclose($lock);
      throw new RuntimeException('Tesla token deletion failed');
    }
    if (is_file($cacheFile) && !unlink($cacheFile)) {
      error_log('Tesla cache deletion failed for user '.$userId);
    }
    $connectorFile=ev_tesla_connector_path($userId);
    if (is_file($connectorFile) && !unlink($connectorFile)) error_log('Tesla connector preference deletion failed for user '.$userId);
    unset($_SESSION['tesla_oauth'],$_SESSION['tesla_last_live']);
    flock($lock,LOCK_UN); fclose($lock);
    ev_response(200,['ok'=>true,'disconnected'=>true,'tesla_revoke_required'=>true]);
  }
  if ($action==='start') {
    $drive=($_GET['drive']??'')==='1';
    $state=bin2hex(random_bytes(32));
    $scope='openid offline_access vehicle_device_data'.($drive?' vehicle_cmds':'');
    $_SESSION['tesla_oauth']=['state'=>$state,'uid'=>(int)$u['id'],'created'=>time(),'drive'=>$drive,'scope'=>$scope,'required_scopes'=>$drive];
    $params=[
      'response_type'=>'code','client_id'=>$cfg['TESLA_CLIENT_ID'],
      'redirect_uri'=>TESLA_CALLBACK,
      'scope'=>$scope,
      'state'=>$state
    ];
    if ($drive) { $params['prompt_missing_scopes']='true'; $params['require_requested_scopes']='true'; }
    header('Location: https://auth.tesla.com/oauth2/v3/authorize?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),true,302);
    exit;
  }
  if ($action==='callback' || str_starts_with($_SERVER['REQUEST_URI']??'','/auth/tesla/callback')) {
    $pending=$_SESSION['tesla_oauth']??null; unset($_SESSION['tesla_oauth']);
    $GLOBALS['tesla_drive_return']=!empty($pending['drive']);
    if (!is_array($pending)||!is_string($_GET['state']??null)
        ||!hash_equals((string)($pending['state']??''),$_GET['state'])
        ||(int)$pending['uid']!==(int)$u['id']
        ||time()-(int)$pending['created']>600 ||time()<(int)$pending['created']) tesla_redirect('expired');
    if (isset($_GET['error'])) tesla_redirect('cancelled');
    $code=$_GET['code']??null;
    if (!is_string($code)||!$code||strlen($code)>4096) tesla_redirect('invalid_code');
    [$status,$tokens]=tesla_request('https://fleet-auth.prd.vn.cloud.tesla.com/oauth2/v3/token',[
      'grant_type'=>'authorization_code','client_id'=>$cfg['TESLA_CLIENT_ID'],
      'client_secret'=>$cfg['TESLA_CLIENT_SECRET'],'code'=>$code,
      'audience'=>TESLA_AUDIENCE,'redirect_uri'=>TESLA_CALLBACK,
      'scope'=>(string)($pending['scope']??'openid offline_access vehicle_device_data')
    ]);
    if ($status!==200||!is_string($tokens['access_token']??null)) tesla_redirect('token_failed');
    $tokens['expires_at']=time()+max(60,(int)($tokens['expires_in']??3600));
    $granted=tesla_granted_scopes($tokens);
    if ($granted===null && !empty($pending['required_scopes']) && !empty($pending['drive'])) {
      // Tesla was explicitly instructed to require every requested scope. OAuth may omit an unchanged scope.
      $granted=explode(' ',(string)$pending['scope']);
    }
    if ($granted!==null) $tokens['scope']=implode(' ',$granted);
    $tokens['drive_authorized']=$granted!==null&&in_array('vehicle_cmds',$granted,true);
    tesla_store((int)$u['id'],$tokens,$cfg);
    tesla_redirect(!empty($pending['drive'])&&!tesla_drive_authorized($tokens)?'scope_missing':'connected');
  }
  if (in_array($action,['drive_vehicles','drive_navigate'],true)) {
    if ($action==='drive_navigate') {
      if ($method!=='POST') ev_response(405,['error'=>'method_not_allowed']);
      $input=ev_input(); ev_csrf($input);
      $vin=$input['vin']??null; $lat=$input['lat']??null; $lng=$input['lng']??null;
      if (!is_string($vin)||!preg_match('/^[A-HJ-NPR-Z0-9]{17}$/D',$vin)||!(is_int($lat)||is_float($lat))||!(is_int($lng)||is_float($lng))||abs($lat)>90||abs($lng)>180) ev_response(422,['error'=>'invalid_destination']);
      if (time()-(int)($_SESSION['drive_last_command']??0)<15) ev_response(429,['error'=>'wait_before_retry']);
    }
    $uid=(int)$u['id'];
    $cacheDir='/home/g143326/.tesla-vehicle-cache';
    if (!is_dir($cacheDir)&&!@mkdir($cacheDir,0700)&&!is_dir($cacheDir)) throw new RuntimeException('Tesla cache unavailable');
    $lock=fopen($cacheDir.'/user-'.$uid.'.json.lock','c');
    if (!$lock||!flock($lock,LOCK_EX)) throw new RuntimeException('Tesla lock unavailable');
    $tokens=tesla_load($uid,$cfg);
    if (!$tokens) {
      if ($action==='drive_navigate') ev_response(403,['error'=>'reauthorize_tesla']);
      ev_response(200,['authorized'=>false,'vehicles'=>[]]);
    }
    if (($tokens['expires_at']??0)<time()+120) {
      [$status,$next]=tesla_request('https://fleet-auth.prd.vn.cloud.tesla.com/oauth2/v3/token',[
        'grant_type'=>'refresh_token','client_id'=>$cfg['TESLA_CLIENT_ID'],'client_secret'=>$cfg['TESLA_CLIENT_SECRET'],
        'refresh_token'=>$tokens['refresh_token']??'','audience'=>TESLA_AUDIENCE
      ]);
      if ($status!==200||empty($next['access_token'])) ev_response(409,['error'=>'reauthorize_tesla']);
      $tokens=tesla_merge_refresh($tokens,$next);
      $tokens['expires_at']=time()+max(60,(int)($next['expires_in']??3600));
      tesla_store($uid,$tokens,$cfg);
    }
    if (!tesla_drive_authorized($tokens)) {
      if ($action==='drive_navigate') ev_response(403,['error'=>'reauthorize_tesla']);
      ev_response(200,['authorized'=>false,'vehicles'=>[],'reason'=>'scope_missing']);
    }
    // Always verify the vehicle belongs to the current Tesla account.
    [$status,$body]=tesla_request(TESLA_AUDIENCE.'/api/1/vehicles',[],(string)$tokens['access_token']);
    if ($status!==200) ev_response(502,['error'=>'vehicle_list_unavailable']);
    $vehicles=[];
    foreach ($body['response']??[] as $vehicle) {
      $v=$vehicle['vin']??'';
      if (is_string($v)&&preg_match('/^[A-HJ-NPR-Z0-9]{17}$/D',$v)) $vehicles[]=['vin'=>$v,'suffix'=>substr($v,-4),'name'=>(string)($vehicle['display_name']??'Tesla')];
    }
    if ($action==='drive_vehicles') ev_response(200,['authorized'=>true,'vehicles'=>$vehicles]);
    if (!in_array($vin,array_column($vehicles,'vin'),true)) ev_response(403,['error'=>'vehicle_not_owned']);
    $_SESSION['drive_last_command']=time();
    // Only the navigation command is exposed; no wake-up or vehicle-control commands.
    $ch=curl_init(TESLA_AUDIENCE.'/api/1/vehicles/'.rawurlencode($vin).'/command/navigation_gps_request');
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['lat'=>$lat,'lon'=>$lng,'order'=>0],JSON_THROW_ON_ERROR),
      CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','Authorization: Bearer '.$tokens['access_token']],
      CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>18,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
    $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $result=is_string($raw)?json_decode($raw,true):null;
    if ($http===401||$http===403) ev_response(403,['error'=>'tesla_permission_denied']);
    if ($http!==200||($result['response']['result']??false)!==true) ev_response(502,['error'=>'navigation_rejected']);
    ev_response(200,['ok'=>true]);
  }
  if ($action==='status') {
    $tokens=tesla_load((int)$u['id'],$cfg);
    if (!$tokens) ev_response(200,['connected'=>false]);
    // This server-side cache avoids calling Tesla on every account page view.
    // Only low-cost, cached API endpoints are used. The vehicle is never woken.
    $cacheDir='/home/g143326/.tesla-vehicle-cache';
    if (!is_dir($cacheDir) && !@mkdir($cacheDir,0700) && !is_dir($cacheDir)) throw new RuntimeException('Tesla cache directory unavailable');
    $cacheFile=$cacheDir.'/user-'.(int)$u['id'].'.json';
    $lockFile=$cacheFile.'.lock';
    $lock=fopen($lockFile,'c');
    if ($lock===false || !flock($lock,LOCK_EX)) throw new RuntimeException('Tesla cache lock unavailable');
    $old=is_file($cacheFile)?json_decode((string)file_get_contents($cacheFile),true):null;
    if (!is_array($old)) $old=null;
    $age=$old?time()-(int)($old['checked_at']??0):PHP_INT_MAX;
    if ($old && $age>=0 && $age<900) {
      flock($lock,LOCK_UN);fclose($lock);
      ev_response(200,['connected'=>true,'vehicles'=>$old['vehicles']??[],'cache_checked_at'=>$old['checked_at'],'cache_source'=>'server']);
    }
    $vehicles=[];
    $upstreamOk=false;
    try {
      if (($tokens['expires_at']??0)<time()+120) {
        if (empty($tokens['refresh_token'])) {
          flock($lock,LOCK_UN);fclose($lock);
          ev_response(200,['connected'=>false,'reason'=>'reauthorize']);
        }
        [$refreshStatus,$next]=tesla_request('https://fleet-auth.prd.vn.cloud.tesla.com/oauth2/v3/token',[
          'grant_type'=>'refresh_token','client_id'=>$cfg['TESLA_CLIENT_ID'],
          'client_secret'=>$cfg['TESLA_CLIENT_SECRET'],
          'refresh_token'=>$tokens['refresh_token'],'audience'=>TESLA_AUDIENCE
        ]);
        if ($refreshStatus!==200 || empty($next['access_token'])) throw new RuntimeException('Tesla refresh unavailable');
        $tokens=tesla_merge_refresh($tokens,$next);
        $tokens['expires_at']=time()+max(60,(int)($next['expires_in']??3600));
        tesla_store((int)$u['id'],$tokens,$cfg);
      }
      [$listStatus,$body]=tesla_request(TESLA_AUDIENCE.'/api/1/vehicles',[],(string)$tokens['access_token']);
      if ($listStatus!==200) throw new RuntimeException('Tesla vehicle list unavailable: '.$listStatus);
      $upstreamOk=true;
      $previous=[];
      foreach (($old['vehicles']??[]) as $saved) {
        if (is_array($saved) && isset($saved['vin_suffix'])) $previous[$saved['vin_suffix']]=$saved;
      }
      foreach (array_slice($body['response']??[],0,3) as $vehicle) {
        if (!is_array($vehicle)) continue;
        $vin=(string)($vehicle['vin']??'');
        $suffix=substr($vin,-4);
        $previousEntry=$previous[$suffix]??[];
        $entry=['display_name'=>(string)($vehicle['display_name']??'Tesla'),
          'state'=>(string)($vehicle['state']??'unknown'),'vin_suffix'=>$suffix];
        // In Tesla VINs the fourth character normally identifies 3, Y, S or X.
        // Prefer explicit vehicle_config.car_type where available.
        $vinModel=strtoupper(substr($vin,3,1));
        $entry['model']=in_array($vinModel,['3','Y','S','X'],true)?$vinModel:'unknown';
        if ($entry['model']==='unknown' && isset($previousEntry['model'])) $entry['model']=$previousEntry['model'];
        foreach (['battery_level','battery_range','inside_temp','outside_temp','odometer','data_timestamp'] as $field) {
          if (isset($previousEntry[$field])) $entry[$field]=$previousEntry[$field];
        }
        if (preg_match('/^[A-HJ-NPR-Z0-9]{17}$/D',$vin)) {
          [$cachedStatus,$cached]=tesla_request(TESLA_AUDIENCE.'/api/1/vehicles/'.rawurlencode($vin).'/vehicle_data_cached',[],(string)$tokens['access_token']);
          if ($cachedStatus===200 && is_array($cached['response']??null)) {
            $details=$cached['response'];
            $charge=is_array($details['charge_state']??null)?$details['charge_state']:[];
            $climate=is_array($details['climate_state']??null)?$details['climate_state']:[];
            $vehicleState=is_array($details['vehicle_state']??null)?$details['vehicle_state']:[];
            $config=is_array($details['vehicle_config']??null)?$details['vehicle_config']:[];
            foreach (['battery_level','battery_range'] as $field) {
              if (isset($charge[$field]) && is_numeric($charge[$field])) $entry[$field]=(float)$charge[$field];
            }
            foreach (['inside_temp','outside_temp'] as $field) {
              if (isset($climate[$field]) && is_numeric($climate[$field])) $entry[$field]=(float)$climate[$field];
            }
            if (isset($vehicleState['odometer']) && is_numeric($vehicleState['odometer'])) $entry['odometer']=(float)$vehicleState['odometer'];
            $type=strtolower((string)($config['car_type']??''));
            if (preg_match('/(?:model|^m)([3ysx])(?:$|[^a-z0-9])/', $type,$match)) $entry['model']=strtoupper($match[1]);
            elseif (in_array($type,['3','y','s','x'],true)) $entry['model']=strtoupper($type);
            $times=[];
            foreach ([$charge['timestamp']??null,$climate['timestamp']??null,$vehicleState['timestamp']??null] as $time) {
              if (is_numeric($time) && (float)$time>0) $times[]=(int)$time;
            }
            if ($times) $entry['data_timestamp']=max($times);
          }
        }
        $vehicles[]=$entry;
      }
    } catch (Throwable $upstreamError) {
      error_log('Tesla cached vehicle fetch: '.$upstreamError->getMessage());
      if ($old) $vehicles=$old['vehicles']??[];
    }
    $checkedAt=time();
    $payload=json_encode(['checked_at'=>$checkedAt,'vehicles'=>$vehicles],JSON_THROW_ON_ERROR);
    $temp=$cacheFile.'.'.bin2hex(random_bytes(6)).'.tmp';
    if (file_put_contents($temp,$payload,LOCK_EX)===false) throw new RuntimeException('Tesla cache write failed');
    chmod($temp,0600);
    if (!rename($temp,$cacheFile)) { @unlink($temp);throw new RuntimeException('Tesla cache move failed'); }
    flock($lock,LOCK_UN);fclose($lock);
    ev_response(200,['connected'=>true,'vehicles'=>$vehicles,'cache_checked_at'=>$checkedAt,'cache_source'=>$upstreamOk?'tesla_cached':'server_stale']);
  }
  ev_response(404,['error'=>'unknown_action']);
} catch (Throwable $e) {
  error_log('Tesla OAuth: '.$e->getMessage());
  ev_response(503,['error'=>'tesla_unavailable']);
}
