<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require_once is_file(__DIR__.'/account-bootstrap.php')
  ? __DIR__.'/account-bootstrap.php' : __DIR__.'/../public/api/account-bootstrap.php';

const ASC_APP_ID = '6842093463';
const ASC_ORIGIN = 'https://api.appstoreconnect.apple.com';

function asc_base64(string $data): string {
  return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function asc_token(array $config): string {
  $issuer = $config['ASC_ISSUER_ID'] ?? '';
  $id = $config['ASC_KEY_ID'] ?? '';
  $keyFile = $config['ASC_PRIVATE_KEY_PATH'] ?? '';
  if (!preg_match('/\A[a-f0-9-]{36}\z/i', $issuer) || !preg_match('/\A[A-Z0-9]{10}\z/', $id)
      || !is_readable($keyFile)) {
    throw new RuntimeException('Configure ASC_ISSUER_ID, ASC_KEY_ID and ASC_PRIVATE_KEY_PATH in the private environment file.');
  }
  $header = asc_base64(json_encode(['alg'=>'ES256','kid'=>$id,'typ'=>'JWT'], JSON_THROW_ON_ERROR));
  $payload = asc_base64(json_encode(['iss'=>$issuer,'iat'=>time(),'exp'=>time()+900,'aud'=>'appstoreconnect-v1'], JSON_THROW_ON_ERROR));
  $input = $header.'.'.$payload;
  $key = openssl_pkey_get_private(file_get_contents($keyFile));
  if ($key === false || !openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256)) {
    throw new RuntimeException('Could not sign the App Store Connect token.');
  }
  // OpenSSL returns a DER sequence of two P-256 integers. JWT uses 32 raw bytes for each.
  if (!preg_match('/\A\x30[\x06-\x46]\x02([\x01-\x21])/', $der)) {
    throw new RuntimeException('Invalid ES256 signature.');
  }
  $rLength = ord($der[3]);
  $sTag = 4 + $rLength;
  if (($der[$sTag] ?? '') !== "\x02" || !isset($der[$sTag+1])) throw new RuntimeException('Invalid ES256 signature.');
  $sLength = ord($der[$sTag+1]);
  $r = ltrim(substr($der, 4, $rLength), "\0");
  $s = ltrim(substr($der, $sTag+2, $sLength), "\0");
  if (!$r || !$s || strlen($r)>32 || strlen($s)>32 || strlen($der)!==$sTag+2+$sLength) {
    throw new RuntimeException('Invalid ES256 signature.');
  }
  return $input.'.'.asc_base64(str_pad($r,32,"\0",STR_PAD_LEFT).str_pad($s,32,"\0",STR_PAD_LEFT));
}

function asc_get(string $url, ?string $token = null, ?array $payload = null): string {
  $parts = parse_url($url);
  if (($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])
      || ($token !== null && (($parts['host'] ?? '') !== 'api.appstoreconnect.apple.com' || isset($parts['port'])))) {
    throw new RuntimeException('Invalid Apple report URL.');
  }
  $curl = curl_init($url);
  $headers = $token === null ? [] : ['Authorization: Bearer '.$token,'Accept: application/json'];
  if ($payload !== null) {
    $headers[] = 'Content-Type: application/json';
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
  }
  curl_setopt_array($curl, [
    CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
    CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>45,
    CURLOPT_MAXFILESIZE=>25*1024*1024,
  ]);
  $response = curl_exec($curl);
  $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
  curl_close($curl);
  if ($response === false || $status<200 || $status>=300) throw new RuntimeException('Apple request failed (HTTP '.$status.').');
  return $response;
}

function asc_list(string $path, string $token): array {
  $url = ASC_ORIGIN.$path;
  $items = [];
  while ($url) {
    $page = json_decode(asc_get($url,$token), true, 512, JSON_THROW_ON_ERROR);
    array_push($items, ...$page['data']);
    $url = $page['links']['next'] ?? null;
  }
  return $items;
}

