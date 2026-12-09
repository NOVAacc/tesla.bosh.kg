<?php
declare(strict_types=1);
require_once __DIR__.'/fcm-push.php';
require_once __DIR__.'/news-storage.php';

const EV_PUSH_PLATFORMS = ['ios'=>'iOS','web'=>'Веб','android'=>'Android'];

function ev_push_platforms_available(): array {
  return array_filter(['ios'=>ev_push_config()!==null,
    'web'=>ev_fcm_web_config()!==null,'android'=>ev_fcm_config()!==null]);
}

function ev_queue_push_campaign(array $form, array $available): int {
  $platforms = $form['platforms'] ?? [];
  $request = $form['request_key'] ?? '';
  $title = is_string($form['title'] ?? null) ? trim($form['title']) : '';
  $body = is_string($form['body'] ?? null) ? trim($form['body']) : '';
  if (!is_array($platforms) || !$platforms ||
      array_filter($platforms,static fn($platform)=>!is_string($platform) || !isset($available[$platform])) ||
      !is_string($request) || !preg_match('/\A[a-f0-9]{32}\z/D',$request) ||
      !preg_match('/\A.{1,120}\z/usD',$title) || !preg_match('/\A.{1,255}\z/usD',$body)) {
    throw new InvalidArgumentException('Заполните заголовок, текст и выберите доступные платформы.');
  }
  $platforms = array_values(array_unique($platforms));
  $db = ev_db();
  $rawNewsId = $form['news_id'] ?? '';
  $newsId = $rawNewsId === '' ? null : filter_var($rawNewsId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
  if ($newsId !== null && (!$newsId || !ev_news_find($db, $newsId))) {
    throw new InvalidArgumentException('Выберите опубликованную новость.');
  }
  $db->beginTransaction();
  try {
    $insert = $db->prepare('INSERT INTO push_campaigns (request_key,title,body,platforms) VALUES (?,?,?,?)
      ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
    $insert->execute([$request,$title,$body,implode(',',$platforms)]);
    $id = (int)$db->lastInsertId();
    if ($insert->rowCount() === 1) {
      foreach ($platforms as $platform) {
        $sql = $platform === 'ios'
          ? "SELECT ?,'ios',token,user_id FROM ios_push_devices WHERE expires_at>?"
          : "SELECT ?,platform,token,user_id FROM fcm_push_devices WHERE expires_at>? AND platform=?";
        $args = [$id,time()];
        if ($platform !== 'ios') $args[] = $platform;
        $db->prepare('INSERT INTO push_campaign_deliveries (campaign_id,platform,token,user_id) '.$sql)->execute($args);
      }
      $eventKey = $newsId === null ? "campaign:$id" : "campaign:$id:news:$newsId";
      $db->prepare("INSERT INTO user_notifications (user_id,event_key,title,body)
        SELECT DISTINCT user_id,?,?,?
        FROM push_campaign_deliveries WHERE campaign_id=?")->execute([$eventKey,$title,$body,$id]);
    }
    $db->commit();
    return $id;
  } catch (Throwable $error) {
    $db->rollBack();
    throw $error;
  }
}

function ev_push_campaign_history(int $offset): array {
  $query = ev_db()->prepare("SELECT * FROM (
    SELECT c.id,c.created_at,c.title,c.body,c.platforms,'campaign' AS source,
      COUNT(d.id) AS total,COALESCE(SUM(d.status='queued'),0) AS queued,
      COALESCE(SUM(d.status='accepted'),0) AS accepted,COALESCE(SUM(d.status='failed'),0) AS failed,
      COALESCE(SUM(d.status='skipped'),0) AS skipped,
      GROUP_CONCAT(DISTINCT d.provider_reason ORDER BY d.provider_reason SEPARATOR ' · ') AS provider_reasons
    FROM push_campaigns c LEFT JOIN push_campaign_deliveries d ON d.campaign_id=c.id
    GROUP BY c.id,c.created_at,c.title,c.body,c.platforms
    UNION ALL
    SELECT id,created_at,title,body,'ios','order',NULL,NULL,NULL,NULL,NULL,NULL
    FROM user_notifications WHERE event_key LIKE 'order:%'
  ) history ORDER BY created_at DESC,source,id DESC LIMIT 31 OFFSET ?");
  $query->bindValue(1,$offset,PDO::PARAM_INT);
  $query->execute();
  return $query->fetchAll();
}
