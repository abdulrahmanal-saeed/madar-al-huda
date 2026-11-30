<?php
declare(strict_types=1);
// Shared helpers for the hadith tests. All data is synthetic placeholder text.
require_once __DIR__ . '/../admin/hadith-package.php';
require_once __DIR__ . '/../admin/hadith-agent.php';
require_once __DIR__ . '/../admin/content.php';
require_once __DIR__ . '/../admin/sections.php';
require_once __DIR__ . '/../admin/library-media.php';
require_once __DIR__ . '/../admin/storage.php';
require_once __DIR__ . '/../admin/agent.php';

function hcheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function hreject(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException | AgentError $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) {
            throw new RuntimeException('Rejected for the wrong reason: ' . $error->getMessage() . ' (wanted "' . $contains . '")');
        }
        return;
    }
    throw new RuntimeException('Expected a rejection' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}

function hdb(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    hadithMigrate($db);
    return $db;
}

function huser(string $role = 'reviewer', int $id = 2): array
{
    return ['id' => $id, 'role' => $role, 'name' => 'test'];
}

function hsource(string $id = 'test-source', string $redistribution = 'allowed', string $modification = 'forbidden'): array
{
    return ['id' => $id, 'name' => ['ar' => 'مصدر اختبار', 'en' => 'Test source'], 'publisher' => 'Test publisher', 'version' => '1.0.0',
        'redistribution' => $redistribution, 'modification' => $modification, 'credit' => ['ar' => 'مصدر اختبار', 'en' => 'Test source']];
}

function hbook(string $id = 'test-book', array $extra = []): array
{
    return $extra + ['id' => $id, 'title' => ['ar' => 'كتاب اختبار', 'en' => 'Test book'], 'author' => ['ar' => 'مؤلف', 'en' => 'Author'],
        'sortOrder' => 1, 'expectedCount' => 2];
}

function hhadith(string $stableId = 'mh:test-1', array $extra = []): array
{
    return $extra + ['stableId' => $stableId, 'legacyId' => null,
        'title' => ['ar' => 'عنوان اختبار', 'en' => 'Test title'], 'text' => ['ar' => 'نص اختبار', 'en' => 'Test text'],
        'narrator' => ['ar' => 'راوي اختبار', 'en' => 'Test narrator'],
        'explanation' => ['ar' => 'شرح اختبار', 'en' => ''], 'takhrij' => ['ar' => 'تخريج اختبار', 'en' => 'Test takhrij'],
        'sources' => ['text' => 'test-source', 'translation' => 'test-source', 'explanation' => 'test-source'],
        'sourceVersion' => '1.0.0',
        'references' => [['book' => ['ar' => 'كتاب مرجع', 'en' => 'Reference book'], 'number' => '7']],
        'gradings' => [['grade' => ['ar' => 'درجة اختبار', 'en' => 'Test grade'], 'scholar' => ['ar' => 'عالم اختبار', 'en' => 'Test scholar']]],
        'benefits' => [['text' => ['ar' => 'فائدة اختبار', 'en' => 'Test benefit'], 'sourceId' => 'test-source']],
        'words' => [['word' => 'كلمة', 'meaning' => ['ar' => 'معنى', 'en' => ''], 'sourceId' => 'test-source']],
        'topics' => ['topic-1'],
        'entries' => [['bookId' => 'test-book', 'chapterId' => 'test-book-ch1', 'number' => '1', 'order' => 1, 'edition' => '']]];
}

/** Saves and fully publishes one record as a reviewer, bypassing nothing. */
function hpublish(PDO $db, string $kind, array $body, array $user = null): int
{
    $user ??= huser();
    $saved = hadithSave($db, $kind, $body, 0, hadithActor($user));
    $r = $saved['revision'];
    foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $user, $kind, (string) hadithItemId($kind, $body), $step, $r);
    return $r;
}

/** A small, fully published library: one source, topic, book, chapter and two hadiths. */
function hlibrary(PDO $db): void
{
    hadithSave($db, 'source', hsource(), 0, 'user:1');
    hpublish($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic'], 'sortOrder' => 1]);
    hpublish($db, 'book', hbook());
    hpublish($db, 'chapter', ['id' => 'test-book-ch1', 'bookId' => 'test-book', 'title' => ['ar' => 'باب اختبار', 'en' => 'Test chapter'], 'sortOrder' => 1]);
    hpublish($db, 'hadith', hhadith('hadeethenc:9001', ['legacyId' => '9001']));
    hpublish($db, 'hadith', hhadith('mh:test-2', ['text' => ['ar' => 'نص ثان', 'en' => 'Second text'],
        'entries' => [['bookId' => 'test-book', 'chapterId' => null, 'number' => '2', 'order' => 2, 'edition' => '']]]));
}
