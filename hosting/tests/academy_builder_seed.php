<?php
declare(strict_types=1);

/**
 * A synthetic curriculum written the way the owner writes it, form by form: one level, one subject, three units of ten lessons, and
 * five exams with questions of three kinds. Nothing in it is religious content. Returns the ids and the helpers that made them.
 */
function academyBuilderSeed(M4Site $site, callable $hc): array
{
    $B = 'section=academy&tab=builder';
    $idOf = static function () use ($site): string { preg_match('/[?&]id=(X-[A-Z]{2}-\w{8})/', '&' . $site->at, $m); return $m[1] ?? ''; };
    $create = static function (string $kind, string $parent, array $values) use ($site, $B, $idOf, $hc): string {
        $page = $site->submit("{$B}&kind={$kind}&part={$parent}", ['value="academy_cat_save"'], $values);
        $hc($idOf() !== '' && str_contains($page, 'أُنشئ'), "{$kind} created and opened: " . $site->status);
        return $idOf();
    };
    $name = static fn (string $ar, string $en): array => ['title[ar]' => $ar, 'title[en]' => $en];

    $level = $create('level', '', $name('مستوى من الواجهة', 'Level from the page'));
    $subject = $create('subject', $level, $name('مادة من الواجهة', 'Subject from the page'));
    $units = $lessons = [];
    foreach ([1, 2, 3] as $u) {
        $units[$u] = $create('unit', $subject, $name("الوحدة {$u}", "Unit {$u}"));
        $lines = implode("\n", array_map(static fn (int $n): string => "الدرس {$u}-{$n} | Lesson {$u}-{$n}", range(1, 10)));
        $page = $site->submit("{$B}&id={$units[$u]}", ['value="academy_cat_bulk"'], ['lines' => $lines]);
        preg_match_all('/id=(X-LS-\w{8})"/', html_entity_decode($page), $found);
        $lessons[$u] = array_values(array_unique($found[1]));
        $hc(count($lessons[$u]) === 10, "ten lessons in unit {$u}");
    }
    $all = array_merge(...$lessons);
    foreach ($all as $n => $id) {
        $site->submit("{$B}&id={$id}", ['value="academy_cat_save"'], ['text[ar]' => "# درس\n\nنص الدرس رقم " . ($n + 1), 'text[en]' => "# Lesson\n\nText " . ($n + 1), 'references' => 'مرجع اصطناعي']);
        $hc($site->status === 200 && str_contains($site->last, 'حُفظت النسخة 2'), 'lesson text saved ' . ($n + 1));
    }
    $rules = ['passMark' => '2', 'maxAttempts' => '3', 'cooldownHours' => '24', 'durationMinutes' => '30'];
    $exams = ['after a lesson' => $create('exam', $units[1], $name('امتحان منتصف الوحدة', 'Middle exam') + ['after' => $lessons[1][4]] + $rules), 'end of unit 1' => $create('exam', $units[1], $name('امتحان الوحدة الأولى', 'Unit 1 exam') + $rules),
        'end of unit 3' => $create('exam', $units[3], $name('امتحان الوحدة الثالثة', 'Unit 3 exam') + $rules), 'subject' => $create('exam', $subject, $name('امتحان المادة', 'Subject exam') + $rules), 'level' => $create('exam', $level, $name('امتحان المستوى', 'Level exam') + $rules)];
    $ask = static function (string $owner, array $values) use ($site, $B): string { return $site->submit("{$B}&id={$owner}", ['value="academy_cat_question_add"'], $values); };
    foreach ($exams as $place => $id) {
        $ask($id, ['type' => 'multiple_choice', 'prompt[ar]' => "سؤال اختيار {$place}", 'options[0][text][ar]' => 'خطأ', 'options[1][text][ar]' => 'صواب', 'options[1][correct]' => '1', 'options[2][text][ar]' => 'خطأ آخر', 'explanation[ar]' => 'شرح-سري']);
        $ask($id, ['type' => 'ordering', 'prompt[ar]' => "سؤال ترتيب {$place}", 'options[0][text][ar]' => 'ثانيًا', 'options[0][pos]' => '2', 'options[1][text][ar]' => 'أولًا', 'options[1][pos]' => '1', 'options[2][text][ar]' => 'ثالثًا', 'options[2][pos]' => '3']);
        $page = $ask($id, ['type' => 'matching', 'prompt[ar]' => "سؤال توصيل {$place}", 'options[0][text][ar]' => 'أ', 'options[0][match][ar]' => '١', 'options[1][text][ar]' => 'ب', 'options[1][match][ar]' => '٢']);
        $hc(str_contains($page, 'أسئلة الامتحان (<bdi>3</bdi>)'), "three questions in the exam: {$place}");
    }
    $page = $ask($all[0], ['type' => 'true_false', 'prompt[ar]' => 'سؤال قصير', 'options[0][text][ar]' => 'صح', 'options[0][correct]' => '1', 'options[1][text][ar]' => 'خطأ']);
    $site->submit("{$B}&id={$all[0]}", ['value="academy_cat_save"'], ['quizPass' => '1', 'completion' => 'quiz']);
    return compact('level', 'subject', 'units', 'lessons', 'all', 'exams', 'rules', 'ask', 'create', 'name');
}
