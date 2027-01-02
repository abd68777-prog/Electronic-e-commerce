# Smart Life — Backend API

الواجهة البرمجية (REST API) لمتجر Smart Life الإلكتروني، مبنية بـ Laravel. تخدم واجهتين:

- **المتجر** (Next.js): الكتالوج، السلة، الطلبات، وحساب الزبون والتاجر.
- **لوحة الإدارة**: المنتجات، الطلبات، الزبائن والتجار، المحتوى والإعدادات.

يبيع المتجر بالمفرق للزبائن وبالجملة للتجار المقبولين فقط، مع الدفع عند الاستلام أو عبر شام كاش (برفع وصل).

> **حالة المشروع:** مكتمل وجاهز للنشر. أُنجزت المهام الثلاثون (T01–T30)، ومعها الأسعار بالدولار والليرة (FX1) وصور Cloudinary (MEDIA1).
> المرجع لكل مسار وحقل هو [`docs/openapi.yaml`](docs/openapi.yaml)، وفيه ملاحظات التنفيذ (`x-implementation-notes`) وتغييرات الواجهات (`x-frontend-changes`).

## التقنيات

| | |
|---|---|
| اللغة | PHP 8.3 (يدعم 8.4) |
| الإطار | Laravel 13 |
| قاعدة البيانات | MySQL 8 (`utf8mb4_unicode_ci`) |
| المصادقة | Laravel Sanctum (رموز وصول) |
| الاختبارات | Pest 4 |
| تنسيق الكود | Laravel Pint |

المتطلبات: PHP 8.3 أو 8.4، وMySQL 8، وComposer 2. (وصف T30 يذكر PHP 8.4؛ المشروع مبني ومختبر على 8.3، وصورة Docker على 8.3.)

إضافات PHP المطلوبة: `bcmath`، `intl`، `pdo_mysql`، `gd` (مع jpeg وwebp: تحويل الصور إلى WebP)، `exif`، `zip`، `pcntl`.

## التشغيل محلياً

```bash
git clone https://github.com/abd68777-prog/Electronic-e-commerce.git
cd Electronic-e-commerce

composer install
cp .env.example .env
php artisan key:generate
```

أنشئ قاعدتي البيانات في MySQL:

```sql
CREATE DATABASE smart_life     CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE smartlife_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

ثم:

```bash
php artisan migrate --seed     # المناطق، المالك، الإعدادات، الصفحات (+ بيانات تجريبية في local/staging)
php artisan demo:images          # صور المنتجات التجريبية لقاعدة مبذورة قبل رسمها (MEDIA_DRIVER=local فقط)
php artisan serve

# في نافذتين أخريين: البريد والمهام المؤجلة، والمهام المجدولة
php artisan queue:work
php artisan schedule:work
```

البذور:

- `ProductionSeeder` (كل البيئات، يُعاد تشغيله بأمان): سوريا ومحافظاتها وأحياء دمشق، وحساب المالك من `OWNER_*`، والإعدادات الافتراضية، والصفحات الأربع.
  **لا توجد كلمة مرور افتراضية للمالك:** يُنشأ الحساب من `OWNER_NAME` و`OWNER_EMAIL` و`OWNER_PASSWORD` مرة واحدة (إن كانت فارغة يُتخطى مع تحذير).
  اختر كلمة مرور قوية، وبعد أول دخول غيّرها من «تغيير كلمة المرور» في اللوحة، ثم امسح `OWNER_PASSWORD` من `.env` على الخادم.
  إن ضاع الدخول: `php artisan owner:reset-password` (انظر «استعادة حساب المالك»).
- `DemoSeeder` (في `local` و`staging` فقط): تصنيفات وماركات ونحو 10 منتجات، وكوبون `WELCOME10`، ومستخدمون بكلمة المرور `password`:
  `customer@smartlife.test`، `trader@smartlife.test`، `pending-trader@smartlife.test`، `staff@smartlife.test`.
  هذه حسابات تجريبية بكلمة مرور معروفة: لا تشغّل `DemoSeeder` على خادم عام.

تحقق أن الخادم يعمل:

```bash
curl http://localhost:8000/up
curl http://localhost:8000/api/v1/__ping
# {"data":{"pong":true}}
```

## التشغيل عبر Docker

صورة واحدة (`Dockerfile`) بأهداف: `dev` للتطوير، و`prod` و`web` للإنتاج. فيها PHP 8.3-FPM مع `bcmath` و`intl` و`pdo_mysql`، وNginx، وMySQL 8.4، وعامل الطابور (`queue:work`) والمجدول (`schedule:work`).

### التطوير (`compose.yaml`)

```bash
cp .env.example .env
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
docker compose restart queue scheduler

