<?php
/**
 * Bağımlılıksız testler: php tests/run.php
 * Geçici bir SQLite veritabanı kullanır; ağ ya da Shopier hesabı gerekmez.
 */

declare(strict_types=1);
$db = tempnam(sys_get_temp_dir(), 'spt') . '.sqlite';
putenv("APP_DB=$db");
putenv('CAMPAIGN_PERCENT');
require __DIR__ . '/../lib/webhook.php';
require __DIR__ . '/../lib/shopier.php';
require __DIR__ . '/../lib/store.php';

$fail = 0; $n = 0;
function ok(bool $c, string $m): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "✗ $m\n"; } }

// --- İmza ---
$body = '{"id":"123"}'; $tok = 'gizli-anahtar';
$mac = hash_hmac('sha256', $body, $tok, true);
ok(shopier_signature_valid($body, bin2hex($mac), $tok), 'hex imza');
ok(shopier_signature_valid($body, 'sha256=' . base64_encode($mac), $tok), 'base64 imza');
ok(!shopier_signature_valid($body . ' ', bin2hex($mac), $tok), 'değişmiş gövde reddedilir');
ok(!shopier_signature_valid($body, bin2hex($mac), ''), 'anahtarsız reddedilir');

// --- Sipariş doğrulama ---
$so = fn(array $o = []) => $o + ['paymentStatus' => 'paid', 'status' => 'fulfilled', 'lineItems' => [['productId' => 'P1', 'quantity' => 1, 'total' => 100]], 'totals' => ['total' => 100]];
ok(shopier_verify_order($so(), 'P1', 100) === 100.0, 'tam ödeme kabul');
ok(shopier_verify_order($so(['paymentStatus' => 'unpaid']), 'P1', 100) === null, 'ödenmemiş reddedilir');
ok(shopier_verify_order($so(['totals' => ['total' => 0]]), 'P1', 100) === null, '0 TL reddedilir');
ok(shopier_verify_order($so(['totals' => ['total' => 60]]), 'P1', 100) === null, 'eksik tutar reddedilir');
ok(shopier_verify_order($so(['totals' => []]), 'P1', 100) === null, 'tutarsız bildirim reddedilir');
ok(shopier_verify_order($so(['refunds' => [['id' => 1]]]), 'P1', 100) === null, 'iadeli reddedilir');
ok(shopier_verify_order($so(['lineItems' => [['productId' => 'P1', 'quantity' => 1], ['productId' => 'P2', 'quantity' => 1]]]), 'P1', 100) === null, 'çok ürünlü reddedilir');
ok(shopier_verify_order($so(['totals' => ['total' => 60]]), 'P1', 60.0) === 60.0, 'indirimli beklenen tutar kabul');

// --- İndirimler ---
db();
[$kod] = coupon_create('TEST', 'percent', 40);
$r = first_payment(100.0, 'a@b.c', $kod, $neden);
ok($r['amount'] === 60.0 && $r['code'] === $kod, '%40 kod: 60 TL');
coupon_hold($kod, 'ORD-1', 'a@b.c');
first_payment(100.0, 'x@y.z', $kod, $neden);
ok($neden === 'Kodun kullanım hakkı dolmuş.', 'ayrılmış tek kullanımlık kod başkasına verilmez');
db()->exec("INSERT INTO orders (id, email, title, amount, list_amount, discount_code, discount_label, shopier_product_id) VALUES ('ORD-1', 'a@b.c', 'Pro', 60, 100, '$kod', 'Kod: $kod', 'P9')");
coupon_consume('ORD-1');
ok((int) db()->query("SELECT used FROM coupons WHERE code = '$kod'")->fetchColumn() === 1, 'ödemede kod kullanıldı sayılır');
coupon_consume('ORD-1');
ok((int) db()->query("SELECT used FROM coupons WHERE code = '$kod'")->fetchColumn() === 1, 'ikinci ödeme bildirimi kodu iki kez düşmez');
ok(expected_amount('P9') === 60.0, 'beklenen tutar indirimli tutar');

[$sabit] = coupon_create('', 'fixed', 500, 1, 5);
ok(first_payment(100.0, 'a@b.c', $sabit)['amount'] === 1.0, 'tutar 1 TL altına inmez');
[$kisi] = coupon_create('K', 'percent', 10, 1, 1, 'veli@ornek.com');
first_payment(100.0, 'baska@ornek.com', $kisi, $neden);
ok($neden === 'Bu kod başka bir e-posta adresine tanımlı.', 'kişiye özel kod başkasında çalışmaz');
first_payment(100.0, 'a@b.c', 'YOK-KOD', $neden);
ok($neden === 'Kod bulunamadı.', 'olmayan kod');
[$eski] = coupon_create('E', 'percent', 10, 1, 1, null, '2000-01-01 00:00:00');
first_payment(100.0, 'a@b.c', $eski, $neden);
ok($neden === 'Kodun süresi dolmuş.', 'süresi dolan kod');

putenv('CAMPAIGN_PERCENT=30'); putenv('CAMPAIGN_UNTIL=2999-01-01 00:00');
ok(first_payment(100.0, 'a@b.c')['amount'] === 70.0, 'kampanya %30');
[$k20] = coupon_create('', 'percent', 20);
ok(first_payment(100.0, 'a@b.c', $k20)['amount'] === 70.0, 'kampanya ve kod birleşmez, düşük olan');
[$k50] = coupon_create('', 'percent', 50);
ok(first_payment(100.0, 'a@b.c', $k50)['amount'] === 50.0, 'kod daha ucuzsa kod');
putenv('CAMPAIGN_UNTIL=2000-01-01 00:00');
ok(first_payment(100.0, 'a@b.c')['amount'] === 100.0, 'süresi biten kampanya uygulanmaz');

@unlink($db);
echo $fail ? "$fail / $n test BAŞARISIZ\n" : "$n test geçti\n";
exit($fail ? 1 : 0);
