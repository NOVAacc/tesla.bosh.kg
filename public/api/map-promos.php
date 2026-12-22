<?php
declare(strict_types=1);

function promo_path(): string {
    return dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.bosh-map-promos.json';
}

const PROMO_REASONS = ['content'=>'Неуместная реклама', 'age'=>'Не подходит по возрасту',
    'fraud'=>'Обман или мошенничество', 'other'=>'Другое'];

function promo_report(array $items, int $now): void {
    $raw = file_get_contents('php://input', false, null, 0, 1025);
    $data = json_decode($raw, true, 4);
    $reason = $data['reason'] ?? null;
    if (strlen($raw)>1024 || !is_string($reason) || !isset(PROMO_REASONS[$reason])
        || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        http_response_code(400); exit('{"ok":false}');
    }
    foreach ($items as $item) {
        if ($item['id'] !== ($data['id'] ?? null) || $item['revision'] !== ($data['revision'] ?? null)) continue;
        $path = promo_path().'.reports';
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException();
        try {
            $rows = is_file($path) ? json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR) : [];
            $key = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '').$item['revision'].intdiv($now,300));
            foreach ($rows as $row) {
                if ($row['key'] === $key && $row['reason'] === $reason) {
                    echo '{"ok":true}'; return;
                }
            }
            array_unshift($rows, ['key'=>$key,'time'=>$now,'reason'=>$reason,'item'=>$item]);
            $json = json_encode(array_slice($rows,0,500),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if (file_put_contents($path.'.tmp',$json) !== strlen($json) || !rename($path.'.tmp',$path)) {
                throw new RuntimeException();
            }
        } finally { fclose($lock); }
        echo '{"ok":true}'; return;
    }
    http_response_code(409); echo '{"ok":false}';
}

function promo_read(): array {
    if (!is_file(promo_path())) return ['enabled'=>false,'seconds'=>0,'items'=>[]];
    return json_decode(file_get_contents(promo_path()), true, 32, JSON_THROW_ON_ERROR);
}

function promo_expired(array $item, int $now): bool {
    return !empty($item['expiresAt']) && $item['expiresAt'] <= $now;
}

function promo_image_path(string $key): string {
    if (!preg_match('/^[a-f0-9]{32}$/D', $key)) throw new InvalidArgumentException('Некорректный баннер.');
    return promo_path().'.'.$key;
}

function promo_image_type(string $path): string {
    if (!is_file($path) || filesize($path) > 2097152) throw new InvalidArgumentException('Максимальный размер баннера — 2 МБ.');
    $info = @getimagesize($path);
    if (!$info || !in_array($info['mime'], ['image/jpeg','image/png','image/webp'], true)
        || !$info[0] || !$info[1] || $info[0] > 8192 || $info[1] > 4096 || $info[0]*$info[1] > 12000000) {
        throw new InvalidArgumentException('Выберите изображение JPG, PNG или WebP до 12 Мп.');
    }
    return $info['mime'];
}

function promo_serve_image(array $item): never {
    $path = promo_image_path($item['image']);
    header('Content-Type: '.promo_image_type($path));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, max-age=300');
    readfile($path);
    exit;
}