curl http://localhost:8010/api/v1/__ping
docker compose exec app php artisan test
```

- الكود مربوط من المجلد مباشرة، و`vendor` في volume خاص بالحاوية (لذلك `composer install` يُشغّل داخلها).
- كل شيء في حاويات التطوير يعمل بالمستخدم `www-data` بنفس رقم مستخدمك على الجهاز (`UID`/`GID`، 1000 افتراضياً؛
  على Linux بغير 1000 شغّل `UID=$(id -u) GID=$(id -g) docker compose build`)، فلا تظهر ملفات يملكها root في `storage`.
- إن كانت عندك حاوية قديمة (قبل هذا التعديل) وظهر `Permission denied` على `storage/logs/laravel.log`، أعد البناء
  وصحّح الملكية مرة واحدة:
  `docker compose build && docker compose run --rm --user root app chown -R www-data:www-data storage bootstrap/cache vendor && docker compose up -d`
- الحاوية تأخذ `DB_HOST=mysql` بنفسها، فلا داعي لتعديل `.env` المستعمل مع Laragon.
- قاعدتا `smart_life` و`smartlife_test` تُنشآن تلقائياً أول مرة (`docker/mysql/init`)، ومستخدم root بلا كلمة مرور.
- المنافذ: الواجهة `8010` وMySQL `3310` من الجهاز، وتُغيّر بـ `APP_PORT` و`FORWARD_DB_PORT`.

### الإنتاج (`compose.prod.yaml` و`deploy.sh`)

على الخادم (Docker وgit فقط)، أول مرة:

```bash
git clone https://github.com/abd68777-prog/Electronic-e-commerce.git smartlife && cd smartlife
cp .env.example .env          # ثم اضبطه: انظر «متغيرات البيئة» (APP_KEY، DB_*، DB_ROOT_PASSWORD، MAIL_*، OWNER_*، ...)
./deploy.sh
docker compose -f compose.prod.yaml exec app php artisan db:seed --force   # أول مرة فقط: ProductionSeeder
```

`APP_KEY` تُولّد مرة واحدة: `docker compose -f compose.prod.yaml run --rm --no-deps app php artisan key:generate --show` وانسخ الناتج إلى `.env`.

بعدها كل نشر هو `./deploy.sh`. يتوقف عند أول خطأ (`set -euo pipefail`)، ويعمل بالترتيب:

1. `git pull --ff-only`.
2. بناء الصورتين. `composer install --no-dev --optimize-autoloader` يتم داخل الصورة، و`public/` تُنسخ إلى صورة Nginx.
3. `php artisan down --retry=15` على الحاوية العاملة (يُتخطى في أول نشر). الواجهة ترد 503 مع `Retry-After: 15`.
4. `php artisan migrate --force` في حاوية مؤقتة من الصورة الجديدة.
5. تشغيل الحاويات الجديدة. نقطة الدخول تشغّل `config:cache` و`route:cache` و`event:cache`.
6. `php artisan queue:restart` ثم `php artisan up`.

- `storage/app` (الإيصالات، صور السجل التجاري، النسخ الاحتياطية) و`storage/logs` وبيانات MySQL في volumes دائمة.
- الصور العامة على Cloudinary (`MEDIA_DRIVER=cloudinary`)، فلا حاجة لـ `storage:link`.
- `DemoSeeder` لا يعمل في production.
- الحاويات `queue` و`scheduler` تقوم مقام supervisor وcron، وتعيد Docker تشغيلها تلقائياً (`restart: unless-stopped`).

### النسخ الاحتياطي والاسترجاع

كل يوم 03:00 بتوقيت دمشق: dump القاعدة و`storage/app` في zip على `BACKUP_DISK` (يُحفظ 14 يوماً). يدوياً:

```bash
docker compose -f compose.prod.yaml exec app php artisan backup:run
docker compose -f compose.prod.yaml exec app php artisan backup:list
```

**النسخة على نفس الخادم لا تحمي من ضياع الخادم.** انسخ مجلد `storage/app/private/smartlife-backups` (volume `storage-app`) دورياً لمكان آخر،
أو أضف قرصاً خارجياً: `BACKUP_DISK=local,s3` (يحتاج الحزمة `league/flysystem-aws-s3-v3` ومتغيرات `AWS_*`).

الاسترجاع (يمسح القاعدة الحالية؛ جرّبه أولاً على قاعدة أخرى):

```bash
# داخل حاوية app، من zip منسوخ إلى /tmp/backup.zip
cd /tmp && unzip -o backup.zip
mariadb --skip-ssl-verify-server-cert -h mysql -u"$DB_USERNAME" -p"$DB_PASSWORD" "$DB_DATABASE" < db-dumps/mysql-*.sql
# ملفات storage/app في المسار var/www/html/storage/app داخل الـ zip: انسخها إلى /var/www/html/storage/app
```

### استعادة حساب المالك

إن نسي المالك كلمة المرور ولا يصله البريد:

```bash
docker compose -f compose.prod.yaml exec app php artisan owner:reset-password
```

يطبع كلمة مرور عشوائية مرة واحدة، ويغلق كل الجلسات، ويُسجَّل في التدقيق. غيّرها بعد الدخول من «تغيير كلمة المرور» في اللوحة.
إن كان هناك أكثر من مالك، أضف بريد المالك المطلوب: `owner:reset-password name@example.com`.

### إضافة مالك آخر

من الخادم فقط، لا من اللوحة. للمالك الجديد كل الصلاحيات، ولا يمكن إيقافه من اللوحة:

```bash
docker compose -f compose.prod.yaml exec app php artisan owner:create name@example.com --name="الاسم"
```

يطبع كلمة مرور عشوائية مرة واحدة، ويُسجَّل في التدقيق. يرفض بريداً يستعمله أي حساب آخر (زبون أو تاجر أو موظف).

### الإنتاج بلا Docker

على خادم PHP عادي (PHP-FPM وNginx إلى `public/`)، النشر هو الخطوات نفسها بأوامر مباشرة:

```bash
git pull --ff-only
composer install --no-dev --optimize-autoloader --no-interaction
php artisan down --retry=15
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan event:cache
php artisan storage:link      # مرة واحدة، فقط إن كان MEDIA_DRIVER=local
php artisan queue:restart
php artisan up
```

عامل الطابور عبر supervisor (`/etc/supervisor/conf.d/smartlife-worker.conf`):

```ini
[program:smartlife-worker]
command=php /var/www/smartlife/artisan queue:work --tries=3 --sleep=3 --max-time=3600
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=/var/www/smartlife/storage/logs/worker.log
```

والجدولة عبر cron للمستخدم `www-data` (`crontab -u www-data -e`):

```cron
* * * * * cd /var/www/smartlife && php artisan schedule:run >> /dev/null 2>&1
```

المهام المجدولة (`routes/console.php`، بتوقيت دمشق): نسخة احتياطية 03:00 وتنظيفها 03:30، وسعر الصرف 10:00 و14:00 و18:00، وحذف التنبيهات الأقدم من 90 يوماً 04:00، والمهام الفاشلة الأقدم من أسبوع أسبوعياً، والرموز المنتهية يومياً.

## متغيرات البيئة

| المتغير | الاستعمال |
|---|---|
| `APP_NAME`, `APP_ENV`, `APP_DEBUG`, `APP_URL` | المعتادة. في الإنتاج: `APP_ENV=production` و`APP_DEBUG=false` (يضبطها `compose.prod.yaml`) |
| `APP_KEY` | مفتاح التشفير، يُولّد مرة بـ `key:generate` ولا يتغير بعدها |
| `APP_LOCALE=ar`, `APP_FALLBACK_LOCALE=en` | لغة الاستجابات الافتراضية ولغة الرجوع |
| `APP_TIMEZONE=UTC` | كل الأوقات في القاعدة UTC، والتواريخ التي يدخلها المستخدم بتوقيت دمشق |
| `LOG_CHANNEL`, `LOG_LEVEL` | السجلات (`storage/logs`) |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | MySQL 8. في Docker الإنتاج `DB_USERNAME` غير root (ينشئه MySQL أول تشغيل) |
| `DB_ROOT_PASSWORD` | كلمة مرور root لحاوية MySQL في `compose.prod.yaml` |
| `SESSION_DRIVER`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database` | الجلسات والتخزين المؤقت والطابور في القاعدة (لا حاجة لـ Redis) |
| `STORE_URL`, `ADMIN_URL` | رابطا المتجر واللوحة: روابط البريد، وCORS (يُؤخذ منهما الأصل فقط). اللوحة جزء من تطبيق المتجر تحت `/admin`: في الإنتاج `STORE_URL=https://{site}` و`ADMIN_URL=https://{site}/admin` |
| `CORS_ALLOWED_ORIGINS` | أصول إضافية لـ CORS، مفصولة بفواصل |
| `TRUSTED_PROXIES` | البروكسيات الموثوقة لـ `X-Forwarded-For` (عناوين أو `*`)، فارغ في التطوير |
| `SANCTUM_EXPIRATION` | عمر رمز دخول المتجر بالدقائق (43200 = 30 يوماً) |
| `ADMIN_TOKEN_DAYS` | عمر رمز دخول اللوحة بالأيام (7) |
| `STORE_REVALIDATE_URL`, `REVALIDATE_SECRET` | إبلاغ المتجر بإبطال صفحاته (`x-revalidate` في العقد). فارغ: لا يُرسل شيء. في Docker يضع `compose.yaml` الرابط `http://host.docker.internal:3000/api/revalidate` (غيّره بـ `DOCKER_STORE_REVALIDATE_URL`، وفارغاً لا يُرسل شيء)، والسر من `.env` |
| `MAIL_MAILER`, `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | البريد عبر Brevo: `smtp` على `smtp-relay.brevo.com:587` (STARTTLS). `log` في التطوير |
| `MAIL_RENDER_URL`, `MAIL_RENDER_SECRET` | الواجهة التي تبني HTML الرسائل (`x-email-render` في العقد) والسر المشترك |
| `MEDIA_DRIVER` | الصور العامة: `local` أو `cloudinary` |
| `CLOUDINARY_URL`, `CLOUDINARY_FOLDER` | حساب Cloudinary (`cloudinary://KEY:SECRET@CLOUD`، سرّي) ومجلد الصور |
| `SPTODAY_API_KEY` | مفتاح SP Today لسعر الدولار (سرّي). فارغ: لا يُجلب السعر |
| `OWNER_NAME`, `OWNER_EMAIL`, `OWNER_PASSWORD` | حساب المالك الذي ينشئه `ProductionSeeder` مرة واحدة |
| `BACKUP_DISK`, `BACKUP_NAME`, `BACKUP_ARCHIVE_PASSWORD` | النسخ الاحتياطي اليومي (القاعدة و`storage/app`، 14 يوماً): القرص أو عدة أقراص بفواصل، والاسم، وكلمة مرور الأرشيف |
| `DB_DUMP_OPTIONS` | خيار إضافي لـ mysqldump في النسخ. يضبطه compose على `--skip-ssl-verify-server-cert`؛ فارغ مع Laragon |
| `APP_PORT`, `FORWARD_DB_PORT` | منفذا Docker (8010 و3310 في التطوير، 80 في الإنتاج) |
| `APP_ENV_FILE` | ملف البيئة لـ `compose.prod.yaml` (`.env` افتراضياً) |
| `RUN_MIGRATIONS` | ترحيل تلقائي عند تشغيل حاوية الإنتاج (`true` افتراضياً، و`deploy.sh` يجعله `false` ويرحّل بنفسه) |

