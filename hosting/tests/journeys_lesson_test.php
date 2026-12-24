<?php
declare(strict_types=1);

/*
 * The `lesson` document kind (madar.lesson/1): checked on import like the
 * app checks it, kept beside an overview for older apps, released and
 * served unchanged, and read as plain text by the catalog. Placeholder
 * words only, never religious text; every database is in memory.
 */

require __DIR__ . '/../admin/catalog-agent.php';
require __DIR__ . '/../admin/journeys-agent.php';

function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
function field(string $key): string { return is_string($_POST[$key] ?? null) ? $_POST[$key] : ''; }

require __DIR__ . '/../admin/journeys-admin.php';
require __DIR__ . '/../admin/journeys-public.php';

function jl(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function jlLesson(string $title = 'Placeholder lesson'): string
{
    return implode("\n", ["@title $title", '@subtitle Placeholder subtitle', '', 'Opening paragraph with a note[^1].', '',
        '## First section', '', '::quran 1:1', 'Placeholder verse words', '', '::hadith test:1 | Placeholder collection 1',
        'Placeholder hadith words', '', 'Second paragraph with **bold** and a note[^2].', '', '## Summary', '', '- One point.', '',
        '[^1]: Placeholder source one.', '[^2]: Placeholder source two.']);
}

function jlDefinition(): array
{
    return ['id' => 'synthetic-lesson', 'version' => 1, 'title' => ['ar' => 'رحلة تجريبية', 'en' => 'Synthetic'],
        'category' => 'learning', 'publication' => 'draft', 'plans' => [['id' => 'steady', 'strategy' => 'sequential']],
        'phases' => [['id' => 'one', 'sessions' => [['id' => 'S-01', 'title' => ['ar' => 'عنوان', 'en' => 'Title'],
            'blocks' => [['id' => 'body', 'type' => 'overview']]]]]]];
}

function jlPackage(array $documents): string
{
    return catalogJson(['schemaVersion' => 1, 'kind' => 'madar-journey-package', 'packageId' => 'synthetic-lesson-pkg',
        'journeyId' => 'synthetic-lesson', 'publishAllowed' => false, 'definition' => jlDefinition(),
        'sessions' => [['id' => 'S-01', 'title' => ['ar' => 'عنوان', 'en' => 'Title'], 'documents' => $documents,
            'source' => ['lessonId' => 'lesson-synthetic-S-01', 'compositionRecord' => 'record-1']]]]);
}

$overview = [['kind' => 'overview', 'language' => 'ar', 'plainText' => 'نص تجريبي'],
    ['kind' => 'overview', 'language' => 'en', 'plainText' => 'Placeholder overview']];
$lessons = [['kind' => 'lesson', 'language' => 'ar', 'plainText' => jlLesson('درس تجريبي')],
    ['kind' => 'lesson', 'language' => 'en', 'plainText' => jlLesson()]];

// The markup rules match the app's parser.
jl(jrnLessonProblems(jlLesson()) === [], 'a well-formed lesson has no problems: ' . implode('; ', jrnLessonProblems(jlLesson())));
foreach ([
    'needs one @title line' => str_replace('@title ', '@nottitle ', jlLesson()),
    'marker 2 has no note' => str_replace('[^2]: Placeholder source two.', '', jlLesson()),
    'note 3 is not used' => jlLesson() . "\n[^3]: Unused.",
    'note 2 appears twice' => jlLesson() . "\n[^2]: Again.",
    'unknown directive' => jlLesson() . "\n::video 1",
    'has a link or a tag' => str_replace('Opening', '<b>Opening</b>', jlLesson()),
    'a verse or hadith without its words' => str_replace('Placeholder verse words', '', jlLesson()),
    'no such verse' => str_replace('::quran 1:1', '::quran 115:1', jlLesson()),
] as $expected => $markup) {
    $problems = implode('; ', jrnLessonProblems($markup));
    jl(str_contains($problems, $expected), "expected '$expected', got: $problems");
}
jl(str_contains(implode('; ', jrnLessonProblems('[x](https://example.test)')), 'link'), 'a markdown link is refused');
jl(jrnLessonInternalIds('see fiqh-088, hadeethenc:4810, RAM-HLOOK-13 and (repentance-007)') === ['fiqh-088', 'hadeethenc:4', 'RAM-HLOOK-13', 'repentance-007'],
    'internal ids in reader text are found');
jl(jrnLessonInternalIds("::hadith bukhari:1957 | Label\n::quran 2:184\nSahih Muslim (2577), verses 2:1-5.") === [], 'ordinary references are not internal ids');

// Import: a lesson needs its overview beside it, for apps that do not show lessons.
$ok = jrnReadPackage(jlPackage([...$overview, ...$lessons]));
jl($ok['invalid'] === [], 'a session with an overview and a lesson imports: ' . implode('; ', $ok['invalid']));
$alone = jrnReadPackage(jlPackage($lessons));
jl(str_contains(implode('; ', $alone['invalid']), 'needs an overview in ar'), 'a lesson without an overview is refused');
$broken = $lessons;
$broken[1]['plainText'] = str_replace('[^2]: Placeholder source two.', '', $broken[1]['plainText']);
$bad = jrnReadPackage(jlPackage([...$overview, ...$broken]));
jl(str_contains(implode('; ', $bad['invalid']), 'lesson marker 2 has no note'), 'a broken lesson is refused before saving');
$twice = jrnReadPackage(jlPackage([...$overview, ...$lessons, $lessons[0]]));
jl(str_contains(implode('; ', $twice['invalid']), 'a second lesson in ar'), 'one lesson per language');

// Saved as a draft, reviewed, released, and served exactly as given; the private source stays private.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$preview = jrnPreviewImport($db, $ok, 5);
jl(isset($preview['confirmation']) && $preview['published'] === false, 'the preview offers a token and publishes nothing');
$saved = jrnCommitImport($db, $ok, 5, 'test', $preview['confirmation'], true);
jl($saved['saved'] && !$saved['published'], 'the lesson is saved as a draft only');
$draft = jrnSessionDraft($db, 'synthetic-lesson', 'S-01');
jl(array_column($draft['documents'], 'kind') === ['overview', 'overview', 'lesson', 'lesson'], 'the draft keeps all four documents');
jl(jrnStageBundle($db)['files'] === ['catalog.json' => jrnStageBundle($db)['files']['catalog.json']]
    && jrnPublicPayload($db, 'journey-session', ['journey' => 'synthetic-lesson', 'session' => 'S-01']) === null,
    'an unreleased lesson reaches no public file');
foreach (jrnSessionHeads($db, 'synthetic-lesson') as $id => $head) {
    jrnRecordDecision($db, 'synthetic-lesson', 'session', $id, $head['revision'], $head['hash'], 'approved', '', 'owner');
}
jrnRelease($db, 'synthetic-lesson', jrnDefinition($db, 'synthetic-lesson')['revision'], true, 'owner');
jrnSaveSettings($db, 'synthetic-lesson', ['enabled' => true] + jrnSettings($db, 'synthetic-lesson'), 'owner');
$one = jrnPublicPayload($db, 'journey-session', ['journey' => 'synthetic-lesson', 'session' => 'S-01']);
jl($one['documents'][3]['kind'] === 'lesson' && $one['documents'][3]['plainText'] === jlLesson(), 'the released lesson is served unchanged');
jl($one['documents'][1]['plainText'] === 'Placeholder overview', 'the overview is still served for older apps');
jl(!isset($one['source']), 'the composition record reference stays private');

// Plain reading text for the catalog and AI readers: no markup left, notes at the end.
$plain = jrnLessonPlainText(jlLesson());
jl(!str_contains($plain, '::') && !str_contains($plain, '@title') && !str_contains($plain, '**') && !str_contains($plain, '[^'),
    'no markup is left in the plain text');
jl(str_contains($plain, '﴿Placeholder verse words﴾ [1:1]') && str_contains($plain, '«Placeholder hadith words» (Placeholder collection 1)'),
    'verses and hadith keep their references');
jl(str_ends_with($plain, "1. Placeholder source one.\n2. Placeholder source two."), 'notes come at the end');

// A story: the lesson with pictures and a question. Older apps keep the lesson, so both say the same words.
$story = static fn (string $picture = 'one-ab12.webp'): string => str_replace("::quran 1:1", "::image $picture | Placeholder picture\n::quran 1:1",
    str_replace('## Summary', "::quiz Placeholder question?\n- One\n* Two\n= Placeholder praise\n\n## Summary", jlLesson()));
jl(jrnLessonProblems($story(), true) === [], 'a well-formed story has no problems: ' . implode('; ', jrnLessonProblems($story(), true)));
jl(str_contains(implode('; ', jrnLessonProblems($story())), 'unknown directive'), 'a lesson may not carry pictures: older apps would refuse it');
foreach (['../one.webp', '/journey-media/x/one.webp', 'One.webp', 'one.svg', 'one.webp?x=1'] as $file) {
    jl(jrnLessonProblems($story($file), true) !== [], "the picture name $file is refused");
}
foreach (['no right answer' => ['* Two', '- Two'], 'two right answers' => ['- One', '* One'], 'one answer' => ["- One\n", ''], 'no praise' => ["= Placeholder praise\n", '']] as $what => [$from, $to]) {
    jl(str_contains(implode('; ', jrnLessonProblems(str_replace($from, $to, $story()), true)), 'a question needs'), "a question with $what is refused");
}
jl(jrnStoryPictures($story()) === ['one-ab12.webp'], 'the picture names are read');
$withStory = [...$overview, ...$lessons, ['kind' => 'story', 'language' => 'en', 'plainText' => $story()]];
$read = jrnReadPackage(jlPackage($withStory));
jl($read['invalid'] === [], 'a story beside its lesson imports: ' . implode('; ', $read['invalid']));
$other = $withStory;
$other[4]['plainText'] = str_replace('Second paragraph', 'Another paragraph', $other[4]['plainText']);
jl(str_contains(implode('; ', jrnReadPackage(jlPackage($other))['invalid']), 'same words'), 'a story that says something else than its lesson is refused');
jl(str_contains(implode('; ', jrnReadPackage(jlPackage([...$overview, $lessons[0], $withStory[4]]))['invalid']), 'needs a lesson in en'), 'a story needs its lesson');

// It is not released before its pictures are on the server, and then it is served unchanged beside the lesson.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
jrnCommitImport($db, $read, 5, 'test', jrnPreviewImport($db, $read, 5)['confirmation'], true);
foreach (jrnSessionHeads($db, 'synthetic-lesson') as $id => $head) {
    jrnRecordDecision($db, 'synthetic-lesson', 'session', $id, $head['revision'], $head['hash'], 'approved', '', 'owner');
}
$ready = jrnReadiness($db, 'synthetic-lesson');
jl($ready['missingPictures'] === ['one-ab12.webp'] && !$ready['readyForRelease'], 'a missing picture holds the release');
$site = sys_get_temp_dir() . '/madar-story-' . bin2hex(random_bytes(6));
define('ROOT', $site);
mkdir("$site/journey-media/synthetic-lesson", 0700, true);
file_put_contents("$site/journey-media/synthetic-lesson/one-ab12.webp", 'x');
$ready = jrnReadiness($db, 'synthetic-lesson');
unlink("$site/journey-media/synthetic-lesson/one-ab12.webp");
foreach (["$site/journey-media/synthetic-lesson", "$site/journey-media", $site] as $folder) rmdir($folder);
jl($ready['missingPictures'] === [] && $ready['readyForRelease'], 'with its picture the story can be released');

// A plan may open every session from the first day; a definition without it keeps its bytes.
$plan = static fn (array $extra): array => ['plans' => [['id' => 'steady', 'strategy' => 'flexible'] + $extra]] + jlDefinition();
$open = jrnDefinitionPayload(catalogJson($plan(['open' => true])));
jl($open['issues'] === [] && $open['definition']['plans'][0]['open'] === true, 'an open plan is kept');
jl(jrnDefinitionPayload(catalogJson($plan(['open' => false])))['body'] === jrnDefinitionPayload(catalogJson($plan([])))['body'], 'a plan that is not open is stored as before');

echo "journeys lesson tests passed\n";
