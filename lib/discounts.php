<?php
/**
 * İndirimler: zaman sınırlı kampanya ve indirim kodları (hediye çeki, kupon).
 *
 * - İndirim yalnızca İLK ödemeye (siparişe) uygulanır; abonelik liste fiyatıyla devam eder.
 * - Kampanya ile kod BİRLEŞMEZ: müşteri için hangisi daha ucuzsa o uygulanır.
 * - Kod sipariş oluşurken 24 saatliğine ayrılır, ödeme DOĞRULANINCA kullanılmış sayılır.
 *   Ödenmeyen siparişin ayırması süresi dolunca kendiliğinden düşer.
 * - Shopier'e indirimli tutar gider; ödeme doğrulaması (shopier_verify_order) aynen bu tutara göre yapılır.
 *   Shopier panelindeki kupon kodlarını KULLANMAYIN: ödenen tutar beklenenden düşük olur ve ödeme reddedilir.
 */

declare(strict_types=1);

const COUPON_HOLD_HOURS = 24;

function discounts_schema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS coupons (
        code        TEXT PRIMARY KEY,              -- büyük harf, ör. OGRT-7KQ2ZD
        kind        TEXT NOT NULL,                 -- percent | fixed
        value       REAL NOT NULL,                 -- yüzde (1-99) ya da TL
        max_uses    INTEGER NOT NULL DEFAULT 1,
        used        INTEGER NOT NULL DEFAULT 0,
        email       TEXT,                          -- doluysa yalnız bu e-posta kullanabilir
        valid_until TEXT,                          -- UTC "Y-m-d H:i:s"; boşsa süresiz
        note        TEXT NOT NULL DEFAULT "",
        created_at  TEXT DEFAULT CURRENT_TIMESTAMP
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS coupon_holds (
        order_id   TEXT PRIMARY KEY,
        code       TEXT NOT NULL,
        expires_at TEXT NOT NULL,
        consumed   INTEGER NOT NULL DEFAULT 0
    )');
}

function normalize_code(string $code): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $code) ?? '');
}

/** Kampanya ayarı ortam değişkenlerinden: CAMPAIGN_PERCENT, CAMPAIGN_UNTIL (yerel saat), CAMPAIGN_LABEL. */
function campaign(?DateTimeImmutable $now = null): ?array
{
    $pct = (float) (getenv('CAMPAIGN_PERCENT') ?: 0);
    $until = (string) getenv('CAMPAIGN_UNTIL');
    if ($pct <= 0 || $pct >= 100 || $until === '') return null;
    $tz = new DateTimeZone(getenv('APP_TIMEZONE') ?: 'Europe/Istanbul');
    $now ??= new DateTimeImmutable('now', $tz);
    try { $end = new DateTimeImmutable($until, $tz); } catch (Exception) { return null; }
    if ($now >= $end) return null;
    return ['percent' => $pct, 'until' => $end, 'label' => (string) (getenv('CAMPAIGN_LABEL') ?: "%{$pct} kampanya")];
}

/** Kodun bu e-posta için şu an kullanılabilir olup olmadığı; değilse $reason dolar. Ayrılmış (süresi dolmamış) siparişler sayılır. */
function coupon_usable(string $code, string $email, ?string &$reason = null, ?string $exceptOrder = null): ?array
{
    $reason = null;
    $st = db()->prepare('SELECT * FROM coupons WHERE code = ?');
    $st->execute([normalize_code($code)]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) { $reason = 'Kod bulunamadı.'; return null; }
    if ($c['valid_until'] && gmdate('Y-m-d H:i:s') >= $c['valid_until']) { $reason = 'Kodun süresi dolmuş.'; return null; }
    if ($c['email'] && strcasecmp($c['email'], $email) !== 0) { $reason = 'Bu kod başka bir e-posta adresine tanımlı.'; return null; }
    $h = db()->prepare('SELECT COUNT(*) FROM coupon_holds WHERE code = ? AND consumed = 0 AND expires_at > ? AND order_id != ?');
    $h->execute([$c['code'], gmdate('Y-m-d H:i:s'), (string) $exceptOrder]);
    if ((int) $c['used'] + (int) $h->fetchColumn() >= (int) $c['max_uses']) { $reason = 'Kodun kullanım hakkı dolmuş.'; return null; }
    return $c;
}

