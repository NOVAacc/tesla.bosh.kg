<?php
declare(strict_types=1);
require_once __DIR__.'/api/root-access.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; img-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
ev_session();
$user = ev_user();
$allowed = ev_root_access($user);
if (!$allowed) http_response_code($user ? 403 : 401);
if ($allowed && in_array($_GET['page'] ?? null, ['shop', 'orders'], true)) {
  http_response_code(404);
  exit;
}
$page = match ($_GET['page'] ?? null) {
  'comments' => 'comments',
  'businesses' => 'businesses',
  'faq' => 'faq',
  'news' => 'news',
  'promos' => 'promos',
  'donation' => 'donation',
  'users' => 'users',
  'security' => 'security',
  'analytics' => 'analytics',
  'tesla' => 'tesla',
  'wraps' => 'wraps',
  'shop' => 'shop',
  'orders' => 'orders',
  'finances' => 'finances',
  'push' => 'push',
  'smart' => 'smart',
  'share' => 'share',
  'landing' => 'landing',
  'updates' => 'updates',
  default => 'dashboard',
};
$subscriptionTab = $page === 'finances' && ($_GET['tab'] ?? '') === 'subscriptions';
$subscriptionError = '';
if ($allowed && $page === 'dashboard') {
  require_once __DIR__.'/api/redpay.php';
  require_once __DIR__.'/api/station-cache.php';
  $charge24Intervals = [1, 3, 5, 10, 15, 30, 60];
  $charge24File = '/home/g143326/charge24/collector-interval.txt';
  $charge24Error = false;
  if (isset($_POST['charge24_interval'])) {
    ev_csrf($_POST);
    $minutes24 = filter_var($_POST['charge24_interval'], FILTER_VALIDATE_INT);
    if (in_array($minutes24, $charge24Intervals, true)) {
      $tmp24 = @tempnam(dirname($charge24File), '.interval-');
      if ($tmp24 !== false && dirname($tmp24) === dirname($charge24File)
          && @file_put_contents($tmp24, (string)$minutes24) === strlen((string)$minutes24)
          && @rename($tmp24, $charge24File)) {
        header('Location: /root?interval_saved=1#collector24', true, 303);
        exit;
      }
      if ($tmp24 !== false) @unlink($tmp24);
    }
    $charge24Error = true;
  }
  $visibilityError = false;
  if (isset($_POST['map_network'])) {
    ev_csrf($_POST);
    try {
      if (!in_array($_POST['visible'] ?? null, ['0','1'], true)) throw new InvalidArgumentException();
      setMapVisibility($_POST['map_network'], $_POST['visible'] === '1');
      header('Location: /root#mapVisibility', true, 303);
      exit;
    } catch (Throwable $error) {
      $visibilityError = true;
    }
  }
  $hiddenNetworks = hiddenMapNetworks();
  $redpayError = '';
  if (isset($_POST['redpay_enabled'])) {
    ev_csrf($_POST);
    try {
      redpay_set_enabled($_POST['redpay_enabled'] === '1');
      header('Location: /root', true, 303);
      exit;
    } catch (Throwable $error) {
      $redpayError = 'Не удалось сохранить настройку RedPay.';
    }
  }
  $redpayEnabled = redpay_enabled();
  $redpayConfigured = redpay_token() !== '';
  $redpayCache = readCache(cachePath('redpay'));
  $redpayUpdated = strtotime($redpayCache['updatedAt'] ?? '') ?: 0;
  $redpayFresh = $redpayUpdated >= time() - REDPAY_MAX_AGE && empty($redpayCache['error']);
}
if ($allowed && $subscriptionTab && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  require_once __DIR__.'/api/finik-storage.php';
  ev_csrf($_POST);
  $paymentId = $_POST['payment_id'] ?? null;
  $paused = $_POST['paused'] ?? null;
  if (!finik_uuid_valid($paymentId) || !in_array($paused, ['0','1'], true)) {
    http_response_code(422);
    $subscriptionError = 'Выберите подписку и действие.';
  } else {
    try {
      finik_set_subscription_paused(ev_db(), $paymentId, $paused === '1');
      $query = ['page'=>'finances','tab'=>'subscriptions','saved'=>'1'];
      if (is_string($_POST['email'] ?? null)) $query['email'] = substr($_POST['email'], 0, 254);
      header('Location: /root?'.http_build_query($query), true, 303);
      exit;
    } catch (Throwable $error) {
      http_response_code(503);
      $subscriptionError = 'Не удалось сохранить статус подписки.';
    }
  }
}
if ($allowed && $page === 'news') require __DIR__.'/root-news.php';
if ($allowed && $page === 'share') {
  require_once __DIR__.'/api/share-storage.php';
  $shareError = '';
  $shareData = [];
  try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
      ev_csrf($_POST);
      share_save($_POST);
      header('Location: /root?page=share&saved=1', true, 303);
      exit;
    }
    $shareData = share_read();
  } catch (InvalidArgumentException $error) {
    $shareError = $error->getMessage();
    $shareData = array_intersect_key(array_filter($_POST,'is_string'),share_defaults()) + share_defaults();
  } catch (Throwable $error) {
    $shareError = 'Не удалось прочитать или сохранить настройки. Проверьте доступ к хранилищу.';
  }
}
if ($allowed && $page === 'smart') {
  require_once __DIR__.'/api/root-smart-search.php';
  $smartSettings = $smartMetrics = $smartActive = [];
  $smartError = '';
  $smartEscape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  $smartPage = max(1,min(100000,(int) ($_GET['p'] ?? 1)));
  try {
    $db = ev_db();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
      ev_csrf($_POST);
      smart_admin_save($db,$_POST);
      header('Location: /root?page=smart&saved=1',true,303);
      exit;
    }
  } catch (InvalidArgumentException $error) {
    $smartError = $error->getMessage();
  } catch (Throwable $error) {
    $smartError = 'Не удалось сохранить настройки умного поиска.';
  }
  try {
    $smartSettings = smart_settings($db);
    $smartCatalog = smart_catalog();
    [$smartMetrics,$smartPopular] = smart_admin_metrics($db);
    $smartOffset = ($smartPage-1)*30;
    $smartActive = $db->query("SELECT s.id,s.criteria,s.expires_at,u.email FROM smart_searches s
      JOIN users u ON u.id=s.user_id WHERE s.status='waiting' AND s.expires_at>UNIX_TIMESTAMP()
      ORDER BY s.expires_at LIMIT 31 OFFSET $smartOffset")->fetchAll();
    $smartMore = count($smartActive)>30;
    if ($smartMore) array_pop($smartActive);
  } catch (Throwable $error) {
    $smartMetrics = [];
    $smartError = 'Не удалось загрузить данные умного поиска.';
    error_log('Admin smart search request failed');
  }
}
if ($allowed && $page === 'push') {
  require_once __DIR__.'/api/push-campaigns.php';
  $pushError = '';
  $pushHistory = [];
  $pushAvailable = ev_push_platforms_available();
  $pushPage = max(1,min(100000,(int)($_GET['p'] ?? 1)));
  $pushRequest = bin2hex(random_bytes(16));
  try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
      ev_csrf($_POST);
      $campaign = ev_queue_push_campaign($_POST,$pushAvailable);
      header('Location: /root?page=push&queued='.$campaign,true,303);
      exit;
    }
    $pushHistory = ev_push_campaign_history(($pushPage-1)*30);
  } catch (InvalidArgumentException $error) {
    $pushError = $error->getMessage();
    $pushHistory = ev_push_campaign_history(($pushPage-1)*30);
  } catch (Throwable $error) {
    $pushError = 'Не удалось открыть журнал или поставить рассылку в очередь.';
    error_log('Admin push campaign request failed');
  }
}
$updateError='';$updateSettings=null;
if ($allowed && $page==='updates') {
  require_once __DIR__.'/api/app-update-storage.php';
  try {
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
      ev_csrf($_POST);app_update_save($_POST);
      header('Location: /root?page=updates&saved=1',true,303);exit;
    }
    $updateSettings=app_update_read();
  } catch (Throwable $error) {
    $updateError=$error instanceof InvalidArgumentException?$error->getMessage():'Не удалось сохранить или загрузить настройки.';
    try {$updateSettings=app_update_read();}catch(Throwable $ignored){}
  }
}
if ($allowed && $page === 'promos') {
  require_once __DIR__.'/api/map-promos.php';
  $promoDone = $_SESSION['promoDone'] ?? '';
  unset($_SESSION['promoDone']);
  $promoError = '';
  $promos = ['enabled'=>false,'seconds'=>0,'items'=>[]];
  try {
    $promos = promo_read();
    if (isset($_GET['previewImage'])) {
      $previewItem = $promos['items'][$_GET['previewImage']] ?? [];
      if (empty($previewItem['image'])) { http_response_code(404); exit; }
      promo_serve_image($previewItem);
    }
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; img-src 'self' blob:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
      ev_csrf($_POST);
      promo_save($_POST, null, $_FILES['banner'] ?? []);
      $_SESSION['promoDone'] = $_POST['operation'];
      header('Location: /root?page=promos', true, 303);
      exit;
    }
  } catch (InvalidArgumentException $error) {
    $promoError = $error->getMessage();
  } catch (Throwable $error) {
    error_log('Map promotions: '.$error->getMessage());
    $promoError = 'Ошибка доступа к настройкам рекламы.';
  }
}
$donationError = '';
$donation = null;
if ($allowed && $page === 'donation') {
  require_once __DIR__.'/api/donation-storage.php';
  try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
      if (empty($_POST) && !empty($_SERVER['CONTENT_LENGTH'])) {
        throw new InvalidArgumentException('Файл слишком большой. Максимальный размер — 2 МБ.');
      }
      ev_csrf($_POST);
      donation_save($_POST, $_FILES['qr'] ?? []);
      header('Location: /root?page=donation&saved=1', true, 303);
      exit;
    }
  } catch (InvalidArgumentException $error) {
    $donationError = $error->getMessage();
  } catch (Throwable $error) {
    error_log('EV donation settings: '.$error->getMessage());
    $donationError = 'Не удалось сохранить настройки.';
  }
  try {
    $donation = donation_read();
  } catch (Throwable $error) {
    error_log('EV donation settings: '.$error->getMessage());
    $donationError = 'Не удалось загрузить настройки.';
  }
}

