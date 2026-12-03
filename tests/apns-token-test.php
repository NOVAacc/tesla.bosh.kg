<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/public/api/notifications.php';

$key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
if (!$key || !openssl_pkey_export($key,$pem)) throw new RuntimeException('Test EC key creation failed');
$details = openssl_pkey_get_details($key);
$token = ev_apns_token(['APNS_PRIVATE_KEY'=>$pem,'APNS_KEY_ID'=>'A123456789','APNS_TEAM_ID'=>'B123456789']);
[$header,$claims,$signature] = explode('.',$token);
$decode = static fn(string $value): string => base64_decode(strtr($value,'-_','+/'),true);
if (json_decode($decode($header),true) !== ['alg'=>'ES256','kid'=>'A123456789'] ||
    (json_decode($decode($claims),true)['iss'] ?? '') !== 'B123456789' ||
    strlen($decode($signature)) !== 64) throw new RuntimeException('Invalid APNs token format');
$der = '';
foreach (str_split($decode($signature),32) as $part) {
  $part = ltrim($part,"\0") ?: "\0";
  if (ord($part[0]) & 0x80) $part = "\0".$part;
  $der .= "\x02".chr(strlen($part)).$part;
}
if (openssl_verify($header.'.'.$claims,"\x30".chr(strlen($der)).$der,$details['key'],OPENSSL_ALGO_SHA256) !== 1) {
  throw new RuntimeException('APNs signature verification failed');
}
echo "APNs token signature OK\n";
