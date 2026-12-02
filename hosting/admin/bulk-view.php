<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) { http_response_code(404); exit; }

/*
 * The markup of the multi-select controls (see bulk.php and bulk-select.js). A bulk form is a standalone form holding the action, the
 * CSRF token and the toolbar («تحديد الكل», the count and the action button); the checkboxes sit in the list rows and belong to it through
 * their `form` attribute, so rows that contain forms of their own stay valid HTML. Without the script the checkboxes and the button still
 * work; only «تحديد الكل» (and the live count) need it.
 */

/**
 * @param array<string, string> $hidden extra fields the action needs (for example the section id or the operation)
 */
function bulkForm(string $id, string $action, ?int $revision, array $hidden, string $button, string $label = 'تحديد الكل', string $class = 'quiet danger'): void
{
    echo '<form method="post" id="' . e($id) . '" class="bulk-bar" data-bulk>';
    controls($action, $revision);
    echo '<input type="hidden" name="multi" value="1">';
    foreach ($hidden as $name => $value) echo '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
    echo '<label class="check bulk-all" data-bulk-all-label hidden><input type="checkbox" data-bulk-all> ' . e($label) . '</label>';
    echo '<span class="bulk-count" data-bulk-count role="status" aria-live="polite"></span>';
    echo '<button class="' . e($class) . '" data-bulk-submit>' . e($button) . '</button>';
    echo '</form>';
}

function bulkCheckbox(string $formId, string $value, string $label, string $name = 'selected'): void
{
    echo '<input type="checkbox" class="bulk-pick" name="' . e($name) . '[]" value="' . e($value) . '" form="' . e($formId) . '" data-bulk-item aria-label="' . e($label) . '">';
}

/** The sentence on the confirmation page for a multiple action, with how many it is about. */
function bulkConfirmMessage(string $section, string $action, string $op, int $count): ?string
{
    if ($count < 1) return null;
    $n = arabicDigits((string) $count);
    $tail = ' لا يتغيّر التطبيق حتى تنشر المسودة، ويمكن استرجاع إصدار منشور سابق من «سجل النشر». هل تريد المتابعة؟';
    if ($action === 'archive_stories') return 'ستُخفى ' . $n . ' حلقة بكل ملفاتها من التطبيق وتنتقل إلى الأرشيف، ويمكن استعادتها منه. هل تريد المتابعة؟';
    if ($action !== 'delete') return null;
    if ($section === 'library_sections') {
        return match ($op) {
            'sections' => 'سيُحذف ' . $n . ' قسمًا وكل ما فيها من روابط ومواسم وحلقات من المسودة.' . $tail,
            'links' => 'سيُحذف ' . $n . ' رابطًا من هذا القسم في المسودة.' . $tail,
            'seasons' => 'سيُحذف ' . $n . ' موسمًا بكل حلقاتها من المسودة. ملفات التسجيل نفسها لا تُحذف.' . $tail,
            'episodes' => 'ستُحذف ' . $n . ' حلقة من هذا الموسم في المسودة. ملفات التسجيل نفسها لا تُحذف.' . $tail,
            default => null,
        };
    }
    return 'سيُحذف ' . $n . ' عنصرًا من المسودة.' . $tail;
}
