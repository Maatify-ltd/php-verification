# معيار GitHub Phase Stack Workflow

## بيانات المعيار

- **Standard ID:** `std-github-phase-stack-workflow`
- **Standard Version:** `5.1.0`
- **Standard Version Format:** `MAJOR.MINOR.PATCH`
- **اللغة المعتمدة:** العربية.
- **الهدف:** تقليل زمن التسليم الكلي عبر Phase Draft أو Execution Batch وDependency-Aware Execution Train، مع الحفاظ على traceability والمراجعة والاختبارات وجودة `main` دون فرض Branch/PR أو تسلسل إداري لا تدعمه dependencies فعلية.

---

# 1. قاعدة الـPhase الأساسية

**كل Phase ذات عمل فعلي (Executed Phase) يجب أن تصل إلى حد تكامل ومراجعة مكتمل، بحيث لا يدخل إلى `main` إلا عمل مكتمل ومراجع ومثبت بالأدلة كوحدة هندسية مفهومة.** قد يكون حد التكامل هذا Phase Draft مستقلة، أو Work Branch واحدة تمثل Execution Batch تضم عدة Phases مترابطة، وفق قرار boundary المبني على dependencies والمخاطر وقابلية المراجعة.

أما الـPhase التي يثبت Baseline Reconciliation أنها `No-op` بالكامل وفق §5، فلا تنشأ لها Phase Draft أو دورة فروع وPRs؛ تغلق تشغيليًا بأدلة ذلك الإثبات دون إسقاط Acceptance Criteria أو اختلاق تغيير.

يستخدم هذا المعيار نموذج:

```text
Dependency-Aware Phase Train
```

بدل فرض:

```text
Strict Sequential Stack
```

ولا يعني السماح بالتوازي أو batching تخفيف أي Quality Gate أو قبول Phase ناقصة.

## 1.1 فصل المفاهيم وقاعدة `Phase ≠ Branch ≠ PR`

يجب عدم استخدام هذه المصطلحات كأنها طبقات متطابقة:

- **Roadmap Phase:** حد تخطيطي وقبول منطقي يحدد ما الذي يجب إنجازه وإثباته. لا تعني تلقائيًا Branch أو PR مستقلة.
- **Execution Batch:** وحدة تسليم تشغيلية قد تضم Phase واحدة أو عدة Roadmap Phases مترابطة عندما تشترك في repository context أو architecture أو dependencies أو الملفات أو إعداد التحقق، أو عندما يكون استمرار نفس المنفذ على السياق الحالي أسرع من إعادة الفهم في جلسات متعددة.
- **Work Branch:** حد Git للعزل والتنفيذ والمراجعة والـrollback. قد تخدم Branch واحدة Execution Batch كاملة، وقد تكون Phase Draft نفسها عندما لا توجد حاجة لحد تجميع إضافي.
- **Commit:** وحدة traceability داخل Work Branch. يجوز إنشاء Commit واضحة لكل Phase أو logical milestone دون تحويل كل واحدة منها إلى Branch أو PR.
- **PR:** حد المراجعة والتكامل والـcurrent-state لكل governed Work Branch منشورة. لا تعني كل Phase أو Work Unit PR مستقلة؛ قد تغطي PR واحدة Execution Batch كاملة وعدة Phases، لكن لا تبقى non-default work branch منشورة بلا PR مرتبطة بالـtarget الصحيح.

القاعدة الصريحة:

```text
Phase ≠ Branch ≠ PR
```

ولا تعني هذه القاعدة أن Branch وPR يجوز فصلهما بعد نشر العمل. الـinvariant المنفصل هو:

```text
Local unpublished work branch
→ may exist without PR

Published non-default governed work branch
→ MUST have an associated PR
```

تُفتح الـPR كجزء من نفس publication handoff إلى الـparent/integration target الصحيح، ولا يستمر governed execution أو delegation على remote branch جديدة قبل وجودها. إذا كانت branch مرتبطة بالفعل بـPR صحيحة قائمة، تُستخدم الـPR نفسها ولا تُنشأ أخرى.

لا تنشأ دورة GitHub مستقلة لمجرد أن Roadmap تحتوي Phase مرقمة. إذا كانت عدة Phases مترابطة وآمنة للتنفيذ المتتابع، يجوز تنفيذها في Execution Batch واحدة وWork Branch واحدة وPR واحدة، مع حفظ phase-level traceability عبر Commits واضحة وتوثيق الـmapping والـevidence.

المبدأ التشغيلي:

```text
Prefer context reuse over artificial parallelism.
```

إذا استطاع نفس المنفذ تنفيذ عدة Phases مترابطة بكفاءة باستخدام فهمه الحالي للمستودع والمعايير والـarchitecture، فلا تقسم المهمة على عدة agents أو sessions لمجرد تحقيق parallelism شكلي.

## 1.2 الهيكل النموذجي

يكون الهيكل المفاهيمي:

```text
main
└── phase-draft أو batch-integration-branch
    ├── execution batch 1 / work branch
    │   ├── phase-a commits
    │   └── phase-b commits
    ├── execution wave 2 (إذا أثبتت استقلالًا حقيقيًا)
    │   ├── work-branch-c
    │   └── work-branch-d
    └── phase closure
        ├── required fixes         (إذا لزم تغيير)
        └── integration gates
```

الـPhase Draft في هذا الرسم حد تكامل ومراجعة اختياري حسب Execution Topology، وليست وعدًا بBranch لكل Phase. يمكن أن تمثل Draft واحدة عدة Phases داخل Batch واحدة، ويمكن أن تكون Work Branch نفسها عندما لا توجد حاجة لBranch تجميع أخرى. الـWave تخطيط تشغيلي اختياري وليست ملفًا دائمًا إلزاميًا. ولا تصبح الـVerification أو Final Review أو Gate Component لمجرد وجودها في هذا الهيكل؛ لا تنشأ لها Branch أو PR إلا إذا نتج عنها تغيير مستودع مستقل ذي معنى.

---

# 2. Phase Draft

## 2.1 اختيار حد التكامل للـPhase أو الـExecution Batch

1. تُفحص أحدث حالة فعلية لـ`main` دائمًا بوصفها مرجع freshness وdivergence. يبدأ Standalone Work من أحدث `main` مصرح بها، ويبدأ Stacked Work من الـauthorized parent أو Integration Boundary الخاصة بالـstack. تحرك `main` لا يغيّر execution parent تلقائيًا؛ وتأخر الفرع عن `main` ليس مانعًا تلقائيًا للعمل أو الدمج (انظر §8.2 و§8.3). يحتاج Material Divergence وحده إلى Owner-authorized reconciliation، ولا يوجد fallback تلقائي إلى `main` أو Automatic Merge. وتحدد Phase Stack الحاجة إلى reconciliation وحدودها، بينما تُحكم طريقة Git الدقيقة وفق صلاحيات AI Collaboration.
2. قبل إنشاء Branch جديدة، يحدد المساعد القائد هل توجد حاجة فعلية إلى Work Branch مستقلة أو Phase Draft منفصلة. استمرار عدة Phases مترابطة على Work Branch واحدة هو الخيار المفضل عندما تكون dependencies والملفات والسياق مشتركة ولا يضيف الفصل عزلًا أو مراجعة أو rollback وضوحًا. إذا أُنشئت Work Branch ثم نُشرت إلى GitHub، يجب أن ترتبط بـPR صحيحة ضمن نفس publication handoff قبل استمرار العمل عليها.
3. إذا احتاجت الـBatch إلى حد تجميع ومراجعة مستقل، تُعيّن Work Branch واحدة كـPhase Draft أو Batch Integration Branch. لا تنشأ Phase Draft إضافية إذا كانت Work Branch الحالية تؤدي هذا الدور بأمان.
4. يمكن أن تستهدف Work Branches المنفصلة Phase Draft عند وجود توازٍ حقيقي أو ownership مستقل. أما عند عدم الحاجة إلى تجميع منفصل، فتكون Work Branch/Batch PR الواحدة هي حد المراجعة النهائي قبل `main`.
5. لا يدخل `main` إلا حد التكامل المعيّن بعد اكتمال جميع Phases وWork Units وGates المطلوبة. وكل GitHub Merge، سواء كان إلى Phase Draft أو Batch Integration Boundary أو `main`، يحتاج Owner authorization صريحة وفق §8.4.

إذا أثبت Baseline Reconciliation أن الـPhase `No-op` بالكامل، فلا تنفذ هذه الخطوات؛ يطبق مسار الإثبات والإغلاق التشغيلي في §5 بدل إنشاء Draft أو Branch أو PR.

## 2.2 Work Units ذات التغيير

1. كل Work Unit أو Component ينتج تغييرًا في المستودع يجب أن يملك حدًا واضحًا للملكية والقبول، لكنه لا يحتاج تلقائيًا إلى Branch أو PR **مستقلة**؛ يجوز أن يستخدم Branch/PR قائمة للـExecution Batch. أما إذا احتاج Work Branch مستقلة ونُشرت إلى GitHub، فتكون لها PR مرتبطة بها إلزاميًا وفق `DEC-017` المركزي لمستودع `Maatify/php-engineering-standards` (سجل `PUBLISHED_GOVERNED_WORK_BRANCH_REQUIRES_PR_DECISION.md`، وليس قرارًا محليًا للمستهلك).
2. عندما تكون الوحدات مترابطة أو متتابعة أو تشترك في الملفات أو architecture أو verification setup، يجوز تنفيذها على Work Branch واحدة مع Commits واضحة لكل Phase أو logical milestone.
3. عندما تكون الوحدات مستقلة فعليًا ويكون التوازي أسرع بعد احتساب setup وإعادة الفهم والمراجعة وCI والتكامل والتعارضات، يجوز إنشاء Work Branches منفصلة لها؛ وكل Branch منشورة منها تُفتح لها PR مستقلة إلى Phase Draft أو الـparent الصحيح.
4. إذا كانت Phase Draft Branch منفصلة عن Work Branch، تظل نقطة تجميع محمية ولا تضاف إليها Commits عشوائية. وإذا كانت Work Branch الواحدة هي Batch/Phase Draft المعتمدة، يجوز أن تحتوي على Commits التنفيذ المحددة، مع بقاء review وGates واشتراط Owner authorization لكل GitHub Merge.
5. لا يدخل إلى حد التكامل جزء سليم من Work Unit غير مكتملة. إذا تعثرت Work Unit، تطبق قواعد الاستعادة دون تقسيم acceptance الخاصة بها إلى Branch أو Component بديلة لمجرد مواصلة ceremony.
6. لا يحتاج تغيير صغير مثل ملف واحد أو جدول SQL واحد أو Test صغير أو جزء طبيعي من Phase أكبر إلى Branch أو PR مستقلة إذا أمكن ضمه بأمان داخل Branch/PR قائمة لـBatch مترابطة وقابلة للمراجعة. إذا أنشئت له Branch جديدة ونُشرت رغم ذلك، فلا تُستثنى من mandatory PR pairing.