function asc_download_rows(string $text, string $completeThrough, array &$days): void {
  $lines = preg_split('/\r?\n/', $text);
  $header = array_map('trim', explode("\t", ltrim(array_shift($lines), "\xEF\xBB\xBF")));
  $keys = array_flip($header);
  foreach (['Date','App Apple Identifier','Download Type','Device','Territory','Counts'] as $key) {
    if (!isset($keys[$key])) throw new RuntimeException('Missing Apple report column: '.$key);
  }
  foreach ($lines as $line) {
    if ($line === '') continue;
    $row = explode("\t", $line);
    if (count($row) !== count($header)) throw new RuntimeException('Invalid Apple report row.');
    $day = $row[$keys['Date']];
    if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) || $day > $completeThrough
        || $row[$keys['App Apple Identifier']] !== ASC_APP_ID
        || !in_array(strtolower($row[$keys['Device']]), ['iphone','ipad','ipod touch'], true)) continue;
    $days[$day] ??= [];
    $kind = match (strtolower($row[$keys['Download Type']])) {
      'first-time download'=>0, 'redownload'=>1, default=>null,
    };
    if ($kind === null) continue;
    $country = preg_match('/\A[A-Z]{2,3}\z/', $row[$keys['Territory']]) ? $row[$keys['Territory']] : '—';
    $count = filter_var($row[$keys['Counts']], FILTER_VALIDATE_INT);
    if ($count === false) throw new RuntimeException('Invalid download count.');
    $days[$day][$country] ??= [0,0];
    $days[$day][$country][$kind] += $count;
  }
}

function asc_sync(PDO $db, string $token): int {
  $requests = asc_list('/v1/apps/'.ASC_APP_ID.'/analyticsReportRequests?limit=100', $token);
  $active = array_filter($requests, static fn($item) =>
    ($item['attributes']['accessType'] ?? null) === 'ONGOING' && empty($item['attributes']['stoppedDueToInactivity']));
  if (!$active) {
    asc_get(ASC_ORIGIN.'/v1/analyticsReportRequests', $token, ['data'=>[
      'type'=>'analyticsReportRequests','attributes'=>['accessType'=>'ONGOING'],
      'relationships'=>['app'=>['data'=>['type'=>'apps','id'=>ASC_APP_ID]]],
    ]]);
    return 0;
  }
  $reports = asc_list('/v1/analyticsReportRequests/'.rawurlencode(reset($active)['id']).'/reports?limit=200', $token);
  $downloads = array_filter($reports, static fn($report) =>
    in_array(strtolower($report['attributes']['name'] ?? ''),
      ['app downloads standard','app store downloads standard'], true));
  if (!$downloads) return 0;
  $instances = asc_list('/v1/analyticsReports/'.rawurlencode(reset($downloads)['id'])
    .'/instances?filter%5Bgranularity%5D=DAILY&limit=200', $token);
  $loaded = array_flip($db->query('SELECT processing_day FROM ios_store_downloads GROUP BY processing_day')->fetchAll(PDO::FETCH_COLUMN));
  $save = $db->prepare('INSERT INTO ios_store_downloads (day,processing_day,territories) VALUES (?,?,?)
    ON DUPLICATE KEY UPDATE territories=IF(VALUES(processing_day)>=processing_day,VALUES(territories),territories),
    processing_day=GREATEST(processing_day,VALUES(processing_day))');
  $total = 0;
  foreach ($instances as $instance) {
    $processing = $instance['attributes']['processingDate'];
    if (isset($loaded[$processing])) continue;
    $through = (new DateTimeImmutable($processing))->modify('-2 days')->format('Y-m-d');
    $segments = asc_list('/v1/analyticsReportInstances/'.rawurlencode($instance['id']).'/segments?limit=200', $token);
    if (!$segments) continue;
    $days = [];
    foreach ($segments as $segment) {
      $bytes = asc_get($segment['attributes']['url']);
      $text = gzdecode($bytes, 50*1024*1024);
      if ($text === false) throw new RuntimeException('Invalid compressed Apple report.');
      asc_download_rows($text, $through, $days);
    }
    $db->beginTransaction();
    try {
      foreach ($days as $day=>$territories) {
        $save->execute([$day,$processing,json_encode((object)$territories,JSON_THROW_ON_ERROR)]);
      }
      $db->commit();
      $total += count($days);
    } catch (Throwable $e) {
      $db->rollBack();
      throw $e;
    }
  }
  return $total;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
  try {
    $db = ev_db();
    $db->exec('DELETE FROM ios_analytics_sessions WHERE day < CURRENT_DATE - INTERVAL 180 DAY');
    if (in_array('--purge-only', $argv, true)) exit(0);
    $config = ev_config();
    if (empty($config['ASC_KEY_ID']) && in_array('--scheduled', $argv, true)) exit(0);
    $total = asc_sync($db, asc_token($config));
    echo "Apple report days imported or refreshed: $total\n";
  } catch (Throwable $e) {
    fwrite(STDERR, "iOS analytics sync: ".$e->getMessage()."\n");
    exit(1);
  }
}
