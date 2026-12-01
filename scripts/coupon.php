<?php
/**
 * İndirim kodu yönetimi.
 *   php scripts/coupon.php create --percent 40 [--prefix OGRT] [--count 10] [--uses 1] [--until "2026-12-31 23:59"] [--email a@b.c] [--note "..."]
 *   php scripts/coupon.php create --fixed 50 ...
 *   php scripts/coupon.php list
 * --until yerel saattir (APP_TIMEZONE, varsayılan Europe/Istanbul); veritabanına UTC yazılır.
 */

declare(strict_types=1);
require __DIR__ . '/../lib/store.php';
if (PHP_SAPI !== 'cli') exit;

$cmd = $argv[1] ?? '';
$opt = getopt('', ['percent:', 'fixed:', 'prefix:', 'count:', 'uses:', 'until:', 'email:', 'note:']);

if ($cmd === 'create') {
    $kind = isset($opt['fixed']) ? 'fixed' : 'percent';
    $value = (float) ($opt['fixed'] ?? $opt['percent'] ?? 0);
    $until = null;
    if (!empty($opt['until'])) {
        $until = (new DateTimeImmutable($opt['until'], new DateTimeZone(getenv('APP_TIMEZONE') ?: 'Europe/Istanbul')))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    $codes = coupon_create((string) ($opt['prefix'] ?? ''), $kind, $value, max(1, (int) ($opt['count'] ?? 1)),
        max(1, (int) ($opt['uses'] ?? 1)), $opt['email'] ?? null, $until, (string) ($opt['note'] ?? ''));
    echo implode(PHP_EOL, $codes), PHP_EOL;
} elseif ($cmd === 'list') {
    foreach (db()->query('SELECT code, kind, value, used, max_uses, email, valid_until FROM coupons ORDER BY created_at DESC') as $c) {
        printf("%-16s %s %-6s %d/%d  %s  %s\n", $c['code'], $c['kind'] === 'fixed' ? 'TL' : '% ', $c['value'], $c['used'], $c['max_uses'],
            $c['valid_until'] ? $c['valid_until'] . ' UTC' : 'süresiz', $c['email'] ?? '');
    }
} else {
    fwrite(STDERR, "Kullanım: php scripts/coupon.php create --percent 40 [--prefix X] [--count N] [--until ...] | list\n");
    exit(1);
}