## 2.3 الدمج المنظم مع التوازي

يجوز تنفيذ عدة Work Units بالتوازي، لكن التوازي خيار زمني لا هدف إداري. يستخدم فقط إذا كان صافي زمن التسليم أقل من التنفيذ المتتابع بعد احتساب:

- إعادة قراءة وفهم الـrepository والسياق.
- قراءة المعايير والـarchitecture ذات الصلة.
- Branch setup وbaseline verification.
- review وCI لكل Branch/PR.
- integration وconflict cost وإعادة الاختبارات المتأثرة.

إذا كان نفس المنفذ يستطيع إنهاء الوحدات المترابطة على Work Branch واحدة أسرع، لا تستخدم عدة agents أو sessions لمجرد زيادة عدد المسارات.

عند اختيار التوازي، يظل دمج الوحدات إلى حد التكامل منظمًا:

1. لا تدمج عدة Components إلى Draft بصورة عمياء.
2. عندما يوجد Component مستقل فعليًا، يجب اعتماده واجتياز Component Gate قبل دمجه.
3. عندما تُختار Phase Draft كحد تجميع، تتم عمليات الدمج إليها واحدة تلو الأخرى حتى تظل حالة Draft معروفة بعد كل دمج.
4. قبل دمج Component مبنية على Draft أقدم، يتحقق المساعد القائد من توافقها مع أحدث Draft HEAD، ومن عدم تغير assumptions أو الملفات المشتركة وفق معايير التقييم الثلاثي للاختلاف في §8.2.
5. إذا كانت المزامنة مطلوبة، يحدد Phase Stack الحاجة والـtarget وأثرها على حد التكامل وفق ضوابط §8.2 و§8.3؛ وتُنفذ طريقة Git الدقيقة فقط وفق صلاحيات AI Collaboration، ثم تعاد checks والمراجعة المتأثرة بعد المزامنة.
6. تخضع عمليات Git وقيودها التفصيلية لقواعد AI Collaboration؛ ولا ينشئ هذا المعيار صلاحية عملية محلية من تلقاء نفسه.

عند اكتمال واعتماد Component مستقلة ذات PR، يجوز دمجها إلى Phase Draft إذا كانت Draft جزءًا من topology المختارة وبعد اجتياز Component Gate وOwner authorization الصريحة لذلك الـGitHub Merge. أما الوحدات المتتابعة داخل Work Branch واحدة فتراجع ضمن تلك الـBranch وفق الـGates نفسها، دون إنشاء Component PR لكل وحدة. لا يجوز دمج Component غير مكتملة أو تمرير تعارض لمجرد أن تنفيذها بدأ في Wave سابقة.

## 2.4 PR Current-State وPost-Merge Reconciliation Gate

عندما تستخدم PR كـWork/Component/Phase/Umbrella أو Integration Boundary، يجب أن تحقق current-state/resume contract المملوك لـ`AI_COLLABORATION_WORKFLOW_AR.md`. لا يعيد هذا المعيار نسخ حقول الوصف أو مسؤوليات Lead؛ يحدد فقط موضعها داخل topology ودورة التكامل.

إذا دُمجت Child/Component PR إلى Parent/Umbrella نشطة، فلا يُعامل الـMerge وحده كاكتمال انتقال الحالة. قبل بدء Work Unit متتابعة أو معتمدة تستخدم الـParent الناتجة مصدرًا لها، يجب إغلاق **Post-Merge Reconciliation Gate** التالية:

1. التحقق من أن الـChild دُمجت فعلًا إلى الـtarget الصحيح ومن exact accepted Child HEAD.
2. تثبيت resulting Parent/Integration HEAD الفعلية بعد الدمج.
3. إضافة historical completion milestone جديدة إلى Parent/Umbrella PR تحدد، بالقدر اللازم للاسترجاع: Child PR، accepted Child HEAD، نتيجة Lead review، resulting Parent HEAD، والنطاق الذي أُغلق.
4. تحديث Parent/Umbrella PR body لتصبح snapshot للحالة المجمعة الحالية: ما اكتمل، ما بقي، الـcurrent boundary/HEAD، blockers إن وجدت، والخطوة الصحيحة التالية.
5. تحديث Child PR current-state metadata بحيث لا تبقى تصف نفسها بحالة pre-merge مثل `READY FOR MERGE` بعد اكتمال الدمج.

هذه البوابة لا تفرض تعليقًا مستقلًا لكل micro-step ولا تعيد نسخ تقارير Executor. يُحفظ فقط ما يغير lifecycle أو review أو integration understanding بصورة مادية.

لا توقف هذه البوابة Work Units مستقلة فعلًا كانت تعمل بالتوازي ولا تعتمد على نتيجة الدمج. لكنها تمنع بدء عمل جديد sequential/dependent من Parent غير reconciled أو استخدام Parent stale بوصفها execution source.

### Same-PR Sequential Transition Gate

إذا حملت Work Branch منشورة والـPR المرتبطة بها عدة Work Units أو logical milestones متتابعة، فلا يلزم Merge أو PR مستقلة بين كل وحدة وأخرى، لكن الانتقال نفسه يجب أن يكون موثقًا قبل بدء الوحدة التالية:

1. تُراجع Work Unit المكتملة وتُثبت Acceptance الخاصة بها على exact HEAD التي تمثلها.
2. تسجل PR timeline milestone موجزة تحدد الوحدة/النطاق المكتمل وaccepted HEAD ونتيجة Lead Review بالقدر اللازم للاسترجاع.
3. يُحدّث PR body بحيث تنتقل current-state snapshot من الوحدة المكتملة إلى ما اكتمل إجمالًا، وما هو العمل الحالي/التالي، وأي blocker أو dependency جديدة.
4. إذا نتج عن الوحدة تغيير committed، تحفظ Git history حدًا مفاهيميًا واضحًا لها أو للـlogical milestone؛ لا ينشأ empty commit لمجرد تسجيل PASS أو Gate.

لا تنطبق هذه البوابة على micro-steps داخل Work Unit واحدة، ولا تفرض فصل Work Units مترابطة إلى Branches أو PRs إضافية. هدفها منع ضياع تاريخ الوحدات المتتابعة داخل PR طويلة العمر ومنع الانتقال بينما current-state surface ما زالت تصف الوحدة السابقة.

**استثناء Coherent Internal Batch:** عندما تكون Work Units ضمن نفس PR جزءًا من Batch مصرح بها موحدة تشكل مبادرة هندسية متماسكة (سواء بتبعيات مباشرة أو بانتماء واضح لنفس النتيجة المحددة في التفويض)، بحيث لا تُمثل كل وحدة logical milestone هندسية مستقلة بحد ذاتها، يجوز الاستمرار في تنفيذ الوحدات بعد التحقق من استيفاء prerequisites اللازمة دون اشتراط Lead Acceptance كاملة عند كل وحدة داخلية. يُحدّث PR body ليعكس ما اكتمل وما هو قيد التنفيذ. يبقى Lead Acceptance الكامل عند الحد الهندسي الحقيقي للـBatch ككل وفق Gates المنطبقة. لا يجوز استخدام هذا الاستثناء لتجاوز Integration Boundary حقيقية أو قرار Owner أو dependency معروفة ضارة.

في Umbrella طويلة العمر يكون الفصل الإلزامي:

```text
Parent/Umbrella PR body
= current aggregate state / resume point

Parent/Umbrella timeline
= append-only completed-child and material lifecycle history
```

ولا ينشأ من ذلك status/history Markdown artifact داخل المستودع؛ تظل document retention/history semantics مملوكة لـ`DOCUMENTATION_LIFECYCLE_STANDARD_AR.md` عندما تنطبق.

---

# 3. Dependency-Aware Execution

## 3.1 Dependency Planning وExecution Waves

قبل التفويض، يفهم المساعد القائد dependencies المؤثرة، والملفات والـownership، والـPublic Contracts أو assumptions المشتركة، وAcceptance Criteria، والـGates اللازمة قبل العمل المعتمد على ناتج آخر. يكون formal dependency graph وWave numbering مشروطين بتعدد الوحدات أو وجود ترتيب أو توازٍ يجعل هذا artifact مفيدًا؛ أما Single Bounded Task أو Coherent Batch فلا تحتاج graph artifact أو Waves.

**سجل دورة حياة Issue:** عقد الحالة الحالية للـIssue والـPR (mutable snapshot، تحديث in-place، لا تكرار snapshots) مملوك لـ`AI_COLLABORATION_WORKFLOW_AR.md` §3.2.5؛ يرجع إليه عند كل استئناف أو تنسيق. في سياق Phase Stack: قبل إنشاء PR تكون Issue مرجع الاستئناف الأولي للهدف والقرارات والحالة؛ بعد فتح PR تصبح PR هي المرجع canonical الأساسي لحالة التنفيذ والمراجعة والتكامل؛ PR الفعلية على GitHub المرجع canonical للتحقق من حالة الـdependencies والـWaves الفعلية.

عندما يُختار التوازي أو يكون ترتيب الوحدات مؤثرًا، يمكن تنفيذ Work Units داخل نفس الـWave بالتوازي إذا أثبت المساعد القائد:

- عدم وجود dependency تنفيذية مباشرة تتطلب الترتيب.
- عدم وجود تعارض متوقع في Public Contract.
- عدم وجود overlap خطير في الملفات أو ownership.
- عدم اعتماد Work Unit على ناتج غير مدمج من أخرى.
- استقلال Acceptance Criteria وحدود الملفات والمسؤولية.