function coupon_price(array $c, float $amount): float
{
    $v = $c['kind'] === 'fixed' ? $amount - (float) $c['value'] : $amount * (1 - (float) $c['value'] / 100);
    return round(max($v, 0), 2);
}

/**
 * Siparişin ilk ödeme tutarı. Kampanya ve kod birleşmez; düşük olan kazanır.
 * Sonuç 1 TL'nin altına inemez (Shopier 0 TL ödeme almaz, doğrulama da 0 TL'yi reddeder).
 * @return array{amount: float, code: ?string, label: ?string}
 */
function first_payment(float $listAmount, string $email, ?string $code = null, ?string &$reason = null): array
{
    $best = ['amount' => $listAmount, 'code' => null, 'label' => null];
    if ($k = campaign()) {
        $best = ['amount' => round($listAmount * (1 - $k['percent'] / 100), 2), 'code' => null, 'label' => $k['label']];
    }
    if ($code !== null && trim($code) !== '') {
        if ($c = coupon_usable($code, $email, $reason)) {
            $p = coupon_price($c, $listAmount);
            if ($p < $best['amount']) $best = ['amount' => $p, 'code' => $c['code'], 'label' => 'Kod: ' . $c['code']];
        }
    }
    $best['amount'] = max($best['amount'], 1.0);
    return $best;
}

/** Sipariş oluşurken kodu ayırır (aynı e-postanın ödenmemiş eski siparişindeki ayırma bırakılır). */
function coupon_hold(string $code, string $orderId, string $email): void
{
    $pdo = db();
    $pdo->prepare('DELETE FROM coupon_holds WHERE consumed = 0 AND code = ? AND order_id IN (SELECT id FROM orders WHERE email = ? AND status != "paid")')
        ->execute([$code, $email]);
    $pdo->prepare('INSERT OR REPLACE INTO coupon_holds (order_id, code, expires_at) VALUES (?, ?, ?)')
        ->execute([$orderId, $code, gmdate('Y-m-d H:i:s', time() + COUPON_HOLD_HOURS * 3600)]);
}

/** Ödeme doğrulanınca çağrılır: ayrılmış kod kullanılmış sayılır. Ayırma süresi dolmuş olsa da ödeme geçerlidir. */
function coupon_consume(string $orderId): void
{
    $pdo = db();
    $st = $pdo->prepare('UPDATE coupon_holds SET consumed = 1 WHERE order_id = ? AND consumed = 0');
    $st->execute([$orderId]);
    if ($st->rowCount() === 0) return;
    $pdo->prepare('UPDATE coupons SET used = used + 1 WHERE code = (SELECT code FROM coupon_holds WHERE order_id = ?)')->execute([$orderId]);
}

/** Yeni kod(lar) üretir. Karışan harfler (0/O, 1/I) kullanılmaz. @return string[] */
function coupon_create(string $prefix, string $kind, float $value, int $count = 1, int $maxUses = 1, ?string $email = null, ?string $validUntilUtc = null, string $note = ''): array
{
    if (!in_array($kind, ['percent', 'fixed'], true) || $value <= 0 || ($kind === 'percent' && $value >= 100)) {
        throw new InvalidArgumentException('Geçersiz indirim: yüzde 1-99 ya da pozitif TL olmalı.');
    }
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $codes = [];
    $ins = db()->prepare('INSERT OR IGNORE INTO coupons (code, kind, value, max_uses, email, valid_until, note) VALUES (?, ?, ?, ?, ?, ?, ?)');
    while (count($codes) < $count) {
        $r = '';
        for ($i = 0; $i < 6; $i++) $r .= $abc[random_int(0, strlen($abc) - 1)];
        $code = normalize_code(($prefix !== '' ? $prefix . '-' : '') . $r);
        $ins->execute([$code, $kind, $value, $maxUses, $email, $validUntilUtc, $note]);
        if ($ins->rowCount()) $codes[] = $code;
    }
    return $codes;
}
