# M4-09 — إلزام المعاينة والتأكيد في كل مسارات النشر

الحالة: `REVIEW` — محلي فقط، غير مرتكب. لا نشر ولا إنتاج ولا هاتف. ليست مراجعة مستقلة ولا إعلان إغلاق.

## 1. النتيجة

- كل إجراء أدمن يغيّر ما يراه القارئ من المحتوى يمر بمعاينة قبل/بعد ثم تأكيد لمرة واحدة (15 دقيقة). لا يبقى صف `legacy-unbound`.
- غياب السياسة أو العارض أو الإثبات يعني **الرفض**. المجال المجهول كان مسموحًا قبل هذه الدفعة وأصبح مرفوضًا.
- أداة `publish` في MCP أصبحت مرفوضة دائمًا: الوكيل يجهّز المسودة، والنشر من اللوحة.
- 314 إجراءً مسجلًا مصنّف في `m4-classification.php`، واختبار يفشل إذا ظهر إجراء بلا تصنيف أو كاتب SQL حي خارج البوابة.

## 2. كيف تعمل البوابة

`m1-publish-m4.php`: ينفّذ الإجراء الحقيقي داخل معاملة تُتراجع، يقرأ ما تقدمه التغذية قبل وبعد، يعرض الفرق ويصدر رمزًا مربوطًا بالمدخلات والنتيجة الموعودة. عند التأكيد يعيد التنفيذ ويقارن النتيجة بالوعد؛ أي اختلاف يلغي الكتابة كلها. التفسير يكتب ملفات أيضًا، فيُبنى في مجلد مؤقت، وتُستعاد الملفات عند فشل متأخر.

## 3. الإجراء ← موضع الكتابة ← العارض ← الاختبار

| الإجراءات | موضع الربط | العارض | الاختبار |
|---|---|---|---|
| `fiqh_publish`، `fiqh_publish_bulk`، `fiqh_archive`، `fiqh_metadata_save` | `fiqh-admin.php` | `fiqh-publication/1` | `m1_publish_gate_test`، `m1_publish_http_test` |
| `hadith_publish`، `_archive`، `_bulk_publish`، `_rollback`، `_package_build`، `_source_save`، وقرارات المراجعة والتحرير والوُرَش | `hadith-admin.php` | `hadith-publication/1` | `m1_publish_gate_test`، `hadith_admin_test`، `hadith_phase06_*` |
| `hadith_release_commit` | `hadith-release-admin.php` | `hadith-publication/1` | `hadith_review_test`، `m1_publish_gate_test` |
| `tafsir_publish`، `_unpublish`، `_rebuild`، `_book_save` | `tafsir-admin.php` | `tafsir-publication/1` | `m1_publish_tafsir_test` |
| `relationship_bulk_publish` | `catalog-admin.php` | `relationships-publication/1` | `m1_publish_gate_test` |
| `review_selected` (فقه، تفسير، علاقات، حديث) | `review-selection.php` | عارض المجال نفسه | `review_selection_test`، `m1_publish_gate_test` |
| `academy_media_finish`، `_select`، `academy_relation_set` | `academy-media.php`، `academy-admin-drive.php`، `academy-admin.php` | `academy-attachments/1` | `m1_publish_gate_test`، `academy_relations_test` |
| `news_publish` | `m1-publish-specs.php` | `content-news/1` | `m1_publish_gate_test` |
| `publish`، `agent_publish_approve` (المكتبة) ونصوص الحلقات | `storage.php` ← `library-m4.php` | `library-content/1` | `m4_library_publish_test`، `m1_publish_http_test`، `m1_recovery_test.py` |

القائمة الكاملة لكل الإجراءات في `hosting/admin/m4-classification.php`.

### ما يثبته كل عارض

| المجال والإجراء | العارض | ما يثبته | تغيير بصري | سحب أو رجوع |
|---|---|---|---|---|
| `fiqh.publication\|publish` | `fiqh-publication/1` | كتالوج الفقه المقارن كما يقرؤه التطبيق والموقع قبل النشر وبعده | لا | لا |
| `fiqh.publication\|bulk` | `fiqh-publication/1` | كتالوج الفقه قبل نشر المحدد وبعده، مع ما يُتخطى | لا | لا |
| `fiqh.publication\|withdraw` | `fiqh-publication/1` | اختفاء المسألة من التطبيق والموقع مع بقاء نسخها | لا | نعم |
| `hadith.publication\|publish` | `hadith-publication/1` | السجلات والمصادر والحزم التي تقدمها التغذية بعد الإجراء | يُحسب من البيانات ويتوقف حتى 13 | لا |
| `hadith.publication\|bulk` | `hadith-publication/1` | السجلات والحزم بعد نشر المحدد، مع المستبعد وسببه | يُحسب من البيانات ويتوقف حتى 13 | لا |
| `hadith.publication\|withdraw` | `hadith-publication/1` | اختفاء السجلات من التغذية وأثر ذلك على الحزم | لا | نعم |
| `hadith.publication\|rollback` | `hadith-publication/1` | العودة إلى نسخة محفوظة وأثرها على المنشور | لا | نعم |
| `tafsir.publication\|publish` | `tafsir-publication/1` | بيانات manifest وبصمات الملفات والعزو بعد النشر | لا | لا |
| `tafsir.publication\|withdraw` | `tafsir-publication/1` | خروج التفسير من manifest مع بقاء نسخته | لا | نعم |
| `relationships.publication\|bulk` | `relationships-publication/1` | العلاقات المنشورة قبل الإجراء وبعده | لا | لا |
| `academy.attachments\|publish` | `academy-attachments/1` | ملفات الدرس المنشور وروابطه في التغذية قبل الإجراء وبعده | لا | لا |
| `content.news\|publish` | `content-news/1` | نص الإشعار ووجهته وجمهوره كما سيُرسل | لا | لا |