إذا وجدت dependency أو overlap مؤثر، تنفذ الوحدات المعنية sequential على نفس Work Branch أو على Branchs متتابعة عند الحاجة. التوازي ليس إلزاميًا، وتطبق شروط safe parallelism فقط عندما يُختار التوازي. لا تنتقل الوحدة إلى عمل يعتمد على أخرى قبل اجتياز dependencies الفعلية وGates المطلوبة لها، وبعد إثبات أن كلفة التوازي الصافية أقل.

---

# 4. تعريف Work Unit ومكوناتها

## 4.1 Vertical Work Unit

الأصل أن تكون Work Unit وحدة هندسية كاملة ذات معنى، وليست نوع Artifact منفصلًا. عندما يكون ذلك منطقيًا، تشمل Work Unit الخاصة بـFeature أو Gap واحدة:

```text
Runtime
+ tests الخاصة بها
+ التوثيق المتأثر مباشرة
+ verification الخاص بالتغيير
```

يمنع افتراضيًا تقسيم Gap واحدة إلى Runtime PR وTests PR وDocumentation PR وVerification PR إذا كانت كلها تخص التغيير نفسه ويمكن مراجعتها كوحدة واحدة. تبقى هذه العناصر داخل Work Unit وExecution Batch وWork Branch واحدة متى كان ذلك آمنًا.

يجوز الفصل عند وجود سبب هندسي حقيقي، مثل:

- ownership مستقل.
- dependency مستقلة.
- cross-cutting verification.
- Documentation Sweep عامة للـPhase.
- تغيير واسع يحتاج isolation حقيقيًا.

## 4.2 Verification كـGate

Verification نشاط أو Gate، وليست Component افتراضية.

إذا انتهت Verification بنتيجة `PASSED` ولم تنتج تغييرًا في المستودع:

```text
لا Branch
لا Commit
لا PR
```

يسجل المساعد القائد evidence في التقرير أو المكان التشغيلي المناسب. وإذا كشفت Verification عن تغيير، ينفذ داخل Work Unit أو Work Branch المفتوحة إن كانت ما زالت قيد المراجعة، أو داخل Consolidated Required-Fix Component/Batch عند Phase Closure.

لا تنشأ PR فقط لتسجيل أن الاختبارات نجحت.

## 4.3 Final Review كـGate عند انطباقها

Final Review، إذا اختيرت بسبب risk أو Integration Boundary أو remediation، نشاط قبول ومراجعة وليست Component افتراضية. لا تنشأ Separate Final Review لكل conceptual Phase تلقائيًا.

إذا تضمنت المراجعة remediation غيّرت حالة سبق رفضها أو طلب تعديلها، فيجب قبل الدمج إلى **أي Integration Boundary** تنفيذ `Fresh Full Acceptance Review` للحالة النهائية المتراكمة. فحص إصلاح finding وحدها لا يكفي؛ مسؤولية المساعد القائد ومتطلبات هذه المراجعة يملكها [`AI_COLLABORATION_WORKFLOW_AR.md`](ai/AI_COLLABORATION_WORKFLOW_AR.md)، وهذا القسم يحدد موضعها كبوابة تكامل.

إذا لم تنتج Final Review تغييرًا في المستودع، تسجل نتيجتها كـGate evidence فقط ولا تنشئ Branch أو PR مستقلة. وإذا كشفت عن تغييرات، تطبق قواعد Work Unit أو Consolidated Required Fixes داخل الـBatch، ولا تنشأ سلسلة PRs منفصلة لكل ملاحظة صغيرة.

## 4.4 Consolidated Required Fixes

تجمع findings المتوافقة الناتجة من نفس Review Pass داخل **Consolidated Required-Fix Component أو Batch واحدة** متى كان ذلك آمنًا ومتماسكًا، ويفضل إصلاحها على Work Branch/PR القائمة إن كانت الحدود ما زالت واضحة.

لا تجمع مشاكل غير مترابطة إذا جعل ذلك PR غير قابلة للمراجعة، لكن يمنع إنشاء سلسلة:

```text
fix-1
fix-2
fix-3
docs-fix
status-fix
wording-fix
```

لمجرد أن findings اكتشفت منفردة. إذا كان finding يخص Work Unit مفتوحة، يعالج فيها بدل إنشاء Component إضافية.

---

# 5. No-op وBaseline Reconciliation

## 5.1 No-op Component وPhase Prohibition

إذا كانت Acceptance Criteria لمكوّن أو Phase موجودة بالفعل ومثبتة في الـBaseline الحالي:

```text
لا يعاد تنفيذها
لا ينشأ Branch فارغ
لا تنشأ PR Verification شكلية
```

تصنف الحالة بناءً على الأدلة الفعلية كـ`ALREADY IMPLEMENTED / VERIFIED` أو تصنيف أدق مناسب، ولا تنشأ Component لا تضيف تغييرًا أو دليلًا مطلوبًا.

### Phase مثبتة بالكامل كـNo-op

لا تصنف Phase بأنها `No-op` لمجرد وجود Implementation. يجب أن يثبت Baseline Reconciliation أن **جميع Acceptance Criteria الخاصة بالPhase نفسها** هي:

```text
ALREADY IMPLEMENTED + PROVEN
```

على Baseline معتمدة، وألا يوجد في نطاقها:

- repository change.
- missing proof.
- unresolved decision.
- required verification جديدة.
- documentation change.
- contract gap.

عند تحقق هذه الشروط، تعتبر Phase `Execution No-op` مثبتة بالأدلة، ولا ينشأ لها:

```text
Phase Draft
Branch
PR
empty commit
status-only documentation PR
owner merge ceremony
```

لا يجوز استخدام هذا المسار لإسقاط Acceptance Criteria أو تجاوز دليل مطلوب أو تغيير تاريخ المشروع.

## 5.2 Baseline Reconciliation

في المشاريع ذات Roadmap طويلة أو Legacy Implementation أو Extracted Module/Library أو Migration Baseline، تنفذ Baseline Reconciliation مرة واحدة على النطاق المتبقي عندما يكون ذلك أوفر من إعادة Discovery لكل Phase أو Execution Batch.

التصنيفات الممكنة:

```text
ALREADY IMPLEMENTED + PROVEN
IMPLEMENTED BUT MISSING PROOF
PARTIAL / GAP
NOT IMPLEMENTED
BLOCKED BY DECISION
```

هدفها عدم إعادة بناء الموجود، وكشف الـGaps مبكرًا، وإغلاق الـPhases المثبتة كـNo-op بالأدلة دون إنشاء دورة تنفيذ شكلية، وفهم dependencies الواقعية للعمل المتبقي. Baseline Reconciliation Activity تحليلية وليست PR أو طبقة Approval إلزامية بحد ذاتها.

يجوز أن تنفذ Roadmap طويلة عمدًا في عدد قليل من Execution Batches، مع الاحتفاظ بحدود كل Phase وAcceptance Criteria وphase-level traceability عبر Commits واضحة وEvidence/Documentation مرتبطة بها.

إذا أثبتت Reconciliation أن عدة Phases متتابعة كلها `No-op` بالكامل، يجوز إغلاقها تشغيليًا دفعة واحدة في Evidence/Reconciliation Record واحد، بشرط الاحتفاظ بإثبات Acceptance Criteria لكل Phase وعدم إسقاط أي منها أو تغيير تاريخ المشروع كذبًا.

## 5.3 Phase / Roadmap Compaction

داخل Roadmap معتمدة، يجوز للمساعد القائد **اقتراح** Execution Compaction عندما تكون عدة Phases متتابعة موجودة بالفعل جزئيًا أو كليًا، أو شديدة الترابط، أو لا تمثل Boundaries هندسية مستقلة أثناء التنفيذ. ويجوز عندها تنفيذها في Execution Batch واحدة وWork Branch واحدة وPR واحدة إذا كان ذلك يقلل زمن التسليم الكلي ويحافظ على وضوح المراجعة. إذا كان الدمج المقترح يغير Scope أو Phase Boundaries المعتمدة، فلا ينفذه المساعد القائد من نفسه؛ يعرض الأدلة والبدائل والأثر على المالك، ولا يصبح نافذًا إلا بعد اعتماد المالك.

بعد الاعتماد، يمكن تنفيذ الـPhases ذات العمل الفعلي كـExecution Train أو Phase أوسع وفق هذا المعيار. أما الـPhases المثبتة كـNo-op فتظل مسار Evidence-only وفق §5 ولا تتحول إلى Draft أو PR شكلية.

لا يجوز أن يؤدي ذلك إلى:

- حذف Acceptance Criteria.
- إسقاط Quality Gates.
- الادعاء باكتمال شيء غير مثبت.
- تغيير Architecture أو Public Contract أو Scope مؤثر دون اعتماد مالك المشروع.

يبقى الفصل المفاهيمي في الـRoadmap ممكنًا، بينما تصبح Execution Batches وWork Branches أقل وأكثر منطقية. لا يجوز أن تتحول أرقام الـPhases إلى سبب اصطناعي لفتح Branch أوPR أوSession جديدة.

---

# 6. Tiered Verification وCI

## 6.1 Work Unit وExecution Batch Gates

تشغل كل Work Unit أو Execution Batch checks الكافية لاكتشاف Regression المرتبط بها، إضافة إلى Static/General Gates المطلوبة التي تكون تكلفتها معقولة لنطاقها وProfile المشروع. لا يفرض وجود Commit جديدة أو Phase جديدة تكرار Gate كاملة إذا لم يتغير risk أو dependency أو integration surface.

لا تضطر Documentation-only Work Unit صغيرة إلى تكرار Expensive Integration Matrix بلا سبب، إلا إذا أثبت معيار آخر أن هذا Check إلزامي لهذا النوع من التغيير. لا يجوز في المقابل تخطي Check مرتبطة مباشرة بالسلوك أو العقد المتغير.

## 6.2 Full Applicable Gate عند Meaningful Integration Boundary

