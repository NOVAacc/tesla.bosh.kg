<?php
declare(strict_types=1);
if (empty($allowed) || ($page ?? null) !== 'news') {
  http_response_code(404);
  exit;
}
require_once __DIR__.'/api/news-storage.php';

$newsPage = ev_news_page($_GET['p'] ?? null);
$newsPageUrl = '/root?page=news&p='.$newsPage;
$newsEditId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: null;
$newsForm = ['category'=>'app', 'news_date'=>(new DateTimeImmutable('now', new DateTimeZone('Asia/Bishkek')))->format('Y-m-d'), 'title'=>'', 'body'=>''];
$newsError = '';
$newsList = ['items'=>[], 'has_more'=>false];
$newsReady = false;

try {
  $newsDb = ev_db();
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    ev_csrf($_POST);
    $action = $_POST['news_action'] ?? '';
    if (isset($_GET['edit']) && $newsEditId === null) {
      http_response_code(400);
      $newsError = 'Некорректный номер новости.';
      return;
    }
    if ($action === 'delete' && $newsEditId !== null) {
      $query = $newsDb->prepare('DELETE FROM ev_account_news WHERE id=?');
      $query->execute([$newsEditId]);
      header('Location: '.$newsPageUrl.'&deleted=1', true, 303);
      exit;
    }
    if ($action === 'save') {
      foreach ($newsForm as $key=>$value) {
        if (is_string($_POST[$key] ?? null)) $newsForm[$key] = $_POST[$key];
      }
      try {
        $fields = ev_news_fields($_POST);
        if ($newsEditId === null) {
          $query = $newsDb->prepare('INSERT INTO ev_account_news (category,news_date,title,body) VALUES (?,?,?,?)');
          $query->execute($fields);
        } else {
          $query = $newsDb->prepare('UPDATE ev_account_news SET category=?,news_date=?,title=?,body=? WHERE id=?');
          $query->execute([...$fields, $newsEditId]);
          if ($query->rowCount() === 0) {
            $query = $newsDb->prepare('SELECT 1 FROM ev_account_news WHERE id=?');
            $query->execute([$newsEditId]);
            if (!$query->fetchColumn()) throw new InvalidArgumentException('Эта новость уже удалена.');
          }
        }
        header('Location: '.($newsEditId === null ? '/root?page=news' : $newsPageUrl).'&saved=1', true, 303);
        exit;
      } catch (InvalidArgumentException $error) {
        $newsError = $error->getMessage();
      }
    }
  } elseif ($newsEditId !== null) {
    $query = $newsDb->prepare('SELECT category,news_date,title,body FROM ev_account_news WHERE id=?');
    $query->execute([$newsEditId]);
    $item = $query->fetch();
    if ($item) {
      $newsForm = $item;
    } else {
      $newsError = 'Новость не найдена.';
      $newsEditId = null;
    }
  }
  $newsList = ev_news_list($newsDb, $newsPage, 15);
  $newsReady = true;
} catch (Throwable $error) {
  $newsError = 'Не удалось открыть или сохранить новости. Попробуйте ещё раз.';
  error_log('Admin news request failed');
}
