<?php
declare(strict_types=1);
require_once __DIR__.'/root-access.php';

function ev_notify_business_application(int $id, string $name): void {
  try {
    $subject = '=?UTF-8?B?'.base64_encode('Bosh Charge: новая заявка компании').'?=';
    $sender = 'no-reply@bosh.kg';
    $headers = [
      'MIME-Version' => '1.0',
      'Content-Type' => 'text/plain; charset=UTF-8',
      'From' => 'Bosh Charge <'.$sender.'>',
    ];
    $name = str_replace(["\r", "\n"], ' ', $name);
    $body = "Новая заявка компании №{$id} ожидает модерации.\n"
      ."Компания: {$name}\n\n"
      ."Открыть заявки: https://tesla.bosh.kg/root?page=businesses#businessReviewTitle\n";
    if (!@mail(EV_ROOT_EMAIL, $subject, $body, $headers, '-f'.$sender)) {
      error_log('Business application mail not accepted: '.$id);
    }
  } catch (Throwable $e) {
    error_log('Business application notification unavailable: '.$id);
  }
}
