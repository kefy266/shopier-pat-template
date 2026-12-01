# Shopier PAT Template

Shopier REST API v1 ile **Personal Access Token (PAT)** kullanarak ödeme ve **aylık abonelik** tahsilatı için sade, bağımlılıksız bir PHP şablonu.

- **Ödeme takibi sitenizde:** Shopier ödeme sayfası yeni sekmede açılır, sizin sayfanız ödemeyi canlı izler. Kart bilgisi sunucunuza gelmez.
- **İmzalı webhook:** Ödeme `Shopier-Signature` (HMAC-SHA256) ile doğrulanır.
- **Üç katmanlı doğrulama:** Webhook + ödeme sayfasının canlı sorgusu + cron yedek eşitleme. Bildirim kaçsa bile ödeme işlenir.
- **Aylık faturalandırma:** Fatura oluşturma, hatırlatma, gecikmede askıya alma, ödemede otomatik açma.
- **HTML e-posta bildirimleri:** "Faturanız oluştu", "Son ödeme yarın", "Ödemeniz alındı", "Askıya alındı".
- **PDF fatura:** Ödeme alınınca fatura PDF'i otomatik üretilir ve e-postaya eklenir; imzalı bağlantıyla indirilebilir. Kütüphane gerekmez (TrueType alt küme gömme, Türkçe karakter desteği).
- **İndirimler:** Zaman sınırlı kampanya ve indirim kodları (hediye çeki, kişiye özel kod). Yalnız ilk ödemeye uygulanır, abonelik liste fiyatıyla sürer.
- **Birden çok uygulama, tek Shopier hesabı:** Eşleşmeyen bildirim aynı imzayla diğer uygulamaya iletilir (`WEBHOOK_FORWARD_URL`).
- Aynı ödeme iki kez gelirse ikinci kez işlenmez (idempotent).
- Bağımlılıksız testler (`php tests/run.php`) ve PHP 8.2–8.5 CI.

> PHP 8.2+ (önerilen 8.3 veya üstü; canlıda 8.3 ile çalışıyor, 8.5 ile sözdizimi denetlendi), `curl`, `openssl`, `pdo_sqlite`. Framework veya Composer gerekmez.
> PHP 8.1 artık güvenlik yaması almıyor; 8.2 desteği 2026 sonunda bitiyor.

## Akış

```
checkout.php ──► pay.php ──► (ilk açılışta) Shopier: POST /products → tek kullanımlık ödeme ürünü
                   │
                   ├─ yeni sekme: Shopier ödeme sayfası (kart + 3D Secure)
                   └─ status.php her 5 sn: ödendi mi? (gerekirse Shopier'e doğrudan sorar)

Shopier ──► webhook.php (order.created, imzalı) ──► mark_product_paid()
                                                      ├─ sipariş → on_order_paid() → abonelik başlar
                                                      └─ fatura  → ödendi, askıdaki abonelik açılır

cron: scripts/billing.php      saatlik — yeni dönem faturası, hatırlatma, askıya alma
cron: scripts/sync_orders.php  10 dk   — webhook kaçarsa ödenmiş siparişleri eşitler
cron: scripts/refund_check.php 30 dk   — Shopier'de iade/iptal edilen ödemeleri geri alır
```

## Kurulum

1. **PAT:** Shopier paneli → geliştirici / API. Gerekli yetkiler: `products:write`, `orders:read`.
2. **Ortam değişkenleri:** `.env.example` dosyasını referans alın (`SHOPIER_PAT`, `APP_URL`, `APP_SECRET`, `SMTP_*`).
3. **Web kökü:** Yalnızca `public/` yayınlanmalı. `lib/`, `scripts/`, `storage/` web'den erişilemez olmalı.
4. **Webhook kaydı** (imza anahtarı `storage/webhook.token` dosyasına yazılır):
   ```bash
   php scripts/register_webhook.php https://siteniz.com/webhook.php
   ```
   > Shopier her olay türü için **tek** webhook adresine izin verir (ikinci kayıt `409 conflict` döner).
   > Aynı Shopier hesabını birden çok uygulama kullanıyorsa, webhook'u bir uygulamaya kaydedin; o uygulama
   > eşleştiremediği ödemeleri **aynı gövde ve `Shopier-Signature` başlığıyla** diğer uygulamaya iletsin.
   > Diğer uygulama aynı imza anahtarıyla doğrular. `sync_orders.php` yedeği yine de çalışır.
   > Bu şablonda iletme hazır: webhook'u alan uygulamada `WEBHOOK_FORWARD_URL=https://diger-site/webhook.php` tanımlayın;
   > siparişteki ürünlerin hiçbiri bu uygulamaya ait değilse bildirim değiştirilmeden oraya iletilir.
