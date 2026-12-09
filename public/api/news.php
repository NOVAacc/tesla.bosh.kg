<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';
require_once __DIR__.'/news-storage.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
  header('Allow: GET');
  ev_response(405, ['error'=>'method_not_allowed']);
}
try {
  if (isset($_GET['id'])) {
    $id = filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $item = $id ? ev_news_find(ev_db(), $id) : null;
    if (!$item) ev_response(404, ['error'=>'news_not_found']);
    ev_response(200, ['item'=>$item]);
  }
  ev_response(200, ev_news_list(ev_db(), ev_news_page($_GET['page'] ?? null), 3));
} catch (Throwable $error) {
  error_log('Account news feed unavailable');
  ev_response(503, ['error'=>'news_unavailable']);
}