function promo_link(string $value): string {
    $url = trim($value);
    $error = 'Укажите ссылку HTTPS или номер WhatsApp с кодом страны.';
    if (preg_match('/[\x00-\x1f\x7f]/', $url) || str_contains($url, '\\')) {
        throw new InvalidArgumentException($error);
    }
    $phone = static function (string $number): string {
        $digits = preg_replace('/[\s()+.-]/u', '', $number);
        if (!preg_match('/^[1-9][0-9]{6,14}$/D', $digits)) {
            throw new InvalidArgumentException('Проверьте номер WhatsApp. Укажите код страны, например +996.');
        }
        return $digits;
    };
    if (preg_match('/^\+?[0-9][0-9\s().-]*$/uD', $url)) {
        return 'https://wa.me/'.$phone($url);
    }
    $url = preg_replace('~^whatsapp://send/?\?~i', 'https://api.whatsapp.com/send?', $url);
    if (preg_match('~^(?:(?:https?:)?//)?(wa\.me|(?:api\.|chat\.|www\.|web\.)?whatsapp\.com|wa\.link)(?=[/?#]|$)(.*)$~iD', $url, $match)) {
        $host = strtolower($match[1]);
        $tail = $match[2];
        if ($host === 'wa.me' && preg_match('~^/([^/?#]+)/?([?#].*)?$~D', $tail, $parts)
            && preg_match('/^[+0-9]/',rawurldecode($parts[1]))) {
            $tail = '/'.$phone(rawurldecode($parts[1])).($parts[2] ?? '');
        }
        $tail = preg_replace_callback('~([?&]phone=)([^&#]*)~i', static fn($m) =>
            $m[1].$phone(rawurldecode($m[2])), $tail);
        // Encode spaces and UTF-8 bytes once, preserving existing percent escapes.
        $url = 'https://'.$host.preg_replace_callback('/[\x20\x80-\xff]+/', static fn($m) => rawurlencode($m[0]), $tail);
    }
    if (!str_starts_with($url,'https://') || !filter_var($url,FILTER_VALIDATE_URL) ||
        parse_url($url, PHP_URL_USER) !== null || strlen($url)>8192) {
        throw new InvalidArgumentException($error);
    }
    return $url;
}