5. **Cron:**
   ```cron
   7 * * * *     cd /yol && php scripts/billing.php     >> /var/log/billing.log 2>&1
   */10 * * * *  cd /yol && php scripts/sync_orders.php >> /var/log/shopier-sync.log 2>&1
   */30 * * * *  cd /yol && php scripts/refund_check.php >> /var/log/shopier-iade.log 2>&1
   ```
6. İş mantığınızı `lib/store.php` içindeki `on_order_paid()` fonksiyonuna yazın.
7. **İndirimler (isteğe bağlı):** aşağıdaki "İndirimler" bölümüne bakın.
8. **PDF fatura (isteğe bağlı ayarlar):** `SELLER_INFO` (satırlar `|` ile ayrılır), `PDF_FONT_REGULAR` / `PDF_FONT_BOLD`
   (varsayılan: sistemdeki Noto Sans / DejaVu Sans / Liberation Sans), `PDF_LOGO_SVG` (tek yollu SVG).

## İndirimler

`lib/discounts.php` iki tür indirim sunar; ikisi de yalnızca **ilk ödemeye (siparişe)** uygulanır, aylık faturalar liste fiyatıyla devam eder.

- **Kampanya:** `CAMPAIGN_PERCENT=30`, `CAMPAIGN_UNTIL="2026-11-30 23:59"` (yerel saat, `APP_TIMEZONE`), isteğe bağlı `CAMPAIGN_LABEL`. Süre dolunca kendiliğinden kapanır.
- **İndirim kodu:** yüzde ya da TL, tek ya da çok kullanımlık, isteğe bağlı kişiye özel (e-posta) ve son tarihli.
  ```bash
  php scripts/coupon.php create --percent 40 --prefix OGRT --count 25 --until "2026-11-30 23:59"
  php scripts/coupon.php create --fixed 50 --email veli@ornek.com --note "Hediye çeki"
  php scripts/coupon.php list
  ```
  Müşteri kodu `checkout.php`'ye `coupon` alanıyla gönderir. Kod sipariş oluşurken 24 saat ayrılır, ödeme **doğrulanınca** kullanılmış sayılır; ödenmeyen siparişin ayırması kendiliğinden düşer.
- Kampanya ile kod **birleşmez**: müşteri için hangisi ucuzsa o uygulanır. Tutar 1 TL'nin altına inmez.
- Shopier'e zaten indirimli tutar gider ve ödeme bu tutara göre doğrulanır. **Shopier panelindeki kupon kodlarını kullanmayın:** ödenen tutar beklenenden düşük çıkar ve ödeme reddedilir.

## Testler

```bash
php tests/run.php
```
İmza doğrulama, ödeme atlatma kuralları (0 TL, eksik tutar, iade, çok ürün) ve indirim hesapları geçici bir SQLite veritabanında denenir. GitHub Actions her push'ta PHP 8.2, 8.3, 8.4 ve 8.5 ile çalıştırır.

## Dosyalar

| Dosya | Görev |
|---|---|
| `lib/shopier.php` | API istemcisi: ödeme ürünü, sipariş, webhook |
| `lib/webhook.php` | `Shopier-Signature` doğrulama |
| `lib/store.php` | Örnek SQLite: siparişler, abonelikler, faturalar; `mark_product_paid()` |
| `lib/mailer.php` | SMTP gönderici + HTML bildirim şablonu |
| `lib/discounts.php` | Kampanya ve indirim kodları (ayırma, kullanma, üretme) |
| `lib/links.php` | E-postadaki fatura ödeme bağlantılarının imzası |
| `lib/pdf.php` | Bağımlılıksız PDF üretici (TrueType alt küme, vektör logo) ve fatura şablonu |
| `lib/receipt.php` | Sipariş / aylık fatura için PDF belge |
| `public/checkout.php` | Siparişi kaydeder (indirim uygulanır), ödeme sayfasına yönlendirir |
| `public/pay.php` | Ödeme sayfası: Shopier'i yeni sekmede açar, durumu izler (sipariş / fatura) |
| `public/status.php` | Canlı ödeme durumu |
| `public/webhook.php` | Webhook alıcısı (eşleşmeyen bildirimi isteğe bağlı iletir) |
| `public/invoice_pdf.php` | Fatura PDF'i (imzalı bağlantı) |
| `scripts/billing.php` | Aylık faturalandırma (`--dry-run` destekli) |
| `scripts/register_webhook.php` | `order.created` aboneliği |
| `scripts/sync_orders.php` | Yedek eşitleme |
| `scripts/refund_check.php` | İade / iptal takibi (ödemesi geri alınan hizmeti durdurur) |
| `scripts/coupon.php` | İndirim kodu üretme ve listeleme |
| `tests/run.php` | Bağımlılıksız testler |