ملاحظة: وصف T30 يسمي `STOREFRONT_URL` و`STOREFRONT_REVALIDATE_URL`؛ الأسماء الفعلية `STORE_URL` و`STORE_REVALIDATE_URL`.

## الاختبارات

```bash
php artisan test                      # كل الاختبارات (Unit وFeature وFullText)
php artisan test --parallel           # على عدة عمليات، لكل منها قاعدة smartlife_test_N تُنشأ تلقائياً
php artisan test --compact tests/Feature/RouteListTest.php
```

تعمل الاختبارات على قاعدة MySQL منفصلة `smartlife_test` (مضبوطة في `phpunit.xml`) لأن البحث يعتمد على فهارس FULLTEXT التي لا يدعمها SQLite.
اختبارات `tests/FullText` تحتاج صفوفاً مثبّتة (InnoDB لا يفهرس داخل المعاملة)، فتفرّغ الجداول بدل التراجع.

اختبارات القبول (T30):

- `RouteListTest`: المسارات تحت `/api/v1` تطابق القائمة المعتمدة بالضبط.
- `PermissionMatrixTest`: كل مسار لوحة مع بلا رمز، ورمز متجر، وموظف، ومالك.
- `FullText/WholesaleLeakTest`: سعر الجملة لا يظهر إلا للتاجر المقبول.
- `AcceptanceScenariosTest`: السيناريوهات الستة من البداية للنهاية.