## 4. إجراءات تبقى موقوفة ولماذا

| الإجراء | السبب | متى |
|---|---|---|
| تغيير غلاف كتاب حديث منشور | تغيير بصري لا يثبته الخادم | M4-13 |
| أغلفة المكتبة (سلسلة، موسم، مقال) وغلاف الرحلة | السبب نفسه | M4-13 |
| ألوان التطبيق وثيمه وصور القرّاء | السبب نفسه | M4-13 |
| `publish` من MCP | لا يرى الوكيل معاينة ولا يؤكدها إنسان من خلاله | مرفوض دائمًا |

إصدارات التطبيق وحزمة M3 الموقّعة وإصلاح العلاقات مصنفة `contract`: لها معاينتها أو توقيعها الخاص، ولم تتغير.

## 5. عيوب وُجدت وأُصلحت

1. `m4PreviewPublication()` كانت تسمح لأي مجال غير مسجل.
2. تغيير محتوى خارج مناطق M4 كان ينشر بلا معاينة؛ أصبحت المناطق تشمل باقي المحتوى ونصوص الحلقات.
3. فشل متأخر بعد تأكيد رفع ملف درس كان يترك الملف منقولًا؛ يعود الآن إلى مكانه.
4. طلب JSON بنشر المكتبة بلا رمز كان يرد صفحة HTML؛ أصبح يرد 409 مقروءًا، ولم يُنشر شيء في الحالتين.
5. `library-m4*.php` كانت تعتمد على ترتيب التحميل؛ أضيفت التبعيات صراحة.

## 6. النتائج الفعلية

| الفحص | النتيجة |
|---|---|
| PHP على Windows (170 ملفًا) | 161 نجح و9 فشل في التشغيل الكامل. اثنان من التسعة أُغلقا بعده: `pilot_audio` (أُصلح الاختبار) و`hadith_review_scale` (زمني). السبعة الباقية هي نفسها المسجلة قبل الدفعة. |
| PHP على Linux (`php:8.2-cli` بلا شبكة) | 157 نجح و13 فشل. ثمانية منها نجحت في حاوية ثانية بنسخة قابلة للكتابة وذاكرة 1G. الخمسة الباقية `NOT_RUN` على Linux لأن الصورة بلا python3 أو zip، وكلها ناجحة على Windows. |
| السبعة الفاشلة على Windows | `academy_backup`، `academy_drive`، `academy_drive_import`، `academy_feed`، `academy_media`، `fiqh_stage` تنجح على Linux. `hadith_package` ينجح على Linux مع نهايات أسطر LF، فالسبب CRLF في نسخة Windows. |
| اختبارات Python المتأثرة | 8 من 8. احتاج `m1_r03` و`m1_recovery` تكييفًا لخطوة المعاينة، و`m1_recovery` لاعتماد الدعاء الصناعي. |
| اختبارات طفرات البوابة | 14 من 14 أُسقطت |
| بصمات خط الأساس 01 | الأربع مطابقة |
| Flutter | لم يُعد تشغيله: لا ملف تحت `apps/mobile` تغيّر في هذه الدفعة (مقارنة SHA-256) |
| Deno، هاتف، إنتاج | `NOT_RUN` |

بعد التشغيل الكامل عُدّل `index.php` (رد JSON أعلاه) وثلاثة ملفات اختبار، فأُعيد تشغيل 14 اختبار PHP للبوابة والإقلاع ونجحت كلها. **لم تُعد السلسلة الكاملة بعد هذا التعديل**؛ ستعاد في M4-10.

`hadith_review_scale` اختبار زمن: تجاوز حده (4880 من 4000 مللي ثانية) مع حمل على الجهاز، ونجح مرتين متتاليتين وحده.
`pilot_audio` كان يخلط توقيت UTC بالتوقيت المحلي، فيفشل بين 11 مساءً ومنتصف الليل تقريبًا بتوقيت UTC. العيب في الاختبار وليس في الكود، وعُدّل بمسافة يومين.

## 7. الحدود

- المعاينة تثبت بيانات التغذية، لا شكل الشاشة على الجهاز.
- الإشعار المرسل لا يمكن سحبه؛ المعاينة تقول ذلك قبل التأكيد.
- الرمز لا يعمل بعد 15 دقيقة أو بعد أي تغيير في المدخلات، ويلزم معاينة جديدة.

## 8. التراجع

لا ترحيل قاعدة بيانات في هذه الدفعة. الملفات الأصلية في `D:\02_Projects\Madar-M4-09-evidence\before` ببصماتها. إعادة المعدّل منها وإزالة الملفات الجديدة تعيد السلوك السابق.
