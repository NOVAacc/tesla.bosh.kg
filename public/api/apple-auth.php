<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';

const EV_APPLE_ISSUER = 'https://appleid.apple.com';
const EV_APPLE_CALLBACK = 'https://tesla.bosh.kg/api/apple-callback.php';

const EV_APPLE_NATIVE_CLIENT_ID = 'kg.bosh.tesla';

function ev_apple_config(bool $native = false): ?array {
  $config = ev_config();
  $config['client_id'] = $native ? EV_APPLE_NATIVE_CLIENT_ID : ($config['APPLE_SERVICES_ID'] ?? '');
  $config['client_secret'] = $config[$native ? 'APPLE_IOS_CLIENT_SECRET' : 'APPLE_CLIENT_SECRET'] ?? '';
  foreach (['client_id','client_secret','APPLE_TOKEN_KEY'] as $key) {
    if (empty($config[$key])) return null;
  }
  return preg_match('/^[a-f0-9]{64}$/iD', $config['APPLE_TOKEN_KEY']) ? $config : null;
}

function ev_apple_request(string $path, ?array $fields = null): array {
  $curl = curl_init(EV_APPLE_ISSUER.$path);
  curl_setopt_array($curl, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10,
    CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => ['Accept: application/json'],
  ]);
  if ($fields !== null) {
    curl_setopt($curl, CURLOPT_POST, true);
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
  }
  try {
    $body = curl_exec($curl);
    if (!is_string($body) || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200 || strlen($body) > 32768) {
      throw new RuntimeException('Apple endpoint unavailable');
    }
    return $body === '' ? [] : json_decode($body, true, 32, JSON_THROW_ON_ERROR);
  } finally { curl_close($curl); }
}

function ev_apple_decode(string $input): string {
  $decoded = base64_decode(strtr($input, '-_', '+/'), true);
  if ($decoded === false) throw new UnexpectedValueException('Invalid base64url');
  return $decoded;
}

function ev_apple_der(int $tag, string $bytes): string {
  $size = strlen($bytes);
  $length = $size < 128 ? chr($size) : ($size < 256 ? "\x81".chr($size) : "\x82".pack('n', $size));
  return chr($tag).$length.$bytes;
}

function ev_apple_verify(string $jwt, string $audience, string $nonce, array $keys): array {
  if (strlen($jwt) > 12000 || count($parts = explode('.', $jwt)) !== 3) {
    throw new UnexpectedValueException('Invalid identity token');
  }
  [$header, $body, $signature] = $parts;
  $alg = json_decode(ev_apple_decode($header), true, 16, JSON_THROW_ON_ERROR);
  $claims = json_decode(ev_apple_decode($body), true, 16, JSON_THROW_ON_ERROR);
  if (($alg['alg'] ?? null) !== 'RS256' || !is_string($alg['kid'] ?? null)
      || ($claims['iss'] ?? null) !== EV_APPLE_ISSUER || ($claims['aud'] ?? null) !== $audience
      || ($claims['nonce'] ?? null) !== $nonce || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
      || !is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255) {
    throw new UnexpectedValueException('Invalid Apple claims');
  }
  foreach ($keys as $key) {
    if (($key['kid'] ?? null) !== $alg['kid'] || ($key['kty'] ?? null) !== 'RSA') continue;
    $integer = static function (string $value): string {
      $bytes = ltrim(ev_apple_decode($value), "\0");
      if ($bytes === '') throw new UnexpectedValueException('Invalid Apple RSA key');
      return ev_apple_der(2, ord($bytes[0]) >= 128 ? "\0".$bytes : $bytes);
    };
    $rsa = ev_apple_der(48, $integer($key['n']).$integer($key['e']));
    $spki = ev_apple_der(48, hex2bin('300d06092a864886f70d0101010500').ev_apple_der(3, "\0".$rsa));
    $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki),64,"\n")."-----END PUBLIC KEY-----\n";
    if (openssl_verify($header.'.'.$body, ev_apple_decode($signature), $pem, OPENSSL_ALGO_SHA256) === 1) return $claims;
  }
  throw new UnexpectedValueException('Invalid Apple signature');
}

function ev_apple_encrypt(string $token, array $config): string {
  $iv = random_bytes(12);
  $cipher = openssl_encrypt($token, 'aes-256-gcm', hex2bin($config['APPLE_TOKEN_KEY']), OPENSSL_RAW_DATA, $iv, $tag, 'ev-apple-v1');
  if ($cipher === false) throw new RuntimeException('Apple encryption failed');
  return base64_encode($iv.$tag.$cipher);
}

function ev_apple_revoke(string $encrypted): void {
  $native = str_starts_with($encrypted, 'ios:');
  $config = ev_apple_config($native);
  if ($native) $encrypted = substr($encrypted, 4);
  $packet = base64_decode($encrypted, true);
  if (!$config || $packet === false || strlen($packet) <= 28) throw new RuntimeException('Apple revocation unavailable');
  $token = openssl_decrypt(substr($packet,28),'aes-256-gcm',hex2bin($config['APPLE_TOKEN_KEY']),OPENSSL_RAW_DATA,substr($packet,0,12),substr($packet,12,16),'ev-apple-v1');
  if (!$token) throw new RuntimeException('Apple token unreadable');
  ev_apple_request('/auth/revoke', [
    'client_id'=>$config['client_id'], 'client_secret'=>$config['client_secret'],
    'token'=>$token, 'token_type_hint'=>'refresh_token',
  ]);
}


function ev_apple_sign_in(array $claims, string $refresh, array $config, bool $native = false): void {
  $encrypted = ev_apple_encrypt($refresh, $config);
  if ($native) $encrypted = 'ios:'.$encrypted;
  $db = ev_db();
  $db->beginTransaction();
  try {
    $query = $db->prepare('SELECT user_id FROM user_apple_identities WHERE apple_sub=? FOR UPDATE');
    $query->execute([$claims['sub']]);
    $id = $query->fetchColumn();
    if ($id) {
      $query = $db->prepare('UPDATE user_apple_identities SET refresh_token=? WHERE user_id=?');
      $query->execute([$encrypted,$id]);
    } else {
      $email = $claims['email'] ?? null;
      if (!is_string($email) || strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL)
          || !in_array($claims['email_verified']??false,[true,'true'],true)) {
        throw new DomainException('invalid_identity');
      }
      $email = strtolower($email);
      $query = $db->prepare('SELECT id FROM users WHERE email=? FOR UPDATE');
      $query->execute([$email]);
      if ($query->fetchColumn()) {
        throw new DomainException('existing_email');
      }
      $query = $db->prepare("INSERT INTO users(email,password_hash,display_name,role,email_verified_at) VALUES(?,?,?,'user',NOW())");
      $query->execute([$email,password_hash(bin2hex(random_bytes(48)), PASSWORD_DEFAULT),'']);
      $id = (int)$db->lastInsertId();
      $query = $db->prepare('INSERT INTO user_apple_identities(user_id,apple_sub,refresh_token) VALUES(?,?,?)');
      $query->execute([$id,$claims['sub'],$encrypted]);
    }
    $db->commit();
  } catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    throw $error;
  }
  ev_sign_in((int)$id);
  $_SESSION['apple_sign_in'] = true;
}