التغطية تحتاج pcov، وهو موجود في صورة Docker للتطوير:

```bash
docker compose exec app php artisan test --parallel --coverage --min=80
```

قبل الرفع شغّل التنسيق:

```bash
vendor/bin/pint
```

## أعراف الواجهة البرمجية

عقد الواجهة الكامل في [`docs/openapi.yaml`](docs/openapi.yaml) (OpenAPI 3.0)، وهو المرجع لكل المسارات وأشكال الطلب والاستجابة.
أي تعديل يفرضه التنفيذ يُكتب في العقد نفسه مع الكود في الـ commit ذاته. ما يلي ملخص الأعراف العامة.

### المسارات

| الجزء | البادئة | الملف |
|---|---|---|
| المتجر | `/api/v1` | `routes/api.php` |
| اللوحة | `/api/v1/admin` | `routes/admin.php` (أسماء المسارات `admin.*`) |

### شكل الاستجابة

```jsonc
// عنصر واحد
{ "data": { ... } }

// قائمة
{ "data": [ ... ], "meta": { "page": 1, "per_page": 24, "total": 134 } }
```

`per_page` افتراضياً 24 في المتجر و25 في اللوحة، وحده الأقصى 48 في المتجر و25 في اللوحة.

### الأخطاء

كل خطأ بالشكل نفسه، والرسالة مترجمة حسب لغة الطلب:

