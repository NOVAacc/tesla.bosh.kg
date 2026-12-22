<?php
declare(strict_types=1);

require_once __DIR__.'/account-bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
  header('Allow: GET');
  ev_response(405, ['error'=>'method_not_allowed']);
}

// Keep the original category contract for older installed mobile builds.
$layer = $_GET['layer'] ?? null;
$category = $_GET['category'] ?? 'ev-service';
if ($layer !== null) {
  if ($layer === 'services') $categories=['ev-service','parts','tire-service','software'];
  elseif ($layer === 'shops') $categories=['charging-accessories','dealership'];
  else ev_response(400,['error'=>'invalid_layer']);
} else {
  if (!in_array($category,['ev-service','charging-accessories'],true)) ev_response(400,['error'=>'invalid_category']);
  $categories=[$category];
}
try {
  $query = ev_db()->prepare("
    SELECT b.id, b.name, b.address, b.description, b.phone, b.whatsapp, b.instagram,
      b.latitude AS lat, b.longitude AS lng, c.slug AS category, c.name_ru AS category_name
    FROM businesses AS b
    JOIN business_categories AS c ON c.id = b.category_id
    WHERE b.status = 'approved' AND c.slug IN (".implode(',',array_fill(0,count($categories),'?')).")
      AND b.latitude BETWEEN -90 AND 90 AND b.longitude BETWEEN -180 AND 180
    ORDER BY b.id
  ");
  $query->execute($categories);
  ev_response(200, ['items'=>$query->fetchAll()]);
} catch (Throwable $error) {
  error_log('EV map services: '.$error->getMessage());
  ev_response(503, ['error'=>'services_unavailable']);
}
