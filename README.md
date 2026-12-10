# Smart Life — Backend API

الواجهة البرمجية (REST API) لمتجر Smart Life الإلكتروني، مبنية بـ Laravel. تخدم واجهتين:

- **المتجر** (Next.js): الكتالوج، السلة، الطلبات، وحساب الزبون والتاجر.
- **لوحة الإدارة**: المنتجات، الطلبات، الزبائن والتجار، المحتوى والإعدادات.

يبيع المتجر بالمفرق للزبائن وبالجملة للتجار المقبولين فقط، مع الدفع عند الاستلام أو عبر شام كاش (برفع وصل).

> **حالة المشروع:** مرحلة التأسيس. أُنجزت تهيئة المشروع وأعراف الواجهة (T01)، وكل الجداول والنماذج (T02)، ووحدة المناطق (T03). المصادقة لم تُبنَ بعد.

## التقنيات

| | |
|---|---|
| اللغة | PHP 8.3 (يدعم 8.4) |
| الإطار | Laravel 13 |
| قاعدة البيانات | MySQL 8 (`utf8mb4_unicode_ci`) |
| المصادقة | Laravel Sanctum (رموز وصول) |
| الاختبارات | Pest 4 |
| تنسيق الكود | Laravel Pint |

إضافات PHP المطلوبة: `bcmath`، `intl`، `pdo_mysql`.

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
php artisan migrate
php artisan db:seed            # المناطق، المالك، الإعدادات، الصفحات (+ بيانات تجريبية في local/staging)
php artisan serve
```

البذور:

- `ProductionSeeder` (كل البيئات، يُعاد تشغيله بأمان): سوريا ومحافظاتها وأحياء دمشق، وحساب المالك من `OWNER_*`، والإعدادات الافتراضية، والصفحات الأربع.
- `DemoSeeder` (في `local` و`staging` فقط): تصنيفات وماركات ونحو 10 منتجات، وكوبون `WELCOME10`، ومستخدمون بكلمة المرور `password`:
  `customer@smartlife.test`، `trader@smartlife.test`، `pending-trader@smartlife.test`، `staff@smartlife.test`.

تحقق أن الخادم يعمل:

```bash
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

### الإنتاج (`compose.prod.yaml`)

على الخادم، بعد ضبط `.env` (`APP_KEY`، `DB_DATABASE`، `DB_USERNAME` غير root، `DB_PASSWORD`، `DB_ROOT_PASSWORD`، `MAIL_*`، `OWNER_*`):

```bash
docker compose -f compose.prod.yaml up -d --build
docker compose -f compose.prod.yaml exec app php artisan db:seed --force   # أول مرة فقط: ProductionSeeder
```

- الحاوية تخزّن الإعدادات والمسارات مؤقتاً (`config:cache`، `route:cache`) وتشغّل الترحيلات عند كل تشغيل. لإيقاف الترحيل التلقائي: `RUN_MIGRATIONS=false`.
- `storage/app` و`storage/logs` وبيانات MySQL في volumes دائمة.
- `DemoSeeder` لا يعمل في production.

## متغيرات البيئة

إلى جانب متغيرات Laravel المعتادة:

| المتغير | الاستعمال |
|---|---|
| `APP_LOCALE=ar` | اللغة الافتراضية للاستجابات |
| `APP_FALLBACK_LOCALE=en` | لغة الرجوع للنصوص غير المترجمة |
| `APP_TIMEZONE=UTC` | كل الأوقات في القاعدة بتوقيت UTC |
| `QUEUE_CONNECTION=database` | طابور البريد والمهام |
| `CACHE_STORE=database` | التخزين المؤقت |
| `STORE_URL`, `ADMIN_URL` | روابط واجهتي المتجر واللوحة |
| `STORE_REVALIDATE_URL`, `REVALIDATE_SECRET` | إبلاغ المتجر بإبطال صفحاته المخزّنة |
| `BACKUP_DISK` | قرص النسخ الاحتياطي |
| `OWNER_NAME`, `OWNER_EMAIL`, `OWNER_PASSWORD` | حساب المالك الذي تنشئه البذور |
| `MAIL_*` | البريد عبر Brevo (`smtp-relay.brevo.com`) |

## الاختبارات

```bash
php artisan test
```

تعمل الاختبارات على قاعدة MySQL منفصلة `smartlife_test` (مضبوطة في `phpunit.xml`) لأن البحث يعتمد على فهارس FULLTEXT التي لا يدعمها SQLite.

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
modules/locations/              وحدة المناطق (دول، محافظات، أحياء) كحزمة Composer محلية
lang/{ar,en}/                   errors.php وملفات Laravel
routes/api.php                  مسارات المتجر
routes/admin.php                مسارات اللوحة
tests/                          اختبارات Pest
```

## سير العمل

المهام مرتبة في Notion في صفحة **«Smart Life — مهام الباك اند (Laravel API)»**، 30 مهمة (T01–T30) على سبع مراحل. لكل مهمة وصف ومعايير قبول واعتماديات.

1. خذ أول مهمة حالتها «انتظار» وكل اعتمادياتها «تم الانجاز».
2. غيّر حالتها إلى «قيد الانجاز».
3. نفّذ واكتب اختبارات Pest لمعايير القبول، وتأكد أن `php artisan test` يمر.
4. غيّر الحالة إلى «تم الانجاز»، واكتب ما خالف الوصف في `x-implementation-notes` داخل [`docs/openapi.yaml`](docs/openapi.yaml) لا في Notion.

ملخص القواعد الثابتة للمساعدين الآليين في `CLAUDE.md`، ومُثبّت في المشروع [Laravel Boost](https://laravel.com/docs/boost) (خادم MCP في `.mcp.json`).
