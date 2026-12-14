# وثائق البنية الموحدة لإنتاج المحتوى التعليمي — مدار الهدى

> **الحالة:** مقترحات تنتظر اعتماد المالك. لا شيء هنا معتمد نهائيًا.
> **الإصدار:** v2 — 2026-12-14. يحل محل مسودات v1 (2026-12-13) المحفوظة على Google Drive بصيغة `.md`.
> **المرحلة:** فهم ومراجعة وتخطيط فقط. لم يُعدَّل كود، ولا قاعدة بيانات، ولم يُنتَج درس، ولم تُنفَّذ تجربة، ولم يُنشر شيء.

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
