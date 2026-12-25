<?php
declare(strict_types=1);

function share_path(): string {
    return dirname(getenv('EV_PRIVATE_ENV') ?: '/home/g143326/.tesla-ev.env').'/.bosh-share.json';
}

function share_defaults(): array {
    return [
        'label'=>'Рассказать другу', 'title'=>'Bosh Charge',
        'message'=>'Bosh Charge — карта зарядных станций Кыргызстана. Найди свободный разъём или включи Радар, чтобы узнать, когда он освободится.',
        'url'=>'https://tesla.bosh.kg/', 'ios'=>'', 'android'=>'',
        'style'=>'auto', 'icon'=>'share', 'spacing'=>'normal'
    ];
}

function share_validate(array $input): array {
    $data = [];
    foreach (['label'=>20,'title'=>80,'message'=>1500,'url'=>512,'ios'=>512,'android'=>512] as $key=>$max) {
        $value = $input[$key] ?? '';
        if (!is_string($value)) throw new InvalidArgumentException('Неверный формат поля.');
        $value = trim(str_replace(["\r\n","\r"], "\n", $value));
        if ($value === '' && !in_array($key,['ios','android'],true)) {
            throw new InvalidArgumentException('Заполните название кнопки, заголовок, сообщение и основную ссылку.');
        }
        if (preg_match_all('/./us',$value) > $max || !preg_match('//u',$value)
            || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/',$value)
            || ($key !== 'message' && strpbrk($value,"\t\n") !== false)) {
            throw new InvalidArgumentException('Проверьте длину и символы в полях.');
        }
        if ($value !== '' && in_array($key,['url','ios','android'],true)) {
            $parts = parse_url($value);
            if (!filter_var($value,FILTER_VALIDATE_URL) || ($parts['scheme']??'') !== 'https'
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || str_contains($value,'\\')) {
                throw new InvalidArgumentException('Укажите полные HTTPS-ссылки без логина и пароля.');
            }
        }
        $data[$key] = $value;
    }
    foreach (['style'=>['auto','gold','graphite'],'icon'=>['share','send','none'],'spacing'=>['normal','compact']] as $key=>$options) {
        if (!in_array($input[$key]??null,$options,true)) throw new InvalidArgumentException('Выберите вариант оформления.');
        $data[$key] = $input[$key];
    }
    return $data;
}

function share_read(): array {
    $path = share_path();
    if (!is_file($path)) return share_defaults();
    return share_validate(json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR));
}

function share_save(array $input): void {
    $json = json_encode(share_validate($input),JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $path = share_path();
    $tmp = tempnam(dirname($path),'.share-');
    if (!$tmp) throw new RuntimeException('share storage');
    try {
        if (file_put_contents($tmp,$json,LOCK_EX) !== strlen($json) || !rename($tmp,$path)) {
            throw new RuntimeException('share write');
        }
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}
