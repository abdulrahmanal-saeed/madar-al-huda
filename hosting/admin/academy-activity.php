<?php
declare(strict_types=1);

/*
 * The canonical Academy activity (schema version 2). An activity is practice: it never counts toward a certificate
 * and is never used to judge a learner's belief, piety or scholarly standing.
 *
 *   id, lessonId                     stable ids (<lesson>-A01), never renamed
 *   type                             one of ACADEMY_ACTIVITY_TYPES
 *   gradingMode                      automatic | self_assessed | ungraded
 *   completionMode                   submit_answer | complete_interaction | view_model_answer | mark_complete
 *   title, instructions, objective   {ar, en}; objectives: [O1, ...]; duration (text as written)
 *   blocks                           [{type: heading|paragraph|list_item|quote|table, text {ar,en} | rows [[{ar,en}]]}]
 *   prompts                          [{id: P01, text {ar,en}, evidence?}] (open questions, research steps)
 *   items, categories, itemOptions   graded structures as before (matching, classification, ordering, choices)
 *   key                              item id -> accepted target/option ids (automatic grading only)
 *   acceptedAlternatives             item id -> further accepted written answers (fill in the blanks)
 *   modelAnswer                      {blocks?: [...], byPrompt?: {P01: [{ar,en}]}} shown on request
 *   feedback                         item id -> {correct, incorrect}
 *   evidence, itemEvidence           lesson evidence ids
 *   accessibility                    {ar,en} text alternative for a visual or drag interaction
 *   private                          what the learner writes stays on the device
 *   completion                       completion note as written; declaredType: a graded type the source declared
 *   reader, internalLines            provenance (which reader, how many internal lines were left out); not served
 *
 * Automatic grading needs a complete key: every item keyed to an existing target or option. Open, research and
 * reflective types can never be automatic. A missing key is never filled in.
 */

const ACADEMY_ACTIVITY_GRADED_TYPES = ['single_choice', 'multiple_choice', 'true_false', 'matching', 'ordering', 'classification',
    'categorization', 'sorting', 'fill_blanks', 'structured_comparison', 'multi_matching', 'scenario'];
const ACADEMY_ACTIVITY_OPEN_TYPES = ['guided_reading', 'guided_research', 'open_question', 'reflection', 'written_reflection', 'case_study',
    'research_project', 'scholarly_comparison', 'evidence_analysis', 'source_analysis', 'text_analysis', 'argument_reconstruction',
    'comparative_table', 'self_assessment', 'model_answer', 'short_answer', 'guided_study'];
const ACADEMY_ACTIVITY_TYPES = [...ACADEMY_ACTIVITY_GRADED_TYPES, ...ACADEMY_ACTIVITY_OPEN_TYPES];
const ACADEMY_ACTIVITY_GRADING = ['automatic', 'self_assessed', 'ungraded'];
const ACADEMY_ACTIVITY_COMPLETION = ['submit_answer', 'complete_interaction', 'view_model_answer', 'mark_complete'];
const ACADEMY_ACTIVITY_BLOCKS = ['heading', 'paragraph', 'list_item', 'quote', 'table'];
/** Fields the app never receives. */
const ACADEMY_ACTIVITY_INTERNAL = ['sourceDocuments', 'delivery', 'internalLines', 'internal', 'extraction', 'reader'];

/** {ar, en} where either side may be empty but not both. */
function academyActivityText(mixed $value, string $field, array &$errors): void
{
    if (!is_array($value)) { $errors[] = "{$field} must be an object with ar and en"; return; }
    foreach ($value as $lang => $text) {
        if (!in_array($lang, ['ar', 'en'], true)) $errors[] = "{$field} has unknown language {$lang}";
        elseif (!is_string($text)) $errors[] = "{$field}.{$lang} must be text";
    }
    if (trim((string) ($value['ar'] ?? '')) === '' && trim((string) ($value['en'] ?? '')) === '') $errors[] = "{$field} is empty";
}

function academyActivityBlocks(mixed $blocks, string $field, array &$errors): void
{
    if (!is_array($blocks) || !array_is_list($blocks)) { $errors[] = "{$field} must be a list"; return; }
    foreach ($blocks as $i => $block) {
        $type = is_array($block) ? ($block['type'] ?? null) : null;
        if (!in_array($type, ACADEMY_ACTIVITY_BLOCKS, true)) { $errors[] = "{$field}[{$i}] has an unknown block type"; continue; }
        if ($type === 'table') {
            if (!is_array($block['rows'] ?? null) || $block['rows'] === []) $errors[] = "{$field}[{$i}] table needs rows";
            foreach ((array) ($block['rows'] ?? []) as $r => $row) foreach ((array) $row as $c => $cell) {
                if (!is_array($cell)) { $errors[] = "{$field}[{$i}] cell {$r}:{$c} must be an object with ar and en"; continue; }
                foreach ($cell as $text) if (!is_string($text)) $errors[] = "{$field}[{$i}] cell {$r}:{$c} must be text";
            }
        } else {
            academyActivityText($block['text'] ?? null, "{$field}[{$i}]", $errors);
        }
    }
}

