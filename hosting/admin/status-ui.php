<?php
declare(strict_types=1);

/*
 * One name and one colour for each state of a piece of content, in every module.
 * The values kept in the database do not change: this is only how a state is shown.
 */

/** The six states the dashboard shows, in the order content moves through them. */
const ADMIN_STATES = [
    'draft' => 'مسودة',
    'review' => 'قيد المراجعة',
    'changes' => 'تحتاج تعديلًا',
    'approved' => 'معتمد',
    'published' => 'منشور',
    'withdrawn' => 'مسحوب',
];

/** Each module's stored value, and the shown state it belongs to. */
const ADMIN_STATE_OF = [
    'draft' => 'draft', 'no_draft' => 'draft', 'placeholder' => 'draft',
    'pending_review' => 'review', 'in_review' => 'review', 'pending' => 'review', 'review' => 'review',
    'needs_changes' => 'changes', 'changes_requested' => 'changes', 'changes_required' => 'changes',
    'stale' => 'changes', 'outdated' => 'changes', 'rejected' => 'changes',
    'approved' => 'approved', 'resolved' => 'approved',
    'published' => 'published',
    'archived' => 'withdrawn', 'withdrawn' => 'withdrawn', 'deprecated' => 'withdrawn', 'unavailable' => 'withdrawn',
];

/** The shown state for a stored value; anything unknown is shown as a draft. */
function adminState(string $value): string
{
    return ADMIN_STATE_OF[$value] ?? 'draft';
}

/**
 * The words for a stored value. A value that is one of the six states gets that state's name.
 * A value that means more than its state (rejected, stale, resolved) keeps the module's own
 * words, passed as $own, but takes its state's colour.
 */
function adminStateLabel(string $value, ?string $own = null): string
{
    if ($own !== null && !isset(ADMIN_STATES[$value]) && !in_array($value, ['pending_review', 'in_review', 'pending',
        'needs_changes', 'changes_requested', 'changes_required', 'archived'], true)) {
        return $own;
    }
    return ADMIN_STATES[adminState($value)];
}

/** A coloured state chip. */
function adminStateChip(string $value, ?string $own = null): string
{
    return adminChip(adminState($value), adminStateLabel($value, $own));
}

/** A chip in one of the six states' colours, with words of the page's own (for example "تعديل غير منشور"). */
function adminChip(string $state, string $label): string
{
    $state = isset(ADMIN_STATES[$state]) ? $state : 'draft';
    return '<span class="state state-' . $state . '">' . e($label) . '</span>';
}
