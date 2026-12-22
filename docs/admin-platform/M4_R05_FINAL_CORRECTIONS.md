# M4-R05-FINAL-CORRECTIONS — delivery report

Status: **REVIEW** (local, nothing committed, nothing deployed, no production write, no phone, no Play build). This batch corrects the independent review's findings on the R04 delivery. It does not start M4-04 and does not close anything: closing is the independent reviewer's and the owner's call. `REVIEW.md` was not touched.

## Finding → fix → proof

| # | Finding | What changed | Proof (run locally) |
|---|---|---|---|
| 1 | Discarding a draft deleted by journey id without checking which draft the window saw; after discard + recreate the revision restarted at 1, so an old window could overwrite or delete the new draft | Every draft lifecycle has its own random id (`journey_draft_lifecycles`; ended as `apply`/`discard`). The window carries a token `<id>:<revision>`; save, discard, preview, apply and restore compare it inside `BEGIN IMMEDIATE` (`jrnControlDraftSave/Discard/Preview/Confirm`). The lesson editor's working copy has its own `copy_id`; discard needs the token and saving a version removes only the copy the window saw. Curriculum and certificate discards need the revision the window saw (their version numbers are autoincrement and never reused). Assessment drafts are per-record revisions already guarded by `base_revision`. | `m4_r05_test.php` (stale discard/save/preview of a recreated draft with same text and same revision number, legacy back-fill, working copies), `academy_curriculum_test.php` §10b, `academy_certificates_test.php` |
| 2 | An old preview could still confirm a recreated draft | Discarding or replacing a draft calls `m4PreviewRevokeSubject`; the draft token (identity + revision) is part of the confirmation's `revision` fingerprint. Create → preview → discard → recreate (same and different content) → old token refused; two windows; discard racing an apply (apply ends the lifecycle, the late discard deletes nothing). | `m4_r05_test.php` (section 2), `journeys_corrections_test.php` |
| 3 | The global switch accepted `on` when `manifest_json` was corrupted but `payload_json` and its hash matched | `jrnControlReleaseSwitch` now asks `m3ReleaseEligibility` — the feed's own rule set (exact manifest, manifest hash, canonical form, target, build range checked at both ends, payload hash, key and signature, expiry, payload validation) — and anything it refuses is `unknown`. `only` with an `unknown` or `mixed` switch is refused at preview and confirmation (it would stop the other journeys while nothing proves this one reaches devices). Tests build REAL signed M3 releases with a throw-away key (`m4_m3_support.php`) instead of hand-made rows. | `m4_r05_test.php` (healthy, corrupted manifest with intact payload, wrong-shape manifest, 6 row/manifest conflicts, tampered payload, revoked key, expired, real `m3RollbackTo`, differing channels/platforms/builds, mixed/unknown `only` at preview and at confirmation), `journeys_control_test.php`, `journeys_corrections_test.php` |
| 4 | Visual changes without proven parity | `m4PreviewPolicy()` is a server-side table of the proofs each action needs (the caller's optional `requires` can only add). A change declared visual from the data (a journey **cover**) needs the `layout` claim; no renderer proves it, so its FINAL publication is refused at issue and at execution, with an explanation in the admin. Drafts, saves and local simulation always work. Withdrawals/rollbacks are never blocked by it. "Not claiming parity" never blocks anything by itself. | `m4_targets_test.php`, `m4_r05_test.php` (section 4), `m4_pre_bindings_test.php` |
| 5 | Future integration | One list `m4ReleaseNeeds()` (below) with the guard that protects installed apps today. Nothing built, uploaded or released; Alpha v5 and the old feeds untouched. | `m4_targets_test.php` |
| 6 | Tests and documents | See "Results". | evidence file |

## Per action: what the preview proves and whether it can be published (item 4)

Generated from `m4PreviewActionTable()`; the same table gates `m4PreviewIssue` and `m4PreviewConsume`.

| الإجراء | نوع المعاينة | ما تثبته فعلًا | هل يُنشر نهائيًا؟ | ما يبقى غير مُثبَت | يحتاج Flutter/إصدارًا أحدث؟ |
|---|---|---|---|---|---|
| `academy.lifecycle` · publish | محاكاة خادم بمعاملة تُتراجع | ما يقرؤه التطبيق من الخادم بعد الإجراء مطابق لما وُعد به؛ والتقدّم والإعدادات محفوظة (اختبارات الخادم + Dart) | نعم | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `academy.lifecycle` · withdraw | محاكاة خادم بمعاملة تُتراجع | ما يقرؤه التطبيق من الخادم بعد الإجراء مطابق لما وُعد به؛ والتقدّم والإعدادات محفوظة (اختبارات الخادم + Dart) | نعم (سحب/استرجاع: لا يُحجب بقاعدة التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `academy.lifecycle` · rollback | محاكاة خادم بمعاملة تُتراجع | ما يقرؤه التطبيق من الخادم بعد الإجراء مطابق لما وُعد به؛ والتقدّم والإعدادات محفوظة (اختبارات الخادم + Dart) | نعم (سحب/استرجاع: لا يُحجب بقاعدة التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `academy.curriculum` · publish | محاكاة خادم بمعاملة تُتراجع | بنية المنهج ومسار التعلم المطلوب ومنع دخول دروس الوحدات الاختيارية للتغذية القديمة | نعم | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | الوحدات الاختيارية تحتاج إصدار تطبيق يفهم المنهج؛ التطبيق الحالي يتجاهلها عمدًا |
| `academy.curriculum` · withdraw | محاكاة خادم بمعاملة تُتراجع | العودة إلى المسار المطلوب كما كان | نعم (سحب/استرجاع: لا يُحجب بقاعدة التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `academy.assessment` · publish | محاكاة خادم بمعاملة تُتراجع | سجل الاختبار بعد التغيير بلا إجابات ولا تغيير لتقدّم أحد | نعم | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `academy.certificate` · publish | محاكاة خادم بمعاملة تُتراجع | نص الشهادة نفسه الذي يطبعه التطبيق (23 حالة متطابقة بين PHP وDart) | نعم | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | جلب التطبيق لقالب الشهادة يحتاج إصدارًا جديدًا ومسارًا في التغذية |
| `academy.certificate` · withdraw | محاكاة خادم بمعاملة تُتراجع | عودة الشهادة إلى صياغة التطبيق نفسه | نعم (سحب/استرجاع: لا يُحجب بقاعدة التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `journeys.control` · publish | محاكاة خادم بمعاملة تُتراجع | ما تعرضه التغذية فعلًا للرحلات (تفعيل، ظهور في الرئيسية، ترتيب، نافذة إتاحة) ويقارَن بالوعد قبل الحفظ | نعم، إلا إذا غيّر الغلاف (تغيير بصري ← لا نشر نهائي قبل إثبات التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم؛ وتغيير الغلاف تغيير بصري لا يُنشر نهائيًا قبل إثبات التخطيط | لا (التطبيق الحالي يقرؤه) |
| `journeys.control` · bulk | محاكاة خادم بمعاملة تُتراجع | ما تعرضه التغذية بعد تفعيل رحلة واحدة وإيقاف الباقي (يُرفض عند مفتاح عام مجهول/مختلط) | نعم، إلا إذا غيّر الغلاف (تغيير بصري ← لا نشر نهائي قبل إثبات التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `journeys.control` · rollback | محاكاة خادم بمعاملة تُتراجع | العودة إلى إعداد محفوظ سابقًا | نعم (سحب/استرجاع: لا يُحجب بقاعدة التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `journeys.control` · withdraw | محاكاة خادم بمعاملة تُتراجع | سحب إصدار الرحلة والعودة لما قبله | نعم (سحب/استرجاع: لا يُحجب بقاعدة التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `journeys.lesson` · publish | محاكاة خادم بمعاملة تُتراجع | نسخة الدرس المنشورة والنصوص المحمية دون تغيير (آيات، أحاديث، مصادر) | نعم | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `journeys.lesson` · withdraw | محاكاة خادم بمعاملة تُتراجع | سحب نسخة الدرس والعودة لما قبلها | نعم (سحب/استرجاع: لا يُحجب بقاعدة التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `journeys.lesson` · rollback | محاكاة خادم بمعاملة تُتراجع | العودة إلى نسخة سابقة من الدرس | نعم (سحب/استرجاع: لا يُحجب بقاعدة التخطيط) | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |
| `review.queue` · publish | محاكاة خادم بمعاملة تُتراجع | ما ستنشره الرحلة المختارة من طابور المراجعة مطابق لما اعتُمد | نعم | شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم | لا (التطبيق الحالي يقرؤه) |

Reading the table: every preview is a **server simulation** (the real server code run in a rolled-back transaction); none draws a Flutter screen or claims layout parity. The only action family that can be a *visual* change today is a journey cover; it can be saved as a draft and simulated, but is not finally publishable until a renderer proves `layout`.

## What waits for a compatible app release (item 5)

| Capability | Shipped app today | Needs | What protects installed apps meanwhile | Proof |
|---|---|---|---|---|
| Optional units | The required path is computed from published lessons; nothing reads units | A reader that understands the curriculum schema | Unit lessons never enter the old feed | `academy_optional_unit_compat_test.dart` |
| Certificate templates | The app validates and prints a template but does not fetch one | A release that fetches it, plus a feed route added then | PHP and Dart rules proven identical on 23 cases; no feed route now | `academy_rules_parity_test.php` / `.dart` |
| Progression prerequisites | Only the outline's quiz prerequisites | A reader that applies new kinds | The admin refuses to publish a rule no reader applies | `academy_curriculum_test.php` |
| Attempt limits | No reader enforces a limit | A reader that counts attempts | No attempt rule is published | `academy_assessment_test.php` |
| Real layout preview | Server simulations only | A Flutter-rendered preview (or device screenshots) that proves `layout` | Visual changes are not finally published | `m4_targets_test.php` |

Not done on purpose: no app release, no upload, no change to Alpha v5 or any old client interface.

## Ramadan 97

Unchanged from R04: definition-level check done (97 ids and titles equal the reference, one session's text present); **full text of the other 96 sessions NOT_RUN** — no journey package or lab snapshot exists locally. Needed: the `madar-journey-package` for `ramadan-v2` outside the repository, then `php hosting/tools/journeys-conformance.php <package> <Ramadan-97.csv>`. No text was invented and no religious text was changed.

## Results

- **PHP (كل `hosting/tests/*_test.php`, 151 ملفًا، سجل خام في الأدلة الخاصة):** 142 ناجحًا و9 فاشلًا. السبعة البيئية نفسها كما في R04 (`academy_backup`, `academy_drive_import`, `academy_drive`, `academy_feed`, `academy_media`, `fiqh_stage`, `hadith_package`) + اثنان متعلقان بزمن الجهاز لا بالشيفرة: `hadith_review_scale_test` (يتجاوز حدّ 4000ms؛ **يفشل بالطريقة نفسها في المستودع الأصلي غير المعدَّل** `…\madar-al-huda`) و`hadith_full_scale_test` (تجاوز مهلة 300 ثانية على جهاز مشغول). لا علاقة لهما بالرحلات/الأكاديمية/M4.
- **الاختبارات المعدَّلة/الجديدة (17 ملفًا)** أُعيدت بعد آخر تعديل وكلها خروج 0: `m4_r05_test`, `m4_targets_test`, `m4_pre_bindings_test`, `journeys_{control,corrections,editor,admin_m4,import}_test`, `journeys_test`, `review_selection_test`, `academy_{curriculum,certificates,assessment,curriculum_admin,assessment_admin,admin}_test`, `academy_rules_parity_test`.
- **Flutter 3.50 (journeys + tafsir_journey + academy + ramadan):** 410 اختبارًا ناجحًا (لا تغيير في Dart في هذه الدفعة)؛ `flutter analyze --no-pub --fatal-infos`: No issues found.
- **فحوص الطفرة (16 طفرة على الحواجز الجديدة):** كلها أُسقطت باختبار مسمّى. أربع منها نجت أولًا (إعادة استخدام معرّف المسودة بسبب سطر خاطئ في الطفرة نفسها، استثناء السحب/الاسترجاع، وعدم إلغاء تأكيدات منهج/شهادة عند الإلغاء) فأُضيفت لها اختبارات حقيقية ثم أُسقطت؛ أُعيدت الملفات كما كانت.

## Limits stated plainly

- Previews are server simulations; they do not show a Flutter screen.
- The seven environmental PHP failures are the same as the baseline (they need tools or permissions this machine lacks), not caused by this batch.
- The global switch now needs `m3.php` loaded (the admin entry already loads it); without it the switch is reported as `unknown`, which pauses nothing.
- "Only this journey" is stricter than before: it needs a proven-on global switch. When the switch is unknown or mixed, activate the journey with a draft (apply) instead, or fix the M3 release first.
- Changing a journey cover from the admin is no longer finally publishable until a layout proof exists (draft and simulation still work).
- Nothing was exercised on a hosted copy of the admin.

## Rollback

All changes are uncommitted in the integration worktree: delete the new files (`hosting/tests/m4_r05_test.php`, `hosting/tests/m4_m3_support.php`, this report) and revert the edited ones. Schema: `jrnControlRollbackSchema` drops `journey_draft_lifecycles`; the extra columns `journey_setting_drafts.draft_id` and `journey_editor_autosave.copy_id` have defaults and are ignored by older code, so leaving them is harmless.
