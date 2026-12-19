# maatify/php-verification

مكتبة PHP مستقلة لإصدار رموز التحقق (OTP/Tokens) والتحقق منها بنموذج actors عام `(actor_type, actor_id)`.

**الحالة:** بناء مرحلي. P0 (التأسيس) مقبولة كأساس؛ P1 (العقد العام) مقبولة ومدموجة؛ P2 (المخطط والمستودعات الداخلية) مقبولة ومدموجة؛ P3 (المحرك الأساسي بوضع `ImmediateConsume` في `CoreVerificationService`) مقبولة ومدموجة؛ P4 (الإبطال `invalidateAllFor` والمحو `eraseActor` والتنضيف `PurgeExpiredCodes` وملكية المعاملات) مقبولة ومدموجة؛ P5 (`TransactionalConsume` و`finalizeConsumption` و`releaseConsumption`) مقبولة ومدموجة؛ P6 (الكاش الاختياري: `inspect(Cached)` وadapter الذاكرة ومجموعة مطابقة الـ CAS وadapters Redis المرجعية في الاختبارات) قيد المراجعة. **لا إصدار ولا نشر**، والعقد غير مدعوم ولا يُعتمد عليه قبل أول إصدار.

## Development

- **Governance:** [`AGENTS.md`](https://github.com/Maatify-ltd/php-verification/blob/main/AGENTS.md)، [Standards Manifest](https://github.com/Maatify-ltd/php-verification/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md)، [Decision Index](https://github.com/Maatify-ltd/php-verification/blob/main/docs/decisions/DECISIONS_INDEX.md).
- **التصميم وخطة البناء:** [`docs/design.md`](docs/design.md) و[`docs/build-plan.md`](docs/build-plan.md).
- **الأوامر المحلية** (من نسخة Git كاملة؛ لا تُلتزم `composer.lock`):

| الأمر | ما يتحقق منه | في CI |
|---|---|---|
| `php scripts/verify-php-floor.php` | حدّ أمان بيئة PHP قبل Composer | كل job |
| `composer validate --strict` | سلامة `composer.json` | quality / tests |
| `composer check:static` | حدود قيد PHP، syntax، المسافات، PHPStan max، تنسيق PER-CS | quality |
| `composer analyse` | PHPStan max على الشجرة المحلولة | tests |
| `composer test:unit` | اختبارات Unit (بما فيها تبنّي المعايير وسجلات القرارات) | tests |
| `composer test:integration` | MariaDB 11.4 حقيقي عبر Docker Compose (تأهيل البيئة: InnoDB وCHECK وcollation ثنائي وSKIP LOCKED)، مرتين مع فحص عدم بقاء مخلفات | tests |
| `composer verify:consumer` | Consumer Verification Harness من حالتين نظيفتين: تثبيت الحزمة كاعتمادية، autoload الإنتاج، حدّ قاعدة البيانات، وتحميل العقد العام واستهلاكه وتنفيذ نقاط توسعته من خارج الحزمة، وتطبيق المخطط، وسير عمل واقعي عبر `CoreVerificationService` (إصدار، رفض بالـ cooldown، فحص، كود خاطئ، كود صحيح، إعادة استخدام) بنتائج قابلة للرصد | tests |
| `scripts/lint-workflows.sh .github/workflows` | فحص ملفات الـ workflows | workflow-lint |

أمثلة الاستخدام وUsage Guide تُضاف عند التأهيل (P7) ولا تُدّعى قبل وجودها. مرجع العقد والمحرك: [`VERIFICATION_PACKAGE_REFERENCE.md`](VERIFICATION_PACKAGE_REFERENCE.md).