```json
{
  "code": "VALIDATION_FAILED",
  "message": "بعض الحقول غير صحيحة",
  "details": { "email": ["الحقل البريد الإلكتروني مطلوب."] }
}
```

| الرمز | HTTP | متى |
|---|---|---|
| `VALIDATION_FAILED` | 422 | بيانات غير صالحة؛ `details` فيها أخطاء كل حقل |
| `UNAUTHENTICATED` | 401 | لا يوجد رمز وصول صالح |
| `FORBIDDEN` | 403 | لا صلاحية |
| `NOT_FOUND` | 404 | مسار أو عنصر غير موجود |
| `TOO_MANY_REQUESTS` | 429 | تجاوز حد الطلبات؛ `details.retry_after` بالثواني |
| `ACCOUNT_BLOCKED` | 403 | الحساب محظور (وتُلغى رموزه) |
| `TRADER_PENDING` | — | حساب التاجر قيد المراجعة |
| `LOGIN_THROTTLED` | 429 | 5 محاولات دخول فاشلة للبريد نفسه؛ يُمنع 15 دقيقة، و`details.retry_after` بالثواني |
| `ITEM_UNAVAILABLE` | — | منتج لم يعد متوفراً |
| `PRICE_CHANGED` | — | تغيّرت الأسعار منذ عرض الطلب |
| `COUPON_INVALID` | — | كوبون غير صالح |
| `GOVERNORATE_DISABLED` | — | التوصيل غير متاح للمحافظة |
| `PAYMENT_METHOD_DISABLED` | — | طريقة الدفع غير متاحة |
| `RECEIPT_REQUIRED` | — | يجب رفع وصل الدفع |
| `STATE_CONFLICT` | 409 | الإجراء غير مسموح في حالة الطلب الحالية |
| `PRODUCT_UNAVAILABLE` | 404 | المنتج مخفي أو غير قابل للنشر؛ `details.category` |
| `IN_USE` | 409 | لا يُحذف عنصر مستعمل |
| `CONFIRMATION_REQUIRED` | 409 | التغيير يحتاج `confirm=true` |
| `METHOD_NOT_ALLOWED` | 405 | طريقة HTTP غير مسموحة للمسار |
| `BAD_REQUEST` | 4xx | أخطاء HTTP الأخرى |
| `SERVER_ERROR` | 500 | خطأ غير متوقع (بلا تفاصيل داخلية) |

