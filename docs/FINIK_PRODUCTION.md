# Finik • Радар зарядок

Веб-кабинет, разовая покупка 100 KGS на 30 дней. Перед переключением выключите общий показ, назначьте пилотный аккаунт, дождитесь завершения счетов Beta и опустошения очереди. Проверьте миграцию 040 и работу dispatch-finik-webhooks.php.

Вне сайта создайте /home/g143326/.bosh-finik-production.json (0600, атомарное переименование). Пример без секретов

```json
{
  "mode": "production",
  "origin": "https://tesla.bosh.kg",
  "account_id": "<UUID корпоративного счёта>",
  "api_key": "<production WEB>",
  "private_key_path": "/home/g143326/.finik-live-private.pem",
  "webhook_key_path": "/home/g143326/.finik-live-public.pem",
  "checkout_enabled": false
}
```

Закрытый ключ продавца (0600) и публичный ключ проверки вебхуков Finik Production — разные ключи. Проверьте источник ключа у Finik. Файл production_probe не включает продажи.

Установите checkout_enabled в true, проверьте в Финансах режим Production, создайте счёт из веб-кабинета назначенного пользователя. После реальной оплаты проверьте payment_confirmed, сумму, владельца, срок и лимиты 10 станций / 30 минут. Только затем включайте общий показ.

Для остановки новых продаж верните checkout_enabled в false. Не удаляйте файл и не меняйте mode или ключи при незавершённых платежах. Без файла используется прежний режим Beta. При переопределении FINIK_PRODUCTION_CONFIG путь должен совпадать у PHP и CLI.