عند Meaningful Integration Boundary المختارة، مثل Work Batch مهمة أو Phase Draft أو Final Integration، تشغل Full Applicable Verification لكل الـPhases وWork Units الداخلة في ذلك الحد بحسب Profile المشروع ومعايير CI وTesting، وتشمل عند انطباقها:

- Full Test Suite.
- PHPStan أو Static Analysis.
- Latest وLowest Dependencies.
- Real Service/Database Integration.
- System/E2E Regression Protection.
- Composer/Package Checks.
- Workflow Checks.

تظل CI بواباتها مستقرة وFail-Closed وفق `CI_WORKFLOW_STANDARD.md`، ويظل Testing Standard هو المرجع لتغطية السلوك وSystem/E2E. لا تكرر Full Gate بعد كل تعديل صغير إلا إذا بررته مخاطرة أو dependency أو تغيير في integration surface. لا يعتبر حد التكامل جاهزًا لـ`main` قبل نجاح Full Applicable Gate وجميع Gates وReviews الأخرى المنطبقة.

عند التكامل العادي (لا يشمل تأهيل الإصدار)، تعني Full Applicable Verification اكتمال مجموعة الأدلة المطلوبة الصالحة للحالة المتكاملة الفعلية وفق العقد المنطبق. يجوز الاحتفاظ بنتيجة CI Check مكتملة وناجحة حيث يفرض العقد المنطبق CI evidence، عندما يثبت استمرار صلاحيتها للحالة المتكاملة الفعلية وفق `DEC-033`، مع إعادة تشغيل كل Check تغيرت مدخلاتها أو تعتمد على حدث متغير أو لا يمكن إثبات استمرار صلاحيتها. لا يُقبل PASS بالـSHA أو تطابق الشجرة وحده، ولا بـPASS سابق على main أو تقرير المنفذ وحده حيث يفرض العقد المنطبق CI evidence. إن تعذر إثبات الصلاحية بطريقة موثوقة وبسيطة ضمن الآليات القائمة، أعد تشغيل الفحوص المتأثرة أو Full Applicable Gate كاملة. تأهيل الإصدار استثناء صريح: يستلزم Full Applicable CI وRelease Artifact Verification على exact candidate main SHA/target وفق `CI_WORKFLOW_STANDARD.md` §2.4.

## 6.3 Quality Invariant

هذا التغيير لا يلغي Review أو Testing أو Quality Gates أو Regression Protection أو شرط أن `main` لا يستقبل عملًا ناقصًا أو غير مثبت. ولا يفرض في المقابل Phase Draft أو Component أو **PR مستقلة لكل Work Unit** أو Verification أو Final Review منفصلة عندما لا تبررها Execution Topology أو المخاطر أو حد تكامل ذي معنى. لكن أي governed Work Branch غير افتراضية تُنشر فعليًا إلى GitHub تظل ملزمة بPR مرتبطة بها وفق `DEC-017` المركزي لمستودع `Maatify/php-engineering-standards` (سجل `PUBLISHED_GOVERNED_WORK_BRANCH_REQUIRES_PR_DECISION.md`، وليس قرارًا محليًا للمستهلك). تبقى الأدلة والمراجعة والتحقق مطلوبة بقدر العقد والـrisk الفعليين.

---

# 7. Standards Freeze أثناء Active Execution Train

عند بدء Phase أو Execution Batch/Train على Standards Snapshot مثبتة:

- تظل Snapshot هي الـBaseline طوال الـTrain.
- لا يفرض تحديث Upstream Standards Refresh فوريًا أو تلقائيًا.
- لا يحدث Refresh أثناء Phase نشطة إلا إذا طلبه المالك صراحة، أو وجد Security/Correctness Blocker مؤثر، أو كان التغيير الجديد مطلوبًا لإكمال Phase بشكل صحيح.
- تنتظر التحديثات غير الضرورية Boundary مناسبة بين Phases أو Trains.

---

# 8. اكتمال الـPhase والدمج إلى `main`

## 8.1 شروط اكتمال الـExecuted Phase ذات العمل الفعلي

لا تعتبر Phase مكتملة إلا بعد:

1. اكتمال Acceptance Criteria لكل Phase داخلة في الـBatch، وكل Work Unit مطلوبة، أو إثبات No-op لها.
2. اجتياز checks وGates المتأثرة والتصحيحات اللازمة ضمن الـWork Unit أو حد التكامل المختار.
3. اكتمال Documentation durable المرتبطة مباشرة بالـAcceptance عند الحاجة أو إثبات عدم الحاجة إليها.
4. اجتياز Full Applicable Gate وRegression Protection عند Meaningful Integration Boundary المختارة، مع حفظ phase-level traceability داخل الـBatch.
5. تنفيذ Direct Lead Acceptance Review لحد التكامل المعيّن. تكون Independent أو Separate Final Review مشروطة بالـrisk ولا تُنشأ لكل conceptual Phase تلقائيًا.
6. عدم وجود Public Contract أو Architecture أو Scope غير معتمد.
7. استيفاء بوابات التحقق الميكانيكي لجاهزية الدمج وسلامة الشجرة وفق §8.3.

تنطبق هذه الشروط على كل Phase ذات عمل فعلي وعلى Execution Batch التي تجمعها. أما الـPhase المثبتة بالكامل كـ`Execution No-op`، فتغلق فقط وفق Evidence شروط §5، ولا تنشئ Draft أو Full Applicable Gate أو PR أو Merge.

## 8.2 تقييم تأخر الفرع عن main وقواعد التزامن (Behind-Main Qualification & Concurrency)

### 8.2.1 القاعدة القاطعة لتأخر الفرع (Behind-Main Definitive Rule)

1. **تأخر الفرع عن `main` (Behind Main) ليس مانعًا تلقائيًا للدمج بمفرده.** في بيئات التطوير الموزعة وغير المتزامنة، يتقدم فرع `main` باستمرار نتيجة دمج فروع أخرى مستقلة؛ ولا يجوز معاملة هذا التقدم كسبب تلقائي يفرض إعادة ترتيب الفرع (Rebase) أو دمج `main` إليه قسرًا.
2. يُحظر فرض الـ Rebase أو الـ Merge المتكرر لمجرد أن واجهة GitHub تظهر الفرع "Behind Main" أو لتقليل عداد التأخر شكليًا؛ لأن فرض التحديث القسري دون مقتضى هندسي يؤدي إلى دوران غير مبرر (churn)، ويزيد مخاطر الأخطاء العرضية، ويعيد كتابة التاريخ، ويبطل الاختبارات والفحوصات المنفذة، ويهدر جهود المراجعة السابقة.
3. المعتمد هو **التقييم الموضوعي للاختلاف الفعلي والتبعيات والتعارضات**، لا مجرد المسافة الزمنية أو عدد الـ commits التي تأخر بها الفرع.

### 8.2.2 التقييم الإلزامي للاختلاف والتعارض (Mandatory Divergence Evaluation)

عندما يكون الفرع متأخرًا عن الـ Target Base (Behind > 0)، يجب تقييم أثر هذا التأخر ميكانيكيًا وهندسيًا عبر ثلاثة أبعاد إلزامية بالنسبة إلى الـ Target Base المعيّن (سواء كان `main` أو Phase Draft أو فرع تكامل أب):

1. **تعارض الملفات المباشر (File-Level Divergence):**
   - مقارنة نطاق الملفات المعدلة في الفرع بنطاق الملفات المعدلة على الـ Target Base منذ الـ Merge Base المشترك:
     ```bash
     # ملفات تغيرت على الـ Target Base منذ نقطة التفرع
     git diff --name-only "$MERGE_BASE..$TARGET_BASE_SHA"
     # ملفات تغيرت في فرع العمل
     git diff --name-only "$MERGE_BASE..$PR_HEAD"
     ```
   - إذا كانت مجموعتا الملفات منفصلتين تمامًا (Disjoint File Sets) دون أي تداخل في أي مسار ملف، ينتفي تعارض الملفات المباشر.
2. **التعارض الدلالي وانزياح العقود (Semantic Conflicts & Contract Shifts):**
   - حتى لو كانت مجموعات الملفات منفصلة، يجب فحص ما إذا كانت الـ commits التي دخلت الـ Target Base:
     - قد عدلت عقودًا عامة (Public Interfaces / Contracts) أو توقيعات دوال أو أصناف تشغيلية يستهلكها الفرع.
     - قد غيرت مخططات قواعد بيانات (Database Schemas / Migrations) أو جداول أو حقولًا مشتركة تؤثر على عمل الفرع.
     - قد عدلت افتراضات معمارية أو قواعد عمل أساسية يعتمد عليها الفرع.
   - إذا لم تتغير العقود أو المخططات المشتركة التي يستهلكها الفرع، ينتفي التعارض الدلالي.
3. **انزياح التبعيات وإعدادات التشغيل (Dependency & Configuration Shifts):**
   - فحص ما إذا كان تحرك الـ Target Base قد تضمن تحديثًا لملفات قفل التبعيات (`composer.lock` / `package-lock.json`) أو ترقية مكتبات خارجية تؤثر على الفرع، أو تعديلًا في إعدادات البيئة المشتركة أو مسارات CI يؤثر على سلوك الكود أو نتائج فحوصاته.
   - إذا بقيت التبعيات والإعدادات المشتركة المؤثرة متطابقة، ينتفي تعارض التبعيات.

### 8.2.3 حالات الحسم: متى يستمر العمل ومتى يُلزم التحديث

بناءً على التقييم الثلاثي في §8.2.2:

1. **الاختلاف النظيف غير المتعارض (Clean / Benign Divergence):**
   - إذا ثبت (أ) انفصال مسارات الملفات بالكامل، (ب) وعدم وجود انزياح في العقود أو المخططات المشتركة، (ج) وثبات التبعيات والبيئة المؤثرة؛ يُصنف التأخر كـ **Clean Divergence**.
   - في هذه الحالة:
     - **لا يلزم Rebase ولا يلزم دمج الـ Target Base.**
     - يستمر عمل الفرع ومراجعته بالتوازي دون أي تعطيل.
     - تظل نتائج الاختبارات والفحوصات السابقة سارية وقابلة للاعتماد وفق ضوابط §8.2.4.
     - يظل الفرع مؤهلًا للمضي قدمًا إلى بوابات جاهزية الدمج النهائي (§8.3) دون إجبار على التحديث.