الرموز التي حالتها «—» تحدد المهمة التي تستعملها رمز HTTP الخاص بها. النصوص في `lang/ar/errors.php` و`lang/en/errors.php`.

في الكود ارمِ الخطأ هكذا:

```php
throw ApiException::make('COUPON_INVALID', 422, ['coupon' => $code]);
```

### اللغة

يرسل العميل `Accept-Language: ar` أو `en`، وأي قيمة أخرى أو غيابها يعني العربية. في Resources المتجر يُرجع حقل `name` بلغة الطلب (مع الرجوع للعربية)، وفي Resources اللوحة يُرجع `name_ar` و`name_en` معاً.

### المبالغ

- الأعمدة `decimal(10,2)`، والحساب بـ bcmath على نصوص، **بلا float أبداً**.
- تُرجع المبالغ نصاً بخانتين: `"1000.00"`.
- تقريب الأسعار عبر `App\Support\Money::round()`: ما يُقرّب إلى 20 فما فوق (من 19.50) لأقرب عدد صحيح، وما دونه لأقرب ربع، والنصف للأعلى (19.87 ← 20.00، 2.85 ← 2.75).
- أي قرار سعر (مفرق أو جملة، حد القطع، تسعير السلة) في `App\Services\PricingService` فقط.

### قواعد أخرى

- كل قاعدة عمل في Service واحدة داخل `app/Services`، لا في المتحكمات.
- FormRequest لكل مسار كتابة، و API Resource لكل استجابة (`Resources/Store/*` و `Resources/Admin/*`).
- الحالات `varchar` مع PHP Enums في `app/Enums`، لا enum في MySQL. لا softDeletes.
- **سعر الجملة لا يُرسل إلا لتاجر مقبول**، وأي استجابة جديدة فيها سعر تُختبر لذلك.

## هيكل المجلدات

```
app/
├── Enums/                      حالات وأنواع (UserType, OrderStatus, ...)
├── Exceptions/ApiException.php الخطأ الموحد
├── Http/
│   ├── Middleware/SetLocale.php
│   └── Resources/Concerns/     PaginatesResponse, LocalizedName
├── Models/Concerns/            Translatable
└── Support/                    Money, PerPage
bootstrap/app.php               المسارات وتحويل الاستثناءات
docs/openapi.yaml               عقد الواجهة البرمجية
docker/                         إعدادات PHP وNginx وMySQL للحاويات (Dockerfile وcompose*.yaml في الجذر)
deploy.sh                       سكربت النشر على Docker
modules/locations/              وحدة المناطق (دول، محافظات، أحياء) كحزمة Composer محلية
lang/{ar,en}/                   errors.php وملفات Laravel
routes/api.php                  مسارات المتجر
routes/admin.php                مسارات اللوحة
tests/                          اختبارات Pest
```

## سير العمل

المهام مرتبة في Notion في صفحة **«Smart Life — مهام الباك اند (Laravel API)»**، 30 مهمة (T01–T30) على سبع مراحل، كلها منجزة. لكل مهمة وصف ومعايير قبول واعتماديات.

1. خذ أول مهمة حالتها «انتظار» وكل اعتمادياتها «تم الانجاز».
2. غيّر حالتها إلى «قيد الانجاز».
3. نفّذ واكتب اختبارات Pest لمعايير القبول، وتأكد أن `php artisan test` يمر.
4. غيّر الحالة إلى «تم الانجاز»، واكتب ما خالف الوصف في `x-implementation-notes` داخل [`docs/openapi.yaml`](docs/openapi.yaml) لا في Notion.

ملخص القواعد الثابتة للمساعدين الآليين في `CLAUDE.md`، ومُثبّت في المشروع [Laravel Boost](https://laravel.com/docs/boost) (خادم MCP في `.mcp.json`).
