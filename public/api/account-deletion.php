<?php
declare(strict_types=1);
require_once __DIR__.'/apple-auth.php';

function ev_remove_private_file(string $path): void {
  if (is_file($path) && !unlink($path) && is_file($path)) {
    throw new RuntimeException('Private data cleanup failed');
  }
}

function ev_delete_account(PDO $db, int $id): bool {
  $db->beginTransaction();
  try {
    $query = $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    if (!$query->fetchColumn()) {
      $db->commit();
      return false;
    }
    $query = $db->prepare('SELECT refresh_token FROM user_apple_identities WHERE user_id=?');
    $query->execute([$id]);
    $appleToken = $query->fetchColumn();
    foreach (['oauth-tokens','vehicle-cache'] as $directory) {
      ev_remove_private_file('/home/g143326/.tesla-'.$directory.'/user-'.$id.'.json');
    }
    ev_remove_private_file(ev_tesla_connector_path($id));

    define('EV_WRAP_LIBRARY_ONLY', true);
    require_once __DIR__.'/wraps.php';
    if (is_dir(EV_WRAP_DIR)) {
      $lock = ev_wrap_lock();
      try {
        $index = ev_wrap_index();
        $changed = false;
        foreach ($index as $key=>$item) {
          if ((int)($item['owner']??0) !== $id) continue;
          [$model,$file] = array_pad(explode('/', $key, 2), 2, '');
          if (in_array($model,EV_WRAP_MODELS,true) && ev_wrap_valid_name($file)) {
            ev_remove_private_file(EV_WRAP_DIR.'/'.$key);
          }
          unset($index[$key]);
          $changed = true;
        }
        if ($changed) ev_wrap_write($index);
      } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    require_once __DIR__.'/order-storage.php';
    if (is_file(order_path())) order_atomic(static function (array &$orders) use ($id): array {
      foreach ($orders as &$order) {
        if ((int)($order['user_id']??0) !== $id) continue;
        $order['user_id'] = 0;
        foreach (['email','phone','address','vehicle','comment','admin_note','payment_note'] as $key) $order[$key] = '';
        unset($order['visitor'],$order['ip_hash'],$order['payment_qr']);
      }
      return [];
    });
    $db->prepare('DELETE FROM businesses WHERE owner_user_id=?')->execute([$id]);
    $revokeFailed = false;
    if (is_string($appleToken)) {
      try { ev_apple_revoke($appleToken); }
      catch (Throwable $error) {
        $revokeFailed = true;
        error_log('Apple token revocation failed during account deletion');
      }
    }
    $db->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    $db->commit();
    return $revokeFailed;
  } catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    throw $error;
  }
}
