# المتطلب السادس: المراقبة والقابلية للملاحظة (Monitoring & Observability)

الهدف من الشريحة 3: **نعرف ما يحدث داخل النظام، والعطل قبل أن يخبرنا به المستخدم.**

## لماذا اخترنا Prometheus + Grafana؟

الملف يعرض أدوات several، لكنه في الشريحة 5 يذكر صراحةً **Prometheus** للجمع و**Grafana** للوحات، وهما الأفضل هنا لأننا نحتاج مقاييس من أربع مصادر مختلفة (ثلاث نسخ تطبيق + خدمة المخزون + الطابور + العمّال) في لوحة واحدة وتنبيهات تعمل قبل شكوى المستخدم.

| الأداة في الملف | القرار | السبب |
|---|---|---|
| **Prometheus** | ✅ مختارة للجمع والتخزين | يسحب (pull) من نقاط `/metrics` بصيغة قياسية، ويحفظ السلاسل الزمنية محلياً، ويقيّم قواعد التنبيه بنفسه. |
| **Grafana** | ✅ مختارة للوحات | يعرض المقاييس وربطها بالمتطلبات الخمسة السابقة، مع توفير لوحة مُهيّأة تلقائياً (provisioning) لا تحتاج إعداداً يدوياً. |
| **Alertmanager** | ✅ مكمّل للتنبيهات | يجمع التنبيهات، يمنع التكرار، ويرسلها إلى webhook محلي نراه في السجلات أثناء العرض. |
| Logs / JSON | ✅ مكمّل للسبب | اللوحة تقول «أين»، والتنبيه يقول «ماذا»، والسجل يقول «لماذا» (الشريحة 4). |

لم نضف أي حزمة Composer أو npm جديدة: عدّادات التطبيق مخزّنة في Redis، ونقطة `/metrics` لخدمة المخزون مكتوبة بـ `http` المدمج في Node.

---

## 1) المقاييس (الشريحة 5: كل لوحة تجيب عن سؤال)

| المقياس | المصدر | السؤال الذي يجيب عنه | ربطه بمتطلب سابق |
|---|---|---|---|
| `http_requests_total{instance,status}` | Redis، تكتبه كل نسخة عبر `RequestId` middleware | هل التوزيع متوازن؟ وكم نسبة الأخطاء؟ | R5 (load distribution) |
| `http_request_duration_seconds_bucket` (histogram) | Redis، نفس المصدر | ما الـ p95؟ | R3 (الأداء) |
| `rabbitmq_queue_messages_ready` / `..._unacknowledged` | RabbitMQ Management API عبر `MetricsCollector` | هل العمّال يواكبون الطابور؟ | R4 (الطوابير) |
| `queue_workers_active` | نبضات Redis من `r6:worker-heartbeat` | هل العمّال ما زالوا أحياء؟ | R4 |
| `inventory_grpc_calls_total{method,outcome}` و`inventory_grpc_duration_seconds` | خدمة المخزون على `inventory:9464` | هل خدمة المخزون تستجيب وبأي نتيجة؟ | R2 |

> **ملاحظة تقنية مهمة:** برنامج `vladimir-yuldashev/laravel-queue-rabbitmq` يقرأ الطابور بـ `basic_get` لا بـ `basic_consume`، لذلك RabbitMQ يُظهر دائماً `consumers = 0` حتى والعمّال يعملون. لهذا أضفنا نبضة حقيقية (`queue_workers_active`) بدل الاعتماد على رقم مضلّل.

نقطة التطبيق: `http://localhost:8080/metrics` (عبر nginx). نقطة المخزون: `inventory:9464/metrics` داخل الشبكة. Prometheus يسحب الاثنتين كل 5 ثوان.

## 2) اللوحة (Grafana)

العنوان: **R6 — Monitoring & Observability**، UID: `r6-overview`، مُهيّأة تلقائياً من `monitoring/grafana/`.

الوصول: `http://localhost:3000` (anonymous/admin، وكلمة المرور `admin` للحساب الإداري).

| اللوحة | تجيب عن |
|---|---|
| Requests per replica | هل توزيع الحمل متوازن على النسخ الثلاث؟ |
| p95 latency | هل زمن الاستجابة ضمن الحد بعد التحسينات؟ |
| Server error ratio (5xx) | هل المستخدم يرى أخطاء الآن؟ |
| Orders queue + active workers | هل الطابور ينمو وهل هناك من يفرّغه؟ |
| Inventory gRPC calls | هل خدمة المخزون تعمل؟ |
| Firing alerts | ما الذي يستوجب التدخل لحظياً؟ |

