<?php
declare(strict_types=1);

/*
 * «معالج الاستيراد»: one entry and the same four steps for every import in the dashboard.
 * Each kind runs on the module's own preview and save functions, which save drafts only:
 * nothing is published from an import, and the MCP preview tokens are not touched.
 */

const IMPORT_WIZARD_STEPS = ['المصدر', 'التحقق', 'المعاينة', 'الحفظ كمسودات'];

/** Each kind: title, what it brings in, accepted formats, the module page that runs it, and its preview action. */
const IMPORT_WIZARD_KINDS = [
    'hadith' => ['title' => 'أحاديث وكتب وأبواب', 'about' => 'دفعة من موسوعة الحديث: كتب وأبواب وأحاديث، تُطابق السجلات الموجودة دون تكرار.',
        'formats' => 'JSON أو CSV أو ZIP، لصقًا أو ملفًا', 'section' => 'hadith_editor', 'query' => ['tab' => 'import'], 'action' => 'hadith_import_preview'],
    'fiqh' => ['title' => 'مسائل الفقه المقارن', 'about' => 'من ١ إلى ٥٠ مسألة. JSON ينشئ ويحدّث بالإصدار المحدد، وCSV ينشئ بيانات أساسية فقط.',
        'formats' => 'JSON أو CSV، لصقًا', 'section' => 'fiqh_editor', 'query' => [], 'anchor' => 'fiqh-import', 'action' => 'fiqh_import_preview'],
    'academy' => ['title' => 'حزمة دروس الأكاديمية', 'about' => 'حزمة academy-package/1 من أداة الاستخراج. ما لا يصح يُحجز ولا يُحفظ.',
        'formats' => 'JSON، لصقًا', 'section' => 'academy', 'query' => ['tab' => 'import'], 'action' => 'academy_import_preview'],
    'academy_drive' => ['title' => 'دروس الأكاديمية من Google Drive', 'about' => 'فحص مجلد الأكاديمية في Drive واستخراج الدروس الجاهزة منه.',
        'formats' => 'ملفات المجلد المتصل', 'section' => 'academy', 'query' => ['tab' => 'drive'], 'action' => 'academy_drive_preview'],
    'articles' => ['title' => 'مقالات وتصنيفات', 'about' => 'من ١ إلى ٥٠ عملية إنشاء أو تحديث. الحقول غير المرسلة تبقى كما هي.',
        'formats' => 'JSON، لصقًا أو من النموذج', 'section' => 'articles', 'query' => ['import' => '1'], 'anchor' => 'article-import', 'action' => 'article_preview'],
    'relationships' => ['title' => 'علاقات الشبكة المعرفية', 'about' => 'حزمة علاقات وفق العقد. تُطابق العلاقات الموجودة بدل تكرارها.',
        'formats' => 'JSON، لصقًا', 'section' => 'import_center', 'query' => [], 'action' => 'catalog_import_preview_dashboard'],
];

/** The kinds this user may run, with the link to each. */
function importWizardKinds(array $user): array
{
    $out = [];
    foreach (IMPORT_WIZARD_KINDS as $key => $kind) {
        if (!canSee($user, $kind['section']) || !allowedAction($user, $kind['action'], $kind['section'])) continue;
        $out[$key] = $kind + ['href' => './?' . http_build_query(['section' => $kind['section']] + $kind['query'])
            . (isset($kind['anchor']) ? '#' . $kind['anchor'] : '')];
    }
    return $out;
}

/**
 * The four steps, with $current the step the page is on (1 to 4). Steps before it are done.
 * $failed marks the current step as stopped, for a check that found errors.
 */
function adminImportSteps(int $current, bool $failed = false): string
{
    $html = '<ol class="import-steps" aria-label="خطوات الاستيراد">';
    foreach (IMPORT_WIZARD_STEPS as $index => $label) {
        $step = $index + 1;
        $state = $step < $current ? 'done' : ($step === $current ? ($failed ? 'failed' : 'current') : 'next');
        $html .= '<li class="import-step import-step-' . $state . '"' . ($step === $current ? ' aria-current="step"' : '') . '>'
            . '<span class="import-step-number">' . e(strtr((string) $step, ['1' => '١', '2' => '٢', '3' => '٣', '4' => '٤'])) . '</span>'
            . '<span>' . e($label) . '</span></li>';
    }
    return $html . '</ol><p class="import-steps-back"><a href="./?section=import_wizard">كل أنواع الاستيراد</a> · الاستيراد يحفظ مسودات فقط، ولا يُنشر شيء منه.</p>';
}
