<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/business-profile.php';
require_once __DIR__.'/business-revisions.php';
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','POST'], true)) ev_response(405,['error'=>'method_not_allowed']);
const EV_VEHICLE_LIMIT = 3;
const EV_CONNECTORS = ['CCS2','GB/T','NACS','Type2','CHAdeMO'];
ev_session();
$action = $_GET['action'] ?? 'me';
try {
  if ($action === 'smart_search') {
    require_once __DIR__.'/smart-search.php';
    smart_api($_SERVER['REQUEST_METHOD']);
  }
  if ($action === 'connector_alerts') {
    require_once __DIR__.'/connector-alerts.php';
    $method = $_SERVER['REQUEST_METHOD'];
    ev_connector_alert_account($method, $method === 'GET' ? $_GET : ev_input());
  }
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if ($action === 'me') {
      require_once __DIR__.'/apple-auth.php';
      ev_response(200,['user'=>ev_user(),'csrf'=>$_SESSION['csrf'],'appleSignIn'=>ev_apple_config()!==null]);
    }
    if ($action === 'finik_pilot_service') {
      require_once __DIR__.'/finik-storage.php';
      $owner = (int)ev_require_user()['id'];
      $db = ev_db();
      $offered = finik_pilot_service_offered($db, $owner);
      $payment = finik_pilot_service_payment($db, $owner);
      $paid = ($payment['status'] ?? null) === 'paid';
      $paused = $paid && !empty($payment['access_paused']);
      if (!$offered && !$paid) ev_response(200, ['service'=>null]);
      ev_response(200, ['service'=>[
        'name'=>FINIK_PILOT_SERVICE_NAME,
        'amountMinor'=>FINIK_PILOT_SERVICE_AMOUNT,
        'available'=>$offered && finik_checkout_enabled(finik_config()),
        'active'=>$paid && !$paused,
        'paused'=>$paused,
        'accessExpires'=>isset($payment['access_expires']) ? (int)$payment['access_expires'] : null,
        'paymentId'=>$payment['id'] ?? null,
      ]]);
    }
    if ($action === 'notifications') {
      $user = ev_require_user();
      if (($_GET['count'] ?? null) === 'unread') {
        $query = ev_db()->prepare('SELECT COUNT(*) FROM user_notifications
          WHERE user_id=? AND dismissed_at IS NULL AND read_at IS NULL');
        $query->execute([$user['id']]);
        ev_response(200,['unread'=>(int)$query->fetchColumn()]);
      }
      require_once __DIR__.'/notifications.php';
      $before = filter_var($_GET['before'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: PHP_INT_MAX;
      $query = ev_db()->prepare('SELECT id,title,body,station_id,SUBSTRING_INDEX(event_key,\':\',1) AS type,CASE WHEN event_key LIKE \'smart:%\' THEN SUBSTRING_INDEX(event_key,\':\',-1) END AS smart_id,CASE WHEN event_key LIKE \'campaign:%:news:%\' THEN SUBSTRING_INDEX(event_key,\':\',-1) END AS news_id,UNIX_TIMESTAMP(read_at) AS read_at,UNIX_TIMESTAMP(created_at) AS created_at FROM user_notifications
        WHERE user_id=? AND dismissed_at IS NULL AND id<? ORDER BY id DESC LIMIT 21');
      $query->execute([$user['id'],$before]);
      $items = $query->fetchAll();
      $more = count($items)>20;
      if ($more) array_pop($items);
      require_once __DIR__.'/fcm-push.php';
      ev_response(200,['items'=>$items,'more'=>$more,'pushAvailable'=>ev_push_config()!==null,
        'androidPushAvailable'=>ev_fcm_config()!==null,'webPush'=>ev_fcm_web_config()]);
    }
    if ($action === 'station_favorites') {
      $user = ev_user();
      if (!$user) ev_response(200,['signedIn'=>false]);
      $query = ev_db()->prepare('SELECT station_id FROM user_station_favorites WHERE user_id=? AND station_id NOT LIKE \'charge24:%\'');
      $query->execute([$user['id']]);
      ev_response(200,['signedIn'=>true,'csrf'=>$_SESSION['csrf'],'stations'=>$query->fetchAll(PDO::FETCH_COLUMN)]);
    }
    if ($action === 'map_preferences') {
      $user = ev_user();
      if (!$user) ev_response(200,['signedIn'=>false]);
      $db = ev_db();
      $query = $db->prepare('SELECT use_vehicle_connectors, filters_json FROM user_map_preferences WHERE user_id=?');
      $query->execute([$user['id']]);
      $row = $query->fetch();
      $automatic = (bool)($row['use_vehicle_connectors'] ?? false);
      $connectors = [];
      if ($automatic) {
        $query = $db->prepare('SELECT connector FROM user_vehicles WHERE user_id=?');
        $query->execute([$user['id']]);
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $value) {
          $connectors = array_merge($connectors, explode(',', (string)$value));
        }
        // Tesla connector preferences are user supplied and included alongside manually added cars.
        $connectors=array_merge($connectors,ev_tesla_connector_read((int)$user['id']));
        $connectors = array_values(array_unique(array_intersect(EV_CONNECTORS, $connectors)));
      }
      ev_response(200,[
        'signedIn'=>true, 'csrf'=>$_SESSION['csrf'], 'automatic'=>$automatic, 'connectors'=>$connectors,
        'filters'=>json_decode($row['filters_json'] ?? 'null', true)
      ]);
    }
    if ($action === 'vehicles') {
      $u=ev_require_user(); $s=ev_db()->prepare('SELECT id,make,model,model_year,connector,is_primary FROM user_vehicles WHERE user_id=? ORDER BY is_primary DESC,id DESC');
      $s->execute([$u['id']]);
      $vehicles=$s->fetchAll();
      foreach ($vehicles as &$vehicle) {
        $vehicle['connectors']=$vehicle['connector'] ? explode(',', $vehicle['connector']) : [];
        $vehicle['connector']=$vehicle['connectors'][0] ?? null;
      }
      unset($vehicle);
      ev_response(200,['vehicles'=>$vehicles,'limit'=>EV_VEHICLE_LIMIT]);
    }
    if ($action === 'vehicle_catalog') {
      $s=ev_db()->query('SELECT b.id AS make_id,b.name AS make,m.id AS model_id,m.name AS model
        FROM vehicle_makes b JOIN vehicle_models m ON m.make_id=b.id
        WHERE b.is_active=1 AND m.is_active=1 ORDER BY b.name,m.name');
      $makes=[];
      foreach ($s as $row) {
        $id=(int)$row['make_id'];
        $makes[$id] ??= ['id'=>$id,'name'=>$row['make'],'models'=>[]];
        $makes[$id]['models'][]=['id'=>(int)$row['model_id'],'name'=>$row['model']];
      }
      ev_response(200,['makes'=>array_values($makes)]);
    }
    if ($action === 'categories') ev_response(200,['categories'=>ev_db()->query('SELECT id,slug,name_ru,name_ky FROM business_categories ORDER BY id')->fetchAll()]);
    if ($action === 'my_businesses') {
      $u = ev_require_user();
      $query = ev_db()->prepare("SELECT b.id,b.category_id,b.name,b.address,b.description,b.phone,b.whatsapp,b.instagram,b.latitude,b.longitude,b.status,c.name_ru AS category,c.slug AS category_slug,
        CASE WHEN b.status='rejected' THEN n.note END AS note
        FROM businesses b JOIN business_categories c ON c.id=b.category_id
        LEFT JOIN business_review_notes n ON n.business_id=b.id
        WHERE b.owner_user_id=? ORDER BY b.id DESC");
      $query->execute([$u['id']]);
      $items=$query->fetchAll();
      $counts=ev_business_instagram_counts(ev_db(),array_column($items,'id'));
      $query=ev_db()->prepare("SELECT r.business_id,r.category_id,r.name,r.description,r.phone,r.whatsapp,r.instagram,r.address,
        r.latitude,r.longitude,r.status,r.note,c.name_ru AS category,c.slug AS category_slug
        FROM business_revisions r JOIN businesses b ON b.id=r.business_id JOIN business_categories c ON c.id=r.category_id
        WHERE b.owner_user_id=? AND b.status='approved'");
      $query->execute([$u['id']]);
      $revisions=[];
      foreach ($query->fetchAll() as $revision) $revisions[$revision['business_id']]=$revision;
      foreach ($items as &$item) {
        $item['instagram_clicks_30d']=(int)($counts[$item['id']]??0);
        $item['revision']=$revisions[$item['id']]??null;
      }
      unset($item);
      ev_response(200,['items'=>$items]);
    }
    if ($action === 'businesses') {
      $s=ev_db()->query("SELECT b.id,b.name,b.description,b.phone,b.whatsapp,b.instagram,b.address,b.latitude,b.longitude,c.slug AS category FROM businesses b JOIN business_categories c ON c.id=b.category_id WHERE b.status='approved' ORDER BY b.id DESC LIMIT 500");
      ev_response(200,['businesses'=>$s->fetchAll()]);
    }
    ev_response(404,['error'=>'unknown_action']);
  }
  $data=ev_input();
  if ($action === 'station_favorites') {
    $user = ev_require_user();
    ev_csrf($data);
    $id = $data['stationId'] ?? null;
    $favorite = $data['favorite'] ?? null;
    if (!is_string($id) || strlen($id)>1024 || !preg_match('/\A(?:spark|charge24|weway|evion|tazatok|redpay):[^\p{Cc}]+\z/u',$id) || !is_bool($favorite)) {
      ev_response(422,['error'=>'invalid_favorite']);
    }
    if ($favorite && str_starts_with($id, 'charge24:')) ev_response(422,['error'=>'operator_disabled']);
    $db = ev_db();
    $query = $favorite
      ? $db->prepare('INSERT INTO user_station_favorites (user_id,station_hash,station_id) VALUES (?,UNHEX(SHA2(?,256)),?) ON DUPLICATE KEY UPDATE station_id=VALUES(station_id)')
      : $db->prepare('DELETE FROM user_station_favorites WHERE user_id=? AND station_hash=UNHEX(SHA2(?,256))');
    $params = [$user['id'],$id];
    if ($favorite) $params[] = $id;
    $query->execute($params);
    ev_response(200,['favorite'=>$favorite]);
  }
  ev_csrf($data);
  if ($action === 'notification_read') {
    $user = ev_require_user();
    $id = filter_var($data['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($id === false) ev_response(422,['error'=>'invalid_notification']);
    $query = ev_db()->prepare('UPDATE user_notifications SET read_at=COALESCE(read_at,CURRENT_TIMESTAMP)
      WHERE user_id=? AND id=? AND dismissed_at IS NULL');
    $query->execute([$user['id'],$id]);
    ev_response(200,['ok'=>true]);
  }
  if ($action === 'notification_dismiss') {
    $user = ev_require_user();
    $id = filter_var($data['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($id === false) ev_response(422,['error'=>'invalid_notification']);
    $query = ev_db()->prepare('UPDATE user_notifications SET dismissed_at=CURRENT_TIMESTAMP
      WHERE user_id=? AND id=? AND dismissed_at IS NULL');
    $query->execute([$user['id'],$id]);
    ev_response(200,['ok'=>true]);
  }
  if ($action === 'map_preferences') {
    $user = ev_require_user();
    if (isset($data['automatic']) && is_bool($data['automatic']) && !array_key_exists('filters',$data)) {
      $query = ev_db()->prepare('INSERT INTO user_map_preferences (user_id,use_vehicle_connectors) VALUES (?,?)
        ON DUPLICATE KEY UPDATE use_vehicle_connectors=VALUES(use_vehicle_connectors)');
      $query->execute([$user['id'], (int)$data['automatic']]);
    } elseif (!array_key_exists('automatic',$data) && isset($data['filters']) && is_array($data['filters']) && !array_is_list($data['filters'])) {
      $filters = $data['filters'];
      $clean = [];
      foreach (['spark','weway','evion','tazatok','redpay','favoritesOnly'] as $key) {
        if (is_bool($filters[$key] ?? null)) $clean[$key] = $filters[$key];
      }
      foreach (['availability','current','power','station','portstatus','extras'] as $key) {
        if (is_string($filters[$key] ?? null) && strlen($filters[$key]) <= 24) $clean[$key] = $filters[$key];
      }
      $connectors = $filters['connectors'] ?? [];
      if (!is_array($connectors) || !array_is_list($connectors) || count($connectors) > 64) ev_response(422,['error'=>'invalid_filters']);
      $clean['connectors'] = array_values(array_unique(array_filter($connectors, static fn($value) => is_string($value) && $value !== '' && strlen($value) <= 64)));
      $query = ev_db()->prepare('INSERT INTO user_map_preferences (user_id,filters_json) VALUES (?,?)
        ON DUPLICATE KEY UPDATE filters_json=VALUES(filters_json)');
      $query->execute([$user['id'],json_encode($clean, JSON_THROW_ON_ERROR)]);
    } else {
      ev_response(422,['error'=>'invalid_preferences']);
    }
    ev_response(200,['ok'=>true]);
  }
  if ($action === 'register') {
    $email=strtolower(trim((string)($data['email']??''))); $name=trim((string)($data['name']??'')); $password=$data['password']??null;
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254 || mb_strlen($name)>120 || !is_string($password) || strlen($password)<12 || strlen($password)>1024) ev_response(422,['error'=>'invalid_registration']);
    // Email verification is required before enabling public account creation.
    ev_response(503,['error'=>'registration_not_enabled','message'=>'Регистрация станет доступна после подключения проверки email']);
  }
  if ($action === 'login') {
    $email=strtolower(trim((string)($data['email']??''))); $password=$data['password']??'';
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || !is_string($password)) ev_response(422,['error'=>'invalid_credentials']);
    $db=ev_db(); $emailHash=hash('sha256',$email); $ipHash=hash('sha256',$_SERVER['REMOTE_ADDR']??'unknown');
    $attempts=$db->prepare("SELECT COUNT(*) FROM login_attempts WHERE (email_hash=? OR ip_hash=?) AND attempted_at>DATE_SUB(NOW(),INTERVAL 15 MINUTE)");
    $attempts->execute([$emailHash,$ipHash]);
    if ((int)$attempts->fetchColumn()>=8) ev_response(429,['error'=>'try_later']);
    $s=$db->prepare('SELECT id,password_hash,email_verified_at FROM users WHERE email=?');
    $s->execute([$email]); $u=$s->fetch();
    if (!$u || !password_verify($password,$u['password_hash'])) {
      $log=$db->prepare('INSERT INTO login_attempts(email_hash,ip_hash) VALUES (?,?)'); $log->execute([$emailHash,$ipHash]);
      ev_response(401,['error'=>'invalid_credentials']);
    }
    if (!$u['email_verified_at']) ev_response(403,['error'=>'email_not_verified']);
    ev_sign_in((int)$u['id']);
    ev_response(200,['user'=>ev_user(),'csrf'=>$_SESSION['csrf']]);
  }
  if ($action === 'delete_account') {
    $user = ev_require_user();
    if (($data['confirm']??null) !== true) ev_response(422,['error'=>'confirmation_required']);
    require_once __DIR__.'/account-deletion.php';
    $revokeFailed = ev_delete_account(ev_db(), (int)$user['id']);
    ev_reset_session();
    ev_response(200,['ok'=>true,'appleRevokeFailed'=>$revokeFailed]);
  }
  if ($action === 'fcm_push_device') {
    $user = ev_require_user();
    require_once __DIR__.'/fcm-push.php';
    $platform = $data['platform'] ?? '';
    $token = $data['token'] ?? '';
    if (!in_array($platform,['web','android'],true) || !is_string($token) ||
        !preg_match('/\A[A-Za-z0-9_:\-]{20,512}\z/D',$token)) {
      ev_response(422,['error'=>'invalid_device_token']);
    }
    if (!($platform === 'web' ? ev_fcm_web_config() : ev_fcm_config())) ev_response(503,['error'=>'service_unavailable']);
    $query = ev_db()->prepare('INSERT INTO fcm_push_devices (token,platform,user_id,session_key,expires_at)
      VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE platform=VALUES(platform),user_id=VALUES(user_id),
      session_key=VALUES(session_key),expires_at=VALUES(expires_at)');
    $query->execute([$token,$platform,$user['id'],ev_push_session_key(),(int)$_SESSION['expires_at']]);
    $_SESSION['fcm_push_device'] = true;
    ev_response(200,['ok'=>true]);
  }
  if ($action === 'push_device') {
    $user = ev_require_user();
    require_once __DIR__.'/notifications.php';
    if (!ev_push_config()) ev_response(503,['error'=>'service_unavailable']);
    $token = $data['token'] ?? '';
    if (!is_string($token) || !preg_match('/\A(?:[0-9a-f]{2}){16,128}\z/D',$token)) {
      ev_response(422,['error'=>'invalid_device_token']);
    }
    $query = ev_db()->prepare('INSERT INTO ios_push_devices (token,user_id,session_key,expires_at)
      VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),session_key=VALUES(session_key),expires_at=VALUES(expires_at)');
    $query->execute([$token,$user['id'],ev_push_session_key(),(int)$_SESSION['expires_at']]);
    $_SESSION['ios_push_device'] = true;
    ev_response(200,['ok'=>true]);
  }
  if ($action === 'logout') {
    if (!empty($_SESSION['fcm_push_device'])) {
      require_once __DIR__.'/notifications.php';
      ev_db()->prepare('DELETE FROM fcm_push_devices WHERE user_id=? AND session_key=?')
        ->execute([(int)$_SESSION['uid'],ev_push_session_key()]);
    }
    if (!empty($_SESSION['ios_push_device'])) {
      require_once __DIR__.'/notifications.php';
      ev_db()->prepare('DELETE FROM ios_push_devices WHERE user_id=? AND session_key=?')
        ->execute([(int)$_SESSION['uid'],ev_push_session_key()]);
    }
    ev_reset_session();
    ev_response(200,['ok'=>true,'csrf'=>$_SESSION['csrf']]);
  }
  if ($action === 'vehicle_delete') {
    $user = ev_require_user();
    $id = $data['id'] ?? null;
    if (!is_int($id) || $id < 1) ev_response(422,['error'=>'invalid_vehicle','message'=>'Некорректный автомобиль.']);
    $query = ev_db()->prepare('DELETE FROM user_vehicles WHERE id=? AND user_id=?');
    $query->execute([$id,$user['id']]);
    if (!$query->rowCount()) ev_response(404,['error'=>'vehicle_not_found','message'=>'Автомобиль уже удалён или недоступен.']);
    ev_response(200,['ok'=>true]);
  }
  if ($action === 'vehicle_add' || $action === 'vehicle_update') {
    $u=ev_require_user();
    $editing=$action === 'vehicle_update';
    $id=$data['id']??null;
    $makeId=$data['make_id']??null; $modelId=$data['model_id']??null;
    $keepModel=$editing && $makeId===null && $modelId===null;
    $year=$data['year']??null;
    $legacyConnector=$data['connector']??null;
    $connectors=array_key_exists('connectors',$data) ? $data['connectors'] : ($legacyConnector===null ? [] : [$legacyConnector]);
    if (($editing && (!is_int($id) || $id<1))
        || (!$keepModel && (!is_int($makeId) || $makeId<1 || !is_int($modelId) || $modelId<1))
        || ($year!==null && (!is_int($year) || $year<1990 || $year>2100))
        || !is_array($connectors) || !array_is_list($connectors) || count($connectors)>count(EV_CONNECTORS)) {
      ev_response(422,['error'=>'invalid_vehicle','message'=>'Проверьте марку, модель, год выпуска и разъёмы.']);
    }
    foreach ($connectors as $connector) {
      if (!in_array($connector,EV_CONNECTORS,true)) {
        ev_response(422,['error'=>'invalid_vehicle','message'=>'Выберите разъёмы из списка.']);
      }
    }
    $connector=$connectors ? implode(',',array_unique($connectors)) : null;
    $db=ev_db();
    $db->beginTransaction();
    try {
      // Serialize writes from different sessions of the same user.
      $owner=$db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
      $owner->execute([$u['id']]);
      if (!$owner->fetchColumn()) {
        $db->rollBack();
        ev_response(401,['error'=>'unauthorized']);
      }
      if ($editing) {
        $existing=$db->prepare('SELECT make,model FROM user_vehicles WHERE id=? AND user_id=?');
        $existing->execute([$id,$u['id']]);
        $vehicle=$existing->fetch();
        if (!$vehicle) {
          $db->rollBack();
          ev_response(404,['error'=>'vehicle_not_found','message'=>'Автомобиль не найден.']);
        }
      } else {
        $count=$db->prepare('SELECT COUNT(*) FROM user_vehicles WHERE user_id=?');
        $count->execute([$u['id']]);
        if ((int)$count->fetchColumn()>=EV_VEHICLE_LIMIT) {
          $db->rollBack();
          ev_response(409,['error'=>'vehicle_limit','message'=>'Можно сохранить до '.EV_VEHICLE_LIMIT.' автомобилей.']);
        }
      }
      if (!$keepModel) {
        $catalog=$db->prepare('SELECT b.name AS make,m.name AS model
          FROM vehicle_models m JOIN vehicle_makes b ON b.id=m.make_id
          WHERE m.id=? AND b.id=? AND m.is_active=1 AND b.is_active=1');
        $catalog->execute([$modelId,$makeId]);
        $vehicle=$catalog->fetch();
        if (!$vehicle) {
          $db->rollBack();
          ev_response(422,['error'=>'invalid_vehicle_model','message'=>'Выбранная модель недоступна. Выберите модель из списка.']);
        }
      }
      if ($editing) {
        $s=$db->prepare('UPDATE user_vehicles SET make=?,model=?,model_year=?,connector=? WHERE id=? AND user_id=?');
        $s->execute([$vehicle['make'],$vehicle['model'],$year,$connector,$id,$u['id']]);
      } else {
        $s=$db->prepare('INSERT INTO user_vehicles(user_id,make,model,model_year,connector) VALUES(?,?,?,?,?)');
        $s->execute([$u['id'],$vehicle['make'],$vehicle['model'],$year,$connector]);
        $id=(int)$db->lastInsertId();
      }
      $db->commit();
    } catch (Throwable $e) {
      if ($db->inTransaction()) $db->rollBack();
      throw $e;
    }
    ev_response($editing?200:201,['id'=>$id]);
  }
  if ($action === 'business_delete') {
    $owner=ev_require_user();
    $id=$data['id']??null;
    $name=$data['name']??null;
    if (!is_int($id) || $id<1 || !is_string($name)) ev_response(422,['error'=>'invalid_business']);
    $delete=ev_db()->prepare('DELETE FROM businesses WHERE id=? AND BINARY name=? AND owner_user_id=?');
    $delete->execute([$id,$name,(int)$owner['id']]);
    if ($delete->rowCount()!==1) ev_response(409,['error'=>'business_changed']);
    ev_response(200,['ok'=>true]);
  }
  if ($action === 'business_instagram') {
    $u=ev_require_user();
    $id=$data['id']??null;
    if (!is_int($id)||$id<1||!array_key_exists('instagram',$data)) ev_response(422,['error'=>'invalid_business']);
    try { $instagram=ev_business_instagram($data['instagram']); }
    catch (InvalidArgumentException $e) { ev_response(422,['error'=>'invalid_instagram','message'=>$e->getMessage()]); }
    // Compatibility with installed app versions: Instagram changes now also require review.
    try { ev_business_edit(ev_db(),(int)$u['id'],$id,['instagram'=>$instagram],true); }
    catch (DomainException $e) { ev_response(409,['error'=>'business_changed']); }
    require_once __DIR__.'/business-application-mail.php';
    ev_notify_business_application($id,'Изменение Instagram');
    ev_response(200,['instagram'=>$instagram,'status'=>'pending']);
  }
  if ($action === 'business_apply') {
    $u = ev_require_user();
    $fields = [];
    foreach (['name'=>150,'address'=>255,'description'=>1500,'phone'=>40,'whatsapp'=>40] as $field=>$limit) {
      $value = $data[$field] ?? '';
      if (!is_string($value) || mb_strlen($value)>$limit) ev_response(422,['error'=>'invalid_business']);
      $fields[$field] = trim($value);
    }
    try { $instagram=ev_business_instagram($data['instagram']??''); }
    catch (InvalidArgumentException $e) { ev_response(422,['error'=>'invalid_instagram','message'=>$e->getMessage()]); }
    $cat = $data['category_id'] ?? null;
    $lat = $data['latitude'] ?? null;
    $lng = $data['longitude'] ?? null;
    if (!$fields['name'] || !$fields['address'] || !$fields['description']
      || !is_int($cat) || $cat<1 || (!is_int($lat) && !is_float($lat)) || (!is_int($lng) && !is_float($lng))
      || !is_finite((float)$lat) || !is_finite((float)$lng) || abs($lat)>90 || abs($lng)>180
      || (!$fields['phone'] && !$fields['whatsapp'])) {
      ev_response(422,['error'=>'invalid_business']);
    }
    foreach (['phone','whatsapp'] as $field) {
      if (!$fields[$field]) continue;
      $digits = preg_replace('/[^0-9]/','',$fields[$field]);
      if (!preg_match('/^[+0-9 ()-]+$/D',$fields[$field]) || strlen($digits)<7 || strlen($digits)>15) {
        ev_response(422,['error'=>'invalid_business_contact']);
      }
    }
    $db = ev_db();
    $category = $db->prepare('SELECT id FROM business_categories WHERE id=?');
    $category->execute([$cat]);
    if (!$category->fetchColumn()) ev_response(422,['error'=>'invalid_business']);
    $editId = $data['id'] ?? null;
    if ($editId !== null) {
      if (!is_int($editId) || $editId<1) ev_response(422,['error'=>'invalid_business']);
      $changes=['category_id'=>$cat,'name'=>$fields['name'],'description'=>$fields['description'],
        'phone'=>$fields['phone'] ?: null,'whatsapp'=>$fields['whatsapp'] ?: null,
        'address'=>$fields['address'],'latitude'=>$lat,'longitude'=>$lng];
      if (array_key_exists('instagram',$data)) $changes['instagram']=$instagram;
      try { ev_business_edit($db,(int)$u['id'],$editId,$changes); }
      catch (DomainException $e) { ev_response(409,['error'=>'business_changed']); }
      require_once __DIR__.'/business-application-mail.php';
      ev_notify_business_application($editId,$fields['name']);
      ev_response(200,['id'=>$editId,'status'=>'pending']);
    }
    $query = $db->prepare("INSERT INTO businesses(owner_user_id,category_id,name,description,phone,whatsapp,instagram,address,latitude,longitude,status)
      VALUES(?,?,?,?,?,?,?,?,?,?,'pending')");
    $query->execute([$u['id'],$cat,$fields['name'],$fields['description'],$fields['phone'] ?: null,$fields['whatsapp'] ?: null,
      $instagram,$fields['address'],$lat,$lng]);
    $id = (int)$db->lastInsertId();
    require_once __DIR__.'/business-application-mail.php';
    ev_notify_business_application($id, $fields['name']);
    ev_response(201,['id'=>$id,'status'=>'pending']);
  }
  ev_response(404,['error'=>'unknown_action']);
} catch (PDOException $e) {
  error_log('EV account database error: '.$e->getCode());
  ev_response(503,['error'=>'service_unavailable']);
} catch (Throwable $e) {
  error_log('EV account error: '.$e->getMessage());
  ev_response(503,['error'=>'service_unavailable']);
}
