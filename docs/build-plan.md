# خطة بناء مكتبة `maatify/php-verification` (مرحلية)

- **الحالة:** `PLAN v1.1` — المستودع أُنشئ (DEC-003، issue #1) وتبنّي المعايير Stage 1 مدموج (PR #2)؛ هيكل الحزمة (Stage 2) مدموج وباقي معايير P0 (Stage 3) قيد المراجعة و**P0/G0 ما زالتا مفتوحتين**. تعتمد على [`design.md`](design.md) (v21، قرارات D1–D22 معتمدة أساسًا للبناء).
- **التاريخ:** 2026-12-17
- **الحدود:** اعتماد التصميم للبناء **لا** يعني اعتماد التنفيذ للنشر. لا تُنشأ نماذج تجريبية موازية ولا تُعاد التجارب السابقة (`verification-package-evidence/` مرجع تاريخي فقط)؛ كل ما لم يثبت يُثبَّت **على كود المكتبة الفعلي** داخل المراحل أدناه. لا إعادة فتح للقرارات ولا تعديل للمعايير. **إنشاء المستودع وأي commit أو tag أو نشر أو PR لدى المستهلك صلاحيات منفصلة تُمنح صراحةً**.
- **المسار والمعايير:** `maatify-package-development` (يستدعي `maatify-engineering-execution` و`maatify-testing-verification` و`maatify-contract-verification` و`maatify-documentation-verification` و`maatify-lead-engineering-review`؛ و`maatify-strict-release-acceptance` عند RC فقط). المعايير: Package Building §§1–5 و6 و10 و11 و21–25، Composer §§2–3 و7 و13–17 و24–25، CI Workflow §§2 و5–9، Testing §§3.4 و4، PHP Runtime Security §§2 و4، ومبدأ مصدر الزمن الواحد (`ClockInterface`). **الإقلاع الفعلي يبدأ بتحقق Lead من أن Manifest المستودع الجديد يغطي الوقائع (Adoption §10.1)؛ والتبنّي نفسه بمسار الـ Adoption المعتمد لا ذاتيًا.**

## 1. نطاق المكتبة (ما تبنيه وما لا تبنيه)

**داخل النطاق:** دورة التحقق (Verification Flow) بحالاتها (`open`/`active`/`consuming`/`consumed`/`expired`/`exhausted`/`superseded`/`invalidated`/`released`/`consume_unconfirmed`)؛ العمليات: `startFlow` و`materialize` و`issue` و`verify` و`finalizeConsumption` و`releaseConsumption` و`inspect` و`releaseIssuance` و`invalidateAllFor` و`eraseActor` والتنضيف الدوري؛ الجداول الثلاثة (`verification_codes` و`verification_scopes` و`verification_issuance_ledger`)؛ HMAC (3.9)؛ سلم الـ cooldown وميزانية التخمين؛ `IssuanceThrottleInterface` مع `TableBackedIssuanceThrottle` الافتراضي؛ وضعا ملكية المعاملة (D18/D21) ووضعا الاستهلاك (D19/D20)؛ `VerificationReadCacheInterface` وتكامل Redis الاختياري (D17)؛ عقد المحو `ErasureReport`؛ actors عامة `(actor_type, actor_id)` (D11).

**خارج النطاق (ثابت بالتصميم):** الإرسال بأنواعه، وربط الحساب بالأحقية، وكلمة المرور وتغييرها، وجلسات المستخدم، وأحداث دورة حياة الحساب، ومنطق الـ HTTP، وأي اعتماد على `php-rate-limiter` (D3)، وبحث بالكود وحده (`validateByCode`)، وجدول رابع، ومدير معاملات خاص (D18). المكتبة **تقدّم الحل البرمجي** لما تدّعيه ولا تترك نمطًا معروفًا للـ Host (D13).

**الاعتماديات (من `composer.lock` للـ Host، وتُعاد قراءتها على الإصدارات المؤهَّلة عند P0/P7):** `maatify/php-persistence ^1.2` و`maatify/shared-common ^1.0` (`ClockInterface`) و`maatify/exceptions ^1.1` و`psr/log ^3`؛ PHP `^8.4`؛ `ext-pdo` وقاعدة البيانات الأساسية **MariaDB 11.4** (أي محرك آخر لا يُعلَن مدعومًا قبل اختباره، P7).

## 2. المراحل وبواباتها

كل مرحلة تنتهي ببوابة (G) تُراجَع من Lead قبل التالية. كل مرحلة: اختبارات RED/GREEN لما تُقدّمه، PHPStan وCI المتفق مع المعايير، وتحديث README وPackage Reference بما بُني فقط.

| # | المرحلة | المخرجات | بوابة الخروج |
|---|---|---|---|
| **P0** | تأسيس المستودع (بأمر المالك الصريح) | `Maatify-ltd/php-verification` عبر `maatify-package-development`؛ `composer.json` (§§2–3، 7، 13–17، 24)، بنية `src/` و`tests/` و`schema/` و`docs/`، README وCHANGELOG وPackage Reference هيكلية (`VERIFICATION_PACKAGE_REFERENCE.md`)، `phpstan.neon`، CI (مصفوفة PHP 8.4/8.5، MariaDB 11.4، تدقيق Composer)، سكربت CVH من حالتين نظيفتين (Testing §3.4)، نقل وثيقة التصميم لـ `docs/`؛ تحقق Manifest/Adoption (§10.1) | **G0:** CI أخضر على هيكل فارغ؛ Lead يتحقق من الاعتماديات والـ Manifest |
| **P1** | العقد العام (الأنواع والواجهات) | الواجهات والـ DTOs والـ enums والاستثناءات (`maatify/exceptions`) للعمليات العشر: النتائج الدلالية (`Started`/`CooldownActive`/`AlreadyActive`…)، `ConsumeReservation`، `ErasureReport`، `FlowView`، `VerificationPolicy` بمفتاح `(actor_type, purpose)`، `ActorKey` المركّب، `HashKeyProviderInterface`، `IssuanceThrottleInterface` و`ErasableIssuanceThrottleInterface`، `VerificationReadCacheInterface`، `TransactionOwnership` و`ConsumeMode`، و`ClockInterface` من shared-common؛ Package Reference للعقد؛ **مصالحة تسمية الأعمدة وحالة `consume_unconfirmed`** | **G1: تثبيت الواجهة** بمراجعة Lead (Public Contract Evolution عند التطبيق)؛ ما لم يُثبَّت يوصف `PROVISIONAL_EXPOSURE` وفق Package Building §3 |
| **P2** | المخطط والمستودعات | `schema/` (الجداول الثلاثة، `active_slot` والـ unique، `CHECK (active_slot IS NULL OR =1)` والقيد `(state IN ('open','active','consuming')) = (active_slot IS NOT NULL)`، أعمدة الحجز `consume_token`/`consume_until`/`budget_mark`، `failure_total`/`failure_base`)، collation ثنائي للـ actor، مستودعات PDO (SQL مسمّى §20)؛ اختبار تكامل على MariaDB لكل قيد | **G2:** كل قيد مخطط له اختبار RED (يُرفض الانتقال الخاطئ) وGREEN |
| **P3** | المحرك الأساسي بوضع `ImmediateConsume` | `startFlow` (T0 وledger والـ throttle الداخلي) و`materialize` و`issue` و`verify` (معاملة واحدة تحت قفل النطاق، فشل بنية تحتية = Rollback بلا شحن) و`inspect` (`Fresh`) و`releaseIssuance` بجدول القرار (R22)؛ HMAC بإطار مسبوق بالطول وHKDF؛ سلم الـ cooldown والأرضية؛ ميزانية التخمين بـ`failure_total`/`failure_base` والتصفير داخل `verify`؛ `TableBackedIssuanceThrottle` | **G3:** مصفوفة التزامن 3.8 للأزواج غير المتعلقة بـ`consuming` باختبارات **اتصالات حقيقية متعددة** (Issue×Issue، Verify×Verify، Release×Verify، Materialize×Start…) |
| **P4** | الإبطال والمحو والتنضيف وملكية المعاملات | `invalidateAllFor` و`eraseActor` (+`ErasureReport` وأجزاء الكاش والـ throttle) والتنضيف (`SKIP LOCKED` وحذف بالمفتاح الأساسي، وضابط التصفير المعلّق)؛ `TransactionOwnership::Library|Consumer` وفق D18 | **G4:** اختبارات D18 السبعة وبند (8) لـ`finalizeConsumption`؛ اختبارات الإبطال والمحو والتنضيف من جدول 3.8 |
| **P5** | `TransactionalConsume` (M1) — **بوابة الإثبات الكبرى** | `consuming` و`finalizeConsumption` (داخل معاملة المستهلك، يلمس صف الدورة فقط) و`releaseConsumption` والحجز المحدود وإنهاء المنتهي في `startFlow`/التنضيف و`consume_unconfirmed` والتصفير المعلّق بالعلامة؛ D22 (لا إلغاء ولا تجاوز لـ`maxLiveFlows`، والتحرير يحتفظ بالـ slot) | **G5:** كل بنود (أ–ز) من 3.8أ والجدول 4 أدناه تنجح على **كود المكتبة** بقاعدة حقيقية وحقن أعطال. **إن تعذّر بند: يتوقف P5 ويُدرس بديل يحقق ضوابط D19 نفسها، ثم يُرجع للمالك بالأدلة قبل أي تغيير نطاق** (قاعدة D19 سارية؛ لا اكتفاء بـ`ImmediateConsume`) |
| **P6** | Redis الاختياري (D17) | عقد `put` بالجيل (مقارنة وضبط ذريان) ومجموعة اختبارات مطابقة (contract tests) تُشغَّل على adapter في الذاكرة وعلى Redis حقيقي؛ Redis كـ throttle بديل وفق D10؛ `CacheInvalidationHandle` | **G6:** تكافؤ الكاش (معطّل/مفعّل/معطوب) مطابق، وفشل Redis كـ Cache يكمل من DB، وكـ Throttle fail-closed. لا تُشحن adapter لا تجتاز مطابقة الـ CAS |
| **P7** | التأهيل | بوابة حياد الأحقية D15 مع قياس الفروق الزمنية (توزيع لا قيمة) وتكافؤ الكاش؛ مصفوفة PHP 8.4/8.5؛ التحقق من حدود الاعتماديات (Composer §15.1)؛ فحص Runtime Security؛ اختبار `ClockInterface` بدل `NOW()`؛ قرار دعم محركات أخرى (يُعلَن فقط ما اختُبر)؛ README وPackage Reference كاملان وUsage Guide وexamples وllms.txt وCHANGELOG (Library Presentation)؛ CVH من حالتين نظيفتين؛ مراجعة Lead Fresh Full Acceptance | **G7:** كل بنود Package Building §23 محققة. **لا RC ولا tag ولا نشر دون تفويض صريح منفصل** (`maatify-strict-release-acceptance` عندها) |
| **P8** | تبنّي المستهلكين (PRs منفصلة، كلٌّ بتفويضه) | لكل مستهلك: حسم نقاطه الخاصة (ربط الـ token بسر مُطالَب به إن لزم، وعقد الـ worker، ومسارات التحقق/الإصدار) ثم PR واحد لمستهلك كل مرة؛ حذف الحراس المكررة لاحقًا بعد إثبات التغطية؛ أرشفة الحزمة القديمة | **مشروط بـ G5 لأي مستهلك يجمع الاستهلاك وتغيير الحالة في معاملة واحدة**، وبـ G7 للتبنّي بتوزيع مستقر |

## 3. نقل الملاحظات الهندسية إلى الخطة

| ملاحظة / ضمان غير مثبت | أين يُنفَّذ ويُثبَّت |
|---|---|
| ضمانات M1 (أ–ز) | P5 / G5 (الجدول 4) |
| حياد الأحقية D15 بما فيه الزمن، وتكافؤ الكاش D17 | P7 / G7 (والكاش P6) |
| اختبارات D18 السبعة | P4 / G4 |
| F19-01…05 (تصفير بالعلامة، دورة الحياة، المحو والكاش، التنضيف) | P2–P5، اختبارات RED/GREEN |
| `ClockInterface` بدل ساعة الخادم | من P3؛ تُفحَص في P7 |
| قدرات `php-persistence` على الإصدار المؤهَّل (`PdoOneShotTransactionAttempt`، سلوك HostSavepoint) | P0 قراءة، P4/P5 اختبار فعلي؛ لا يُستنتج commit من receipt |
| حدود المحرك: `SKIP LOCKED`/`NOWAIT`/`CHECK` على MariaDB 11.4 فقط | P2 اختبار، P7 قرار الدعم |
| ربط الـ token بسر مُطالَب به (claim-by-secret) وعقد الـ worker وحارس الإصدار | P8، بند هندسي لا قرار مالك |
| ترحيل `actor_id` لدى مستهلك يستعمل أحرفًا خارج `[A-Za-z0-9._:-]` (مثل `@` و`+`) | P8 (3.5) |

## 4. مصفوفة اختبارات بوابة M1 (G5)

كلها على كود المكتبة وقاعدة MariaDB حقيقية باتصالات متعددة، وتُسجَّل RED قبل GREEN حيث أمكن:

| البند | الاختبار المطلوب |
|---|---|
| (أ) قفل الصف | `releaseConsumption` أثناء معاملة المستهلك بعد `finalize` يُرفض سريعًا (NOWAIT/مهلة)؛ بعد commit صفر صفوف؛ بعد Rollback يعيد `active` ويحتفظ بالـ slot |
| (ب) مسار الـ Host | `finalizeConsumption` داخل معاملة المستهلك (savepoint/HostSavepoint)؛ `NoActiveTransactionException` بلا معاملة؛ لا قرار على receipt `PendingHost` |
| (ج) غياب كشف الـ commit | لا واجهة في المكتبة تدّعي معرفة نتيجة commit المستهلك؛ الحَكَم حالة الصف فقط |
| (د) سباقات | `finalize`×`release`×`invalidate`×`startFlow`×`verify`×تنضيف×`eraseActor` بكل الترتيبات؛ قطع الاتصال قبل/بعد COMMIT وتأخيره (بأداة حقن أعطال ضمن اختبارات المكتبة) |
| (هـ) الساعة | انقضاء `consume_until` و`expires_at` بين الحجز و`finalize` عبر `ClockInterface` |
| (و) لا استهلاك مزدوج ولا إعادة تفعيل | منتهية/ملغاة/مبطلة لا تُعاد، و`consume_unconfirmed` طرفية |
| (ز) الحياد والكاش | `consuming` يُعرض محايدًا (`AlreadyActive`)، وتكافؤ الكاش |
| F19-01 | الفشل بعد الحجز يبقى محسوبًا بعد commit الاستهلاك؛ التصفير المعلّق idempotent؛ Rollback المستهلك لا يمس الميزانية |
| F19-05 | لا حذف لـ`consumed` ذي تصفير معلّق؛ التنضيف لا ينتظر صفًّا مقفولًا |
| D22 | لا `superseded` لـ`consuming`؛ تُحتسب في `maxLiveFlows`؛ الحجز المنتهي لا يمنع الإصدار؛ التحرير يحتفظ بالـ slot |

## 5. الجودة والتسليم في كل مرحلة

- تغيير سلوكي ⇒ اختبار RED ثم GREEN (Testing §4)؛ تغطية لأخطاء ومسارات الفشل لا النجاح وحده.
- لا تنفيذ ذاتي للـ Adoption/الـ release؛ لا commit/push/PR/tag دون صلاحية صريحة؛ التعديلات local حتى تُمنح.
- كل مرحلة تُسلَّم بتقرير: ما بُني، ما اختُبر وكيف، وما لم يُتحقق منه (بلا ادعاء).
- تحديث Package Reference بالمبني فقط؛ لا توثيق لقدرة غير منفّذة.

## 6. مخاطر وقواعد الإيقاف

- **تعذّر M1 على الكود:** إيقاف P5، دراسة بديل بضوابط D19، ثم رجوع للمالك بالأدلة (لا تغيير نطاق منفرد).
- **اختلاف سلوك المحرك (MariaDB/MySQL):** لا يُعلَن دعم غير مختبَر.
- **تعارض بين المعيار والتصميم أو ثغرة في Manifest:** إيقاف الخطوة المتأثرة والإبلاغ (Adoption §10.1/§16) لا تفسير منفرد.
- **قرار جديد من المالك مطلوب:** يظهر في أي مرحلة فقط إن اقتضت الأدلة تغيير ضمان معتمد؛ عندها يُعرض ولا يُنفَّذ.

## 7. حالة P0 وما تبقّى منها

| البند | الحالة |
|---|---|
| أمر المالك بإنشاء `Maatify-ltd/php-verification` (public، initial commit جديد) | **تم** (issue #1) |
| تأكيد اسم الحزمة والـ namespace (`maatify/php-verification`، `Maatify\Verification\`) | **تم** (DEC-003) |
| Stage 1 (تبنّي المعايير) | **مدموج** (PR #2، `bae5853`) |
| Stage 2 — هيكل الحزمة (PR #3) | **مدموج** (`51ab707`)، تسليم وسيط |
| Stage 3 — باقي معايير P0 (هذا الفرع): `schema/` وPackage Reference هيكلية وMariaDB 11.4 CI وCVH من حالتين نظيفتين | **قيد المراجعة** |
| **G0** | **مفتوحة** حتى تحقق Lead منها مقابل معاييرها المعتمدة؛ لا تُدّعى من المنفّذ |

**معايير P0 وما تحقق منها وما بقي (بدون ادعاء G0):**

| المعيار | الحالة | ملاحظة |
|---|---|---|
| بنية `schema/` | موجودة (`schema/README.md` فقط) | DDL الجداول الثلاثة وقيودها ليست من P0: تسمية الأعمدة تُحسم في P1 وDDL واختباراتها في P2 |
| Package Reference هيكلية | موجودة (`VERIFICATION_PACKAGE_REFERENCE.md`) | لا تذكر API أو سلوكًا غير موجود |
| CI على MariaDB 11.4 | موجودة | تأهيل البيئة فقط (InnoDB وCHECK وcollation ثنائي وSKIP LOCKED)، لا سلوك schema أو محرك |
| CVH من حالتين نظيفتين | موجودة بمرحلة **حدّ التثبيت** | تثبيت الحزمة كاعتمادية، autoload الإنتاج، غياب أصول الحوكمة، حدّ قاعدة البيانات. **سير عمل الواجهة العامة غير موجود** لأنها غير موجودة؛ يُضاف في P1/P3 ولا يُحتسب هذا الـ CVH دليلًا عليه |
| اعتماديات مستهلَكة فعليًا من `src/` | غير متحقق | لا كود runtime بعد |
| تحقق Lead من الاعتماديات §15.1 والـ Manifest | بانتظار Lead | |

لا تُصطنع اختبارات أو هياكل فارغة لإغلاق G0 مبكرًا. إن رُئي إعادة توزيع بعض هذه المعايير على بوابات لاحقة (مثل G1/G2)، فهذا **طلب قرار من Lead/المالك** غير مفترض هنا، ولا تتغير D1–D22 ولا بوابات P1–P8.