2. **الاختلاف الجوهري والمعالجة المعمارية (Material Divergence & Bounded Remedies):**
   - عند وجود تعارض ملفات مباشر يمنع الدمج النظيف ميكانيكيًا، أو حدوث انزياح أو كسر في عقد عام أو schema يعتمد عليه الفرع، أو ترقية تبعيات تسبب انكسارًا سلوكيًا، أو صدور قرار صريح من المالك أو المساعد القائد بأن التباعد جوهري (Material Divergence)؛ لا يجوز إعلان الجاهزية للدمج قبل حسم هذا التباعد وإثبات سلامته.
   - **لا يُعد Rebase أو دمج الـ Base المستهدف الحل التقني الإلزامي الوحيد في كل حالة انزياح دلالي.** يحدد المساعد القائد والمالك المعالجة الهندسية المناسبة وفق بنية الـ topology:
     - (أ) **معالجة محصورة (Bounded Compatibility Fix):** تطبيق تصحيح توافقي داخل فرع العمل مع إبقاء نقطة التفرع وتاريخ الفرع سليمين دون تدوير غير ضروري.
     - (ب) **تكامل متتابع منظم (Ordered Sequential Integration):** تسلسل التكامل عبر PR تابعة أو وسيطة تسد الفجوة دون مساس بفرع العمل المكتمل.
     - (ج) **التحديث الصارم (Re-baselining):** لا يكون Rebase أو دمج الـ Base إلزاميًا إلا عندما يتعذر قبول الدمج المختار دونه هندسيًا أو عند وجود تعارض ملفات حقيقي يستحيل حله دونه.
   - يمنع تحويل التقييم المعماري إلى دوران قسري لتاريخ Git؛ ويظل تغيير الـ execution parent المعتمد خاضعًا لسلطة المالك وفق §2.1.

### 8.2.4 حدود التزامن بين الفروع والمراجعات ومتى تجب إعادة المراجعة

1. **استمرار العمل والمراجعة بالتوازي:**
   - يجوز للفروع المستقلة ذات النطاقات المنفصلة والعقود المستقلة الاستمرار في العمل والتطوير والمراجعة بالتوازي دون انتظار دمج بعضها البعض ودون التوقف عند كل commit يدخل الـ Target Base.
   - دمج فرع موازٍ إلى الـ Base لا يبطل الفروع الأخرى النشطة طالما كان الاختلاف نظيفًا (Clean Divergence) وفق §8.2.2.
2. **ضوابط صلاحية الأدلة وإعادة المراجعة وفق `DEC-033` المركزي لمستودع `Maatify/php-engineering-standards` (سجل `VERIFICATION_EVIDENCE_ACCEPTED_CONTENT_INTEGRITY_DECISION.md`، وليس قرارًا محليًا للمستهلك):**
   - تطبيقًا للمعيار الحاكم `DEC-033` المركزي لمستودع `Maatify/php-engineering-standards` (سجل `VERIFICATION_EVIDENCE_ACCEPTED_CONTENT_INTEGRITY_DECISION.md`، وليس قرارًا محليًا للمستهلك): يجب أن يُثبت أن أدلة التحقق المعتمدة (Verification Evidence) ما زالت صالحة للمحتوى النهائي الخاضع للقرار عند حدود Commit أو Direct Lead Acceptance أو Integration.
   - **إعادة التحقق المتأثر (Affected Verification):** إذا طرأ تغيير جوهري مادي على المحتوى (مثل تعديل الكود لحل تعارض، أو انزياح تبعيات يغير السلوك، أو تعذر إثبات استمرار الصلاحية)، يجب إعادة تشغيل التحقق المتأثر (Affected Verification) للمحتوى النهائي، دون فرض تشغيل حزمة كاملة (Full Suite) تلقائيًا بعد كل تغيير صغير، وتشغيل Full Applicable Verification عند Meaningful Integration Boundary كما يوجب العقد القائم.
   - **جواز إعادة استخدام الأدلة غير المتأثرة (Evidence Reuse):** إذا كان التغيير غير مؤثر ماديًا على صلاحية الدليل (مثل commit يضيف تقرير فحص أو توثيقًا منفصلًا فقط دون مساس بكود التشغيل أو مدخلات الاختبار، أو تحديث نسب/ancestry-only مع ثبات شجرة الكود والمدخلات والبيئة)، وكان بالإمكان إثبات استمرار صلاحية الدليل قطعيًا، يجوز إعادة استخدام الدليل السابق دون إجبار على إعادة تشغيل الفحوصات، تجنبًا للدخول في حلقة مفرغة (مثل اشتراط إعادة الفحص بعد كتابة تقرير الفحص).
   - **إلزامية Direct Lead Review طازجة عند حدود التكامل والتصحيح:** تظل Fresh Full Acceptance Review من المساعد القائد إلزامية عند حدوث remediation غيرت حالة سابقة أو عند حد التكامل المعيّن، لتقييم الحالة المتراكمة النهائية بالكامل، وهي مسؤولية مراجعة مستقلة عن إعادة تشغيل الاختبارات ميكانيكيًا عند ثبات صلاحيتها.
3. **متى لا تلزم إعادة الفحص أو المراجعة:**
   - إذا كان الفرع متأخرًا عن الـ Target Base وثبت أنه Clean Divergence دون تعديل على شجرة الكود أو كسر لمدخلات التحقق، فإن المراجعة المكتملة وأدلة التحقق المقبولة على exact PR HEAD تظل سارية وصالحة للاعتماد، ولا يبطل الدليل لمجرد تقدم الـ Base طالما لم يمس شجرة الفرع أو عقوده.

## 8.3 بوابات التحقق الميكانيكي لجاهزية الدمج وسلامة الشجرة (Mechanical Merge Readiness Gates & Tree Integrity)

قبل أن تصبح أي PR جاهزة للدمج النهائي بإذن المالك وفق §8.4، يجب استيفاء بوابات التحقق الميكانيكي الأربع التالية وإثباتها بالأدلة القطعية. يجوز إثبات الحقائق الأربع بأدلة authoritative بعيدة كافية (مثل بيانات GitHub PR API ونتائج CI الرسمية) عندما تثبت تلك الأدلة الحقائق المطلوبة بيقين مكافئ للأوامر المحلية؛ لا يُلزَم Lead بإعادة تشغيل الأوامر المحلية إذا ثبتت الحقائق بمصدر authoritative بعيد، مع الحفاظ على جميع متطلبات شجرة الكود المختبرة واستمرار الصلاحية وسلامة المساهمة وعدم وجود تعارض.

### البوابة 1: التحقق الميكانيكي من SHA الفعلي للـ Base من المستودع البعيد (Actual Remote Target Base SHA)

1. **حظر الاعتماد على المراجع المحلية العائمة:** يُحظر الاعتماد على أسماء الفروع المحلية العائمة أو مراجع التتبع المحلية المنعزلة (مثل `origin/${TARGET_BRANCH}`) وحدها دون إثبات طزاجتها؛ إذ قد تكون متأخرة عن حقيقة المستودع البعيد على GitHub.
2. **استعلام الحقيقة البعيدة (Remote Truth):** يجب التحقق ميكانيكيًا من Commit SHA الفعلي للـ Base المستهدف في المستودع البعيد:
   ```bash
   # استعلام SHA الفعلي للـ target branch من المستودع البعيد مباشرة:
   TARGET_BASE_SHA=$(gh pr view "$PR_NUMBER" --json baseRefOid --jq .baseRefOid 2>/dev/null || git ls-remote origin "refs/heads/${TARGET_BRANCH}" | cut -f1)
   # أو بعد تحديث صريح ومثبت لمراجع التتبع: git fetch origin "${TARGET_BRANCH}" && TARGET_BASE_SHA=$(git rev-parse "origin/${TARGET_BRANCH}")
   ```
3. **تثبيت المرجع والعمومية:** يُثبت هذا الـ `TARGET_BASE_SHA` كقيمة غير قابلة للتغيير طوال عملية فحص التباعد وجاهزية الدمج. ينطبق ذلك على أي target branch معتمد (`main`، أو Phase Draft، أو Umbrella). ويجب إعادة التحقق من ثباته قبل إعلان القبول النهائي؛ فإن تحرك الـ Base البعيد، يعاد تقييم الطزاجة والتباعد.

### البوابة 2: تحديد الـ Merge Base وقياس التباعد بدقة (Merge Base Determination)

1. استخراج نقطة التفرع المشتركة الفعلية بدقة بين الـ PR HEAD والـ `TARGET_BASE_SHA` المعتمد:
   ```bash
   MERGE_BASE=$(git merge-base "$TARGET_BASE_SHA" "$PR_HEAD")
   ```
2. استخراج عداد الـ commits المتقدمة والمتأخرة بدقة:
   ```bash
   # عداد التأخر والتقدم: Behind / Ahead
   git rev-list --left-right --count "$TARGET_BASE_SHA...$PR_HEAD"
   ```
3. إذا كان عداد التأخر صفرًا (Behind = 0)، يكون الفرع محدثًا بالكامل (Fast-Forward Candidate).
4. إذا كان عداد التأخر أكبر من صفر (Behind > 0)، يطبق التقييم الإلزامي في §8.2: إذا صنف Clean Divergence يجوز المتابعة إلى البوابتين 3 و4؛ وإن كشف التقييم عن Material Divergence، تطبق المعالجة المعمارية المناسبة وفق §8.2.3 وإثبات صلاحيتها قبل إعلان الجاهزية.

### البوابة 3: التحقق المستقل من شجرة الكود المختبرة وفق `DEC-033` المركزي (Independent Tested Tree Verification)

