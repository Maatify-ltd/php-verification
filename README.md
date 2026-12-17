# maatify/php-verification

مكتبة PHP مستقلة لإصدار رموز التحقق (OTP/Tokens) والتحقق منها بنموذج actors عام `(actor_type, actor_id)`.

**الحالة:** قيد التأسيس (P0). لا إصدار ولا نشر؛ الواجهة غير مثبّتة بعد.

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
| `scripts/lint-workflows.sh .github/workflows` | فحص ملفات الـ workflows | workflow-lint |

الـ Integration وConsumer Verification Harness وتنفيذ الأمثلة تُضاف مع الـ schema والواجهة العامة التي تتحقق منها (مراحل P2 وما بعدها)، ولا تُدّعى قبل وجودها.
