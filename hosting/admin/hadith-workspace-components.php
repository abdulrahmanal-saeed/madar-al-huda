<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) exit;

function hadithWorkspaceSourceFacts(string $id, ?array $source): void
{
    if ($source === null): ?>
      <p><bdi><?= e($id) ?></bdi> · مصدر غير مسجّل</p>
    <?php return; endif; ?>
    <p><bdi><?= e($id) ?></bdi> · <?= e($source['name']['ar'] ?: $source['name']['en']) ?>
      · الترخيص <bdi><?= e($source['license'] ?: '—') ?></bdi>
      · إصدار المصدر <bdi><?= e($source['version'] ?: '—') ?></bdi>
      · إعادة التوزيع <bdi><?= e($source['redistribution']) ?></bdi>
      · التعديل <bdi><?= e($source['modification']) ?></bdi>
      <?php if ($source['url'] !== ''): ?><br><bdi><?= e($source['url']) ?></bdi><?php endif; ?>
      <?php if ($source['notes'] !== ''): ?><br><?= e($source['notes']) ?><?php endif; ?>
    </p>
    <?php
}

function hadithWorkspaceReader(array $record, string $lang): void
{
    $labels = [
        'ar' => ['intro' => 'المقدمة', 'narrator' => 'راوي المجموعة', 'isnad' => 'الإسناد', 'explanation' => 'شرح المصدر',
            'takhrij' => 'تخريج المصدر', 'editorNote' => 'ملاحظة المحرر', 'editorialNarrators' => 'رواة المجموعة (تحريري)',
            'editorialGlossary' => 'المعجم التحريري', 'editorialWarnings' => 'تنبيهات تحريرية',
            'benefits' => 'فوائد المصدر', 'gradings' => 'أحكام المصدر', 'words' => 'معاني الكلمات', 'references' => 'المراجع',
            'benefit' => 'فائدة تحريرية', 'parallel_narration' => 'رواية موازية', 'grading' => 'حكم على إسناد المجموعة',
            'parallel_grading' => 'حكم على رواية موازية', 'translation_clarification' => 'إيضاح الترجمة'],
        'en' => ['intro' => 'Introduction', 'narrator' => 'Collection narrator', 'isnad' => 'Chain', 'explanation' => 'Source explanation',
            'takhrij' => 'Source takhrij', 'editorNote' => 'Editor note', 'editorialNarrators' => 'Collection narrators (editorial)',
            'editorialGlossary' => 'Editorial glossary', 'editorialWarnings' => 'Editorial warnings',
            'benefits' => 'Source benefits', 'gradings' => 'Source gradings', 'words' => 'Word meanings', 'references' => 'References',
            'benefit' => 'Editorial benefit', 'parallel_narration' => 'Parallel narration', 'grading' => 'Grading of the collection’s chain',
            'parallel_grading' => 'Grading of a parallel narration', 'translation_clarification' => 'Translation clarification'],
    ][$lang];
    $pick = static fn (array $value): string => ($value[$lang] ?? '') !== '' ? $value[$lang] : ($value[$lang === 'ar' ? 'en' : 'ar'] ?? '');
    $line = static function (string $label, string $content): void {
        if ($content !== '') echo '<p><strong>' . e($label) . '</strong> ' . nl2br(e($content)) . '</p>';
    };
    $citations = static fn (array $refs): string => implode("\n", array_map(
        static fn (array $ref): string => $ref['sourceId'] . ' · ' . $ref['citation'], $refs));
    ?>
    <div lang="<?= e($lang) ?>" dir="<?= $lang === 'ar' ? 'rtl' : 'ltr' ?>">
      <h4><?= e($pick($record['title'])) ?></h4>
      <?php $line($labels['narrator'], $pick($record['narrator'])); ?>
      <p lang="ar" dir="rtl"><?= nl2br(e($record['text']['ar'])) ?></p>
      <?php if ($lang === 'en' && $record['text']['en'] !== ''): ?><p lang="en" dir="ltr"><?= nl2br(e($record['text']['en'])) ?></p><?php endif; ?>
      <?php foreach (['intro', 'explanation', 'takhrij', 'editorNote'] as $field) $line($labels[$field], $pick($record[$field])); ?>
      <?php $line($labels['isnad'], $record['isnad']); ?>
      <?php foreach ($record['benefits'] as $row) $line($labels['benefits'], $pick($row['text'])); ?>
      <?php foreach ($record['words'] as $row) $line($labels['words'], $row['word'] . ' · ' . $pick($row['meaning'])); ?>
      <?php foreach ($record['gradings'] as $row) $line($labels['gradings'], $pick($row['grade']) . ' · ' . $pick($row['scholar'])); ?>
      <?php foreach ($record['references'] as $row) $line($labels['references'], implode(' · ', array_filter([$pick($row['book']), $row['chapter'], $row['number']]))); ?>
      <?php foreach ($record['editorialNarrators'] ?? [] as $row) $line($labels['editorialNarrators'], $pick($row['name']) . "\n" . $citations($row['sourceReferences'])); ?>
      <?php foreach ($record['editorialGlossary'] ?? [] as $row) $line($labels['editorialGlossary'], $row['word'] . ' · ' . $pick($row['meaning']) . "\n" . $citations($row['references'])); ?>
      <?php foreach ($record['editorialWarnings'] ?? [] as $row) $line($labels['editorialWarnings'], $pick($row['note']) . "\n" . $citations($row['references'])); ?>
      <?php foreach ($record['editorialEnrichment'] ?? [] as $row):
          $type = $row['type'];
          $label = match ($type) {
              'explanation' => $lang === 'ar' ? 'شرح تحريري' : 'Editorial explanation',
              'takhrij' => $lang === 'ar' ? 'تخريج تحريري' : 'Editorial takhrij',
              'grading' => $labels[isset($row['parallelId']) ? 'parallel_grading' : 'grading'],
              default => $labels[$type],
          };
          $locator = $row['parallelId'] ?? ($type === 'parallel_narration' ? $row['id'] : '');
          if ($locator !== '') $label .= ' · ' . $locator;
          $line($label, implode("\n", array_filter([
              isset($row['scholar']) ? $pick($row['scholar']) : '',
              implode(' / ', array_map($pick, $row['narrators'] ?? [])), $pick($row['text']), $citations($row['references']),
          ])));
      endforeach; ?>
    </div>
    <?php
}
