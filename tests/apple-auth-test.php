<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/apple-auth.php';

function fixture_b64(string $value): string {
  return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}
$key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
$rsa = openssl_pkey_get_details($key)['rsa'];
$jwk = ['kid'=>'test','kty'=>'RSA','n'=>fixture_b64($rsa['n']),'e'=>fixture_b64($rsa['e'])];
$claims = ['iss'=>EV_APPLE_ISSUER,'aud'=>'test.services','nonce'=>'testnonce','exp'=>time()+60,'sub'=>'subject'];
$header = fixture_b64(json_encode(['alg'=>'RS256','kid'=>'test'],JSON_THROW_ON_ERROR));
$sign = static function (array $claims) use ($header,$key): string {
  $input = $header.'.'.fixture_b64(json_encode($claims,JSON_THROW_ON_ERROR));
  if (!openssl_sign($input,$sig,$key,OPENSSL_ALGO_SHA256)) throw new RuntimeException('Fixture signing failed');
  return $input.'.'.fixture_b64($sig);
};
$valid = $sign($claims);
if (ev_apple_verify($valid,'test.services','testnonce',[$jwk])!==$claims) throw new RuntimeException('Valid token rejected');
foreach ([
  $sign(array_replace($claims,['aud'=>'wrong'])),
  $sign(array_replace($claims,['nonce'=>'wrong'])),
  $sign(array_replace($claims,['exp'=>time()-1])),
  $header.'.'.fixture_b64(json_encode($claims,JSON_THROW_ON_ERROR)).'.'.fixture_b64(random_bytes(256)),
] as $invalid) {
  try {
    ev_apple_verify($invalid,'test.services','testnonce',[$jwk]);
    throw new RuntimeException('Invalid token accepted');
  } catch (UnexpectedValueException $expected) {}
}
echo "Apple identity validation passed\n";
