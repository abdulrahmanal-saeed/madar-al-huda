# وثائق البنية الموحدة لإنتاج المحتوى التعليمي — مدار الهدى

> **الحالة:** الرؤية العامة والقرارات أدناه معتمدة من المالك في 2026-12-14. التجربة المحدودة (09) قيد التنفيذ. لا إنتاج جماعي ولا نشر للعامة.
> **الإصدار:** v2 — 2026-12-14. يحل محل مسودات v1 (2026-12-13) المحفوظة على Google Drive بصيغة `.md`.
> **المرحلة:** تجربة محدودة (خمس جلسات) في بيئة معزولة. لا تعديل لقاعدة بيانات الإنتاج، ولا دمج، ولا نشر.

## القرارات المعتمدة (2026-12-14)

قرارات المالك بعد مراجعة v2 (مسجلة أيضًا في [`plan/DECISIONS.md`](../../plan/DECISIONS.md) تحت D-22 إلى D-27):

1. اعتماد البنية بست طبقات (A مصادر، B رسم معرفي، C تأليف، D مراجعة، E محتوى تعليمي منشور، F تجربة المستخدم).
2. العلاقات مدخلات للتأليف وليست بديلًا عنه. تبقى كل العلاقات الحالية، ولا تُعرض العلاقات الداخلية أثناء القراءة. قسم «محتوى ذو صلة» اختياري ويأتي بعد نهاية الدرس فقط.
3. مخزن موحد ومستقل للمحتوى التعليمي المؤلَّف يدعم الإصدارات والمراجعات والمعرّفات الثابتة، **بإعادة استخدام البنية القائمة** (رؤوس ومراجعات جلسات الرحلات) دون نظام مكرر.
4. مراجعة شرعية ولغوية قبل أي نشر للعامة. لا توليد بالذكاء الاصطناعي وقت القراءة.
5. تطوير كتلة `lesson` بالتوازي في فرع وبيئة اختبار معزولين. لا دمج لـ PR #311 ولا لأي PR بغير أمر المالك.
6. لا إنتاج جماعي قبل اعتماد نتائج التجربة.
7. **سياسة الحديث:** حالة نشر سجل الحديث داخل المنصة لا تحدد صحته. إن كان السجل الداخلي مسودة يجوز إيراد الحديث من مصدره الأصلي الموثوق بعد التحقق من النص والمصدر والرقم بحسب المرجع المستخدم والدرجة عند الحاجة وصحة الاستدلال. لا يُحوَّل إلى «بالمعنى» لمجرد أن السجل مسودة. الإحالة غير المحلولة لا تُستخدم قبل التحقق من مصدر موثوق، ولا يُستبدل حديث بآخر بصمت، وما فشل التحقق منه يُسجَّل ويُستبعد. (يحل محل القاعدة 3 القديمة في 06.)

## المبدأ الحاكم

> **العلاقات المعرفية مدخلات لتأليف المحتوى التعليمي، وليست بديلًا عن المحتوى التعليمي النهائي.**
> Knowledge relationships are inputs to content composition, not substitutes for finished learning content.

## فهرس الوثائق

| # | الوثيقة | الملف | مجلد Drive |
|---|---|---|---|
| 00 | الفهرس الرئيسي وحالة المشروع | [Google Doc](https://docs.google.com/document/d/1oPBt6TvFOFLH1T1Rc3JLOmo6LMS6QW8Siw6zqBzx_fE/edit) | الجذر |
| — | آلية المزامنة بين GitHub وDrive | [SYNC.md](SYNC.md) | 01 - Architecture & Strategy |
| 01 | Unified Content Architecture | [01-unified-content-architecture.md](01-unified-content-architecture.md) | 01 - Architecture & Strategy |
| 02 | Knowledge Graph Usage Strategy | [02-knowledge-graph-usage-strategy.md](02-knowledge-graph-usage-strategy.md) | 01 - Architecture & Strategy |
| — | Current System Audit (2026-12-14) | [AUDIT-2026-12-14.md](AUDIT-2026-12-14.md) | 02 - Current System Audit |
| 03 | Integrated Learning Content Standard | [03-integrated-learning-content-standard.md](03-integrated-learning-content-standard.md) | 03 - Editorial Standards |
| 07 | Learning Content Acceptance Criteria | [07-learning-content-acceptance-criteria.md](07-learning-content-acceptance-criteria.md) | 03 - Editorial Standards |
| 05 | Content Composition Workflow | [05-content-composition-workflow.md](05-content-composition-workflow.md) | 04 - Content Composition Workflow |
| 04 | Editorial & Scientific Review Standard | [04-editorial-scientific-review-standard.md](04-editorial-scientific-review-standard.md) | 05 - Scientific Review & References |
| 06 | Source Traceability Standard | [06-source-traceability-standard.md](06-source-traceability-standard.md) | 05 - Scientific Review & References |
| 08 | Migration & Compatibility Plan | [08-migration-compatibility-plan.md](08-migration-compatibility-plan.md) | 06 - Migration & Compatibility |
| 09 | Pilot Experiment Plan | [09-pilot-experiment-plan.md](09-pilot-experiment-plan.md) | 07 - Pilot Experiment |
| 10 | Production Readiness Plan | [10-production-readiness-plan.md](10-production-readiness-plan.md) | 08 - Production Plan |
| 11 | Master Prompts (قوالب، غير مفعّلة) | [11-master-prompts.md](11-master-prompts.md) | 09 - Master Prompts |
| — | التقرير النهائي للمرحلة | [REPORT-2026-12-14.md](REPORT-2026-12-14.md) | 10 - Progress & Reports |

## مرجع موحد لأي وكيل ذكاء اصطناعي

أي وكيل (OpenCode، Codex، Claude، ChatGPT) يعمل على محتوى تعليمي في مدار الهدى:

1. يقرأ هذا الملف ثم 01 و03 و05 و06 و07 قبل أي تأليف أو تعديل.
2. يلتزم أيضًا بالمراجع القائمة: [`AGENTS.md`](../../AGENTS.md)، [`AI_BRIDGE/`](../../AI_BRIDGE/README.md)، [`docs/CONTENT_GOVERNANCE.md`](../CONTENT_GOVERNANCE.md)، [`docs/mcp/MCP_V2_MASTER_GUIDE.md`](../mcp/MCP_V2_MASTER_GUIDE.md)، [`docs/journeys/ENGINE.md`](../journeys/ENGINE.md).
3. لا يخترع نصًا شرعيًا أو حديثًا أو حكمًا أو قصة أو درجة أو مرجعًا.
4. لا ينشر ولا يعتمد ولا يحذف علاقة أو معرّفًا، ولا يغيّر معرّفًا ثابتًا.
5. عند الاختلاف بين نسخة Drive ونسخة GitHub، **GitHub هو الصحيح** (انظر [SYNC.md](SYNC.md)).

## ما لا تغيّره هذه الوثائق

هذه الوثائق إضافية. لا تلغي ولا تعدّل `CONTENT_GOVERNANCE.md` ولا عقود MCP ولا محرك الرحلات. أي تعديل مقترح على وثيقة قائمة مذكور في [AUDIT-2026-12-14.md](AUDIT-2026-12-14.md) §6 وينتظر قرار المالك.
