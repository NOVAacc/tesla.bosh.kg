<?php
declare(strict_types=1);
require_once __DIR__.'/account-bootstrap.php';

const EV_ROOT_EMAIL = 'novalimite@gmail.com';

function ev_root_access(?array $user): bool {
  return $user !== null
    && !empty($user['email_verified_at'])
    && strcasecmp($user['email'], EV_ROOT_EMAIL) === 0;
}