1. **منع الإثبات الدائري والفصل بين Candidate Tree والشجرة المختبرة (Non-Tautological Proof):**
   - قراءة شجرة الـ PR HEAD الحالية (`PR_HEAD^{tree}`) تمثل شجرة المرشح (`CANDIDATE_PR_TREE`)، وإعادة تسميتها "tested" دون إسناد لسجل الفحص الفعلي لا يشكل إثباتًا مستقلاً على خضوعها للفحص.
   - يجب تسجيل مصدر أدلة الفحص بوضوح عبر تحديد commit التشغيل الفعلي (`EVIDENCE_TESTED_COMMIT`) واستخراج شجرته (`EVIDENCE_TESTED_TREE`):
     ```bash
     EVIDENCE_TESTED_TREE=$(git rev-parse "${EVIDENCE_TESTED_COMMIT}^{tree}")
     CANDIDATE_PR_TREE=$(git rev-parse "${PR_HEAD}^{tree}")
     ```
2. **التحقق من سلامة المحتوى واستمرار الصلاحية وفق `DEC-033` المركزي لمستودع `Maatify/php-engineering-standards`:**
   - إذا تطابق المعرفان (`EVIDENCE_TESTED_TREE == CANDIDATE_PR_TREE`)، يثبت بالبايت أن محتوى كود الـ PR لم يتغير منذ إجراء الفحوصات.
   - إذا اختلف المعرفان، يطبق عقد `DEC-033` المركزي (سجل `VERIFICATION_EVIDENCE_ACCEPTED_CONTENT_INTEGRITY_DECISION.md`):
     - إذا كان الاختلاف ناتجًا عن تغيير غير مؤثر ماديًا في كود الإنتاج أو السلوك (مثل commit توثيقي، أو تحديث تقرير فحص، أو تعديل نسبي/وصفي لا يمس الكود المفحوص، أو تباعد سلالي مع ثبات الشجرة والمدخلات)، مع توثيق إثبات استمرار الصلاحية (Continued Validity Proof)، يجوز إعادة استخدام الدليل (Evidence Reuse) دون إلزام إعادة التشغيل الميكانيكي لكل الفحوصات غير المتأثرة لمجرد اختلاف الـ Commit SHA.
     - إذا كان التغيير ماديًا يمس السلوك أو تعذر إثبات استمرار الصلاحية، تبطل الأدلة السابقة وتلزم إعادة تشغيل الفحوصات المتأثرة (Affected Verification) على `CANDIDATE_PR_TREE`.

### البوابة 4: إثبات سلامة الدمج وعدم التشويه عبر الدمج المكتمل (Complete Merge & Application Proof)

1. **في حالة Fast-Forward أو Squash لفرع محدث (Behind = 0):**
   - تطابق الشجرة المدمجة على الـ Base الناتج شجرة `PR_HEAD^{tree}` تلقائيًا، دون مخاطر لتعارض ثلاثي الأطراف.
2. **في حالة الدمج مع وجود تأخر نظيف (Clean Divergence مع Behind > 0):**
   - **طبيعة الشجرة الناتجة:** الشجرة الناتجة عن الدمج (`RESULTING_MERGE_TREE`) تجمع بين تغييرات الـ Base المستقلة وتغييرات الـ PR؛ وبالتالي فإن قيمتها الإجمالية **لا تطابق** بالضرورة شجرة `PR_HEAD^{tree}` بمفردها، ولا يجوز اشتراط التطابق الكامل لمجمل المستودع بين فروع اختلفت قواعدها.
   - **أمر الفحص الحديث المعتمد (Git >= 2.38):**
     يُحظر استخدام صيغة `git merge-tree` الثلاثية القديمة (`git merge-tree <base> <branch1> <branch2>`) لأنها قد تنتهي بخروج 0 رغم وجود تعارضات محتوى حقيقية. كما يُحظر فرض وسيط `--merge-base` في أمر الدمج؛ لأن `--merge-base` لم يظهر إلا في Git 2.40، وتجاوزه يعطل حساب Git التلقائي لنقاط الدمج المتعددة (Multiple Merge Bases / recursive virtual merge base) ويحذر توثيق Git الرسمي من أنه قد ينتج دمجاً مختلفاً ويفقد تغييرات.
     الصيغة الحديثة المعتمدة هي احتساب الدمج الثلاثي المكتمل تلقائياً في الذاكرة:
     ```bash
     # احتساب شجرة الدمج الثلاثي الكامل في الذاكرة دون وسيط --merge-base
     RESULTING_MERGE_TREE=$(git merge-tree --write-tree "$TARGET_BASE_SHA" "$PR_HEAD")
     MERGE_STATUS=$?
     ```
     - **دلالة كود الخروج:**
       - **الخروج 0 (Clean Merge):** دمج نظيف وناجح تماماً دون تعارضات؛ يطبع الأمر معرف شجرة الدمج الناتجة (`RESULTING_MERGE_TREE`) في السطر الأول.
       - **الخروج 1 (Conflict):** وجود تعارضات حقيقية مانعة للدمج (تعارض محتوى، تعارض إعادة تسمية، تعارض ملف/مجلد، أو ملفات ثنائية). يطبع الأمر تفاصيل ومسارات التعارض إلى `stdout`. يُمنع الاعتماد الحصري على البحث النصي عن علامات التعارض (`<<<<<<<`) كبديل لكود الخروج.
       - **الخروج > 1 (Tooling / Fatal Error):** خطأ في الأداة، وسيط غير صالح، أو إشارة إلى commit/ref غير موجود.
     *(ملاحظة: يبقى `git merge-base "$TARGET_BASE_SHA" "$PR_HEAD"` أو `git merge-base --all` وسيلة مستقلة لإثبات الـ ancestry وحساب عداد behind/ahead في البوابة 2، وليس تجاوزاً قسرياً لخوارزمية دمج `git merge-tree`).*
   - **البديل العازل عبر Worktree مؤقت منفصل (لإصدارات Git < 2.38 أو التحقق المنعزل المستقل):**
     إذا كانت أداة Git أقدم من 2.38 ولا تدعم `--write-tree`، أو عند الرغبة في إجراء trial merge حقيقي منعزل، **يُمنع منعاً باتاً** التبديل المباشر في نفس مساحة العمل الحالية (مثل `git checkout --detach`) لما يسببه ذلك من تبديل الـ HEAD الفعلي وتعطيل العمل أو فشله مع التعديلات غير المحفوظة. يجب استخدام مساحة عمل مؤقتة منفصلة ومستقلة (Disposable Separate Worktree) مع ضمان التنظيف الكامل:
     ```bash
     # 1. إنشاء مساحة عمل مؤقتة معزولة تماماً في مسار منفصل
     TEMP_WORKTREE=$(mktemp -d /tmp/git-trial-merge.XXXXXX)
     git worktree add --detach "$TEMP_WORKTREE" "$TARGET_BASE_SHA"

     # 2. تنفيذ محاكاة الدمج المنعزلة داخل الـ Worktree المؤقت دون التأثير على مساحة العمل الأصلية
     set +e
     git -C "$TEMP_WORKTREE" merge --no-commit --no-ff "$PR_HEAD" >/dev/null 2>&1
     TRIAL_STATUS=$?
     set -e

     if [ "$TRIAL_STATUS" -eq 0 ]; then
         # استخراج معرف شجرة الدمج الناتج من الـ index المؤقت المعزول
         RESULTING_MERGE_TREE=$(git -C "$TEMP_WORKTREE" write-tree)
     fi

     # 3. التنظيف الإلزامي الشامل للـ Worktree المؤقت فور الانتهاء
     git worktree remove --force "$TEMP_WORKTREE"
     rm -rf "$TEMP_WORKTREE"
     ```
     - **ضمانات العزل في البديل المؤقت:**
       - تبقى مساحة العمل الأصلية (HEAD الحالي، والـ Index، والتعديلات غير المحفوظة في ملفات العمل) نظيفة ومحفوظة بنسبة 100% دون أي تغيير.
       - يتم التخلص من مساحة العمل المؤقتة وسجلاتها في Git بالكامل فور الانتهاء (`git worktree remove --force`).
   - **إثبات سلامة المساهمة وعدم التشويه:**
     التحقق من أن الفارق الذي تدخله شجرة الدمج على الـ Base المستهدف:
     `git diff "$TARGET_BASE_SHA" "$RESULTING_MERGE_TREE"`
     يطابق بالضبط مساهمة فرع العمل المفحوصة والمراجعة:
     `git diff "$MERGE_BASE" "$PR_HEAD"`
     على كافة المسارات التي يمسها الفرع، مع بقاء المسارات المستقلة التابعة للـ Base سليمة ودون أي حذف أو تشويه صامت.
3. لا تُعلن جاهزية الـ PR للدمج ما لم تجتز هذه البوابات الميكانيكية بالكامل وتُسجل أدلتها بوضوح في وصف الـ PR أو سجل الفحص. ويظل تشغيل Full Applicable Gate بعد الدمج إلزاميًا عند Meaningful Integration Boundary؛ ويعني ذلك اكتمال جميع الأدلة المطلوبة الصالحة للشجرة الفعلية بعد الدمج وفق عقد `DEC-033` والآليات القائمة، دون إلزام إعادة تشغيل كل Job تلقائيًا ما ثبتت صلاحيتها؛ تبقى push CI trigger والـstable fail-closed aggregate gate إلزاميتين حيث يفرضهما عقد CI المنطبق، وتبقى أدلة المصالحة الفعلية (وفق `DEC-041`) إلزامية.

## 8.4 الدمج النهائي

