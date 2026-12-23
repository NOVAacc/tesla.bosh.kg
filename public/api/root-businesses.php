<?php
declare(strict_types=1);
require_once __DIR__.'/root-access.php';
require_once __DIR__.'/business-revisions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method,['GET','POST'],true)) ev_response(405,['error'=>'method_not_allowed']);

try {
  ev_session();
  if (!ev_root_access(ev_user())) ev_response(403,['error'=>'forbidden']);
  $db = ev_db();
  if ($method === 'GET') {
    $before = filter_var($_GET['before'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: null;
    $inactive=($_GET['view']??'')==='inactive';
    $where=$inactive ? "b.status IN ('draft','rejected')" : "(b.status='pending' OR (b.status='approved' AND r.business_id IS NOT NULL))";
    $fields=implode(',',array_map(static fn($field)=>"IF(r.business_id IS NULL,b.$field,r.$field) AS $field",EV_BUSINESS_FIELDS));
    $query = $db->prepare("SELECT b.id,b.status,$fields,c.name_ru AS category,b.name AS published_name,
      IF(r.business_id IS NULL,'new','revision') AS review_kind,r.review_token
      FROM businesses b LEFT JOIN business_revisions r ON r.business_id=b.id AND r.status='pending'
      JOIN business_categories c ON c.id=COALESCE(r.category_id,b.category_id)
      WHERE $where"
      .($before ? ' AND b.id < ?' : '')." ORDER BY b.id DESC LIMIT 31");
    $query->execute($before ? [$before] : []);
    $items = $query->fetchAll();
    foreach ($items as &$item) {
      if ($item['review_kind']==='new') $item['review_token']=ev_business_snapshot_token($item);
    }
    unset($item);
    $more = count($items)>30;
    if ($more) array_pop($items);
    ev_response(200,['items'=>$items,'next'=>$more ? end($items)['id'] : null,'csrf'=>$_SESSION['csrf']]);
  }
  $data = ev_input();
  ev_csrf($data);
  $id = $data['id'] ?? null;
  $decision = $data['decision'] ?? '';
  if ($decision === 'business_delete') {
    $name=$data['name']??null;
    if (!is_int($id) || $id<1 || !is_string($name)) ev_response(422,['error'=>'invalid_business']);
    $delete=$db->prepare('DELETE FROM businesses WHERE id=? AND BINARY name=?');
    $delete->execute([$id,$name]);
    if ($delete->rowCount()!==1) ev_response(409,['error'=>'business_changed']);
    ev_response(200,['ok'=>true]);
  }
  $kind=$data['review_kind']??'new';
  $token=$data['review_token']??null;
  $note = is_string($data['note'] ?? null) ? trim($data['note']) : '';
  if ($token===null) ev_response(409,['error'=>'business_changed']);
  if (!is_int($id) || $id<1 || !in_array($decision,['approved','rejected'],true)
    || !in_array($kind,['new','revision'],true) || (!is_string($token)||!preg_match('/^[a-f0-9]{32}$/D',$token))
    || ($decision==='rejected' && ($note==='' || mb_strlen($note)>500))) {
    ev_response(422,['error'=>'invalid_review']);
  }
  try { ev_business_review($db,$id,$kind,$token,$decision,$note); }
  catch (DomainException $e) { ev_response(409,['error'=>'business_changed']); }
  ev_response(200,['status'=>$decision]);
} catch (Throwable $error) {
  if (isset($db) && $db->inTransaction()) $db->rollBack();
  error_log('EV business review: '.$error->getMessage());
  ev_response(503,['error'=>'service_unavailable']);
}
