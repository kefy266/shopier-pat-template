<?php
/**
 * Shopier webhook imza doğrulama.
 *
 * Shopier her bildirimi "Shopier-Signature" başlığıyla HS256 (HMAC-SHA256) imzalar.
 * İmza anahtarı, webhook aboneliği oluşturulurken yanıtta bir kez dönen "token"dır
 * (scripts/register_webhook.php bunu storage/webhook.token dosyasına yazar).
 *
 * Belgeler imzanın hex mi base64 mü olduğunu belirtmediği için üç biçim de kabul edilir.
 */

declare(strict_types=1);

function shopier_webhook_token(): string
{
    $file = getenv('SHOPIER_WEBHOOK_TOKEN_FILE') ?: __DIR__ . '/../storage/webhook.token';
    return is_readable($file) ? trim((string) file_get_contents($file)) : (string) getenv('SHOPIER_WEBHOOK_TOKEN');
}

function shopier_signature_valid(string $rawBody, string $signatureHeader, string $token): bool
{
    if ($token === '' || $signatureHeader === '') {
        return false;
    }
    $sig = preg_replace('/^(sha256=|hmac-sha256=)/i', '', trim($signatureHeader));
    $mac = hash_hmac('sha256', $rawBody, $token, true);
    return hash_equals(bin2hex($mac), strtolower($sig))
        || hash_equals(base64_encode($mac), $sig)
        || hash_equals(rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), rtrim($sig, '='));
}

/**
 * Bildirimi değiştirmeden başka bir uygulamaya iletir (o uygulama aynı imza anahtarıyla doğrular).
 * İletim başarısız olsa bile diğer uygulamanın sync_orders.php yedeği ödemeyi yakalar. HTTP kodunu döndürür (0 = bağlantı hatası).
 */
function forward_webhook(string $url, string $rawBody, string $signature): int
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $rawBody,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Shopier-Signature: ' . $signature],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($code < 200 || $code >= 300) error_log("Webhook iletimi başarısız ($url): HTTP $code " . curl_error($ch));
    return $code;
}
