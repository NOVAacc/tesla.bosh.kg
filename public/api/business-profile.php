<?php
declare(strict_types=1);

// Store a canonical, HTTPS-only Instagram profile URL. Empty input clears the field.
function ev_business_instagram($value): ?string {
  if (!is_string($value) || strlen($value)>300) throw new InvalidArgumentException('Укажите имя профиля Instagram или ссылку на профиль.');
  $value=trim($value);
  if ($value==='') return null;
  if (preg_match('~\A(?:https?://)?(?:www\.)?instagram\.com/([A-Za-z0-9_.]{1,30})/?(?:\?[^#]*)?\z~iD',$value,$match)) {
    $value=$match[1];
  } elseif (str_starts_with($value,'@')) {
    $value=substr($value,1);
  }
  if (!preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.]{0,29}\z/D',$value) || str_ends_with($value,'.') || str_contains($value,'..')
      || in_array(strtolower($value),['p','reel','reels','stories','explore','accounts','direct','about','developer'],true)) {
    throw new InvalidArgumentException('Укажите имя профиля Instagram или ссылку на профиль.');
  }
  return 'https://www.instagram.com/'.strtolower($value).'/';
}

// Count recorded clicks, not visits or messages. Analytics may not have been initialized.
function ev_business_instagram_counts(PDO $db, array $ids): array {
  if (!$ids) return [];
  $ids=array_map('strval',$ids);
  try {
    $statement=$db->prepare("SELECT event_label,COUNT(*) AS total FROM map_analytics_events
      WHERE event_name='business_instagram' AND occurred_at>=NOW()-INTERVAL 30 DAY
        AND event_label IN (".implode(',',array_fill(0,count($ids),'?')).") GROUP BY event_label");
    $statement->execute($ids);
    return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
  } catch (PDOException $e) {
    if ($e->getCode()==='42S02'||(int)($e->errorInfo[1]??0)===1146) return [];
    throw $e;
  }
}