## 3) التنبيهات (الشريحة 6: حد ليس منخفضاً ولا مرتفعاً جداً)

القواعد في `monitoring/prometheus/alerts.yml`، وتُرسل عبر Alertmanager إلى `alert-sink` فتظهر كسطر JSON في `docker compose logs alert-sink`.

| التنبيه | الشرط | المدة | لماذا هذا الحد؟ |
|---|---|---|---|
| `AppServerErrorRateHigh` | نسبة 5xx > 5% | 5 دقائق | دقيقة واحدة قد تكون ومضة، و٥ دقائق تعني أن المستخدم يرى أخطاء فعلاً. |
| `OrderQueueBacklog` | `messages_ready > 100` | 5 دقائق | دفعة عادية قد تصل إلى ١٠٠، لكن استمرارها خمس دقائق يعني أن العمّال لا يلحقون. |
| `NoActiveWorkers` | `queue_workers_active < 1` | دقيقتان | انخفاض لحظي أثناء إعادة تشغيل حاوية طبيعي؛ دقيقتان تعني توقفاً حقيقياً. |
| `InventoryDown` | `up{job="inventory"} == 0` | دقيقة | فشل سحب واحد ضجيج، ودقيقة كاملة تعني أن الخدمة غير متاحة. |

مثال مخرَج فعلي أثناء العرض:

```json
{"timestamp": "2026-12-01T08:34:15.217083+00:00", "status": "firing", "alert": "InventoryDown", "service": "inventory", "summary": "The inventory service cannot be scraped"}
```

## 4) السجلات المنظمة وحقول ثابتة (الشريحة 7)

كل سطر JSON صالح، وله نفس الحقول في التطبيق والعمّال وخدمة المخزون:

```json
{
  "message": "api request",
  "context": {"method": "GET", "path": "api/v1/products/2", "status": 200},
  "level": 200,
  "level_name": "INFO",
  "channel": "local",
  "datetime": "...",
  "extra": {"service": "app", "instance": "...", "request_id": "demo-r6-trace-inv-02"}
}
```

- `service`: `app` / `worker` / `inventory`.
- `instance`: اسم الحاوية التي أنتجت السطر (يربطه بـ `X-Served-By` في R5).
- `request_id`: المعرّف نفسه الذي وصل في ترويسة `X-Request-Id` أو أُنشئ إن لم يُرسل.
مُطبَّق في `app/Logging/ObservabilityProcessor.php` (Monolog 3 `ProcessorInterface`) و`services/inventory/src/logger.js`.

**منع تسريب الأسرار (الشريحة 9):** المعالج يحذف أي حقل يحمل اسماً مثل `password` / `token` / `authorization` / `secret`، ويستبدل قيم الأسرار المعروفة من `.env` (مثل `MAIL_PASSWORD` و`JWT_SECRET` واسم مستخدم SMTP) بـ `[REDACTED]` داخل الرسالة والـ context، بما في ذلك رسائل `Throwable`. مثال حقيقي بعد الإصلاح:

```json
"message":"Failed to authenticate on SMTP server with username \"[REDACTED]\" ..."
```

## 5) معرّف واحد للرحلة كلها (الشريحة 8 و10)

1. `RequestId` middleware يستقبل `X-Request-Id` (أو ينشئ UUID)، يضعه في `Context`، ويرده في الترويسة.
2. `GrpcInventoryService` يرسل نفس القيمة في metadata باسم `x-request-id`، وخدمة المخزون تقرأها وتكتبها في سجلها.
3. مستمعا الطلبات (`DispatchOrderPlacedEmail` / `DispatchOrderStatusEmail`) يمرّران القيمة داخل `SendOrderEmailJob`، فيستعيدها العامل من `Context` عند التنفيذ وعند الفشل.

نتيجة البحث بمعرّف واحد تظهر ثلاث خدمات:

```bash
REQ=demo-r6-trace-inv-02
docker compose logs | grep -i "$REQ"
```

## 6) سيناريو العرض (الشريحة 10)

> افتح اللوحة أولاً، ثم اعمل الحمل، ثم أوقف خدمة، ثم ابحث بمعرّف واحد.

### أ) شغّل كل شيء

```bash
docker compose up -d --build
```

العناوين: اللوحة `http://localhost:3000`، Prometheus `http://localhost:9090`، Alertmanager `http://localhost:9093`، المقاييس `http://localhost:8080/metrics`.