## PAT ile neler yapılabilir, neler yapılamaz?

| Yapılabilir | Yapılamaz |
|---|---|
| Ödeme bağlantısı (dijital ürün) oluşturma | Kart bilgisini kendi formunuzla alıp çekim yapma |
| Ödeme sayfasını yeni sekmede açıp durumu kendi sitenizde izleme | Kart saklama (tokenization) |
| Siparişleri ve ödeme durumunu sorgulama | Otomatik tekrarlayan kart çekimi |
| Webhook ile anlık ödeme bildirimi | |
| İade, indirim kodu, bakiye, ödeme aktarımları (yetkiye göre) | |

Aylık abonelik bu yüzden "her ay fatura + ödeme bağlantısı" modeliyle çalışır: müşteri e-postadaki bağlantıdan birkaç saniyede öder.

## Ödeme doğrulama kuralları

Ödeme Shopier'in kendi sayfasında yapılır ve müşteri sitenize geri döner; bu yüzden **tarayıcıdan gelen hiçbir şeye güvenilmez.** Bir ödeme ancak şu kurallar sağlanırsa işlenir (`shopier_verify_order`):

- Webhook gövdesi yalnızca sipariş numarasını verir; sipariş **Shopier API'sinden yeniden okunur**, karar o kayda göre verilir.
- `paymentStatus` tam olarak `paid` olmalı (alan yoksa ödenmemiş sayılır); sipariş iptal edilmemiş, iade edilmemiş olmalı.
- Siparişte **yalnızca bu ödeme ürünü, 1 adet** bulunmalı.
- Ödenen tutar bilinmeli ve beklenen tutarı karşılamalı: **0 TL, %100 kupon, eksik tutar ya da tutar bilgisi olmayan bildirim reddedilir.**
- Ödeme sonrası dönüş/başarı sayfası ödemeyi asla onaylamaz; yalnızca veritabanındaki durumu gösterir.
- `refund_check.php`, ödendikten sonra Shopier'de iade/iptal edilen ödemeleri bulur ve hizmeti durdurur ("öde → al → iade et" istismarı).
- Shopier Modül API (api_pay4) dönüşü kullanılmaz: dönüşteki `status` alanı imzanın dışındadır ve müşterinin tarayıcısından gelir; başarısız bir ödemenin dönüşü `success` yapılarak tekrar gönderilebilir.

## Güvenlik ve teslim edilebilirlik

- Tutarı asla istemciden almayın; sunucudaki fiyat listesinden belirleyin.
- İmzası tutmayan webhook işlenmez (401). Ödenen tutar beklenenden düşükse işlenmez.
- Ödeme sayfası yalnızca siparişi oluşturan oturumda veya imzalı fatura bağlantısıyla açılır.
- `storage/` (veritabanı, imza anahtarı) web'e kapatılmalı:
  ```nginx
  location ~* \.(sqlite|db|token|log|env)$ { return 404; }
  ```
- E-postaların spam'e düşmemesi için gönderen alan adında **SPF**, **DKIM** ve **DMARC** kayıtları tanımlı olmalı. Gönderen sunucunun ters DNS (PTR) kaydı da ayarlanmalı.
- PDF belge, ödeme kaydı niteliğindedir; Türkiye'de resmi fatura için e-Arşiv / e-Fatura entegrasyonu (GİB veya özel entegratör) ayrıca gerekir.
- Ödeme kontrolü (status.php, scripts/sync_orders.php) `allOrders()` ile hesaptaki **tüm** siparişleri sayfa sayfa okur. Yalnızca son N siparişe bakmayın: aynı Shopier hesabını birden çok site kullanıyorsa eski ödemeler bulunamaz.
- Shopier'i iframe içinde açmayın: Safari, Brave ve mobil tarayıcılar üçüncü taraf çerezlerini engellediği için Shopier "Hata kodu 1074" gösterebilir. `pay.php` ödemeyi yeni sekmede açar; durum takibi (status.php) bu sekmede çalışmaya devam eder.

## Lisans

MIT
