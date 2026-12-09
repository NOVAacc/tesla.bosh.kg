<?php
declare(strict_types=1);

const EV_NEWS_CATEGORIES = ['app'=>'Bosh Charge', 'tesla'=>'Tesla', 'ev'=>'Электромобили'];

function ev_news_page($raw): int {
  return max(1, min(100000, is_scalar($raw) ? (int)$raw : 1));
}

function ev_news_list(PDO $db, int $page, int $size): array {
  $offset = ($page - 1) * $size;
  $limit = $size + 1;
  $items = $db->query("SELECT id,category,news_date,title,body FROM ev_account_news
    ORDER BY news_date DESC,id DESC LIMIT $limit OFFSET $offset")->fetchAll();
  $more = count($items) > $size;
  if ($more) array_pop($items);
  return ['items'=>$items, 'has_more'=>$more];
}

function ev_news_find(PDO $db, int $id): ?array {
  $query = $db->prepare('SELECT id,category,news_date,title,body FROM ev_account_news WHERE id=?');
  $query->execute([$id]);
  return $query->fetch() ?: null;
}

function ev_news_fields(array $data): array {
  $category = $data['category'] ?? '';
  $date = $data['news_date'] ?? '';
  $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
  $body = is_string($data['body'] ?? null) ? trim($data['body']) : '';
  if (!is_string($category) || !isset(EV_NEWS_CATEGORIES[$category])) {
    throw new InvalidArgumentException('Выберите категорию новости.');
  }
  if (!is_string($date) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
      || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
    throw new InvalidArgumentException('Укажите корректную дату новости.');
  }
  if ($title === '' || $body === '' || !mb_check_encoding([$title, $body], 'UTF-8')
      || mb_strlen($title, 'UTF-8') > 180 || mb_strlen($body, 'UTF-8') > 10000) {
    throw new InvalidArgumentException('Введите заголовок до 180 символов и текст до 10 000 символов.');
  }
  return [$category, $date, $title, $body];
}
