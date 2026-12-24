<?php
declare(strict_types=1);

/*
 * M4-R04-CORRECTIONS item 6: what each preview renderer can honestly claim.
 *
 * A preview is only as good as the thing that produced it. Every renderer used in a preview fingerprint is registered
 * here with, for each kind of claim, whether it is proven and by which test:
 *   data       the server code that decides what readers receive is the real code (run in a rolled-back transaction)
 *   wording    the words a learner reads are the same ones the app would print (checked against the app's own rules)
 *   behaviour  the app's real reader/engine was run on the same data shape
 *   layout     the screen the learner sees looks like the preview (pixels, RTL, fonts) — never claimed by a server page
 * A preview may ask for claims through parts['renderer']['requires']; a claim that is not proven refuses both the
 * confirmation and the execution, so a change whose effect cannot be shown faithfully cannot be published from here.
 * An unregistered renderer id is refused outright. Nothing here is reachable from a public route.
 */

const M4_CLAIMS = ['data', 'wording', 'behaviour', 'layout'];

function m4PreviewTargets(): array
{
    $none = 'not-claimed';
    $dart = static fn (string ...$tests): array => $tests;
    return [
        'academy-lifecycle/1' => ['surface' => 'Academy lesson/question/activity publication', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m4_pre_bindings_test.php'], 'behaviour' => $dart('test/features/academy/academy_path_test.dart', 'test/features/academy/academy_progression_preserved_test.dart')]],
        'academy-curriculum/1' => ['surface' => 'Academy curriculum version with optional units', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/academy_curriculum_test.php'], 'behaviour' => $dart('test/features/academy/academy_optional_unit_compat_test.dart')]],
        'academy-assessment/1' => ['surface' => 'Quiz and exam pass-mark settings', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/academy_assessment_test.php'], 'behaviour' => $dart('test/features/academy/academy_assessment_test.dart', 'test/features/academy/academy_progression_preserved_test.dart')]],
        'academy-certificates/1' => ['surface' => 'Certificate wording', 'claims' => ['data' => 'proven', 'wording' => 'proven', 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/academy_certificates_test.php'], 'wording' => ['hosting/tests/academy_rules_parity_test.php', 'test/features/academy/academy_rules_parity_test.dart'], 'behaviour' => $dart('test/features/academy/academy_certificate_template_test.dart')]],
        'journeys-control/1' => ['surface' => 'Journey activation, Home visibility and availability window', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/journeys_control_test.php', 'hosting/tests/journeys_corrections_test.php'], 'behaviour' => $dart('test/features/journeys/journey_snapshot_change_test.dart')]],
        'journeys-editor/1' => ['surface' => 'Journey lesson publication', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/journeys_editor_test.php'], 'behaviour' => $dart('test/features/journeys/journey_snapshot_change_test.dart')]],
        'review-queue/1' => ['surface' => 'Publication from the shared review queue', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/review_selection_test.php', 'hosting/tests/m4_pre_bindings_test.php'], 'behaviour' => $dart('test/features/journeys/journey_snapshot_change_test.dart', 'test/features/academy/academy_path_test.dart')]],
        'library-content/1' => ['surface' => 'Library series, seasons, aliases, covers, articles, the Hadith provider setting and the Quran resources — installed-edition availability, reciter details, translations (general library publication), and the defaults area — reading, memorising, playback, regional prayer defaults, qibla guidance, Hijri calendar and the Ramadan journey dates — and the worship area — adhkar order and review, supplications, Hisn topics, merits, the Names, zakat presets, tasbih and khatma defaults', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m1_publish_gate_test.php', 'hosting/tests/m4_library_test.php', 'hosting/tests/m4_library_publish_test.php', 'hosting/tests/m4_hadith_provider_test.php', 'hosting/tests/m4_quran_test.php', 'hosting/tests/m4_quran_publish_test.php', 'hosting/tests/m4_defaults_test.php', 'hosting/tests/m4_defaults_publish_test.php', 'hosting/tests/m4_worship_test.php', 'hosting/tests/m4_worship_publish_test.php'],
                'behaviour' => $dart('test/features/library/library_series_identity_test.dart', 'test/features/hadith/hadeeth_enc_outage_test.dart', 'test/features/quran/mushaf_editions_m4_test.dart', 'test/features/quran/verse_timing_m4_test.dart', 'test/features/worship/regional_defaults_m4_test.dart', 'test/features/adhkar/adhkar_order_m4_test.dart')]],
        'library-article/1' => ['surface' => 'Withdrawing and restoring one article', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m4_articles_test.php'], 'behaviour' => $dart('test/features/articles/article_lifecycle_feed_test.dart')]],
        'library-story/1' => ['surface' => 'Hiding and showing prophet-story recordings', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m4_library_publish_test.php'], 'behaviour' => $dart('test/features/library/library_series_identity_test.dart')]],
        'fiqh-publication/1' => ['surface' => 'Comparative-fiqh questions, categories and disclaimer (app and site)', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m1_publish_gate_test.php', 'hosting/tests/fiqh_admin_test.php']]],
        'hadith-publication/1' => ['surface' => 'Hadith books, chapters, records, their sources and offline packages', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m1_publish_gate_test.php', 'hosting/tests/hadith_admin_test.php']]],
        'tafsir-publication/1' => ['surface' => 'Tafsir manifest, files and attribution', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m1_publish_gate_test.php', 'hosting/tests/tafsir_test.php']]],
        'relationships-publication/1' => ['surface' => 'Published relationships between content', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m1_publish_gate_test.php', 'hosting/tests/review_selection_test.php']]],
        'academy-attachments/1' => ['surface' => 'Media files and links of published lessons', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m1_publish_gate_test.php']]],
        'academy-catalog/1' => ['surface' => 'Levels, subjects, units, lessons and exams made in the dashboard (new readers only)', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/academy_catalog_test.php', 'hosting/tests/academy_catalog_http_test.php']]],
        'media-workspace/1' => ['surface' => 'Media centre: another file in the drafts that name one, and holding unused files', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/media_workspace_test.php']]],
        'publication-schedule/1' => ['surface' => 'One approved item (article, announcement, library card, supplication or signed design) at a chosen time', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/publication_jobs_test.php'], 'behaviour' => $dart('test/core/config/campaign_schedule_test.dart')]],
        'site-page/1' => ['kind' => 'public-page', 'surface' => 'A page of the website, drawn by the website\'s own renderer from the draft', 'claims' => ['data' => 'proven', 'wording' => 'proven', 'behaviour' => 'proven', 'layout' => 'proven'],
            'proof' => ['data' => ['hosting/tests/site_test.php'], 'wording' => ['hosting/tests/site_test.php'], 'behaviour' => ['hosting/tests/site_http_test.php'], 'layout' => ['hosting/tests/site_http_test.php']]],
        'books/1' => ['surface' => 'The books of the app: their list, their covers and their PDF files (new readers only)', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/books_test.php'], 'behaviour' => $dart('test/features/books/books_test.dart')]],
        'campaign-release/1' => ['surface' => 'A seasonal campaign inside the signed design release, shown by the app itself in its private preview', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/campaigns_test.php'], 'behaviour' => $dart('test/core/config/campaign_runtime_test.dart')]],
        'screen-layout/1' => ['surface' => 'The arrangement of a screen or of the main tabs inside the signed design release, shown by the app itself in its private preview', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => 'partial', 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/screens_test.php'], 'behaviour' => $dart('test/core/config/screen_layout_test.dart')]],
        'news-campaign/1' => ['surface' => 'A notification: its text in both languages, picture, destination, audience and every time it goes out', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/news_campaigns_test.php']]],
        'content-news/1' => ['surface' => 'Content notification text, destination and audience', 'claims' => ['data' => 'proven', 'wording' => $none, 'behaviour' => $none, 'layout' => $none],
            'proof' => ['data' => ['hosting/tests/m1_publish_gate_test.php']]],
    ];
}

/**
 * M4-R05 item 4: what each ACTION needs before it may be finally published, decided here on the server.
 *
 * Two different things are kept apart:
 *   - "no parity claim": a preview that does not claim to look like the device. That is normal and honest; it never
 *     blocks anything by itself (drafts, saving and local simulation are always allowed).
 *   - "a visual change without proven parity": a publication whose effect is what the learner SEES (a cover image
 *     today) cannot be shown faithfully by a server page. Its final publication needs the `layout` claim, no server renderer
 *     proves it, so it is refused at the confirmation and again at the execution, unless this owner has just seen exactly this
 *     change in the app's own renderer in every required look (m4-screen.php, M4-13). Withdrawals and rollbacks restore
 *     something that was already live and are never blocked by this rule (availability must always be recoverable).
 * The proof types are read from this table, not from whatever the caller put in parts['renderer']['requires'].
 *
 * Fields: renderer id; type = what kind of preview it is; proves = what it really demonstrates; requires = claims that
 * must be proven for the FINAL publication; visual = 'never' or 'declared' (the domain code declares a visual change in
 * parts['renderer']['visualChange'], computed from the data, never typed by a person); revert = a withdrawal/rollback; remaining =
 * what is still not proven; release = the newer app release the capability needs ('' when the shipped app already reads it).
 */
function m4PreviewPolicy(): array
{
    $simulation = 'محاكاة على الخادم بالكود الحقيقي داخل معاملة تُتراجع (لا شاشة Flutter)';
    $layout = 'شكل الشاشة على الجهاز (الخطوط، RTL، الأبعاد) لا يُثبَته الخادم';
    $row = static fn (string $renderer, string $type, string $proves, array $requires, string $visual, bool $revert, string $remaining, string $release = ''): array
        => ['renderer' => $renderer, 'type' => $type, 'proves' => $proves, 'requires' => $requires, 'visual' => $visual, 'revert' => $revert, 'remaining' => $remaining, 'release' => $release];
    $lifecycleProof = 'ما يقرؤه التطبيق من الخادم بعد الإجراء مطابق لما وُعد به؛ والتقدّم والإعدادات محفوظة (اختبارات الخادم + Dart)';
    return [
        'academy.lifecycle|publish' => $row('academy-lifecycle/1', $simulation, $lifecycleProof, ['data'], 'never', false, $layout),
        'academy.lifecycle|withdraw' => $row('academy-lifecycle/1', $simulation, $lifecycleProof, ['data'], 'never', true, $layout),
        'academy.lifecycle|rollback' => $row('academy-lifecycle/1', $simulation, $lifecycleProof, ['data'], 'never', true, $layout),
        'academy.curriculum|publish' => $row('academy-curriculum/1', $simulation, 'بنية المنهج ومسار التعلم المطلوب ومنع دخول دروس الوحدات الاختيارية للتغذية القديمة', ['data'], 'never', false, $layout,
            'الوحدات الاختيارية تحتاج إصدار تطبيق يفهم المنهج؛ التطبيق الحالي يتجاهلها عمدًا'),
        'academy.curriculum|withdraw' => $row('academy-curriculum/1', $simulation, 'العودة إلى المسار المطلوب كما كان', ['data'], 'never', true, $layout),
        'academy.assessment|publish' => $row('academy-assessment/1', $simulation, 'سجل الاختبار بعد التغيير بلا إجابات ولا تغيير لتقدّم أحد', ['data'], 'never', false, $layout),
        'academy.certificate|publish' => $row('academy-certificates/1', $simulation, 'نص الشهادة نفسه الذي يطبعه التطبيق (23 حالة متطابقة بين PHP وDart)', ['data', 'wording'], 'never', false, $layout,
            'جلب التطبيق لقالب الشهادة يحتاج إصدارًا جديدًا ومسارًا في التغذية'),
        'academy.certificate|withdraw' => $row('academy-certificates/1', $simulation, 'عودة الشهادة إلى صياغة التطبيق نفسه', ['data', 'wording'], 'never', true, $layout),
        'journeys.control|publish' => $row('journeys-control/1', $simulation, 'ما تعرضه التغذية فعلًا للرحلات (تفعيل، ظهور في الرئيسية، ترتيب، نافذة إتاحة) ويقارَن بالوعد قبل الحفظ', ['data'], 'declared', false,
            $layout . '؛ وتغيير الغلاف تغيير بصري لا يُنشر نهائيًا قبل إثبات التخطيط'),
        'journeys.control|bulk' => $row('journeys-control/1', $simulation, 'ما تعرضه التغذية بعد تفعيل رحلة واحدة وإيقاف الباقي (يُرفض عند مفتاح عام مجهول/مختلط)', ['data'], 'declared', false, $layout),
        'journeys.control|rollback' => $row('journeys-control/1', $simulation, 'العودة إلى إعداد محفوظ سابقًا', ['data'], 'never', true, $layout),
        'journeys.control|withdraw' => $row('journeys-control/1', $simulation, 'سحب إصدار الرحلة والعودة لما قبله', ['data'], 'never', true, $layout),
        'journeys.lesson|publish' => $row('journeys-editor/1', $simulation, 'نسخة الدرس المنشورة والنصوص المحمية دون تغيير (آيات، أحاديث، مصادر)', ['data'], 'never', false, $layout),
        'journeys.lesson|withdraw' => $row('journeys-editor/1', $simulation, 'سحب نسخة الدرس والعودة لما قبلها', ['data'], 'never', true, $layout),
        'journeys.lesson|rollback' => $row('journeys-editor/1', $simulation, 'العودة إلى نسخة سابقة من الدرس', ['data'], 'never', true, $layout),
        'library.content|publish' => $row('library-content/1', $simulation, 'ما ستعرضه التغذية فعلًا لكل سلسلة وموسم ومقال ومزوّد حديث بعد النشر، مع بقاء أرقام الحلقات ومراجع التشغيل والنصوص كما هي', ['data'], 'declared', false,
            $layout . '؛ وتغيير غلاف سلسلة أو موسم أو مقال، أو ألوان التطبيق المنشورة، تغيير بصري لا يُنشر نهائيًا قبل إثبات التخطيط',
            'الترتيب المخصص للحلقات والأغلفة والأسماء القديمة وحالة المقال بلغة واحدة واختيار مزوّد الحديث تحتاج إصدار تطبيق يقرؤها؛ التطبيق الحالي يتجاهلها ويبقى على ترتيب الأرقام'),
        'library.article|withdraw' => $row('library-article/1', $simulation, 'اختفاء المقال من التغذيتين وصفحاته، وعدم ظهوره من أي نسخة مخزّنة على الخادم', ['data'], 'never', true, $layout),
        'library.article|rollback' => $row('library-article/1', $simulation, 'عودة المقال بنصه المحفوظ كما كان وفق تاريخ السماح واللغات المفعّلة', ['data'], 'never', true, $layout),
        'library.story|withdraw' => $row('library-story/1', $simulation, 'إخفاء تسجيلات القصة من الفهرس مع بقاء الملف محفوظًا ومعرفة أثره على النص ومرجع التشغيل', ['data'], 'never', true, $layout),
        'library.story|publish' => $row('library-story/1', $simulation, 'إظهار التسجيلات في الفهرس بنفس أرقامها ومراجع تشغيلها', ['data'], 'never', false, $layout),
        'review.queue|publish' => $row('review-queue/1', $simulation, 'ما ستنشره الرحلة المختارة من طابور المراجعة مطابق لما اعتُمد', ['data'], 'never', false, $layout),
        // M4-09: the M1 domains and the other live doors, all through m1-publish-m4.php.
        'fiqh.publication|publish' => $row('fiqh-publication/1', $simulation, 'كتالوج الفقه المقارن كما يقرؤه التطبيق والموقع قبل النشر وبعده', ['data'], 'never', false, $layout),
        'fiqh.publication|bulk' => $row('fiqh-publication/1', $simulation, 'كتالوج الفقه قبل نشر المحدد وبعده، مع ما يُتخطى', ['data'], 'never', false, $layout),
        'fiqh.publication|withdraw' => $row('fiqh-publication/1', $simulation, 'اختفاء المسألة من التطبيق والموقع مع بقاء نسخها', ['data'], 'never', true, $layout),
        'hadith.publication|publish' => $row('hadith-publication/1', $simulation, 'السجلات والمصادر والحزم التي تقدمها التغذية بعد الإجراء', ['data'], 'declared', false, $layout . '؛ وتغيير غلاف كتاب منشور ينتظر إثبات التخطيط'),
        'hadith.publication|bulk' => $row('hadith-publication/1', $simulation, 'السجلات والحزم بعد نشر المحدد، مع المستبعد وسببه', ['data'], 'declared', false, $layout . '؛ وتغيير غلاف كتاب منشور ينتظر إثبات التخطيط'),
        'hadith.publication|withdraw' => $row('hadith-publication/1', $simulation, 'اختفاء السجلات من التغذية وأثر ذلك على الحزم', ['data'], 'never', true, $layout),
        'hadith.publication|rollback' => $row('hadith-publication/1', $simulation, 'العودة إلى نسخة محفوظة وأثرها على المنشور', ['data'], 'never', true, $layout),
        'tafsir.publication|publish' => $row('tafsir-publication/1', 'بناء حقيقي في مجلد مؤقت خاص يُحذف بعد المقارنة (لا شاشة Flutter)', 'بيانات manifest وبصمات الملفات والعزو بعد النشر', ['data'], 'never', false, $layout),
        'tafsir.publication|withdraw' => $row('tafsir-publication/1', 'بناء حقيقي في مجلد مؤقت خاص يُحذف بعد المقارنة (لا شاشة Flutter)', 'خروج التفسير من manifest مع بقاء نسخته', ['data'], 'never', true, $layout),
        'relationships.publication|bulk' => $row('relationships-publication/1', $simulation, 'العلاقات المنشورة قبل الإجراء وبعده', ['data'], 'never', false, $layout),
        'academy.attachments|publish' => $row('academy-attachments/1', $simulation, 'ملفات الدرس المنشور وروابطه في التغذية قبل الإجراء وبعده', ['data'], 'never', false, $layout . '؛ والاستماع إلى الملف نفسه مراجعة بشرية'),
        'academy.catalog|publish' => $row('academy-catalog/1', $simulation, 'المنهج الجديد كما يستلمه قارئ يفهمه، وثبات ما يقرؤه التطبيق الحالي بصمةً ببصمة، ودارس جديد ومتقدم ومتخرج قبل وبعد', ['data'], 'never', false, $layout,
            'المستويات والمواد والامتحانات الجديدة وأسماء وقواعد المسار الأساسي تحتاج إصدار تطبيق يقرؤها؛ التطبيق الحالي لا يراها'),
        'academy.catalog|withdraw' => $row('academy-catalog/1', $simulation, 'اختفاء المنهج الجديد من التغذية مع بقاء نسخته ونتائج من بدأ', ['data'], 'never', true, $layout),
        'academy.catalog|rollback' => $row('academy-catalog/1', $simulation, 'العودة إلى نسخة منشورة سابقًا كما كانت', ['data'], 'never', true, $layout),
        // M5-02: a replacement writes drafts only; what readers see still goes through the preview of its own domain. Holding needs no layout: nothing uses the file.
        'media.workspace|publish' => $row('media-workspace/1', 'فحص مباشر لكل أماكن الاستخدام لحظة المعاينة ولحظة التنفيذ (لا شاشة Flutter)', 'المسودات التي ستتغير، وما يبقى على الملف القديم', ['data'], 'never', false, $layout . '؛ وما يراه المستخدم يتغيّر بعد معاينة ونشر القسم نفسه'),
        'media.workspace|withdraw' => $row('media-workspace/1', 'فحص مباشر لكل أماكن الاستخدام لحظة المعاينة ولحظة التنفيذ (لا شاشة Flutter)', 'أن الملف المحجوز لا يستخدمه شيء، وأن نسخته المحجوزة مطابقة له', ['data'], 'never', true, 'رابط مباشر للملف محفوظ خارج مشروعنا لا يمكن معرفته'),
        // M5-04: the same item, frozen, at its time; the worker checks everything again before readers get it.
        'publication.schedule|schedule' => $row('publication-schedule/1', $simulation, 'العنصر المعتمد وحده كما سيصل في موعده، وما يعود بعد نهايته، ومن يظهر عند التداخل', ['data'], 'declared', false,
            $layout . '؛ وغلاف مقال جديد لا يُجدول قبل إثبات التخطيط. وقد يتأخر التنفيذ حتى 5 دقائق'),
        'publication.schedule|withdraw' => $row('publication-schedule/1', $simulation, 'عودة ما كان قبل الموعد فور الإيقاف', ['data'], 'never', true, $layout),
        // M6: the preview is the website's own page, byte for byte except its private links and robots line (site_http_test.php).
        'site|publish' => $row('site-page/1', 'صفحة الموقع نفسها بنفس الكود من المسودة، على مقاس هاتف وكمبيوتر', 'ما سيراه الزائر بالعربية والإنجليزية، وما يتغير عن المنشور', ['data', 'layout'], 'declared', false, 'شكل الصفحة على متصفح لم يُجرَّب'),
        'site|withdraw' => $row('site-page/1', 'صفحة الموقع نفسها بنفس الكود من غير الجزء المسحوب', 'اختفاء الصفحة وروابطها مع بقاء نسخها', ['data', 'layout'], 'never', true, 'نسخة محفوظة عند محرك بحث أو متصفح زائر'),
        // M7-06: a build that has the books section reads them; the ones already on phones never ask.
        'books|publish' => $row('books/1', $simulation, 'قائمة الكتب والملف والغلاف كما سيستلمها التطبيق، وسلامة بناء الملف', ['data'], 'never', false, $layout . '؛ وشكل صفحات الكتاب يُراجع بفتحه', 'قراءة الكتب تحتاج إصدار تطبيق فيه قسم الكتب؛ التطبيق الحالي لا يطلبها'),
        'books|withdraw' => $row('books/1', $simulation, 'خروج الكتاب من القائمة وتوقف تنزيله فورًا', ['data'], 'never', true, 'نسخة على هاتف لم يتصل بعد، أو نسخة شاركها قارئ'),
        'books|rollback' => $row('books/1', $simulation, 'عودة نسخة منشورة سابقًا بملفها نفسه', ['data'], 'never', true, $layout),
        // M5-05: the layout is seen in the app's own private preview of exactly this release (campaignSeen).
        'campaign|publish' => $row('campaign-release/1', $simulation, 'الحملة وحدها فوق المنشور الآن، كما يعرضها التطبيق في معاينته الخاصة', ['data'], 'declared', false,
            $layout . '؛ وتصل للهاتف عند أول مزامنة، ثم تبدأ وتنتهي عليه بلا إنترنت'),
        'campaign|withdraw' => $row('campaign-release/1', $simulation, 'المنشور الآن من غير الحملة', ['data'], 'never', true, $layout),
        // M5-06: seen in the same private preview.
        'screen|publish' => $row('screen-layout/1', $simulation, 'ترتيب شاشة واحدة أو التبويبات فوق المنشور الآن، كما يعرضه التطبيق في معاينته الخاصة', ['data'], 'declared', false, $layout),
        'screen|withdraw' => $row('screen-layout/1', $simulation, 'الترتيب الأصلي الموجود في التطبيق', ['data'], 'never', true, $layout),
        'news.campaign|publish' => $row('news-campaign/1', $simulation, 'نص الإشعار وصورته ووجهته وجمهوره وكل مواعيده كما ستُرسل', ['data'], 'declared', false, 'شكل الإشعار على كل هاتف؛ وما خرج لا يمكن سحبه'),
        'content.news|publish' => $row('content-news/1', $simulation, 'نص الإشعار ووجهته وجمهوره كما سيُرسل', ['data'], 'never', false, 'شكل الإشعار على الجهاز؛ والإشعار المرسل لا يمكن سحبه'),
    ];
}

/**
 * The server's verdict on publishing [$action] in [$domain] with [$parts]: may it be FINALLY published, which proofs are
 * missing, and why. Drafts, saving and simulation are never asked about here. [$policy] and [$targets] exist so a test can
 * try other tables; production passes nothing.
 *
 * @return array{allowed: bool, reason: ?string, visual: bool, missing: list<string>, type: string, proves: string, remaining: string, release: string, required: list<string>}
 */
function m4PreviewPublication(string $domain, string $action, array $parts, ?array $policy = null, ?array $targets = null, bool $layoutSeen = false): array
{
    $policy ??= m4PreviewPolicy();
    $targets ??= m4PreviewTargets();
    $entry = $policy[$domain . '|' . $action] ?? null;
    $blank = ['allowed' => false, 'reason' => null, 'visual' => false, 'missing' => [], 'type' => '', 'proves' => '', 'remaining' => '', 'release' => '', 'required' => []];
    if ($entry === null) {
        // Default deny: an action nobody described here, in a known or an unknown domain, is never finally published.
        return ['reason' => 'هذا الإجراء غير مسجَّل في جدول الإثباتات المطلوبة، فلا يُنشر نهائيًا: ' . $domain . ' / ' . $action] + $blank;
    }
    $id = m4PreviewRendererId($parts['renderer'] ?? null);
    $target = $id === null ? null : ($targets[$id] ?? null);
    $base = ['type' => $entry['type'], 'proves' => $entry['proves'], 'remaining' => $entry['remaining'], 'release' => $entry['release']] + $blank;
    if ($target === null || $id !== $entry['renderer']) {
        return ['reason' => 'مُصيِّر المعاينة لا يطابق هذا الإجراء أو غير مسجَّل. المتوقع: ' . $entry['renderer']] + $base;
    }
    $visual = !$entry['revert'] && ($entry['visual'] === 'always' || ($entry['visual'] === 'declared' && is_array($parts['renderer'] ?? null) && ($parts['renderer']['visualChange'] ?? false) === true));
    $required = $entry['requires'];
    if (is_array($parts['renderer'] ?? null) && is_array($parts['renderer']['requires'] ?? null)) {
        foreach ($parts['renderer']['requires'] as $claim) $required[] = is_string($claim) ? $claim : '?';   // a caller may ask for more, never for less
    }
    // [$layoutSeen] is the server's own record that this owner saw exactly this change in the app's renderer (m4PreviewSeen). It answers
    // the layout question of this one change; it never turns the target's claim into "proven", and a caller's own demand still stands.
    if ($visual && !$layoutSeen) $required[] = 'layout';
    $required = array_values(array_unique($required));
    $missing = [];
    foreach ($required as $claim) {
        if (!in_array($claim, M4_CLAIMS, true)) return ['reason' => 'نوع إثبات غير معروف: ' . $claim, 'required' => $required] + $base;
        if (($target['claims'][$claim] ?? 'not-claimed') !== 'proven') $missing[] = $claim;
    }
    $reason = null;
    if ($missing !== []) {
        $reason = $visual && in_array('layout', $missing, true)
            ? 'هذا تغيير بصري ينتظر إثبات التخطيط: افتح «معاينة كما يراها المستخدم»، وراجع الشاشات الأربع واعتمدها، ثم اعرض المعاينة مرة أخرى. المسودة محفوظة ويمكن تعديلها.'
            : 'لا يمكن النشر: الإثبات المطلوب (' . implode('، ', $missing) . ') لهذا الإجراء غير مُثبَت لـ ' . $target['surface'] . '.';
    }
    return ['allowed' => $missing === [], 'reason' => $reason, 'visual' => $visual, 'missing' => $missing, 'required' => $required] + $base;
}

/** The table the owner and the reviewer read: one row per action, straight from the policy. */
function m4PreviewActionTable(): array
{
    $targets = m4PreviewTargets();
    $rows = [];
    foreach (m4PreviewPolicy() as $key => $entry) {
        [$domain, $action] = explode('|', $key, 2);
        $claims = $targets[$entry['renderer']]['claims'];
        $rows[] = ['domain' => $domain, 'action' => $action, 'renderer' => $entry['renderer'], 'type' => $entry['type'], 'proves' => $entry['proves'], 'requires' => $entry['requires'],
            'visual' => $entry['revert'] ? 'revert' : $entry['visual'], 'claims' => $claims, 'canPublish' => 'نعم' . ($entry['visual'] === 'declared' ? ' (والتغيير البصري بعد إثبات شاشاته)' : ''),
            'remaining' => $entry['remaining'], 'release' => $entry['release']];
    }
    return $rows;
}

/** The registered id of a renderer descriptor (a plain string or an array with an id), or null. */
function m4PreviewRendererId(mixed $renderer): ?string
{
    if (is_string($renderer)) return $renderer;
    return is_array($renderer) && is_string($renderer['id'] ?? null) ? $renderer['id'] : null;
}

/** The honest descriptor a preview shows to the owner for [$id]: what is proven and what is only a simulation. */
function m4PreviewRendererDescriptor(string $id): array
{
    $target = m4PreviewTargets()[$id] ?? throw new InvalidArgumentException('مُصيِّر المعاينة غير مسجَّل: ' . $id);
    // The website is the one surface this server draws itself: its preview is the page, not a picture of an app screen.
    if (($target['kind'] ?? '') === 'public-page') return ['kind' => 'public-page', 'id' => $id, 'flutterParity' => 'not-applicable', 'claims' => $target['claims'], 'surface' => $target['surface']];
    return ['kind' => 'server-simulation', 'id' => $id, 'flutterParity' => $target['claims']['layout'] === 'proven' && $target['claims']['behaviour'] === 'proven' ? 'proven' : 'not-claimed',
        'claims' => $target['claims'], 'surface' => $target['surface']];
}

/**
 * Refuses a preview whose renderer is unknown, or that requires a claim the renderer cannot prove. Called when the
 * confirmation is issued and again when it is used.
 */
function m4PreviewAssertTarget(array $parts, ?string $domain = null, ?string $action = null, bool $layoutSeen = false): void
{
    if ($domain !== null && $action !== null) {
        // The proofs an action needs come from the server's own table (m4PreviewPolicy), whatever the caller asked for.
        $verdict = m4PreviewPublication($domain, $action, $parts, null, null, $layoutSeen);
        if (!$verdict['allowed']) throw new InvalidArgumentException($verdict['reason'] ?? 'لا يمكن النشر نهائيًا من هنا.');
    }
    if (!array_key_exists('renderer', $parts) || $parts['renderer'] === null) return;
    $id = m4PreviewRendererId($parts['renderer']);
    $target = $id === null ? null : (m4PreviewTargets()[$id] ?? null);
    if ($target === null) throw new InvalidArgumentException('لا يمكن إصدار تأكيد: مُصيِّر المعاينة غير مسجَّل في قائمة الأهداف.');
    $requires = is_array($parts['renderer']) ? ($parts['renderer']['requires'] ?? []) : [];
    if (!is_array($requires)) throw new InvalidArgumentException('طلب إثبات غير صالح.');
    foreach ($requires as $claim) {
        if (!in_array($claim, M4_CLAIMS, true)) throw new InvalidArgumentException('نوع إثبات غير معروف: ' . (is_string($claim) ? $claim : '?'));
        if (($target['claims'][$claim] ?? 'not-claimed') !== 'proven') {
            throw new InvalidArgumentException("لا يمكن النشر: تطابق «{$claim}» لهذه المعاينة ({$target['surface']}) غير مُثبَت بعد، فالمعاينة محاكاة على الخادم فقط. يلزم اختبار على قارئ Flutter الحقيقي قبل النشر.");
        }
    }
}

/**
 * One line the owner reads when a preview was NOT given a confirmation because the action may not be finally published
 * (a visual change nobody can prove from here, a missing proof). Drafts and the simulation above it stay usable.
 */
function m4PreviewBlockedNotice(?array $publication): void
{
    if ($publication === null || $publication['allowed'] !== false || ($publication['reason'] ?? null) === null) return;
    echo '<p role="alert" class="notice">' . e((string) $publication['reason']) . '</p>';
    if (($publication['release'] ?? '') !== '') echo '<p><small>' . e((string) $publication['release']) . '</small></p>';
}

/**
 * M4-R05 item 5: every capability the admin can already prepare, validate or simulate that a LATER, compatible app release
 * must adopt before any installed device can use it. One list, one place. Nothing here is built, uploaded or released;
 * Alpha v5 and the old client interfaces are untouched. [guard] is what the admin does today so that nothing breaks
 * meanwhile; [proof] names the test that pins that guard. [reader] names the app test that shows the coming release reading
 * it (M4-11 and M4-12, in this tree and in no installed app); empty when nothing in the app reads it yet.
 *
 * @return list<array{id: string, capability: string, shippedToday: string, needs: string, guard: string, proof: string, reader: string}>
 */
function m4ReleaseNeeds(): array
{
    return [
        ['id' => 'optional-units', 'capability' => 'وحدات اختيارية في المنهج', 'shippedToday' => 'المسار المطلوب يُحسب من الدروس المنشورة فقط؛ لا شيء يقرأ وحدات',
            'needs' => 'قارئ يفهم مخطط المنهج (units/requires) ويعرض الوحدات الاختيارية', 'guard' => 'دروس الوحدة لا تدخل التغذية القديمة أبدًا؛ المنهج يُنشر في مفتاحه الخاص', 'proof' => 'test/features/academy/academy_optional_unit_compat_test.dart', 'reader' => 'test/features/academy/academy_made_test.dart'],
        ['id' => 'academy-catalog', 'capability' => 'مستويات ومواد ومناهج وامتحانات تُنشأ من الإدارة، وأسماء وترتيب وقواعد المستويات الحالية', 'shippedToday' => 'المستويات والمواد والامتحانات ثابتة في التطبيق ولا يقرأ ?feed=academy-catalog',
            'needs' => 'قارئ يقرأ academy-catalog (reader=1) ويحسب الفتح والإتمام بقواعد academy-catalog-rules.php ويعدّ المحاولات على الجهاز', 'guard' => 'معرّفات مستقلة لا يقبلها أي نمط قديم؛ التغذية القديمة تُقارن بصمةً ببصمة قبل كل نشر', 'proof' => 'hosting/tests/academy_catalog_test.php', 'reader' => 'test/features/academy/academy_made_server_test.dart'],
        ['id' => 'certificate-template', 'capability' => 'قالب الشهادة من الخادم', 'shippedToday' => 'التطبيق يتحقق من قالب ويطبعه (certificate_template.dart) لكنه لا يجلبه',
            'needs' => 'إصدار يجلب القالب ومسار تغذية جديد يُضاف وقتها', 'guard' => 'قواعد الشهادة في PHP وDart متطابقة (23 حالة)؛ لا مسار تغذية الآن', 'proof' => 'hosting/tests/academy_rules_parity_test.php', 'reader' => 'test/features/academy/academy_made_server_test.dart'],
        ['id' => 'progression-prerequisites', 'capability' => 'شروط التقدّم الجديدة (أنواع متطلبات، منع بالدرجة)', 'shippedToday' => 'متطلبات الاختبارات في المخطط فقط',
            'needs' => 'قارئ يطبّق أنواع المتطلبات الجديدة', 'guard' => 'الإدارة ترفض نشر قاعدة لا يطبّقها أي قارئ', 'proof' => 'hosting/tests/academy_curriculum_test.php', 'reader' => 'test/features/academy/academy_made_test.dart'],
        ['id' => 'attempt-limits', 'capability' => 'حدّ عدد محاولات الاختبار', 'shippedToday' => 'لا قارئ يفرض حدًّا',
            'needs' => 'قارئ يعدّ المحاولات ويفرض الحد', 'guard' => 'لا تُنشر قاعدة محاولات', 'proof' => 'hosting/tests/academy_assessment_test.php', 'reader' => 'test/features/academy/academy_made_server_test.dart'],
        ['id' => 'episode-order', 'capability' => 'ترتيب مخصص للحلقات (حقل order)', 'shippedToday' => 'التطبيق يرتّب الحلقات بالرقم دائمًا ويتجاهل order',
            'needs' => 'قارئ يرتّب بـ order ويبقي الرقم مرجع التشغيل والنص', 'guard' => 'النقل لا يغيّر رقم الحلقة ولا ملفها ولا نصها؛ ومنع تغيير رقم حلقة منشورة', 'proof' => 'hosting/tests/m4_library_test.php', 'reader' => 'test/core/managed_feeds_screens_test.dart'],
        ['id' => 'series-covers', 'capability' => 'أغلفة السلاسل والمواسم والمقالات', 'shippedToday' => 'التطبيق لا يعرض غلاف سلسلة؛ المقال يقرأ coverImage فقط',
            'needs' => 'قارئ يعرض الغلاف + إثبات تخطيطه', 'guard' => 'الغلاف تغيير بصري: مسودة ومحاكاة فقط ولا نشر نهائي قبل إثبات التخطيط', 'proof' => 'hosting/tests/m4_library_publish_test.php', 'reader' => 'test/core/managed_feeds_screens_test.dart'],
        ['id' => 'series-aliases', 'capability' => 'الأسماء القديمة للسلاسل (alias)', 'shippedToday' => 'التطبيق يعرف السلسلة بمعرّفها فقط',
            'needs' => 'قارئ/روابط تحوّل الاسم القديم إلى المعرّف الثابت', 'guard' => 'الاسم المحفوظ لا يتعارض مع سلسلة أو قصة أو قسم أساسي؛ التعارض يمنع النشر', 'proof' => 'hosting/tests/m4_library_test.php', 'reader' => 'test/core/managed_feeds_screens_test.dart'],
        ['id' => 'single-language-articles', 'capability' => 'مقال بلغة واحدة (سحب ترجمة أو أصل)', 'shippedToday' => 'التطبيق يرفض تغذية فيها مقال ناقص لغة',
            'needs' => 'قارئ يقرأ locales وlocaleFallback ويعرض لغة واحدة', 'guard' => 'المقال يصل التطبيق الحالي بلغة بديلة مسموحة أو لا يصل أبدًا', 'proof' => 'hosting/tests/m4_articles_test.php', 'reader' => 'test/core/managed_feeds_screens_test.dart'],
        ['id' => 'hadith-provider-choice', 'capability' => 'اختيار مزوّد الحديث من قائمة مدعومة', 'shippedToday' => 'التطبيق يتصل بـ HadeethEnc فقط ويقرأ الحزم المثبتة',
            'needs' => 'قارئ يقرأ library.hadithProvider ويطبّق ترتيب المصادر والعزو', 'guard' => 'الاختيار من قائمة ثابتة، العزو والشروط من القائمة لا من الإدخال، لا عنوان حر', 'proof' => 'hosting/tests/m4_hadith_provider_test.php', 'reader' => 'test/features/hadith/local/hadith_providers_m4_test.dart'],
        ['id' => 'quran-edition-availability', 'capability' => 'إتاحة طبعة مصحف مثبّتة أو إيقافها من الإدارة', 'shippedToday' => 'قائمة الطبعات ثابتة في التطبيق (التجويد والمدينة) ولا يقرأ إتاحتها من التغذية',
            'needs' => 'قارئ يقرأ library.quran.editions ويُخفي الطبعة الموقوفة ويفتح الافتراضية لمن اختارها', 'guard' => 'لا يُوقَف كل الطبعات؛ المعرّفات والمجلدات ثابتة؛ التطبيق الحالي لا يتأثر', 'proof' => 'hosting/tests/m4_quran_test.php', 'reader' => 'test/features/quran/published_quran_test.dart'],
        ['id' => 'quran-new-edition', 'capability' => 'إضافة مصحف جديد من الإدارة (معالج M4-Q1)', 'shippedToday' => 'الطبعات enum في القارئ وخدمة القرآن ترفض أي طبعة غير 1 و19',
            'needs' => 'إصدار واحد يدعم بروتوكول page-glyph-v1؛ بعده تُضاف أي طبعة متوافقة من الإدارة بلا تعديل في التطبيق ولا في خدمة القرآن', 'guard' => 'الطبعة تُبنى من ملفاتها الأصلية وتُفحص كلمة كلمة وببصمة لكل ملف، ولا تصل القارئ المثبّت', 'proof' => 'hosting/tests/quran_editions_test.php', 'reader' => 'test/features/quran/hosted_mushaf_test.dart'],
        ['id' => 'quran-audio-sources', 'capability' => 'ترتيب مصادر صوت التلاوة وإيقافها من القائمة المعتمدة', 'shippedToday' => 'الترتيب ثابت في التطبيق: Quran Foundation ثم MP3Quran',
            'needs' => 'قارئ يقرأ library.quran.audioSources', 'guard' => 'قائمة ثابتة بلا عنوان حر؛ لا يُوقَف كل المصادر ولا يُترك قارئ مفعّل بلا تسجيل', 'proof' => 'hosting/tests/quran_editions_test.php', 'reader' => 'test/features/quran/published_quran_test.dart'],
        ['id' => 'reciter-details', 'capability' => 'رواية القارئ وصورته وترخيصه وسياسة التوقيت وإيقاف سور القرّاء الافتراضيين', 'shippedToday' => 'التطبيق يقرأ تفعيل القارئ وقائمة سور القرّاء المرخّصين فقط',
            'needs' => 'قارئ يقرأ library.quran.reciterDetails (الرواية، الصورة، التوقيت، السور الموقوفة)', 'guard' => 'ما لا يقرؤه التطبيق يُحفظ في التفاصيل ولا يُكتب في صف القارئ؛ قائمة سور القارئ المرخّص تتبع الإيقاف فعلًا', 'proof' => 'hosting/tests/m4_quran_test.php', 'reader' => 'test/core/managed_feeds_screens_test.dart'],
        ['id' => 'translation-catalog', 'capability' => 'فهرس ترجمات مدعوم يُفعَّل ويُوقَف', 'shippedToday' => 'التطبيق يطلب ترجمة QuranEnc الإنجليزية الثابتة مباشرة',
            'needs' => 'قارئ يقرأ library.quran.translations ويعرض العزو والإصدار', 'guard' => 'الفهرس ثابت (لا مزوّد حر)، وخريطة الآيات تُطابق المصحف أو تُرفض', 'proof' => 'hosting/tests/m4_quran_test.php', 'reader' => 'test/features/quran/unified_reader_test.dart'],
        ['id' => 'quran-font-activation', 'capability' => 'خط عام جديد وخط صفحات لطبعة جديدة', 'shippedToday' => 'الخطوط مضمّنة في البناء وخطوط صفحات الطبعتين تأتي من خدمة القرآن',
            'needs' => 'بناء يضمّن الخط أو بروتوكول صفحات معتمد متوافق', 'guard' => 'الخط الجديد يُسجَّل ويُجهَّز ويبقى «بانتظار إصدار يدعمه»؛ لا رابط خط حر؛ خط الصفحات لا يُستبدل بخط عام', 'proof' => 'hosting/tests/m4_quran_test.php', 'reader' => ''],
        ['id' => 'signed-font-bundles', 'capability' => 'حزم خطوط موقّعة تُنزَّل (قرار منفصل، غير مفعّل)', 'shippedToday' => 'لا آلية في التطبيق ولا في الخادم',
            'needs' => 'موافقة المالك وتقييم أمني وقارئ متوافق — لا تُفعَّل ضمن M4-05', 'guard' => 'لا حقل في الإدارة ولا مسار لتنزيل خط', 'proof' => 'hosting/tests/m4_quran_test.php', 'reader' => ''],
        ['id' => 'reader-defaults', 'capability' => 'قيم افتراضية للقراءة والتحفيظ وسرعة التشغيل لمن لم يختر', 'shippedToday' => 'القيم الافتراضية داخل التطبيق (حجم الخط 27، ورق تلقائي، تمرير؛ تكرار 5؛ سرعة 1)، ولا يقرأ شيئًا من التغذية، وأي تغيير يكتب كل حقول المجموعة',
            'needs' => 'قارئ يقرأ library.defaults ويطبّقها حيث لا مفتاح محفوظًا فقط ويعدّ المجموعة المكتوبة كاملة اختيارًا', 'guard' => 'النطاقات مطابقة لما يقصّه التطبيق؛ الاختيار الصريح (ولو طابق القديم) لا يُستبدل؛ الصوت الجاري لا يتغيّر', 'proof' => 'hosting/tests/m4_defaults_test.php', 'reader' => 'test/core/managed_feeds_test.dart'],
        ['id' => 'regional-prayer-defaults', 'capability' => 'طريقة حساب الصلاة وفواصل الإقامة وعصر الحنفية افتراضيًا لكل دولة', 'shippedToday' => 'جدول الدول في الكود (PrayerMethod.forCountry وIqamaOffsets.forCountry) والمستخدم يختار طريقته',
            'needs' => 'قارئ يقرأ library.defaults.prayer ويطبّقها فقط لمن لا يملك طريقة محفوظة', 'guard' => 'طرق التطبيق المعروفة فقط، وجهة الدولة أو الطريقتان العامّتان؛ مقابلة بمخرجات مثبّتة؛ لا موقع يُرفع', 'proof' => 'hosting/tests/m4_defaults_test.php', 'reader' => 'test/core/managed_feeds_test.dart'],
        ['id' => 'qibla-guidance', 'capability' => 'سطر إرشاد للقبلة', 'shippedToday' => 'نصوص الإرشاد داخل التطبيق ولا تُقرأ من التغذية',
            'needs' => 'قارئ يعرض نص الإرشاد من library.defaults.qibla', 'guard' => 'نص عادي فقط بلا روابط؛ لا حقل لاتجاه أو إحداثيات أو مستشعر؛ حساب الاتجاه لا يُمسّ', 'proof' => 'hosting/tests/m4_defaults_test.php', 'reader' => 'test/core/managed_feeds_screens_test.dart'],
        ['id' => 'reminder-defaults', 'capability' => 'الأوقات التي تبدأ بها تذكيرات الجهاز، وسطر قصير من نصوص التطبيق فيها', 'shippedToday' => 'أوقات ونصوص ثابتة في التطبيق، وكل التذكيرات مقفولة حتى يشغّلها المستخدم',
            'needs' => 'قارئ يبدأ بها لمن لم يحفظ إعدادات تذكيراته بعد (نسخة Play 9)', 'guard' => 'لا حقل يشغّل تذكيرًا؛ المحفوظ على الجهاز يبقى كما هو؛ لا آية ولا ذكر ولا حديث من هنا', 'proof' => 'hosting/tests/m4_defaults_test.php', 'reader' => 'test/core/managed_feeds_test.dart'],
        ['id' => 'calendar-overrides', 'capability' => 'تعديل التاريخ الهجري بيوم أو يومين وتواريخ مناسبات بعد الرؤية وإخفاء مناسبة', 'shippedToday' => 'التقويم أم القرى ثابت في التطبيق؛ يقرأ فقط تواريخ رحلة رمضان (app.ramadan)',
            'needs' => 'قارئ يطبّق library.defaults.calendar على التاريخ والمناسبات دون المساس بثيم رمضان', 'guard' => 'الاستثناء ضمن يومين من حساب أم القرى؛ تواريخ رحلة رمضان خلال ثلاثة أيام؛ لا علاقة بالثيم ولا بالإشعارات', 'proof' => 'hosting/tests/m4_defaults_test.php', 'reader' => 'test/core/managed_feeds_test.dart'],
        ['id' => 'zakat-presets', 'capability' => 'أساس النصاب (ذهب أو فضة) وسعر مرجعي بمصدره وعملته وتاريخه ومدة صلاحيته', 'shippedToday' => 'يكتب المستخدم أسعار الجرام بنفسه؛ لا مصدر سعر في التطبيق ولا قراءة من التغذية',
            'needs' => 'قارئ يقرأ library.worship.zakat ويعرض مصدر السعر وتقادمه ويملأ حقل السعر اقتراحًا لا إلزامًا', 'guard' => 'المعادلة (٢٫٥٪، ٨٥ جم، ٥٩٥ جم) ثابتة ولا تُدخل من الخادم؛ الوحدة الجرام؛ عملة واحدة؛ لا مدخل شخصي يُحفظ', 'proof' => 'hosting/tests/m4_worship_test.php', 'reader' => 'test/core/managed_feeds_screens_test.dart'],
        ['id' => 'tasbih-khatma-defaults', 'capability' => 'عبارة وهدف التسبيح وصفحات جلسة الختمة افتراضيًا لمن لا عدّاد ولا خطة عنده', 'shippedToday' => 'القيم الافتراضية داخل التطبيق (سبحان الله، ٣٣؛ عشرون صفحة) ولا يقرأ شيئًا من التغذية',
            'needs' => 'قارئ يقرأ library.worship.defaults ويطبّقها فقط حيث لا مفتاح محفوظًا (tasbih.v1 وworship.dailyReadingPlan.v1) ويعدّ المخزَّن اختيارًا', 'guard' => 'ما خزّنه الجهاز يبقى كما هو؛ الأهداف والعبارات من قوائم التطبيق نفسها', 'proof' => 'hosting/tests/m4_worship_test.php', 'reader' => 'test/core/managed_feeds_test.dart'],
        ['id' => 'layout-preview', 'capability' => 'معاينة حقيقية لشكل الشاشة (الخطوط، RTL، الأبعاد)', 'shippedToday' => 'معاينات الخادم محاكاة بيانات ولا تدّعي تطابق التخطيط',
            'needs' => 'نسخة ويب من التطبيق نفسه مثبتة في مخزن الخادم الخاص (tool/screen_app) تعرض النسخة الخاصة وتقيسها؛ وتطابق الهاتف يبقى اختبار جهاز', 'guard' => 'التغيير البصري لا يُنشر نهائيًا قبل اعتماد المالك أربع شاشات مقيسة لنفس البصمة؛ المسودة والمحاكاة تعمل دائمًا', 'proof' => 'hosting/tests/m4_screen_test.php', 'reader' => 'test/screen/screen_probe_test.dart'],
    ];
}