1. يمنع إدخال أي Work Unit أو Documentation أو Fix غير مكتملة أو غير مراجعة مباشرة إلى `main`.
2. بعد اكتمال حد التكامل المعيّن للـExecution Batch وكل Gates وReviews وبوابات التحقق الميكانيكي المنطبقة وفق §8.3، يكون الحد نفسه جاهزًا للدمج.
3. يظل كل GitHub Merge، بما في ذلك Component PR إلى Phase Draft وPhase Draft أو Batch Integration Boundary إلى `main`، مشروطًا بـOwner authorization صريحة. لا توجد Standing Merge Authority للـLead.
لا يشكل دمج حد التكامل إلى `default branch` بحد ذاته `Standards Adoption` أو `Standards Upgrade`. وتظل `Standards Adoption` و`Standards Upgrade` محكومتين حصريًا بـ`STANDARDS_ADOPTION_STANDARD_AR.md`.
4. إذا ضمت Work Branch/PR واحدة عدة Phases، يجوز أن تنتج Squash Commit واحدة إلى `main`، بشرط أن تكون Commits الـBranch وتوثيق الـPR قد حافظا على phase-level traceability لكل Phase وlogical milestone قبل الدمج.
5. كل Merge إلى Parent/Umbrella نشطة يخضع بعده لـPost-Merge Reconciliation Gate في §2.4 قبل بدء عمل sequential/dependent جديد من الـParent الناتجة.
6. **التحقق بعد الدمج إلى `main` (Post-Merge Main Verification):** بعد إتمام GitHub Merge المصرح بها من المالك إلى `main` بأي طريقة مسموحة (`merge` أو `squash` أو `rebase`)، يجب على Technical Lead إثبات الـactual integration result من المصدر البعيد وفق الطريقة المستخدمة: Merge Commit لطريقة `merge`، وSquash Commit لطريقة `squash`، وCommit(s) الناتجة عن `rebase` كما تبلغها GitHub، باستخدام آخر Commit مُعاد تأسيسها (rebased) كنتيجة التكامل. لا يُشترط Merge/Squash Commit غير موجودة في طريقة `rebase`، وتُسجل هويات Commits الناتجة الجديدة ولا تُعامل كـPR HEAD القديمة. ثم يُثبت result Tree، ويُتحقق أن **المساهمة المقبولة في المراجعة** وصلت إلى الناتج دون حذف أو تغيير أو إضافة مادية غير مراجعة، حتى عندما ينشئ `rebase` هويات Commits مختلفة عن PR HEAD المراجعة. تستخدم Whole-Tree equality عندما تبررها ancestry وtopology الفعلية، وتستخدم changed-path Git Blobs/patch equivalence أو ما يعادلها مع سلامة التغييرات المستقلة عند Clean Divergence أو Rebase؛ ولا يُشترط تطابق شجرة PR الكاملة مع `main` التي تلقت تغييرات مستقلة. إذا تقدم `main` بعد هذا الدمج وقبل المصالحة، تُحدد نتيجة هذا التكامل المعين وشجرتها من تاريخ PR/Commits غير القابل للتغيير، ويُثبت احتواء `main` الحالية عليها؛ ولا تُعتبر `main` الحية الأحدث حالة التكامل السابق المباشر. إثبات `git merge-tree` السابق للدمج ليس إثبات دمج حدث بالفعل. عند Material discrepancy لا يُعلن reconciliation PASS، ويطبق `DEC-033` وقواعد الـintegration/verification القائمة. هذا ليس Full Suite Gate جديدًا عند كل Squash أو Rebase، ولا يوجب إعادة اختبارات بلا مبرر لمجرد تغير الـSHA، ولا يعني نشرًا أو Release أو Migration.

عندما لا توجد Phase Draft منفصلة، يظل أي GitHub Merge من Work Branch/Batch Integration Boundary مشروطًا بـOwner authorization صريحة؛ لا ينشئ ذلك دورة PR مستقلة لكل Phase.

لا يوجد Phase-to-main Merge أو owner merge ceremony للـPhase المثبتة كـ`Execution No-op`، لأنها لا تنشئ Draft أو Commit أو PR أصلًا.

## 8.5 Git History المستهدف

يظل تاريخ `main` نظيفًا ومفاهيميًا، بينما تحفظ الـBranch والـPR والتوثيق traceability التفصيلية. داخل PR نفسها يكون الوصف current-state snapshot قابلة للاستئناف، بينما تحفظ الـtimeline التاريخ التنفيذي material دون تحويل الوصف إلى diary:

```text
Execution Batch 1 — Phase A + Phase B — complete
Execution Batch 2 — Phase C — complete
```

ولا يتحول إلى سجل تفصيلي لكل Work Unit أو Gate داخل Phase.

---

# 9. الصلاحيات والتوافق

- يظل مالك المشروع صاحب القرار النهائي في الهدف، والأولوية، والـArchitecture الجوهرية، وقرارات Public Contract الجوهرية، وتوسيع Scope المؤثر، واعتماد Execution Compaction عندما يغير Phase Boundaries، ودمج Phase Draft إلى `main`، وTag، وRelease، وPublishing.
- بعد اعتماد Scope الـPhase أو Execution Batch من المالك، يجوز للمساعد القائد إدارة دورة التنفيذ داخل النطاق، عندما تكون الأدوات والصلاحيات متاحة، دون الرجوع للمالك عند كل Micro-step، بما يشمل تقسيم Work Units عند الحاجة، وفهم dependencies، واختيار المنفذين، وتشغيل الوحدات المستقلة بالتوازي عندما يثبت أن صافي الزمن أقل، وإعادة استخدام السياق، وفتح وإدارة Branches/PRs اللازمة فقط، ومراجعتها، وطلب Fixes، وإعادة Verification، واعتماد Component مستقل إن وجد.
- لا تمنح هذه الصلاحية للمساعد القائد أو أي Lead Standing Merge Authority؛ **كل GitHub Merge يحتاج Owner authorization صريحة**. ولا يجوز تغيير Architecture أو Policy أو Public Contract جوهري أو توسيع Scope مؤثر أو Tag/Release/Publish من نفسه.
- لا يحصل المنفذ تلقائيًا على Merge Authority لمجرد أن المساعد القائد يملك إدارة الـPhase. يظل Merge إلى `main` للمالك، ويظل تنفيذ المنفذ محصورًا في التكليف المحدد.
- تطبق صلاحيات Git التفصيلية وقواعد Amend وForce Push وStaging من `AI_COLLABORATION_WORKFLOW_AR.md` دون تعارض مع هذا المعيار.

---

# 10. سجل تغييرات المعيار