### ب) حمل مع اللوحة مفتوحة

```bash
docker compose --profile perf run --rm -e LABEL=r6 -e RUN=1 k6 run /perf/k6/baseline.js
```

سترتفع `Requests per replica` على النسخ الثلاث ويتحرك p95، وتبقى نسبة 5xx منخفضة.

### ج) أوقف خدمة حتى ينطلق التنبيه

```bash
docker compose stop inventory
# انتظر ~70 ثانية حتى يصبح InventoryDown في حالة firing، ثم ~30 ثانية حتى يصل webhook
curl -s http://localhost:9090/api/v1/alerts | python3 -m json.tool | grep alertname
docker compose logs alert-sink
```

ثم أعدها: `docker compose start inventory`. يمكن تكرار العرض مع `docker compose stop worker` لإطلاق `NoActiveWorkers` بعد دقيقتين.

### د) ابحث بمعرّف طلب واحد

```bash
REQ=demo-r6-trace-001
curl -s -o /dev/null -H "X-Request-Id: $REQ" http://localhost:8080/api/v1/categories
docker compose logs app | grep -i "$REQ"
```

ولإظهار الرحلة الكاملة (تطبيق + مخزون + عامل) أنشئ طلباً يحجز مخزوناً ويُرسل بريداً:

```bash
TOKEN=$(docker compose exec -T app php artisan tinker --execute="echo auth('api')->tokenById(2);" | head -1)
REQ=demo-r6-full-trace
curl -s -X POST http://localhost:8080/api/v1/orders \
  -H "Authorization: Bearer $TOKEN" -H "X-Request-Id: $REQ" \
  -H 'Content-Type: application/json' -d '{"items":[{"product_id":2,"quantity":1}]}'
sleep 5
docker compose logs | grep -i "$REQ"
```

المتوقع: سطر من `app`، وسطر `GetStock` من `inventory`، وسطر من `worker` — وكلها تحمل نفس `request_id`، مع `[REDACTED]` بدل أي سر.

---

## 7) الاختبارات

```bash
docker compose exec -T app php artisan test
```

النتيجة: **65 passed، 533 assertions**. منها 7 اختبارات جديدة لهذا المتطلب:

- `tests/Feature/Monitoring/MetricsEndpointTest.php` — صيغة Prometheus وعدم احتساب السحبة نفسها.
- `tests/Unit/Logging/ObservabilityProcessor.php` — الحقول الثابتة، إخفاء الحقول الحساسة، وتنظيف رسالة `Throwable`.
- `tests/Feature/Monitoring/RequestIdPropagationTest.php` — وصول المعرّف إلى وظائف البريد عند الإنشاء وتغيير الحالة.

## 8) الملفات المضافة/المعدّلة

| المسار | الغرض |
|---|---|
| `docker-compose.yml` | خدمات Prometheus وAlertmanager وalert-sink وGrafana + متغيرات السجل JSON + نبضة العمّال. |
| `monitoring/prometheus/prometheus.yml`, `alerts.yml` | أهداف السحب وقواعد التنبيه الأربع. |
| `monitoring/alertmanager/alertmanager.yml`, `monitoring/alert-sink/sink.py` | التوجيه ومستقبل webhook محلي يطبع سطر JSON. |
| `monitoring/grafana/datasources/prometheus.yml`, `dashboards/*` | مصدر البيانات واللوحة المُهيّأة. |
| `Modules/Shared/Metrics/MetricsCollector.php`, `Modules/Shared/Http/Controllers/MetricsController.php`, `routes/web.php` | نقطة `/metrics` للتطبيق. |
| `Modules/Shared/Http/Middleware/RequestId.php` | قياس كل طلب وتسجيله بمعرّف ثابت. |
| `Modules/Shared/Console/WorkerHeartbeatCommand.php`, `Modules/Shared/Providers/SharedServiceProvider.php` | نبضة حقيقية للعمّال. |
| `app/Logging/ObservabilityProcessor.php`, `config/logging.php` | سجلات JSON بحقول ثابتة وإخفاء الأسرار. |
| `Modules/Notifications/Jobs/SendOrderEmailJob.php` والمستمعان | نقل المعرّف إلى العامل. |
| `services/inventory/src/metrics.js`, `server.js`, `logger.js`, `Dockerfile` | مقاييس وسجلات JSON لخدمة المخزون. |
| `phpunit.xml` | إسكات السجلات أثناء الاختبارات. |