function promo_save(array $post, ?int $now = null, array $upload = []): void {
    $now ??= time();
    $path = promo_path();
    $lock = fopen($path.'.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException();
    try {
        $config = promo_read();
        $action = $post['operation'] ?? '';
        $id = $post['id'] ?? '';
        $oldImage = $config['items'][$id]['image'] ?? null;
        if ($action === 'stop') {
            $config['enabled'] = false;
        } elseif ($action === 'settings') {
            $config['enabled'] = isset($post['enabled']);
            $config['seconds'] = in_array((int)$post['seconds'],[10,15,30,60],true) ? (int)$post['seconds'] : 0;
        } elseif (in_array($action,['first','pause','resume'],true)) {
            if (!isset($config['items'][$id])) throw new InvalidArgumentException('Объявление уже удалено.');
            if ($action === 'first') {
                $config['items'] = [$id=>$config['items'][$id]] + $config['items'];
            } else {
                if ($action === 'resume' && promo_expired($config['items'][$id], $now)) {
                    throw new InvalidArgumentException('Срок истёк. Запустите новый срок в редакторе.');
                }
                $config['items'][$id]['active'] = $action === 'resume';
            }
        } elseif ($action === 'delete') {
            unset($config['items'][$id]);
        } elseif ($action === 'save') {
            if ($id === '') $id = bin2hex(random_bytes(12));
            elseif (!isset($config['items'][$id])) throw new InvalidArgumentException('Объявление уже удалено.');
            $item = ['id'=>$id,'active'=>isset($post['active'])];
            foreach (['title'=>60,'body'=>400,'url'=>8192,'business'=>16,'mode'=>10] as $key=>$limit) {
                $item[$key] = trim($post[$key] ?? '');
                if (preg_match_all('/./us',$item[$key]) > $limit) throw new InvalidArgumentException('Сократите текст объявления.');
            }
            if ($item['title'] === '' || !in_array($item['mode'],['expand','link','company'],true))
                throw new InvalidArgumentException('Проверьте заголовок и действие.');
            if ($item['mode'] === 'expand' && $item['body'] === '') throw new InvalidArgumentException('Введите описание.');
            if ($item['mode'] !== 'expand') $item['body'] = '';
            if ($item['mode'] !== 'link') $item['url'] = '';
            if ($item['mode'] !== 'company') $item['business'] = '';
            if ($item['mode'] === 'link') $item['url'] = promo_link($item['url']);
            if ($item['mode'] === 'company' && !isset(promo_companies()[$item['business']]))
                throw new InvalidArgumentException('Выберите компанию на карте.');
            $old = $config['items'][$id] ?? [];
            if (($post['format'] ?? $old['format'] ?? 'text') === 'image') {
                $item['format'] = 'image';
                if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    if (empty($old['image'])) throw new InvalidArgumentException('Загрузите картинку для баннера.');
                    $item['image'] = $old['image'];
                } else {
                    if ($upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
                        throw new InvalidArgumentException('Не удалось загрузить изображение. Проверьте размер файла.');
                    }
                    promo_image_type($upload['tmp_name']);
                    $item['image'] = bin2hex(random_bytes(16));
                    $newFile = promo_image_path($item['image']);
                }
            }
            $days = trim((string)($post['days'] ?? ($old['days'] ?? '')));
            if ($days !== '' && !preg_match('/^[1-9][0-9]{0,3}$/D', $days)) {
                throw new InvalidArgumentException('Укажите от 1 до 9999 дней или оставьте поле пустым.');
            }
            if ($days !== '') {
                $item['days'] = (int)$days;
                if (!isset($post['restart']) && !empty($old['expiresAt'])) {
                    $item['expiresAt'] = $old['expiresAt'] + ($item['days'] - $old['days']) * 86400;
                }
                if (promo_expired($item, $now)) $item['active'] = false;
            }
            $config['items'][$id] = $item;
        } else throw new InvalidArgumentException('Неизвестное действие.');
        foreach ($config['items'] as $key => $campaign) {
            if (promo_expired($campaign, $now)) {
                $config['items'][$key]['active'] = false;
            } elseif ($config['enabled'] && $campaign['active'] && !empty($campaign['days']) && empty($campaign['expiresAt'])) {
                $config['items'][$key]['expiresAt'] = $now + $campaign['days'] * 86400;
            }
        }
        if (isset($newFile) && !move_uploaded_file($upload['tmp_name'], $newFile)) throw new RuntimeException();
        $tmp = tempnam(dirname($path),'promo');
        $json = json_encode($config,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (!$tmp || file_put_contents($tmp,$json) !== strlen($json) || !rename($tmp,$path)) throw new RuntimeException();
        $saved = true;
        if ($oldImage && ($config['items'][$id]['image'] ?? null) !== $oldImage) {
            @unlink(promo_image_path($oldImage));
        }
    } finally {
        if (isset($newFile) && empty($saved)) @unlink($newFile);
        fclose($lock);
    }
}

function promo_companies(): array {
    return ev_db()->query("SELECT b.id, b.name, c.slug FROM businesses b
        JOIN business_categories c ON b.category_id=c.id
        WHERE b.status='approved' AND c.slug IN ('ev-service','parts','tire-service','software','charging-accessories','dealership')
        AND b.latitude BETWEEN -90 AND 90 AND b.longitude BETWEEN -180 AND 180 ORDER BY b.name")
        ->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    try {
        $config = promo_read();
        $items = [];
        $now = time();
        if ($config['enabled']) {
            foreach ($config['items'] as $item) {
                if (!$item['active'] || promo_expired($item, $now)) continue;
                unset($item['days']);
                if ($item['mode'] === 'company') {
                    require_once __DIR__.'/account-bootstrap.php';
                    $companies ??= promo_companies();
                    if (!isset($companies[$item['business']])) continue;
                    $item['category'] = $companies[$item['business']]['slug'];
                }
                if (isset($_GET['image']) && isset($item['image']) && $item['image'] === $_GET['image']) {
                    promo_serve_image($item);
                }
                $item['revision'] = hash('sha256',json_encode($item,JSON_THROW_ON_ERROR));
                $items[] = $item;
            }
        }
        if (isset($_GET['image'])) { http_response_code(404); exit; }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_GET['action'] ?? '') === 'report') {
            promo_report($items, $now);
            exit;
        }
        echo json_encode(['serverTime'=>$now,'seconds'=>$config['seconds'],'items'=>$items],JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        http_response_code(503);
        echo '{"items":[]}';
    }
}