/** Record checks for an activity; legacy (version 1) records keep their former, looser shape. */
function academyValidateActivity(array $body): array
{
    $errors = [];
    $type = $body['type'] ?? null;
    if ($type !== null && !is_string($type)) $errors[] = 'type must be text';
    $v2 = ($body['schemaVersion'] ?? 1) === 2 || isset($body['gradingMode']) || isset($body['completionMode']);
    if (!$v2) return $errors;
    if (!in_array($type, ACADEMY_ACTIVITY_TYPES, true)) $errors[] = 'unknown activity type';
    $grading = $body['gradingMode'] ?? null;
    if (!in_array($grading, ACADEMY_ACTIVITY_GRADING, true)) $errors[] = 'gradingMode must be automatic, self_assessed or ungraded';
    if (!in_array($body['completionMode'] ?? null, ACADEMY_ACTIVITY_COMPLETION, true)) $errors[] = 'completionMode is not one of ' . implode(', ', ACADEMY_ACTIVITY_COMPLETION);
    if (isset($body['lessonId']) && is_string($body['id'] ?? null) && !str_starts_with((string) $body['id'], (string) $body['lessonId'] . '-')) $errors[] = 'the activity id does not belong to its lesson';
    foreach (['title', 'instructions', 'objective', 'accessibility'] as $f) if (isset($body[$f])) academyActivityText($body[$f], $f, $errors);
    if (isset($body['blocks'])) academyActivityBlocks($body['blocks'], 'blocks', $errors);
    $promptIds = [];
    foreach ((array) ($body['prompts'] ?? []) as $i => $prompt) {
        $pid = is_array($prompt) ? ($prompt['id'] ?? '') : '';
        if (!is_string($pid) || preg_match('/^P\d{2}$/', $pid) !== 1) $errors[] = "prompt {$i} needs an id like P01";
        elseif (isset($promptIds[$pid])) $errors[] = "prompt {$pid} repeated";
        $promptIds[$pid] = true;
        academyActivityText(is_array($prompt) ? ($prompt['text'] ?? null) : null, "prompt {$pid}", $errors);
    }
    if (isset($body['modelAnswer'])) {
        $m = $body['modelAnswer'];
        if (!is_array($m)) $errors[] = 'modelAnswer must be an object';
        else {
            if (isset($m['blocks'])) academyActivityBlocks($m['blocks'], 'modelAnswer.blocks', $errors);
            foreach ((array) ($m['byPrompt'] ?? []) as $pid => $parts) foreach ((array) $parts as $part) academyActivityText($part, "modelAnswer {$pid}", $errors);
        }
    }
    $hasContent = !empty($body['blocks']) || !empty($body['prompts']) || !empty($body['items']) || !empty($body['instructions']);
    if (!$hasContent) $errors[] = 'the activity has nothing to show';
    $items = array_column(array_filter((array) ($body['items'] ?? []), 'is_array'), 'id');
    if (count($items) !== count(array_unique($items))) $errors[] = 'item ids repeated';
    if ($grading === 'automatic') {
        if (in_array($type, ACADEMY_ACTIVITY_OPEN_TYPES, true)) $errors[] = "a {$type} activity cannot be graded automatically";
        $key = $body['key'] ?? null;
        if ($items === [] || !is_array($key) || $key === []) $errors[] = 'automatic grading needs items and a key';
        else {
            $targets = array_merge(array_column(array_filter((array) ($body['categories'] ?? []), 'is_array'), 'id'), $items);
            foreach ((array) ($body['itemOptions'] ?? []) as $opts) $targets = array_merge($targets, array_column(array_filter((array) $opts, 'is_array'), 'id'));
            foreach ($items as $id) {
                $answers = $key[$id] ?? null;
                if (!is_array($answers) || $answers === []) { $errors[] = "item {$id} has no key"; continue; }
                if ($type === 'fill_blanks' || $type === 'ordering') continue; // written answers / positions
                foreach ($answers as $a) if (!in_array($a, $targets, true)) $errors[] = "item {$id} is keyed to unknown target {$a}";
            }
        }
    }
    return $errors;
}

/** The activity as the app receives it. */
function academyActivityPublic(array $body): array
{
    return array_diff_key($body, array_flip(ACADEMY_ACTIVITY_INTERNAL));
}