$businessError = '';
$businessRows = [];
$businessCategories = [];
$businessEdit = null;
$businessCount = 0;
$businessMapCount = 0;
$businessPage = 1;
$businessPages = 1;
$businessLoadError = false;
if ($allowed && $page === 'businesses') {
  require_once __DIR__.'/api/business-profile.php';
  try {
    $db = ev_db();
    $businessCategories = $db->query('SELECT id,slug,name_ru FROM business_categories ORDER BY name_ru')->fetchAll(PDO::FETCH_ASSOC);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
      ev_csrf($_POST);
      $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      $category = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      $fields = [];
      foreach (['name'=>150,'address'=>255,'description'=>1500,'phone'=>40,'whatsapp'=>40] as $field=>$limit) {
        $value = $_POST[$field] ?? '';
        if (!is_string($value) || mb_strlen($value)>$limit) throw new InvalidArgumentException('Проверьте длину полей.');
        $fields[$field] = trim($value);
      }
      $instagram=ev_business_instagram($_POST['instagram']??'');
      $lat = filter_var($_POST['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
      $lng = filter_var($_POST['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
      if (!$id || !$category || $fields['name']==='' || $fields['address']==='' || $lat===false || $lng===false ||
          !is_finite($lat) || !is_finite($lng) || abs($lat)>90 || abs($lng)>180 ||
          !in_array($category, array_map(static fn($c)=>(int)$c['id'], $businessCategories), true)) {
        throw new InvalidArgumentException('Проверьте название, категорию, адрес и координаты.');
      }
      foreach (['phone','whatsapp'] as $field) {
        if ($fields[$field]==='') continue;
        $digits = preg_replace('/[^0-9]/','',$fields[$field]);
        if (!preg_match('/^[+0-9 ()-]+$/D',$fields[$field]) || strlen($digits)<7 || strlen($digits)>15) {
          throw new InvalidArgumentException('Проверьте формат телефона и WhatsApp.');
        }
      }
      $db->beginTransaction();
      $existing = $db->prepare("SELECT id FROM businesses WHERE id=? AND status='approved' FOR UPDATE");
      $existing->execute([$id]);
      if (!$existing->fetchColumn()) {
        $db->rollBack();
        throw new InvalidArgumentException('Компания не найдена или больше не опубликована.');
      }
      $pending=$db->prepare("SELECT business_id FROM business_revisions WHERE business_id=? AND status='pending' FOR UPDATE");
      $pending->execute([$id]);
      if ($pending->fetchColumn()) {
        $db->rollBack();
        throw new InvalidArgumentException('Сначала рассмотрите изменения владельца в разделе заявок.');
      }
      $update = $db->prepare("UPDATE businesses SET category_id=?,name=?,address=?,description=?,phone=?,whatsapp=?,instagram=CASE WHEN ? THEN ? ELSE instagram END,latitude=?,longitude=? WHERE id=? AND status='approved'");
      $update->execute([$category,$fields['name'],$fields['address'],$fields['description'] ?: null,$fields['phone'] ?: null,$fields['whatsapp'] ?: null,(int)array_key_exists('instagram',$_POST),$instagram,$lat,$lng,$id]);
      $db->commit();
      header('Location: /root?page=businesses&edit='.$id.'&saved=1', true, 303);
      exit;
    }
  } catch (InvalidArgumentException $error) {
    $businessError = $error->getMessage();
  } catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('EV admin business update: '.$error->getMessage());
    $businessError = 'Не удалось сохранить или загрузить данные компании.';
  }
  try {
    $db = ev_db();
    $businessCount = (int)$db->query("SELECT COUNT(*) FROM businesses WHERE status='approved'")->fetchColumn();
    $businessMapCount = (int)$db->query("SELECT COUNT(*) FROM businesses b JOIN business_categories c ON c.id=b.category_id WHERE b.status='approved' AND c.slug IN ('ev-service','parts','tire-service','software','charging-accessories','dealership') AND b.latitude BETWEEN -90 AND 90 AND b.longitude BETWEEN -180 AND 180")->fetchColumn();
    $businessPages = max(1, (int)ceil($businessCount/25));
    $requested = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $businessPage = min($requested ?: 1,$businessPages);
    $baseSql = "SELECT b.id,b.name,b.category_id,b.address,b.description,b.phone,b.whatsapp,b.instagram,b.latitude,b.longitude,c.name_ru AS category,
      (c.slug IN ('ev-service','parts','tire-service','software','charging-accessories','dealership') AND b.latitude BETWEEN -90 AND 90 AND b.longitude BETWEEN -180 AND 180) AS on_map
      FROM businesses b JOIN business_categories c ON c.id=b.category_id WHERE b.status='approved'";
    $list = $db->prepare($baseSql.' ORDER BY on_map DESC,b.id DESC LIMIT 25 OFFSET :offset');
    $list->bindValue(':offset',($businessPage-1)*25,PDO::PARAM_INT);
    $list->execute();
    $businessRows = $list->fetchAll(PDO::FETCH_ASSOC);
    $instagramCounts=ev_business_instagram_counts($db,array_column($businessRows,'id'));
    $editId = filter_var($_GET['edit'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($editId) {
      $edit = $db->prepare($baseSql.' AND b.id=?');
      $edit->execute([$editId]);
      $businessEdit = $edit->fetch(PDO::FETCH_ASSOC) ?: null;
      if (!$businessEdit && $businessError==='') $businessError='Компания не найдена.';
      if ($businessEdit && ($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST' && $businessError!=='') {
        foreach (['name','category_id','address','description','phone','whatsapp','instagram','latitude','longitude'] as $field) {
          if (is_string($_POST[$field] ?? null)) $businessEdit[$field]=$_POST[$field];
        }
      }
    }
  } catch (Throwable $error) {
    error_log('EV admin business directory: '.$error->getMessage());
    $businessLoadError = true;
  }
}
function root_business_html($value): string {
  return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$wrapItems=[];
if ($allowed && $page==='wraps') {
  define('EV_WRAP_LIBRARY_ONLY',true);
  require_once __DIR__.'/api/wraps.php';
  $wrapItems=ev_wrap_list(true,(int)$user['id']);
}
$shopError=''; $shopRows=[]; $shopItem=[]; $shopPhone='';
if ($allowed && $page==='shop') {
  require_once __DIR__.'/api/shop-storage.php';
  try {
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
      if(empty($_POST)&&!empty($_SERVER['CONTENT_LENGTH'])) throw new InvalidArgumentException('Размер запроса превышает лимит сервера.');
      ev_csrf($_POST);
      if(($_POST['action']??'')==='contact') shop_contact_save($_POST['seller_phone']??'');
      else shop_save($_POST,$_FILES['photos']??[]);
      header('Location: /root?page=shop&saved=1',true,303);
      exit;
    }
  } catch (InvalidArgumentException $e) {
    $shopError=$e->getMessage();
  } catch (Throwable $e) {
    error_log('Shop save: '.$e->getMessage());
    $shopError='Не удалось сохранить товар.';
  }
  try {
    $shopRows=shop_read();$shopPhone=shop_contact_read();
  } catch (Throwable $e) {
    error_log('Shop read: '.$e->getMessage());
    $shopError='Не удалось загрузить каталог.';
  }
  $shopEdit=is_string($_GET['edit']??null)?$_GET['edit']:'';
  if ($shopEdit!==''&&!isset($shopRows[$shopEdit])&&$shopError==='') $shopError='Товар не найден.';
  $shopItem=$shopRows[$shopEdit]??[];
  if ($shopError!==''&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&($_POST['action']??'')!=='contact') {
    $shopItem=$_POST;
    $submittedId=is_string($_POST['id']??null)?$_POST['id']:'';
    $shopItem['photos']=shop_photo_ids($shopRows[$submittedId]??[]);
    $shopItem['image']=$shopRows[$submittedId]['image']??'';
  }
}

$orderError='';$orderRows=[];
if($allowed&&$page==='orders'){
 require_once __DIR__.'/api/order-storage.php';
 try{
  if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
   if(empty($_POST)&&!empty($_SERVER['CONTENT_LENGTH']))throw new InvalidArgumentException('Файл превышает лимит загрузки.');
   ev_csrf($_POST);order_status_only($_POST,'order_notify');header('Location: /root?page=orders&saved=1',true,303);exit;
  }
 }catch(InvalidArgumentException $e){$orderError=$e->getMessage();}catch(Throwable $e){error_log('Order update: '.$e->getMessage());$orderError='Не удалось обновить заказ.';}
 try{$orderRows=order_read();uasort($orderRows,static fn($a,$b)=>$b['created_at']<=>$a['created_at']);}catch(Throwable $e){error_log('Order read: '.$e->getMessage());$orderError='Не удалось загрузить заказы.';}
}
$csrf = $_SESSION['csrf'] ?? '';
session_write_close();
$userCount = null;
$userRows = [];
$userListError = false;
$userPage = 1;
$userTotalPages = 1;
const EV_ROOT_USERS_PAGE_SIZE = 25;
if ($allowed && in_array($page, ['dashboard', 'users'], true)) {
  try {
    $db = ev_db();
    $userCount = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($page === 'users') {
      $requested = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      $userTotalPages = max(1, (int) ceil($userCount / EV_ROOT_USERS_PAGE_SIZE));
      $userPage = min($requested === false ? 1 : $requested, $userTotalPages);
      $offset = ($userPage - 1) * EV_ROOT_USERS_PAGE_SIZE;
      $list = $db->prepare('SELECT u.id, u.email, EXISTS(SELECT 1 FROM user_google_identities g WHERE g.user_id=u.id) AS google_linked
        FROM users u ORDER BY u.id DESC LIMIT :limit OFFSET :offset');
      $list->bindValue(':limit', EV_ROOT_USERS_PAGE_SIZE, PDO::PARAM_INT);
      $list->bindValue(':offset', $offset, PDO::PARAM_INT);
      $list->execute();
      $userRows = $list->fetchAll(PDO::FETCH_ASSOC);
    }
  } catch (Throwable $error) {
    error_log('EV admin user list or count unavailable: '.$error->getMessage());
    if ($page === 'users') $userListError = true;
  }
}

// Read only local connection metadata and cached vehicle lists; never call Tesla API.
$teslaAccounts = null;
$teslaVehicleCount = null;
$teslaUnknown = 0;
$teslaRows = [];
$teslaError = false;
if ($allowed && in_array($page, ['dashboard', 'tesla'], true)) {
  try {
    $tokenDir = '/home/g143326/.tesla-oauth-tokens';
    $cacheDir = '/home/g143326/.tesla-vehicle-cache';
    if (is_dir($tokenDir) && !is_readable($tokenDir)) throw new RuntimeException('Tesla connection directory unreadable');
    $files = is_dir($tokenDir) ? glob($tokenDir.'/user-*.json') : [];
    if ($files === false) throw new RuntimeException('Tesla connection directory unavailable');
    $ids = [];
    foreach ($files as $file) {
      if (is_file($file) && preg_match('/^user-([1-9][0-9]*)\\.json$/D', basename($file), $match)) {
        $ids[(int)$match[1]] = true;
      }
    }
    $teslaAccounts = 0;
    $teslaVehicleCount = 0;
    $lookup = ev_db()->prepare('SELECT email FROM users WHERE id = :id');
    foreach (array_keys($ids) as $id) {
      $lookup->execute(['id' => $id]);
      $email = $lookup->fetchColumn();
      if ($email === false) continue;
      ++$teslaAccounts;
      $cacheFile = $cacheDir.'/user-'.$id.'.json';
      $cache = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
      $vehicles = is_array($cache['vehicles'] ?? null) ? array_filter($cache['vehicles'], 'is_array') : null;
      if ($vehicles === null || !$vehicles) ++$teslaUnknown;
      if ($vehicles !== null) $teslaVehicleCount += count($vehicles);
      if ($page === 'tesla') {
        $teslaRows[] = ['email' => $email, 'vehicles' => $vehicles ?? [], 'checked_at' => (int)($cache['checked_at'] ?? 0)];
      }
    }
  } catch (Throwable $error) {
    error_log('EV admin Tesla summary unavailable: '.$error->getMessage());
    $teslaError = true;
    $teslaAccounts = $teslaVehicleCount = null;
    $teslaRows = [];
  }
}

?><!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Панель управления · Bosh Charge</title><link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png?v=bc2">
  <?php if ($allowed && $page === 'promos'): ?>
    <link rel="stylesheet" href="/root-promos.css?v=2">
    <script defer src="/root-promos.js?v=3"></script>
  <?php endif ?>
  <link rel="stylesheet" href="/root.css?v=<?= hash_file('sha256', __DIR__.'/root.css') ?>">
  <?php if ($allowed && in_array($page,['faq','smart','news','share'],true)): ?>
  <link rel="stylesheet" href="/root-faq.css?v=<?= hash_file('sha256', __DIR__.'/root-faq.css') ?>">
  <?php endif; ?>
  <?php if ($allowed && in_array($page,['shop','orders','push','finances'],true)): ?>
  <link rel="stylesheet" href="/root-shop.css?v=<?= hash_file('sha256', __DIR__.'/root-shop.css') ?>">
  <?php endif; ?>
  <?php if ($allowed && $page === 'push'): ?>
  <link rel="stylesheet" href="/root-push.css?v=<?= hash_file('sha256', __DIR__.'/root-push.css') ?>">
  <?php endif; ?>
<link rel="stylesheet" href="/context-help.css?v=1"><script defer src="/context-help.js?v=1"></script>
</head>
<body>
<?php if ($allowed): ?>
<div class="bc-layout">
  <aside class="bc-sidebar">
    <a class="bc-brand" href="/root"><svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="10" fill="#ffbb00"/><path d="M18 4 7 18h8l-1 10 11-15h-8z"/></svg>Bosh Charge</a>
    <button type="button" id="bcToggle" aria-expanded="false" aria-controls="bcMenu">Меню</button>
    <nav class="root-menu" id="bcMenu" aria-label="Разделы админки">
      <div class="bc-group"><strong>Обзор</strong>
      <a href="/root"<?= $page === 'dashboard' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z"/></svg>Обзор системы</a>
      <a href="/root?page=analytics"<?= $page === 'analytics' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 20V10m8 10V4m8 16v-6"/></svg>Аналитика</a>
      <a href="/root?page=finances&amp;tab=finik"<?= $page === 'finances' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M2 5h20v14H2zM2 10h20M6 15h3"/></svg>Финансы</a>
      <a href="/root?page=security"<?= $page === 'security' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 2 3 6v6q1 7 9 10 8-3 9-10V6zM8 12l3 3 5-6"/></svg>Безопасность</a>
      </div>
      <div class="bc-group"><strong>Аудитория</strong>
      <a href="/root?page=users"<?= $page === 'users' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M16 21v-2a7 6 0 0 0-14 0v2 M13 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0M17 4q6 3 0 6m0 4q5 1 5 7"/></svg>Пользователи</a>
      <a href="/root?page=tesla"<?= $page === 'tesla' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 17V11l3-7h12l3 7v6H3zm0-6h18M5 17v3m14-3v3M6 14h2m8 0h2"/></svg>Tesla</a>
      <a href="/root?page=businesses"<?= $page === 'businesses' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 10v11h16V10M2 10l3-7h14l3 7H2zm7 11v-7h6v7"/></svg>Компании</a>
      <a href="/root?page=comments"<?= $page === 'comments' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 4h18v13H9l-6 4zM7 9h10m-10 4h5"/></svg>Сообщения о станциях</a>
      <a href="/root?page=push"<?= $page === 'push' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M5 10a7 7 0 0 1 14 0v4l2 3H3l2-3zM10 20q2 3 4 0"/></svg>Уведомления</a>
      </div>
      <div class="bc-group"><strong>Контент</strong>
      <a href="/root?page=news"<?= $page === 'news' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 3h15v17H3zM7 8h7m-7 4h7m-7 4h4M18 8h4v12h-4"/></svg>Новости</a>
      <a href="/root?page=faq"<?= $page === 'faq' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M9 9a3 3 0 1 1 4 3l-1 2m0 3v.1"/></svg>FAQ</a>
      <a href="/root?page=promos"<?= $page === 'promos' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 9h6l12-5v16L9 15H3zM9 9v6l2 6H7l-2-6"/></svg>Реклама на карте</a>
      <a href="/root?page=donation"<?= $page === 'donation' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 21 3 12C-2 4 8 0 12 7c4-7 14-3 9 5z"/></svg>Поддержка проекта</a>
      </div>
      <div class="bc-group"><strong>Приложение</strong>
      <a href="/root?page=smart"<?= $page === 'smart' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0zm-2 5 6 6"/></svg>Умный поиск</a>
      <a href="/root?page=share"<?= $page === 'share' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M8 12 16 6M8 12l8 6M8 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0M22 5a3 3 0 1 1-6 0 3 3 0 1 1 6 0M22 19a3 3 0 1 1-6 0 3 3 0 1 1 6 0"/></svg>Рассказать другу</a>
      <a href="/root?page=updates"<?= $page === 'updates' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 15v5h16v-5M12 15V3m-5 5 5-5 5 5"/></svg>Обновления</a>
      <a href="/root?page=landing"<?= $page === 'landing' ? ' aria-current="page"' : '' ?>><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M2 4h20v16H2zM2 9h20M8 9v11"/></svg>Лендинг</a>
      </div>
    </nav>
  </aside>
  <script type="module" src="/root-menu.js?v=1"></script>
<?php endif; ?>
<main class="admin">
  <nav><a href="/">Карта зарядок</a><a href="/account.html">Кабинет</a></nav>
  <h1><?= $allowed ? ([
    'dashboard' => 'Обзор системы',
    'comments' => 'Сообщения о станциях',
    'updates' => 'Обновления',
    'analytics' => 'Аналитика',
    'finances' => 'Финансы',
    'security' => 'Безопасность',
    'users' => 'Пользователи',
    'tesla' => 'Tesla',
    'businesses' => 'Компании',
    'push' => 'Уведомления',
    'news' => 'Новости',
    'faq' => 'FAQ',
    'promos' => 'Реклама на карте',
    'donation' => 'Поддержка проекта',
    'smart' => 'Умный поиск',
    'share' => 'Рассказать другу',
    'landing' => 'Лендинг',
  ][$page] ?? 'Панель управления') : 'Панель управления' ?></h1>
  <?php if ($allowed): ?>
    <?php if ($page === 'push'): ?>
    <?php require __DIR__.'/root-push-view.php'; ?>
    <?php elseif ($page === 'share'): ?>
    <?php require __DIR__.'/root-share.php'; ?>
    <?php elseif ($page === 'smart'): ?>
    <?php require __DIR__.'/root-smart-view.php'; ?>
    <?php elseif ($page === 'finances'): ?>
    <div class="shop-admin finance-admin">
      <?php require __DIR__.'/root-finance-nav.php'; ?>
      <?php require __DIR__.($subscriptionTab ? '/root-subscriptions-view.php' : '/root-finik-view.php'); ?>
    </div>
    <?php elseif ($page === 'orders'): ?>
    <?php require __DIR__.'/root-orders-view.php'; ?>
    <?php elseif ($page === 'shop'): ?>
    <?php require __DIR__.'/root-shop-view.php'; ?>
    <?php elseif ($page === 'news'): ?>
    <?php require __DIR__.'/root-news-view.php'; ?>
    <?php elseif ($page === 'faq'): ?>
    <div class="section-heading"><h2>Вопросы и ответы</h2><a href="/faq">Открыть FAQ</a></div><p class="note">Изменения сохраняются в базе данных и сразу становятся доступны посетителям. Скрытые вопросы видны только здесь.</p>
    <p id="faqStatus" role="status"></p>
    <section class="faq-editor card">
    <h2 id="editorTitle">Новый вопрос</h2><form id="faqForm">
    <input type="hidden" name="id" id="faqId">
    <label>Категория<select id="faqCategory" required></select></label>
    <label>Вопрос<input id="faqQuestion" maxlength="350" required></label>
    <label>Ответ<textarea id="faqAnswer" rows="7" maxlength="10000" required></textarea></label>
    <div class="faq-form-row"><label>Порядок<input type="number" id="faqOrder" min="0" max="100000" value="100" required></label><label class="check"><input type="checkbox" id="faqPublished" checked> Опубликован</label></div>
    <div class="faq-buttons"><button type="submit" id="faqSave">Сохранить вопрос</button><button type="button" id="faqCancel" class="secondary">Отмена</button></div>
    </form></section>
    <section class="faq-admin-list"><div class="section-heading"><h2>Все вопросы</h2><input type="search" id="faqFilter" placeholder="Найти вопрос…"></div><p class="note" id="faqReorderHint">Перетащите вопрос за заголовок или используйте стрелки. Порядок сохраняется автоматически.</p><div id="faqCards"></div></section>
    <script src="/root-faq.js?v=<?= hash_file('sha256', __DIR__.'/root-faq.js') ?>" type="module"></script>
    <?php elseif ($page === 'wraps'): ?>
    <section class="card">
      <h2>Пользовательские скины</h2>
      <p class="note">Загрузите до 10 PNG за раз. Они появятся в кабинете выбранной модели без значка Tesla. Размер каждого — до 1 МБ.</p>
      <?php if (isset($_GET['saved'])): ?><p role="status">Добавлено: <?= (int)$_GET['saved'] ?> · Не принято: <?= (int)($_GET['failed']??0) ?></p><?php endif; ?>
      <?php if (isset($_GET['error'])): ?><p role="alert"><?= htmlspecialchars(is_string($_GET['error'])?$_GET['error']:'Не удалось принять файлы.',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p><?php endif; ?>
      <form class="donation-form" method="post" action="/api/wraps.php" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="from" value="admin">
        <label>Модель <select name="model" required>
        <?php foreach (EV_WRAP_MODELS as $model): ?>
          <option value="<?= htmlspecialchars($model,ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars($model==='model3'?'Model 3 · 2017–2023':$model,ENT_QUOTES,'UTF-8') ?></option>
        <?php endforeach; ?>
        </select></label>
        <label>PNG <input type="file" name="skins[]" accept="image/png,.png" multiple required></label>
        <button type="submit">Добавить скины</button>
      </form>
      <h3>Загружено: <?= count($wrapItems) ?></h3>
      <?php foreach ($wrapItems as $item): ?>
        <article class="card business-directory-item">
          <img width="100" height="100" loading="lazy" src="<?= htmlspecialchars($item['url'],ENT_QUOTES,'UTF-8') ?>" alt="">
          <h3><?= htmlspecialchars($item['title'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></h3>
          <p><?= htmlspecialchars($item['model'].' · '.$item['author'].' · '.$item['email'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p>
          <p class="note"><?= $item['status']==='pending'?'На модерации':'Опубликован' ?> · <?= htmlspecialchars((string)$item['date'],ENT_QUOTES,'UTF-8') ?> · Скачиваний: <?= (int)$item['downloads'] ?></p>
          <form method="post" action="/api/wraps.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf,ENT_QUOTES,'UTF-8') ?>">
            <input type="hidden" name="from" value="admin">
            <input type="hidden" name="model" value="<?= htmlspecialchars($item['model'],ENT_QUOTES,'UTF-8') ?>">
            <input type="hidden" name="file" value="<?= htmlspecialchars($item['file'],ENT_QUOTES,'UTF-8') ?>">
            <?php if ($item['status']==='pending'): ?><button type="submit" name="action" value="approve">Одобрить</button><?php endif; ?>
            <button type="submit" name="action" value="delete">Удалить</button>
          </form>
        </article>
      <?php endforeach; ?>
    </section>
    <?php elseif ($page === 'tesla'): ?>
    <section class="card users" aria-labelledby="teslaSummary">
      <h2 id="teslaSummary">Подключённые Tesla</h2>
      <p class="total"><?= $teslaVehicleCount === null ? 'Недоступно' : number_format($teslaVehicleCount, 0, ',', ' ') ?></p>
      <p class="note">Аккаунтов с локальной привязкой: <?= $teslaAccounts === null ? 'Недоступно' : number_format($teslaAccounts, 0, ',', ' ') ?> · Без сведений об автомобилях: <?= $teslaAccounts === null ? '—' : $teslaUnknown ?></p>
      <p class="note">Количество записей автомобилей в кэше (до 3 на аккаунт), без запросов к Tesla API. Отозванные разрешения могут оставаться в локальной привязке.</p>
      <?php if ($page === 'dashboard'): ?><a href="/root?page=tesla">Список подключений</a><?php endif; ?>
    </section>

    <section class="card root-user-list">
      <div class="section-heading"><h2>Автомобили и аккаунты</h2><a href="/root?page=tesla">Обновить</a></div>
      <?php if ($teslaError): ?>
        <p role="alert">Не удалось загрузить подключения.</p>
      <?php elseif (!$teslaRows): ?>
        <p class="note">Подключений пока нет.</p>
      <?php else: ?>
      <div class="root-user-table-wrap"><table class="root-user-table">
        <thead><tr><th scope="col">Email</th><th scope="col">Модель</th><th scope="col">VIN (последние 4)</th><th scope="col">Обновление (UTC)</th></tr></thead>
        <tbody>
        <?php foreach ($teslaRows as $row): ?>
          <?php foreach ($row['vehicles'] ?: [[]] as $car): ?>
          <tr>
            <td><?= htmlspecialchars((string)$row['email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
            <td><?= htmlspecialchars(in_array($car['model'] ?? '', ['3','Y','S','X'], true) ? 'Model '.$car['model'] : ($car ? 'Tesla' : 'Нет данных'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
            <td><?= htmlspecialchars((string)($car['vin_suffix'] ?? '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
            <td><?= $row['checked_at'] > 0 ? gmdate('d.m.Y H:i', $row['checked_at']) : '—' ?></td>
          </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </section>
    <?php elseif ($page === 'security'): require __DIR__.'/root-security.php'; ?>
    <?php elseif ($page === 'analytics'): ?>
    <?php $iosTab = ($_GET['tab'] ?? '') === 'ios'; ?>
    <nav class="root-user-pages" aria-label="Разделы аналитики">
      <a href="/root?page=analytics"<?= !$iosTab ? ' aria-current="page"' : '' ?>>Аудитория</a>
      <a href="/root?page=analytics&amp;tab=ios"<?= $iosTab ? ' aria-current="page"' : '' ?>>iOS</a>
    </nav>
    <?php if ($iosTab): require __DIR__.'/root-ios-analytics.php'; else: ?>
    <section aria-labelledby="analyticsTitle">
      <div class="section-heading"><h2 id="analyticsTitle">Аналитика аудитории<button type="button" data-help="audience" aria-label="Справка. Аналитика аудитории" aria-haspopup="dialog"></button></h2><div><label for="analyticsDays">Период</label> <select id="analyticsDays"><option value="1">Сегодня</option><option value="7">7 дней</option><option value="30" selected>30 дней</option><option value="90">90 дней</option></select> <button id="analyticsRefresh" type="button">Обновить</button></div></div>
      <p id="analyticsStatus" class="note" role="status"></p><div id="analyticsContent"></div>
    </section>
    <script src="/root-analytics.js?v=<?= hash_file('sha256', __DIR__.'/root-analytics.js') ?>" type="module"></script>
    <?php endif; ?>
    <?php elseif ($page === 'businesses'): ?>

    <section class="card users" aria-labelledby="publishedBusinessTitle">
      <div class="section-heading"><h2 id="publishedBusinessTitle">Опубликованные компании</h2><a href="/root?page=businesses">Обновить</a></div>
      <?php if ($businessLoadError): ?>
        <p role="alert">Не удалось загрузить каталог.</p>
      <?php else: ?>
        <p class="total"><?= $businessMapCount ?></p>
        <p class="note">На карте · Всего одобрено: <?= $businessCount ?></p>
      <?php endif; ?>
      <?php if ($businessError!==''): ?><p role="alert"><?= root_business_html($businessError) ?></p><?php elseif (isset($_GET['saved'])): ?><p role="status">Данные компании сохранены.</p><?php endif; ?>
      <?php if ($businessEdit): ?>
        <h3>Редактирование компании</h3>
        <form class="donation-form" method="post" action="/root?page=businesses&amp;edit=<?= (int)$businessEdit['id'] ?>&amp;p=<?= $businessPage ?>">
          <input type="hidden" name="csrf" value="<?= root_business_html($csrf) ?>">
          <input type="hidden" name="id" value="<?= (int)$businessEdit['id'] ?>">
          <label>Название<input name="name" required maxlength="150" value="<?= root_business_html($businessEdit['name']) ?>"></label>
          <label>Категория <select name="category_id" required>
          <?php foreach ($businessCategories as $category): ?>
            <option value="<?= (int)$category['id'] ?>"<?= (int)$businessEdit['category_id']===(int)$category['id']?' selected':'' ?>><?= root_business_html($category['name_ru']) ?></option>
          <?php endforeach; ?>
          </select></label>
          <p class="note">Одобренные компании с корректными координатами показываются в слоях «Сервисы» (EV-автосервисы) и «Зарядные аксессуары».</p>
          <label>Адрес<input name="address" required maxlength="255" value="<?= root_business_html($businessEdit['address']) ?>"></label>
          <label>Описание<textarea name="description" rows="5" maxlength="1500"><?= root_business_html($businessEdit['description']) ?></textarea></label>
          <label>Телефон<input name="phone" type="tel" maxlength="40" value="<?= root_business_html($businessEdit['phone']) ?>"></label>
          <label>WhatsApp<input name="whatsapp" type="tel" maxlength="40" value="<?= root_business_html($businessEdit['whatsapp']) ?>"></label>
          <label>Instagram (необязательно)<input name="instagram" maxlength="300" placeholder="@company" value="<?= root_business_html($businessEdit['instagram']) ?>"></label>
          <div class="donation-total-fields">
            <label>Широта<input name="latitude" type="number" step="0.0000001" min="-90" max="90" required value="<?= root_business_html($businessEdit['latitude']) ?>"></label>
            <label>Долгота<input name="longitude" type="number" step="0.0000001" min="-180" max="180" required value="<?= root_business_html($businessEdit['longitude']) ?>"></label>
          </div>
          <div><button type="submit">Сохранить</button> <a href="/root?page=businesses&amp;p=<?= $businessPage ?>">Закрыть</a></div>
        </form>
      <?php endif; ?>
      <?php if (!$businessLoadError && !$businessRows): ?><p class="note">Опубликованных компаний пока нет.</p><?php endif; ?>
      <?php foreach ($businessRows as $company): ?>
        <details class="card root-user-list business-directory-item">
          <summary><strong><?= root_business_html($company['name']) ?></strong> · <span class="feedback-state"><?= $company['on_map']?'На карте':'Не на карте' ?></span></summary>
          <p class="note"><?= root_business_html($company['category']) ?> · ID <?= (int)$company['id'] ?></p>
          <p>Адрес: <?= root_business_html($company['address'] ?? '—') ?></p>
          <p>Описание: <?= root_business_html($company['description'] ?? '—') ?></p>
          <p>Телефон: <?= root_business_html($company['phone'] ?? '—') ?><br>WhatsApp: <?= root_business_html($company['whatsapp'] ?? '—') ?></p>
          <p>Instagram: <?php if ($company['instagram']): ?><a href="<?= root_business_html($company['instagram']) ?>" target="_blank" rel="noopener noreferrer"><?= root_business_html($company['instagram']) ?></a><?php else: ?>—<?php endif; ?><br>Переходы в Instagram за 30 дней: <?= (int)($instagramCounts[$company['id']]??0) ?></p>
          <p>Координаты: <?= root_business_html($company['latitude'] ?? '—') ?>, <?= root_business_html($company['longitude'] ?? '—') ?></p>
          <?php if ($company['latitude']!==null && $company['longitude']!==null): ?>
            <a target="_blank" rel="noopener noreferrer" href="https://www.openstreetmap.org/?mlat=<?= rawurlencode((string)$company['latitude']) ?>&amp;mlon=<?= rawurlencode((string)$company['longitude']) ?>#map=17/<?= rawurlencode((string)$company['latitude']) ?>/<?= rawurlencode((string)$company['longitude']) ?>">Посмотреть точку</a><br>
          <?php endif; ?>
          <a class="action" href="/root?page=businesses&amp;p=<?= $businessPage ?>&amp;edit=<?= (int)$company['id'] ?>">Редактировать</a>
          <button type="button" data-delete-company="<?= (int)$company['id'] ?>" data-name="<?= root_business_html($company['name']) ?>" data-csrf="<?= root_business_html($csrf) ?>">Удалить компанию</button>
        </details>
      <?php endforeach; ?>
      <?php if (!$businessLoadError && $businessPages>1): ?>
        <nav class="root-user-pages" aria-label="Страницы компаний">
          <?php if ($businessPage>1): ?><a href="/root?page=businesses&amp;p=<?= $businessPage-1 ?>">Назад</a><?php endif; ?>
          <span>Страница <?= $businessPage ?> из <?= $businessPages ?></span>
          <?php if ($businessPage<$businessPages): ?><a href="/root?page=businesses&amp;p=<?= $businessPage+1 ?>">Вперёд</a><?php endif; ?>
        </nav>
      <?php endif; ?>
    </section>

    <section aria-labelledby="businessReviewTitle">
      <div class="section-heading"><h2 id="businessReviewTitle">Заявки компаний</h2><button type="button" id="businessReviewRefresh">Обновить</button></div>
      <select id="businessView" aria-label="Статус заявок"><option value="pending">На проверке</option><option value="inactive">Черновики и на доработке</option></select>
      <p id="businessReviewStatus" role="status"></p>
      <div id="businessReviewCards"></div>
      <button type="button" id="businessReviewNext" hidden>Показать ещё</button>
    </section>
    <script src="/root-businesses.js?v=<?= hash_file('sha256', __DIR__.'/root-businesses.js') ?>" type="module"></script>
    <?php elseif ($page === 'landing'): ?>
    <section class="card" id="landing-apk" data-token="<?= htmlspecialchars($csrf,ENT_QUOTES,'UTF-8') ?>">
      <h2>Лендинг · Android APK</h2>
      <p><a href="/api/landing-apk.php?download=1">Скачать текущий APK</a> · charge.bosh.kg</p>
      <div id="apk-live"></div>
      <fieldset class="donation-form" disabled>
        <legend>Новая версия</legend>
        <label>Перетащите APK сюда или выберите файл до 150 МБ
          <input type="file" accept=".apk" id="apk-file">
        </label>
        <p>Подписанный релиз kg.bosh.tesla. Новая загрузка заменит черновик.</p>
        <div id="apk-draft"></div>
      </fieldset>
      <p role="status" id="apk-status">Загрузка…</p>
      <h3>История публикаций</h3>
      <div id="apk-history"></div>
      <p>Храним три сборки, включая текущую. Счётчик показывает запросы на скачивание. Откат меняет файл на сайте. Установленные приложения останутся без изменений.</p>
    </section>
    <script defer src="/root-landing.js"></script>
    <?php elseif ($page === 'updates'): ?>
    <section class="card"><h2>Обновления приложения<button type="button" data-help="update" aria-label="Справка. Обновления приложения" aria-haspopup="dialog"></button></h2>
    <p>Включайте уведомление после публикации версии в магазине. Оно появится при открытии приложения у пользователей более старой версии; рекомендованное обновление можно отложить на сутки. Обязательное действует только ниже минимальной версии. Не включайте его до доступности релиза во всех нужных регионах.</p>
    <?php if ($updateError!==''): ?><p role="alert"><?= htmlspecialchars($updateError,ENT_QUOTES,'UTF-8') ?></p><?php elseif(isset($_GET['saved'])): ?><p role="status">Настройки сохранены.</p><?php endif; ?>
    <?php if ($updateSettings!==null): ?>
    <form class="donation-form" method="post" action="/root?page=updates">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf,ENT_QUOTES,'UTF-8') ?>">
      <?php foreach (['ios'=>'iOS / App Store','android'=>'Android / Google Play','apk'=>'Android / APK с сайта'] as $os=>$label): $item=$updateSettings[$os]; ?>
      <fieldset><legend><?= $label ?></legend>
      <label><input type="checkbox" name="<?= $os ?>[enabled]"<?= $item['enabled']?' checked':'' ?>> Показывать уведомление</label>
      <label>Новая версия <input name="<?= $os ?>[version]" maxlength="24" placeholder="1.1.0" value="<?= htmlspecialchars($item['version'],ENT_QUOTES,'UTF-8') ?>"></label>
      <?php if ($os==='apk'): ?>
      <p>Только для сборок с сайта. Обновление можно отложить на сутки. Включайте после проверки подписи и установки поверх предыдущей версии.</p>
      <label>versionCode <input type="number" name="apk[versionCode]" min="1" max="2100000000" value="<?= (int)$item['versionCode'] ?: '' ?>"></label>
      <label>Что изменилось (кыргызча) <textarea name="apk[message_ky]" maxlength="500"><?= htmlspecialchars($item['message_ky'],ENT_QUOTES,'UTF-8') ?></textarea></label>
      <?php else: ?>
      <label>Минимальная поддерживаемая версия <input name="<?= $os ?>[minimum_version]" maxlength="24" placeholder="1.0.0" value="<?= htmlspecialchars($item['minimum_version'],ENT_QUOTES,'UTF-8') ?>"></label>
      <label>Режим <select name="<?= $os ?>[mode]"><option value="optional"<?= $item['mode']==='optional'?' selected':'' ?>>Рекомендованное</option><option value="required"<?= $item['mode']==='required'?' selected':'' ?>>Обязательное ниже минимальной версии</option></select></label>
      <?php endif; ?>
      <label><?= $os==='apk'?'Подписанный APK · https://charge.bosh.kg/BoshCharge.apk':'Ссылка на приложение' ?> <input type="url" name="<?= $os ?>[url]" maxlength="500" value="<?= htmlspecialchars($item['url'],ENT_QUOTES,'UTF-8') ?>"></label>
      <label>Заголовок <input name="<?= $os ?>[title]" maxlength="80" required value="<?= htmlspecialchars($item['title'],ENT_QUOTES,'UTF-8') ?>"></label>
      <label><?= $os==='apk'?'Что изменилось (RU)':'Сообщение' ?> <textarea name="<?= $os ?>[message]" maxlength="500" required rows="3"><?= htmlspecialchars($item['message'],ENT_QUOTES,'UTF-8') ?></textarea></label>
      <div class="update-preview" aria-label="Предпросмотр уведомления"><strong data-preview-title></strong><p data-preview-message></p><p data-preview-version></p><span>Обновить</span> <span data-preview-later> · Позже</span></div>
      </fieldset><?php endforeach; ?>
      <button type="submit">Сохранить настройки</button>
    </form><script src="/root-updates.js" defer></script><?php endif; ?></section>
    <?php elseif ($page === 'promos'): ?>
    <section class="promos"><?php require __DIR__.'/root-promos.php'; ?></section>
    <?php elseif ($page === 'donation'): ?>
    <section class="card">
      <h2>Поддержка проекта</h2>
      <?php if ($donationError !== ''): ?>
        <p role="alert"><?= htmlspecialchars($donationError, ENT_QUOTES, 'UTF-8') ?></p>
      <?php elseif (isset($_GET['saved'])): ?>
        <p role="status">Настройки сохранены.</p>
      <?php endif; ?>
      <?php if ($donation !== null): ?>
      <form class="donation-form" action="/root?page=donation" method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <label>Сообщение <textarea name="message" rows="3" maxlength="240" required><?= htmlspecialchars($donation['message'], ENT_QUOTES, 'UTF-8') ?></textarea></label>
        <label>Текст кнопки <input name="button" maxlength="48" value="<?= htmlspecialchars($donation['button'], ENT_QUOTES, 'UTF-8') ?>" required></label>
        <div class="donation-total-fields">
          <label>Всего собрано, сом <input type="number" name="total_amount" min="0" max="999999999.99" step="0.01" inputmode="decimal" placeholder="Например, 12500" value="<?= htmlspecialchars((string)($donation['total_amount'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
          <label>Дата обновления суммы <input type="date" name="total_updated_at" value="<?= htmlspecialchars((string)($donation['total_updated_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></label>
        </div>
        <p class="note">Сумма и дата указываются вручную. Оставьте оба поля пустыми, чтобы скрыть статистику на главной.</p>
        <label>QR-код <input name="qr" type="file" accept="image/png,image/jpeg,image/webp"></label>
        <p class="note"><?= $donation['image'] === '' ? 'QR-код ещё не загружен.' : 'QR-код загружен. Выберите новый файл для замены.' ?> PNG, JPEG или WebP до 2 МБ.</p>
        <label><input type="checkbox" name="enabled"<?= $donation['enabled'] ? ' checked' : '' ?>> Показывать на карте</label>
        <button type="submit">Сохранить</button>
      </form>
      <?php endif; ?>
    </section>
    <?php elseif ($page === 'dashboard' || $page === 'users'): ?>
    <?php if ($page === 'users'): ?>
    <section class="card users" aria-labelledby="users">
      <h2 id="users">Пользователи в базе</h2>
      <p class="total"><?= $userCount === null ? 'Недоступно' : number_format($userCount, 0, ',', ' ') ?></p>
    </section>
    <section class="card root-user-list" aria-labelledby="rootUserListTitle">
      <div class="section-heading"><h2 id="rootUserListTitle">Зарегистрированные пользователи</h2><span class="muted">По 25 на странице</span></div>
      <?php if ($userListError): ?>
        <p class="note" role="alert">Не удалось загрузить список пользователей.</p>
      <?php elseif (!$userRows): ?>
        <p class="note">Пользователей пока нет.</p>
      <?php else: ?>
        <div class="root-user-table-wrap">
          <table class="root-user-table">
            <thead><tr><th scope="col">ID</th><th scope="col">Email</th><th scope="col">Google</th></tr></thead>
            <tbody>
            <?php foreach ($userRows as $row): ?>
              <tr>
                <td><?= (int) $row['id'] ?></td>
                <td><?= htmlspecialchars((string) $row['email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                <td><?= (int) $row['google_linked'] ? 'Подключён' : 'Нет' ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <nav class="root-user-pages" aria-label="Страницы пользователей">
          <?php if ($userPage > 1): ?><a href="/root?page=users&amp;p=<?= $userPage - 1 ?>">Назад</a><?php endif; ?>
          <span>Страница <?= $userPage ?> из <?= $userTotalPages ?></span>
          <?php if ($userPage < $userTotalPages): ?><a href="/root?page=users&amp;p=<?= $userPage + 1 ?>">Вперёд</a><?php endif; ?>
        </nav>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($page === 'dashboard'): ?>
    <?php require __DIR__ . '/root-charge24.php'; ?>
    <section class="bc-overview" aria-labelledby="networks">
      <div class="section-heading">
        <div><h2 id="networks">Зарядные станции</h2><p id="networkStatus" role="status">Загрузка статистики…</p></div>
        <button id="refreshNetworks" type="button">Обновить сети</button>
      </div>
      <div id="bcNotice" role="status" hidden></div>
      <div class="bc-metrics">
        <a href="#networkCards">Станции на карте<b id="bcTotal">—</b><small id="bcCoverage">По видимым сетям</small></a>
        <a href="#networkCards">Работают<b id="bcWorking">—</b><small id="bcRate">Включая занятые</small></a>
        <a href="/root?page=users">Пользователи ↗<b><?= $userCount === null ? '—' : number_format($userCount, 0, ',', ' ') ?></b><small><?= $userCount === null ? 'Данные недоступны' : 'Всего в базе' ?></small></a>
        <a href="/root?page=tesla">Сохранённые Tesla ↗<b><?= $teslaVehicleCount === null ? '—' : number_format($teslaVehicleCount, 0, ',', ' ') ?></b><small><?= $teslaAccounts === null ? 'Данные недоступны' : 'Аккаунты · '.$teslaAccounts.' / без данных об авто · '.$teslaUnknown ?></small></a>
      </div>
      <div class="card bc-report">
        <div class="section-heading"><h2>Операторы</h2><a href="#mapVisibility">Показ на карте ↓</a></div>
        <div id="networkCards"></div>
        <p class="note">Станция работает, если хотя бы один разъём исправен, даже когда он занят. Раскройте строку для просмотра тарифов и времени обновления.</p>
      </div>
    </section>
    <section class="bc-settings" aria-label="Настройки операторов">
      <article class="card" id="mapVisibility">
        <h3>Показ на карте и в фильтрах</h3>
        <p class="note">Изменения действуют для всех пользователей. Сбор данных продолжается.</p>
        <?php if ($visibilityError): ?><p role="alert">Не удалось изменить показ оператора.</p><?php endif; ?>
        <?php foreach (MAP_NETWORKS as $key => $label): $shown = !in_array($key, $hiddenNetworks, true); ?>
          <form method="post" action="/root#mapVisibility" class="map-network">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="map_network" value="<?= $key ?>">
            <strong><?= $label ?></strong>
            <button type="submit" role="switch" aria-label="Показ на карте · <?= $label ?>" aria-checked="<?= $shown ? 'true' : 'false' ?>" name="visible" value="<?= $shown ? '0' : '1' ?>"><?= $shown ? 'Вкл.' : 'Выкл.' ?></button>
          </form>
        <?php endforeach; ?>
      </article>
      <article class="card">
        <h3>Настройки RedPay</h3>
        <p>Оператор <?= $redpayEnabled ? 'включён' : 'отключён' ?>.
          API <?= !$redpayConfigured ? 'ожидает RP_TOKEN' : (!$redpayEnabled ? 'приостановлен' : ($redpayFresh ? 'доступен' : 'ожидает успешного обновления')) ?>.</p>
        <p>Кэш <?= !$redpayUpdated ? 'пуст' : ($redpayEnabled && $redpayConfigured && $redpayFresh ? 'актуален' : 'сохранён, статусы неактуальны') ?>.
          Последнее успешное обновление <?= $redpayUpdated ? htmlspecialchars(gmdate('Y-m-d H:i', $redpayUpdated).' UTC', ENT_QUOTES, 'UTF-8') : '—' ?>.</p>
        <p>Локаций <?= (int) ($redpayCache['locationCount'] ?? 0) ?> · станций <?= count($redpayCache['stations'] ?? []) ?> · рукавов <?= (int) ($redpayCache['connectorCount'] ?? 0) ?></p>
        <?php if (!empty($redpayCache['error'])): ?><p>Ошибка API · <?= htmlspecialchars($redpayCache['error'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <?php if ($redpayError): ?><p role="alert"><?= htmlspecialchars($redpayError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <form method="post" action="/root">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
          <button type="submit" name="redpay_enabled" value="<?= $redpayEnabled ? '0' : '1' ?>"><?= $redpayEnabled ? 'Отключить RedPay' : 'Включить RedPay' ?></button>
        </form>
      </article>
    </section>
    <?php endif; ?>
    <?php else: ?>
    <section class="feedback-section" aria-labelledby="feedbackTitle">
      <div class="section-heading"><h2 id="feedbackTitle">Сообщения о станциях</h2><button id="refreshFeedback" type="button">Обновить</button></div>
      <p class="note">Новые сообщения сверху. Метка показывает, виден ли текст на карте.</p>
      <p id="feedbackStatus" role="status" aria-live="polite">Загрузка сообщений…</p>
      <div id="feedbackCards" class="feedback-cards"></div>
      <div class="feedback-pages"><button id="feedbackPrev" type="button" disabled>Назад</button><span id="feedbackPage"></span><button id="feedbackNext" type="button" disabled>Вперёд</button></div>
    </section>
    <?php endif; ?>
    <?php if ($page === 'dashboard' || $page === 'comments'): ?>
    <script src="/root.js?v=<?= hash_file('sha256', __DIR__.'/root.js') ?>" type="module"></script>
    <?php endif; ?>
  <?php else: ?>
    <section class="card">
      <h2><?= $user ? 'Доступ закрыт' : 'Войдите в аккаунт владельца' ?></h2>
      <?php if (isset($_GET['auth_error'])): ?><p>Не удалось завершить вход. Попробуйте ещё раз.</p><?php endif; ?>
      <a class="action" href="/api/google-start.php?return=root">Войти через Google</a>
    </section>
  <?php endif; ?>
</main>
<?php if ($allowed): ?></div><?php endif; ?>
</body>
</html>
