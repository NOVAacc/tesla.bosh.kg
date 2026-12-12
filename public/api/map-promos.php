<?php
declare(strict_types=1);

function promo_path(): string {
    return dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.bosh-map-promos.json';
}

function promo_read(): array {
    if (!is_file(promo_path())) return ['enabled'=>false,'seconds'=>0,'items'=>[]];
    return json_decode(file_get_contents(promo_path()), true, 32, JSON_THROW_ON_ERROR);
}

function promo_save(array $post): void {
    $path = promo_path();
    $lock = fopen($path.'.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException();
    try {
        $config = promo_read();
        $action = $post['operation'] ?? '';
        $id = $post['id'] ?? '';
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
                $config['items'][$id]['active'] = $action === 'resume';
            }
        } elseif ($action === 'delete') {
            unset($config['items'][$id]);
        } elseif ($action === 'save') {
            if ($id === '') $id = bin2hex(random_bytes(12));
            elseif (!isset($config['items'][$id])) throw new InvalidArgumentException('Объявление уже удалено.');
            $item = ['id'=>$id,'active'=>isset($post['active'])];
            foreach (['title'=>60,'body'=>400,'url'=>512,'business'=>16,'mode'=>10] as $key=>$limit) {
                $item[$key] = trim($post[$key] ?? '');
                if (preg_match_all('/./us',$item[$key]) > $limit) throw new InvalidArgumentException('Сократите текст объявления.');
            }
            if ($item['title'] === '' || !in_array($item['mode'],['expand','link','company'],true))
                throw new InvalidArgumentException('Проверьте заголовок и действие.');
            if ($item['mode'] === 'expand' && $item['body'] === '') throw new InvalidArgumentException('Введите описание.');
            if ($item['mode'] !== 'expand') $item['body'] = '';
            if ($item['mode'] !== 'link') $item['url'] = '';
            if ($item['mode'] !== 'company') $item['business'] = '';
            if ($item['mode'] === 'link' && (!filter_var($item['url'],FILTER_VALIDATE_URL) || !str_starts_with($item['url'],'https://')))
                throw new InvalidArgumentException('Укажите полную ссылку HTTPS.');
            if ($item['mode'] === 'company' && !isset(promo_companies()[$item['business']]))
                throw new InvalidArgumentException('Выберите компанию на карте.');
            $config['items'][$id] = $item;
        } else throw new InvalidArgumentException('Неизвестное действие.');
        $tmp = tempnam(dirname($path),'promo');
        $json = json_encode($config,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (!$tmp || file_put_contents($tmp,$json) !== strlen($json) || !rename($tmp,$path)) throw new RuntimeException();
    } finally {
        fclose($lock);
    }
}

function promo_companies(): array {
    return ev_db()->query("SELECT b.id, b.name, c.slug FROM businesses b
        JOIN business_categories c ON b.category_id=c.id
        WHERE b.status='approved' AND c.slug IN ('ev-service','charging-accessories')
        AND b.latitude BETWEEN -90 AND 90 AND b.longitude BETWEEN -180 AND 180 ORDER BY b.name")
        ->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    try {
        $config = promo_read();
        $items = [];
        if ($config['enabled']) {
            foreach ($config['items'] as $item) {
                if (!$item['active']) continue;
                if ($item['mode'] === 'company') {
                    require_once __DIR__.'/account-bootstrap.php';
                    $companies ??= promo_companies();
                    if (!isset($companies[$item['business']])) continue;
                    $item['category'] = $companies[$item['business']]['slug'];
                }
                $items[] = $item;
            }
        }
        echo json_encode(['seconds'=>$config['seconds'],'items'=>$items],JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        http_response_code(503);
        echo '{"items":[]}';
    }
}