> **توضيح مرجعي (Issue #149):** كل معرف `DEC-###` في هذا السجل التاريخي يشير إلى قرار مركزي في `Maatify/php-engineering-standards` وليس إلى قرار محلي للمستهلك. هذا التوضيح لا يعيد كتابة التاريخ ولا يغير نطاق أي إصدار مذكور.

## `5.1.0`

- Issue #242 (`F242-02`): (1) §6.2: توضيح أن Full Applicable Verification عند التكامل العادي (لا يشمل تأهيل الإصدار) تعني اكتمال مجموعة الأدلة المطلوبة الصالحة وفق العقد المنطبق؛ يجوز الاحتفاظ بنتيجة CI Check مكتملة وناجحة حيث يفرض العقد المنطبق CI evidence عند إثبات استمرار صلاحيتها وفق `DEC-033`؛ لا يُقبل PASS بالـSHA أو تطابق الشجرة أو تقرير المنفذ وحده حيث يفرض العقد المنطبق CI evidence؛ تأهيل الإصدار استثناء صريح. (2) §8.3 البوابة 4 البند 3: توضيح أن Full Applicable Gate بعد الدمج يعني اكتمال جميع الأدلة المطلوبة الصالحة للشجرة الفعلية بعد الدمج وفق `DEC-033`؛ تبقى push CI trigger والـstable fail-closed aggregate gate إلزاميتين حيث يفرضهما عقد CI المنطبق، وتبقى أدلة المصالحة الفعلية (وفق `DEC-041`) إلزامية. التصنيف `NORMATIVE / BACKWARD_COMPATIBLE_CONTRACT_CHANGE` (Minor).
- Issue #243 (F243-04): تعديل استثناء Coherent Internal Batch في Same-PR Sequential Transition Gate (§2.4): يجوز الاستمرار في تنفيذ الوحدات ضمن Batch مصرح بها موحدة تشكل مبادرة هندسية متماسكة (سواء بتبعيات مباشرة أو بانتماء واضح لنفس النتيجة المحددة) بعد التحقق من استيفاء prerequisites دون اشتراط Lead Acceptance كاملة عند كل وحدة داخلية. يبقى Lead Acceptance الكامل عند الحد الهندسي الحقيقي للـBatch ككل وفق Gates المنطبقة. لا يجوز استخدام الاستثناء لتجاوز Integration Boundary حقيقية أو قرار Owner أو dependency معروفة ضارة. التصنيف `NORMATIVE / BACKWARD_COMPATIBLE_CONTRACT_CHANGE` (Minor؛ توسعة صلاحيات متوافقة، يُمتص في Minor القائم).
- Issue #243 (F243-06): إضافة resume point قبل PR في §3.1: قبل إنشاء PR تكون Issue المرتبطة (عند وجودها) المرجع الأولي للاستئناف؛ بعد فتح PR تصبح هي المرجع canonical الأساسي. تكون PR الفعلية على GitHub المرجع canonical لاستئناف العمل والتحقق من حالة الـdependencies والـWaves الفعلية. التصنيف `CLARIFICATION / NO_CONTRACT_CHANGE` (Patch؛ يُمتص في Minor القائم).
- Issue #243: إضافة بند سجل دورة حياة Issue في §3.1 (استخدام Issue كـindex استئناف عند تعدد PRs، لا تكرار كل تحديثات التنفيذ فيها). التصنيف `CLARIFICATION / NO_CONTRACT_CHANGE` (Patch؛ يُمتص في Minor القائم).
- Issue #243: إضافة بند §8.3 — جواز إثبات الحقائق الأربع لجاهزية الدمج بأدلة authoritative بعيدة كافية (GitHub PR API ونتائج CI)؛ لا إلزام بإعادة الأوامر المحلية مع الحفاظ على كل متطلبات شجرة الكود المختبرة واستمرار الصلاحية وسلامة المساهمة وعدم التعارض. التصنيف `NORMATIVE / BACKWARD_COMPATIBLE_CONTRACT_CHANGE` (Minor؛ توسعة صلاحيات متوافقة، يُمتص في Minor القائم).
- التصنيف التراكمي `NORMATIVE / BACKWARD_COMPATIBLE_CONTRACT_CHANGE` (Minor): جميع تغييرات Issue #242 وIssue #243 توسعات للصلاحيات أو توضيحات — لا التزامات إلزامية جديدة تُضاف على implementations متوافقة سابقًا مع Frozen Baseline `5.0.0`. Frozen Version Baseline `5.0.0` (exact artifact blob `c1bbc75d7de3c66bc56f1a42ee7b90dbe9366f45`, proven by a Completed VALID consumer Upgrade at upstream Adoption Commit `14505abd4e3790a02c0e0830aa3bd273ebbc0e70` (identity withheld per `DEC-042`)). Mutable Candidate `5.1.0`. الاعتماد النهائي للمرشح خارج هذه المسودة.

## `5.0.0`

- تنفيذ Issue #166 (التابع لـ Issue #152): إضافة §8.4 البند 6 (Post-Merge Main Verification) وفق `DEC-041`، وتغطي طرق `merge` و`squash` و`rebase` (هويات Commits الناتجة عن Rebase) وتقدم `main` قبل المصالحة. التصنيف `NORMATIVE / BREAKING_CONTRACT_CHANGE`، وهو التصنيف الأعلى نفسه القائم؛ تبقى Mutable Candidate `5.0.0` المحسوبة مرة واحدة من خط الأساس المجمد `4.0.0` دون Bump إضافي. لا Freeze ولا Version Finalization ولا Adoption.
- تنفيذ Issue #156 (التابع لـ Issue #152) ومعالجة مراجعة Lead (F160-01 إلى F160-06):
  - **Standard ID:** `std-github-phase-stack-workflow`
  - **Standard Version:** `5.0.0` (Mutable Candidate Version مؤقتة محسوبة من خط الأساس المجمد `4.0.0` ذي الـ Blob المعتمد `f96f94a7be5a90caea629ad4fa5051819084859c` والمطابق لدى المستهلكين المعتمدين).
  - **Change Nature:** `NORMATIVE`.
  - **Compatibility Impact:** `BREAKING_CONTRACT_CHANGE` (حساب Candidate على أساس Major من خط الأساس المجمد `4.0.0`). يرتكز هذا التصنيف إلى أن إضافة بوابات تحقق ميكانيكية ملزمة لجاهزية الدمج (الاستعلام عن الحقيقة البعيدة لـ Base SHA، تحديد Merge Base بدقة، التحقق المستقل من شجرة الكود المختبرة تحت DEC-033، واعتماد الدمج الثلاثي المكتمل عبر `git merge-tree --write-tree` مع التدقيق الصارم لكود الخروج) تفرض شروطًا وإجراءات ملزمة جديدة على مسارات عمل PRs كانت تعتبر مكتملة ومتوافقة سابقًا. تظل هذه النسخة مرشحًا مؤقتًا خاضعًا للمراجعة، دون إقرار أي تجميد أو إصدار نهائي في هذه المرحلة.
  - **Behind-Main Qualification (§8.2):** تثبيت القاعدة القاطعة بأن تأخر الفرع عن `main` ليس مانعًا تلقائيًا للدمج ولا يبرر فرض Rebase أو Merge بمفرده؛ واعتماد التقييم الثلاثي الإلزامي للاختلاف (تعارض الملفات المباشر مع تعميم التسمية للـ Target Base، التعارض الدلالي وانزياح العقود، انزياح التبعيات وإعدادات التشغيل).
  - **المعالجة المعمارية للتباعد الجوهري (§8.2.3):** إزالة فرض Rebase أو Merge كحل تقني وحيد إجباري عند حدوث تباعد دلالي، وإتاحة المعالجة المحصورة (Bounded Compatibility Fix) أو التكامل المتتابع المنظم، وقصر إلزامية Re-baselining على الحالات التي يتعذر قبول الدمج المختار دونها هندسيًا.
  - **صلاحية الأدلة وحدود التزامن وفق `DEC-033` (§8.2.4):** مطابقة القواعد مع `DEC-033` بالسماح الصريح بإعادة استخدام الأدلة غير المتأثرة التي يثبت استمرار صلاحيتها قطعيًا (مثل commits التوثيق/التقارير أو ancestry-only مع ثبات شجرة الكود)، وتخصيص إعادة الفحص للتحقق المتأثر (Affected Verification) عند التغيير المادي، مع الحفاظ على إلزامية Fresh Full Acceptance Review من المساعد القائد عند حدود التكامل والتصحيح.
  - **بوابات الجاهزية الميكانيكية وسلامة شجرة الكود (§8.3):**
    - استعلام الحقيقة البعيدة لـ `TARGET_BASE_SHA` عبر GitHub API / `ls-remote` / fetch لمنع الاعتماد على مراجع التتبع المحلية المنعزلة التي قد تكون متأخرة.
    - استخراج شجرة الفحص بصورة مستقلة عن شجرة المرشح لمنع الإثبات الدائري.
    - تصحيح عقد `git merge-tree` باعتماد الأمر الحديث `--write-tree` مع التحقق الصارم من كود الخروج (0 للدمج النظيف، 1 للتعارضات الحقيقية) مع بديل الدمج المنعزل.
    - توضيح أن الشجرة الناتجة عن دمج فرع متأخر نظيفًا تجمع تغييرات الـ Base والـ PR، وإثبات السلامة بمطابقة فارق المساهمة (`diff $TARGET_BASE_SHA $RESULTING_MERGE_TREE` مقابل `diff $MERGE_BASE $PR_HEAD`).
- Issue #149: توضيح مرجعي فقط لمعرفات `DEC-###` لتشير صراحةً إلى قرارات `Maatify/php-engineering-standards` المركزية لا إلى قرارات المستهلك المحلية، دون تغيير أي Obligation أو Permission ودون اعتماد على `docs/decisions/` داخل المستهلك. التصنيف `CLARIFICATION / NO_CONTRACT_CHANGE` (Patch)؛ بعد تجميعه مع الأثر الأعلى القائم (`NORMATIVE / BREAKING_CONTRACT_CHANGE / Major`) من Frozen Version Baseline `4.0.0` تظل Mutable Candidate `5.0.0` دون Bump إضافي. لا Freeze ولا Version Finalization ولا Adoption.

## `4.0.0`

- تطبيق `DEC-016`: إضافة PR current-state / Same-PR Sequential Transition / Post-Merge Reconciliation Gates داخل topology التنفيذ والتكامل.
- إلزام Child→Parent/Umbrella propagation بعد الدمج بتثبيت resulting parent HEAD، historical completion milestone، وتحديث parent/child current-state metadata قبل بدء sequential/dependent work جديد من الـParent.
- تثبيت فصل PR body كحالة حالية عن GitHub timeline كتاريخ تنفيذي، مع الحفاظ على `Phase ≠ Branch ≠ PR` وعدم فرض micro-PRs أو تغيير Owner-only GitHub Merge authority.
- تطبيق `DEC-017`: تثبيت pairing إلزامية بين أي published non-default governed work branch والـPR الصحيحة، مع إبقاء عدة Work Units قابلة للمشاركة في Branch/PR واحدة وعدم إنشاء Branch/PR للـNo-op.
## `3.0.1`

- توضيح أن Merge إلى default branch لا يعني Standards Adoption؛ تظل آلية Adoption مملوكة حصريًا لـ`STANDARDS_ADOPTION_STANDARD_AR.md`.
- توضيح أن Phase Stack يملك Phase topology وlifecycle وIntegration Boundary، بينما تظل detailed Git-operation permissions مملوكة لـ`AI_COLLABORATION_WORKFLOW_AR.md`.

## `3.0.0`

- تثبيت أحدث حالة فعلية لـ`main` كمرجع freshness وdivergence فقط، مع إبقاء التنفيذ على الـauthorized stack parent أو Integration Boundary وعدم تحويل تحرك `main` إلى execution parent تلقائي.
- اعتماد topology متناسبة مع المخاطر والتبعيات بدل الفروع وPRs الاحتفالية الإلزامية، مع دعم dependency graphs وExecution Waves وFinal Review عند الحاجة الفعلية.
- إلزام Full Applicable Gate عند Meaningful Integration Boundary، واشتراط Owner authorization صريحة لكل GitHub Merge، مع نفي Standing Merge Authority عن الـLead.
- إلزام `Fresh Full Acceptance Review` بعد remediation وقبل أي Integration Boundary ذات معنى.

## `2.2.0`

- ربط أي remediation تغيّر حالة سبق رفضها أو طلب تعديلها بـ`Fresh Full Acceptance Review` قبل الدمج إلى أي Integration Boundary، مع إحالة مسؤولية المراجعة إلى معيار AI Collaboration.

## `2.1.0`

- تثبيت الفصل المفاهيمي `Phase ≠ Branch ≠ PR` وإضافة `Execution Batch` كوحدة تسليم قد تضم عدة Roadmap Phases مترابطة.
- تفضيل إعادة استخدام السياق على التوازي الاصطناعي، وقصر parallel execution على الحالات المستقلة التي يكون فيها صافي زمن التسليم أقل بعد احتساب كلفة الفهم والإعداد والمراجعة وCI والتكامل.
- منع micro-branching وmicro-PRs غير الضرورية، وإبقاء Runtime والاختبارات والتوثيق والـverification المرتبطة مباشرة داخل Batch وWork Branch واحدة متى كان ذلك آمنًا.
- توضيح أن Phase Draft وحد تكامل اختياريان على مستوى الـBatch، مع إبقاء Phase Draft → `main` owner-only وGitHub Squash Merge وStanding Execution Authority وdependency-aware Waves وNo-op وQuality Gates دون تغيير.
- تركيز Full CI عند Work Batch مهمة أو Phase Draft أو Final Integration بدل تكراره بعد كل Commit أو تعديل صغير بلا سبب risk/dependency.

## `2.0.0`

- استبدال Strict Sequential Stack بنموذج Dependency-Aware Phase Train وExecution Waves.
- اعتماد Vertical Work Units، وتحويل Verification وFinal Review إلى Gates ما لم تنتجا تغييرًا مستقلًا.
- اعتماد Consolidated Required Fixes ومنع No-op Components وBaseline Reconciliation وPhase/Roadmap Compaction.
- اعتماد Component Gate وPhase Integration Gate مع الحفاظ على Full Required Verification قبل `main`.
- إضافة Standards Freeze أثناء Active Execution Train.
- تثبيت Standing Execution Authority للمساعد القائد داخل Phase بعد اعتماد Scope، مع إبقاء سلطة الدمج إلى `main` للمالك.

## `1.0.0`

- الإصدار الأول لنظام Phase Stack ودورة فروع الـPhase Draft والـComponents والدمج النهائي.
