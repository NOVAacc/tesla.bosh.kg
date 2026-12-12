<?php
declare(strict_types=1);

const FINIK_INBOX_DIR = '/home/g143326/.bosh-finik-inbox';

function finik_inbox_save(string $directory, object $body, string $mode = 'beta'): void {
  $notification = [
    'verifiedEnvironment' => $mode,
    'id' => $body->id ?? null,
    'status' => $body->status ?? null,
    'amount' => $body->amount ?? null,
    'currency' => $body->currency ?? null,
    'fields' => ['paymentId' => $body->fields->paymentId ?? null],
    'data' => ['accountId' => $body->data->accountId ?? null],
  ];
  $json = json_encode($notification, JSON_THROW_ON_ERROR);
  $target = $directory.'/'.hash('sha256', $json).'.json';
  $temporary = $directory.'/.'.bin2hex(random_bytes(16)).'.tmp';
  $file = fopen($temporary, 'xb');
  if (!$file) throw new RuntimeException('Cannot open Finik inbox file');
  try {
    try {
      if (!chmod($temporary, 0600) || fwrite($file, $json) !== strlen($json) || !fflush($file) || !fsync($file)) {
        throw new RuntimeException('Cannot persist Finik notification');
      }
    } finally {
      fclose($file);
    }
    if (!rename($temporary, $target)) throw new RuntimeException('Cannot publish Finik notification');
  } finally {
    if (is_file($temporary)) unlink($temporary);
  }
}

function finik_inbox_pending(string $directory): array {
  return array_slice(glob($directory.'/*.json') ?: [], 0, 50);
}
