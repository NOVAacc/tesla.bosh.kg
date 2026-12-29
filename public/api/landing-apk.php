<?php
declare(strict_types=1);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$method=$_SERVER['REQUEST_METHOD'];
$download=isset($_GET['download']);
if ($download && !in_array($method,['GET','HEAD'],true)) {http_response_code(405);exit;}
if (!$download) {
    require_once __DIR__.'/root-access.php';
    ev_session();
    if (!ev_root_access(ev_user())) {http_response_code(403);exit;}
    if ($method==='POST') ev_csrf($_POST);
    elseif ($method!=='GET') {http_response_code(405);exit;}
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
}
function landing_save(string $dir,array $data): void {
    $json=json_encode($data,JSON_THROW_ON_ERROR);
    if (file_put_contents("$dir/state.tmp",$json)!==strlen($json) || !rename("$dir/state.tmp","$dir/state.json")) throw new RuntimeException();
}
try {
    $dir=dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.landing-apk';
    if (!is_dir($dir) && !mkdir($dir,0700) && !is_dir($dir)) throw new RuntimeException();
    $lock=fopen("$dir/lock",'c');
    if (!flock($lock,LOCK_EX)) throw new RuntimeException();
    $state=is_file("$dir/state.json") ? json_decode(file_get_contents("$dir/state.json"),true,512,JSON_THROW_ON_ERROR)
        : ['active'=>null,'draft'=>null,'history'=>[]];
    if ($download) {
        $id=$state['active'];
        if (!$id) {header('Location: https://charge.bosh.kg/BoshCharge-2.apk',true,302);exit;}
        $file=fopen("$dir/$id.apk",'rb');
        if (!$file) throw new RuntimeException();
        if ($method==='GET') {
            $state['history'][$id]['downloads']++;
            landing_save($dir,$state);
        }
        fclose($lock);
        header('Content-Type: application/vnd.android.package-archive');
        header('Content-Disposition: attachment; filename="BoshCharge-'.$state['history'][$id]['code'].'.apk"');
        header('Content-Length: '.fstat($file)['size']);
        if ($method==='GET') fpassthru($file);
        exit;
    }
    if ($method==='POST') {
        $action=$_POST['action']??'';
        $id=(string)($_POST['id']??'');
        if ($action==='chunk') {
            $offset=(int)($_POST['offset']??-1);
            $part=$_FILES['part']??[];
            if (!preg_match('/^[a-f0-9]{32}$/D',$id) || ($part['error']??1)!==0 || !$part['size'] ||
                $part['size']>524288 || $offset<0 || $offset+$part['size']>157286400)
                throw new InvalidArgumentException('Ошибка загрузки. Максимум 150 МБ.');
            $tmp="$dir/upload";
            if (!$offset) {
                if (file_put_contents("$dir/upload-id",$id)!==32 || file_put_contents($tmp,'')!==0) throw new RuntimeException();
            }
            if (!is_file($tmp) || file_get_contents("$dir/upload-id")!==$id || filesize($tmp)!==$offset)
                throw new InvalidArgumentException('Загрузка прервалась. Выберите файл заново.');
            if (file_put_contents($tmp,file_get_contents($part['tmp_name']),FILE_APPEND)!==$part['size']) throw new RuntimeException();
            if (($_POST['last']??'')!=='1') {echo '{}';exit;}
            clearstatcache();
            require_once __DIR__.'/apk-verifier.php';
            try {
                $entry=apk_info($tmp);
                $hash=hash_file('sha256',$tmp);
                if (isset($state['history'][$hash])) throw new InvalidArgumentException('Эта сборка уже есть в истории.');
                $old=$state['draft']['id']??null;
                $state['draft']=$entry+['id'=>$hash,'bytes'=>filesize($tmp),'downloads'=>0];
                if (!rename($tmp,"$dir/$hash.apk")) throw new RuntimeException();
                landing_save($dir,$state);
                if ($old && $old!==$hash) @unlink("$dir/$old.apk");
            } finally { if (is_file($tmp)) unlink($tmp); }
        } elseif ($action==='publish' || $action==='rollback') {
            if (($_POST['current']??'')!==($state['active']??'')) throw new InvalidArgumentException('Страница устарела. Обновите её.');
            $item=$action==='publish' ? $state['draft'] : ($state['history'][$id]??null);
            if (!$item || $id!==$item['id'] || !is_file("$dir/$id.apk") || hash_file('sha256',"$dir/$id.apk")!==$id)
                throw new InvalidArgumentException('Сборка недоступна. Обновите страницу.');
            if ($action==='publish') $state['draft']=null;
            $item['published']=gmdate('c');
            $state['active']=$id;
            $all=[$id=>$item]+$state['history'];
            $state['history']=array_slice($all,0,3,true);
            landing_save($dir,$state);
            foreach (array_diff_key($all,$state['history']) as $key=>$unused) @unlink("$dir/$key.apk");
        } else throw new InvalidArgumentException('Неизвестное действие.');
    }
    echo json_encode($state,JSON_THROW_ON_ERROR);
} catch(Throwable $e) {
    $invalid=$e instanceof InvalidArgumentException;
    http_response_code($invalid?422:503);
    if (!$invalid) error_log('Landing APK: '.$e->getMessage());
    if (!$download) echo json_encode(['error'=>$invalid?$e->getMessage():'Ошибка сервера. Проверьте хранилище, PHP Zip и OpenSSL.']);
}
