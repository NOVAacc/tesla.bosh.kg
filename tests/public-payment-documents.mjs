import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
const read = path => fs.readFileSync(path, 'utf8');
const documents = ['offer','refund','payment','services','privacy','terms'];

test('Public payment documents are current, linked and indexable', () => {
  for (const slug of documents) {
    const html = read('public/' + slug + '/index.html');
    assert.match(html, /Редакция от 24 декабря 2026 года/);
    assert.doesNotMatch(html, /noindex,nofollow|Не вступил в силу|проект дополнения|Для утверждения|До согласования|планируемый способ/i);
    for (const target of ['offer','refund','payment','services','privacy']) {
      assert.ok(html.includes('href="/' + target + '/"'), slug + ' missing ' + target);
    }
  }
});

test('Radar purchase terms match server price, plan and account description', () => {
  const storage = read('public/api/finik-storage.php');
  const alerts = read('public/api/connector-alerts.php');
  const minor = Number(storage.match(/const FINIK_PILOT_SERVICE_AMOUNT = (\d+);/)[1]);
  const max = Number(alerts.match(/EV_CONNECTOR_ALERT_RADAR_PLAN = \['maxActive' => (\d+)/)[1]);
  const minutes = Number(alerts.match(/EV_CONNECTOR_ALERT_RADAR_PLAN = \['maxActive' => \d+, 'durationMinutes' => (\d+)/)[1]);
  const account = read('public/account.html');
  const services = read('public/services/index.html');
  const offer = read('public/offer/index.html');
  assert.ok(services.includes((minor / 100) + ' сомов (KGS) за 30 дней'));
  assert.ok(services.includes(max + ' станциях одновременно'));
  assert.ok(services.includes(minutes + ' минут'));
  assert.ok(offer.includes(max + ' станциях, до ' + minutes + ' минут'));
  assert.ok(account.includes('до ' + max + ' станций одновременно'));
  assert.doesNotMatch(account, /на любом количестве станций одновременно/);
});

test('Refund deadline and availability of payment methods are explicit', () => {
  const refund = read('public/refund/index.html');
  const payment = read('public/payment/index.html');
  const offer = read('public/offer/index.html');
  for (const html of [refund, payment, offer]) assert.match(html, /10 календарных дней/);
  assert.match(refund, /Полный возврат/);
  assert.match(refund, /50 сомов/);
  assert.match(payment, /Visa, Mastercard и Элкарт[^<]*<strong>не принимается<\/strong>/);
  assert.match(payment, /15 минут с момента создания/);
});
