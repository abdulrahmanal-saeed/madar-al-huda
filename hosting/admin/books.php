<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/media-workspace.php';
require_once __DIR__ . '/ops.php';

/*
 * M7-06 (REQ-039): the books, PDF files a reader opens in the app.
 *
 * - A book is a draft until the owner confirms exactly what they looked at. Each publication is a version that stays, so an earlier one can come back.
 * - Nobody can publish a book without saying by what right: the basis, who holds it, and where the proof is. The proof stays in the dashboard.
 * - The file never gets a public address of its own. ?feed=book gives it only while the book is published and its permission still runs, so
 *   taking a book back stops the next download at once.
 * - The PDF comes from the media centre. It is read here before it can be published: whole, not locked, and with nothing in it that runs.
 */

const BOOKS_DOMAIN = 'books';
const BOOKS_RENDERER = 'books/1';
const BOOKS_MAX = 300;
const BOOK_BYTES = 100 * 1024 * 1024;
const BOOK_PAGES = 5000;
const BOOK_CATEGORIES = ['quran' => ['القرآن وعلومه', 'Quran'], 'hadith' => ['الحديث', 'Hadith'], 'aqidah' => ['العقيدة', 'Belief'], 'fiqh' => ['الفقه', 'Fiqh'], 'seerah' => ['السيرة والتاريخ', 'Seerah and history'],
    'adhkar' => ['الأذكار والدعاء', 'Adhkar and dua'], 'manners' => ['الأخلاق والتزكية', 'Manners'], 'children' => ['للأطفال', 'For children'], 'other' => ['متنوع', 'Other']];
const BOOK_RIGHTS = ['permission' => ['إذن مكتوب من صاحب الحق', 'Written permission from the holder'], 'licence' => ['رخصة نشر مفتوحة', 'An open licence'], 'own' => ['من تأليفي أو ملكي', 'My own work'], 'public_domain' => ['انتهت حقوقه', 'Public domain']];
/** What a PDF may not hold: things that run, open something else, or carry another file. */
const BOOK_PDF_REFUSED = ['Encrypt' => ['مشفّر أو محمي بكلمة سر', 'locked or protected by a password'], 'JavaScript' => ['فيه أوامر برمجية', 'it holds scripts'], 'JS' => ['فيه أوامر برمجية', 'it holds scripts'],
    'Launch' => ['يفتح برامج أخرى', 'it starts other programs'], 'EmbeddedFile' => ['بداخله ملفات أخرى', 'it carries other files'], 'EmbeddedFiles' => ['بداخله ملفات أخرى', 'it carries other files'],
    'RichMedia' => ['فيه وسائط تشغيل', 'it holds players'], 'XFA' => ['نموذج إلكتروني لا يقرؤه التطبيق', 'an electronic form the app cannot read'], 'SubmitForm' => ['يرسل بيانات', 'it sends data'], 'ImportData' => ['يستورد بيانات', 'it imports data']];

function booksTables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    mediaWorkspaceMigrate($db);
    $db->exec('CREATE TABLE IF NOT EXISTS books(id TEXT PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL)');
    // Every publication, kept. The one readers have is named by books_live.
    $db->exec('CREATE TABLE IF NOT EXISTS book_versions(id INTEGER PRIMARY KEY AUTOINCREMENT, book TEXT NOT NULL, body TEXT NOT NULL, sha TEXT NOT NULL, actor TEXT NOT NULL, at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS book_versions_book ON book_versions(book, id)');
    $db->exec('CREATE TABLE IF NOT EXISTS books_live(book TEXT PRIMARY KEY, version INTEGER NOT NULL, first_at INTEGER NOT NULL, at INTEGER NOT NULL)');
    // What a PDF turned out to be, by its digest: the same bytes are read once.
    $db->exec('CREATE TABLE IF NOT EXISTS book_files(sha256 TEXT PRIMARY KEY, pages INTEGER NOT NULL, problem TEXT NOT NULL, checked_at INTEGER NOT NULL)');
    $done[$db] = true;
}

function booksOwner(array $user): string
{
    if (!opsEnabled()) throw new InvalidArgumentException(m2L('مكتبة الكتب غير مفعّلة على هذا الخادم.', 'The book library is not turned on on this server.'));
    return mediaWorkspaceOwner($user);
}

// ---- The PDF --------------------------------------------------------------------------------------------------------------------------------

/**
 * Reads a PDF without opening it: what is outside its streams, and the packed object lists inside them, where names can hide.
 * It proves the file is whole and holds nothing that runs. It does not prove every page draws; that is seen on the phone.
 * @return array{pages: int, problem: string} problem is '' when the file is good; otherwise a key of BOOK_PDF_REFUSED or: type, cut, packed, empty, large
 */
function bookPdfFacts(string $path): array
{
    $bad = static fn (string $why): array => ['pages' => 0, 'problem' => $why];
    $size = (int) @filesize($path);
    if ($size > BOOK_BYTES) return $bad('large');
    $in = @fopen($path, 'rb');
    if ($in === false) return $bad('type');
    try {
        if (!str_starts_with((string) fread($in, 8), '%PDF-')) return $bad('type');
        fseek($in, max(0, $size - 2048));
        $end = (string) stream_get_contents($in);
        if (!str_contains($end, '%%EOF') || !str_contains($end, 'startxref')) return $bad('cut');
        rewind($in);
        $pages = $loose = $packed = 0;
        $carry = '';
        // Looks at one stretch of ordinary PDF text. The last bytes are looked at again with the next one, so a name on the edge is not missed.
        $look = static function (string $text) use (&$carry, &$pages, &$loose): ?string {
            // A name may be written with codes: /J#61vaScript is /JavaScript.
            $plain = (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn (array $m): string => chr((int) hexdec($m[1])), $carry . $text);
            foreach (BOOK_PDF_REFUSED as $name => $_) if (preg_match('#/' . $name . '(?![A-Za-z0-9_])#', $plain) === 1) return $name;
            if (preg_match_all('#/Count\s+(\d{1,6})#', $plain, $m) > 0) $pages = max($pages, ...array_map(intval(...), $m[1]));
            $loose += preg_match_all('#/Type\s*/Page(?![A-Za-z])#', $text);
            $carry = substr($carry . $text, -64);
            return null;
        };
        $buffer = '';
        $held = null;     // the packed object list being collected, or null
        $inside = false;
        while (true) {
            $more = (string) fread($in, 1048576);
            $buffer .= $more;
            $last = $more === '';
            while (true) {
                if ($inside) {
                    $at = strpos($buffer, 'endstream');
                    if ($at === false) {
                        $keep = $last ? 0 : 16;
                        if (strlen($buffer) > $keep) { if ($held !== null) $held .= substr($buffer, 0, strlen($buffer) - $keep); $buffer = $keep === 0 ? '' : substr($buffer, -$keep); }
                        if ($held !== null && strlen($held) > 16777216) return $bad('packed');
                        break;
                    }
                    if ($held !== null) {
                        $body = $held . substr($buffer, 0, $at);
                        $open = @gzuncompress($body, 33554432);
                        if ($open === false) $open = @gzuncompress(rtrim($body, "\r\n"), 33554432);
                        if ($open === false) return $bad('packed');   // what cannot be read cannot be called clean
                        if (($why = $look(' ' . $open . ' ')) !== null) return $bad($why);
                        $packed++;
                        $held = null;
                    }
                    $buffer = substr($buffer, $at + 9);
                    $inside = false;
                }
                if (preg_match('/>>\s*stream\r?\n/', $buffer, $m, PREG_OFFSET_CAPTURE) !== 1) {
                    $keep = $last ? 0 : 32;
                    // A long dictionary has to stay whole, so that the stream after it is known for what it is.
                    $cut = $last ? strlen($buffer) : (($p = strrpos($buffer, 'endobj')) === false ? 0 : $p);
                    if (!$last && strlen($buffer) - $cut > 8388608) $cut = strlen($buffer) - $keep;
                    if ($cut > 0) { if (($why = $look(substr($buffer, 0, $cut))) !== null) return $bad($why); $buffer = substr($buffer, $cut); }
                    break;
                }
                $head = substr($buffer, 0, $m[0][1] + 2);
                if (($why = $look($head)) !== null) return $bad($why);
                $dictionary = substr($head, (int) strrpos($head, ' obj'));
                if (preg_match('#/Type\s*/ObjStm(?![A-Za-z])#', $dictionary) === 1) {
                    if (preg_match('#/Filter\s*\[?\s*/FlateDecode\s*\]?#', $dictionary) !== 1 || str_contains($dictionary, '/DecodeParms')) return $bad('packed');
                    $held = '';
                }
                $buffer = substr($buffer, $m[0][1] + strlen($m[0][0]));
                $inside = true;
            }
            if ($last) break;
        }
        if ($inside) return $bad('cut');
        $count = max($pages, $loose);
        return $count < 1 ? $bad('empty') : ($count > BOOK_PAGES ? $bad('large') : ['pages' => $count, 'problem' => '']);
    } finally { fclose($in); }
}

function bookPdfWhy(string $problem): string
{
    if (isset(BOOK_PDF_REFUSED[$problem])) return m2L('ملف الكتاب مرفوض: ' . BOOK_PDF_REFUSED[$problem][0] . '.', 'The book’s file is refused: ' . BOOK_PDF_REFUSED[$problem][1] . '.');
    return match ($problem) {
        'type' => m2L('الملف ليس PDF.', 'The file is not a PDF.'),
        'cut' => m2L('ملف الكتاب ناقص أو تالف. ارفعه من جديد.', 'The book’s file is cut short or damaged. Upload it again.'),
        'packed' => m2L('جزء من ملف الكتاب مضغوط بطريقة لا نقدر نفحصها. احفظه من جديد من برنامج PDF ثم ارفعه.', 'Part of the book’s file is packed in a way we cannot check. Save it again from a PDF program, then upload it.'),
        'empty' => m2L('لا توجد صفحات في ملف الكتاب.', 'The book’s file has no pages.'),
        default => m2L('ملف الكتاب أكبر من المسموح (100 ميجابايت أو 5000 صفحة).', 'The book’s file is over the limit (100 MB or 5000 pages).'),
    };
}

/** The checked facts of a PDF of the media centre. @return array{asset: string, sha256: string, bytes: int, pages: int, problem: string, path: string} */
function bookFile(PDO $db, string $asset): array
{
    booksTables($db);
    [$path, $version, $row] = mediaCurrentFile($db, $asset);
    if ($row['store'] !== 'files' || !str_ends_with(strtolower($path), '.pdf')) throw new InvalidArgumentException(m2L('اختر ملف PDF مرفوعًا في مركز الوسائط.', 'Choose a PDF uploaded to the media centre.'));
    $q = $db->prepare('SELECT pages, problem FROM book_files WHERE sha256 = ?');
    $q->execute([$version['sha256']]);
    $facts = $q->fetch(PDO::FETCH_ASSOC);
    if ($facts === false) {
        $facts = bookPdfFacts($path);
        $db->prepare('INSERT OR REPLACE INTO book_files(sha256, pages, problem, checked_at) VALUES(?, ?, ?, ?)')->execute([$version['sha256'], $facts['pages'], $facts['problem'], time()]);
    }
    return ['asset' => $asset, 'sha256' => $version['sha256'], 'bytes' => $version['bytes'], 'pages' => (int) $facts['pages'], 'problem' => $facts['problem'], 'path' => $path];
}

/** The cover, one of the pictures of the media centre. @return array{asset: string, sha256: string, bytes: int, ext: string, path: string} */
function bookCover(PDO $db, string $asset): array
{
    [$path, $version, $row] = mediaCurrentFile($db, $asset);
    if ($row['store'] !== 'files') throw new InvalidArgumentException(m2L('اختر غلافًا مرفوعًا في مركز الوسائط.', 'Choose a cover uploaded to the media centre.'));
    [$ext] = mediaPublicImage($path, $version, $row, true);
    return ['asset' => $asset, 'sha256' => $version['sha256'], 'bytes' => $version['bytes'], 'ext' => $ext, 'path' => $path];
}

// ---- The draft ------------------------------------------------------------------------------------------------------------------------------

function bookBlank(): array
{
    return ['title' => ['ar' => '', 'en' => ''], 'author' => ['ar' => '', 'en' => ''], 'about' => ['ar' => '', 'en' => ''], 'category' => 'other', 'language' => 'ar', 'file' => null, 'cover' => null,
        'rights' => ['basis' => '', 'holder' => '', 'proof' => '', 'until' => null]];
}

/** The one shape a book is kept in. Anything else a form sends is refused here, before it is a draft. */
function bookValidate(array $b): array
{
    $line = static function (mixed $v, int $max, string $what) : string {
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) throw new InvalidArgumentException($what . ': ' . m2L('نص غير صالح.', 'not valid text.'));
        $v = trim(str_replace("\r\n", "\n", $v));
        if (mb_strlen($v) > $max) throw new InvalidArgumentException($what . ': ' . m2L("الحد {$max} حرف.", "the limit is {$max} characters."));
        if (preg_match('/[\x00-\x08\x0b-\x1f\x7f]|<[a-z!\/]/iu', $v) === 1) throw new InvalidArgumentException($what . ': ' . m2L('نص عادي فقط.', 'plain text only.'));
        return $v;
    };
    $pair = static fn (string $key, int $max, string $what): array => ['ar' => $line($b[$key]['ar'] ?? '', $max, $what), 'en' => $line($b[$key]['en'] ?? '', $max, $what)];
    $asset = static function (string $key) use ($b): ?string {
        $v = $b[$key] ?? null;
        if ($v === null || $v === '') return null;
        if (!is_string($v) || strlen($v) > 200) throw new InvalidArgumentException(m2L('الملف المختار غير معروف.', 'The chosen file is not known.'));
        return $v;
    };
    if (!isset(BOOK_CATEGORIES[$b['category'] ?? ''])) throw new InvalidArgumentException(m2L('اختر التصنيف من القائمة.', 'Choose the category from the list.'));
    if (!in_array($b['language'] ?? '', ['ar', 'en'], true)) throw new InvalidArgumentException(m2L('اختر لغة الكتاب.', 'Choose the book’s language.'));
    $rights = is_array($b['rights'] ?? null) ? $b['rights'] : [];
    $basis = $rights['basis'] ?? '';
    if ($basis !== '' && !isset(BOOK_RIGHTS[$basis])) throw new InvalidArgumentException(m2L('اختر سند حق النشر من القائمة.', 'Choose the publishing right from the list.'));
    $until = $rights['until'] ?? null;
    if ($until === '') $until = null;
    if ($until !== null && (!is_string($until) || preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/D', $until, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) throw new InvalidArgumentException(m2L('تاريخ نهاية الإذن غير صالح.', 'The last day of the permission is not a date.'));
    return ['title' => $pair('title', 150, m2L('العنوان', 'Title')), 'author' => $pair('author', 150, m2L('المؤلف', 'Author')), 'about' => $pair('about', 1500, m2L('الوصف', 'Description')),
        'category' => $b['category'], 'language' => $b['language'], 'file' => $asset('file'), 'cover' => $asset('cover'),
        'rights' => ['basis' => $basis, 'holder' => $line($rights['holder'] ?? '', 200, m2L('صاحب الحق', 'Rights holder')), 'proof' => $line($rights['proof'] ?? '', 500, m2L('إثبات الحق', 'Proof of the right')), 'until' => $until]];
}

function bookRow(PDO $db, string $id): array
{
    booksTables($db);
    $q = $db->prepare('SELECT * FROM books WHERE id = ?');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException(m2L('الكتاب غير موجود.', 'There is no such book.'));
    return ['id' => $row['id'], 'draft' => json_decode($row['draft'], true, 16, JSON_THROW_ON_ERROR), 'revision' => (int) $row['revision'], 'updated_at' => (int) $row['updated_at']];
}

/** @return list<array> the newest first */
function booksAll(PDO $db): array
{
    booksTables($db);
    return array_map(static fn (string $id): array => bookRow($db, $id), $db->query('SELECT id FROM books ORDER BY updated_at DESC, id')->fetchAll(PDO::FETCH_COLUMN));
}

function bookCreate(PDO $db, array $user): string
{
    $actor = booksOwner($user);
    booksTables($db);
    return locked($db, static function () use ($db, $actor): string {
        if ((int) $db->query('SELECT COUNT(*) FROM books')->fetchColumn() >= BOOKS_MAX) throw new InvalidArgumentException(m2L('وصلت لحد الكتب (300).', 'The limit of 300 books is reached.'));
        $id = 'bk-' . bin2hex(random_bytes(6));
        $db->prepare('INSERT INTO books(id, draft, revision, updated_at, updated_by) VALUES(?, ?, 1, ?, ?)')->execute([$id, encode(bookBlank()), time(), $actor]);
        return $id;
    });
}

/** Saves the draft over the revision the owner was looking at. Readers get nothing from it. */
function bookSave(PDO $db, array $user, string $id, int $revision, array $draft): void
{
    $actor = booksOwner($user);
    $draft = bookValidate($draft);
    // The choice is checked now, so the owner hears about a bad file here and not at the end.
    if ($draft['file'] !== null) bookFile($db, $draft['file']);
    if ($draft['cover'] !== null) bookCover($db, $draft['cover']);
    locked($db, static function () use ($db, $id, $revision, $draft, $actor): void {
        $q = $db->prepare('UPDATE books SET draft = ?, revision = revision + 1, updated_at = ?, updated_by = ? WHERE id = ? AND revision = CAST(? AS INTEGER)');
        $q->execute([encode($draft), time(), $actor, bookRow($db, $id)['id'], $revision]);
        if ($q->rowCount() !== 1) throw new InvalidArgumentException(m2L('تغيّر الكتاب منذ فتحت الصفحة. راجعه ثم أعد الحفظ.', 'The book changed since you opened the page. Look again, then save.'));
    });
}

/** Removes a book that readers never had. One that was published is taken back instead, and its versions stay. */
function bookDelete(PDO $db, array $user, string $id, int $revision): void
{
    booksOwner($user);
    locked($db, static function () use ($db, $id, $revision): void {
        if (bookRow($db, $id)['revision'] !== $revision) throw new InvalidArgumentException(m2L('تغيّر الكتاب منذ فتحت الصفحة.', 'The book changed since you opened the page.'));
        if (bookVersions($db, $id) !== []) throw new InvalidArgumentException(m2L('الكتاب نُشر من قبل، فسجله يبقى. اسحبه بدل حذفه.', 'This book was published, so its record stays. Withdraw it instead.'));
        $db->prepare('DELETE FROM books WHERE id = ?')->execute([$id]);
    });
}

// ---- What readers have ----------------------------------------------------------------------------------------------------------------------

/** @return list<array{id: int, body: array, at: int, actor: string}> the oldest first */
function bookVersions(PDO $db, string $id): array
{
    booksTables($db);
    $q = $db->prepare('SELECT * FROM book_versions WHERE book = ? ORDER BY id');
    $q->execute([$id]);
    return array_map(static fn (array $v): array => ['id' => (int) $v['id'], 'body' => json_decode($v['body'], true, 16, JSON_THROW_ON_ERROR), 'at' => (int) $v['at'], 'actor' => $v['actor']], $q->fetchAll(PDO::FETCH_ASSOC));
}

/** @return array<string, array{version: int, first: int, at: int, body: array}> by book, whatever its permission says today */
function booksLive(PDO $db): array
{
    booksTables($db);
    $out = [];
    foreach ($db->query('SELECT l.*, v.body FROM books_live l JOIN book_versions v ON v.id = l.version AND v.book = l.book ORDER BY l.first_at, l.book')->fetchAll(PDO::FETCH_ASSOC) as $r)
        $out[$r['book']] = ['version' => (int) $r['version'], 'first' => (int) $r['first_at'], 'at' => (int) $r['at'], 'body' => json_decode($r['body'], true, 16, JSON_THROW_ON_ERROR)];
    return $out;
}

/** The permission runs through its last day in Cairo, the project's own clock. */
function bookOver(array $body, ?int $now = null): bool
{
    $until = $body['rights']['until'] ?? null;
    return $until !== null && (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d') > $until;
}

/** One book as the app gets it. The proof of the right is not in it. */
function bookPublic(string $id, array $body, int $first): array
{
    return ['id' => $id, 'title' => $body['title'], 'author' => $body['author'], 'about' => $body['about'], 'category' => $body['category'], 'language' => $body['language'],
        'pages' => $body['file']['pages'], 'bytes' => $body['file']['bytes'], 'sha256' => $body['file']['sha256'], 'cover' => $body['cover'] === null ? null : substr($body['cover']['sha256'], 0, 16),
        'rights' => ['basis' => $body['rights']['basis'], 'holder' => $body['rights']['holder']], 'added' => gmdate('Y-m-d', $first)];
}

/** @param array<string, ?array> $change what a publication would put, by book; null takes it away */
function booksPayload(PDO $db, ?int $now = null, array $change = []): array
{
    $live = booksLive($db);
    foreach ($change as $id => $body) if ($body === null) unset($live[$id]); else $live[$id] = ['body' => $body, 'first' => $live[$id]['first'] ?? $now ?? time()];
    $books = [];
    foreach ($live as $id => $b) if (!bookOver($b['body'], $now)) $books[] = bookPublic($id, $b['body'], $b['first']);
    return ['version' => 1, 'categories' => array_map(static fn (array $n): array => ['ar' => $n[0], 'en' => $n[1]], array_intersect_key(BOOK_CATEGORIES, array_flip(array_column($books, 'category')))) ?: new stdClass(), 'books' => $books];
}

/** What stops this draft from being published, in the owner's words. */
function bookProblems(PDO $db, array $draft, ?int $now = null): array
{
    $out = [];
    foreach (['title' => m2L('العنوان', 'The title'), 'author' => m2L('المؤلف', 'The author'), 'about' => m2L('الوصف', 'The description')] as $key => $what)
        if ($draft[$key]['ar'] === '' || $draft[$key]['en'] === '') $out[] = $what . ' ' . m2L('مطلوب بالعربية والإنجليزية.', 'is needed in Arabic and English.');
    if ($draft['file'] === null) $out[] = m2L('اختر ملف الكتاب.', 'Choose the book’s file.');
    else try { if (($why = bookFile($db, $draft['file'])['problem']) !== '') $out[] = bookPdfWhy($why); } catch (InvalidArgumentException $e) { $out[] = $e->getMessage(); }
    if ($draft['cover'] !== null) try { bookCover($db, $draft['cover']); } catch (InvalidArgumentException $e) { $out[] = $e->getMessage(); }
    $r = $draft['rights'];
    if ($r['basis'] === '' || $r['holder'] === '' || $r['proof'] === '') $out[] = m2L('حق النشر مطلوب كاملًا: السند، وصاحب الحق، ومكان الإثبات.', 'The publishing right is needed in full: its basis, its holder and where the proof is.');
    if (bookOver($draft, $now)) $out[] = m2L('انتهى تاريخ إذن النشر.', 'The permission to publish has ended.');
    return $out;
}

/** The draft with its files named by what they are, which is what a version keeps. */
function bookFrozen(PDO $db, array $draft): array
{
    $file = bookFile($db, $draft['file']);
    $cover = $draft['cover'] === null ? null : bookCover($db, $draft['cover']);
    return ['file' => array_intersect_key($file, ['asset' => 1, 'sha256' => 1, 'bytes' => 1, 'pages' => 1]) , 'cover' => $cover === null ? null : array_intersect_key($cover, ['asset' => 1, 'sha256' => 1, 'bytes' => 1, 'ext' => 1])] + $draft;
}

/** Everything about one publication, withdrawal or return, worked out again whenever it is asked for. */
function bookPlan(PDO $db, string $id, string $mode, int $version = 0, ?int $now = null): array
{
    if (!in_array($mode, ['publish', 'withdraw', 'rollback'], true)) throw new InvalidArgumentException('Unknown mode');
    $row = bookRow($db, $id);
    $live = booksLive($db)[$id] ?? null;
    $before = $live['body'] ?? null;
    $after = null;
    $problems = [];
    if ($mode === 'withdraw') { if ($before === null) $problems[] = m2L('الكتاب ليس عند المستخدمين الآن.', 'Readers do not have this book now.'); }
    elseif ($mode === 'publish') { $problems = bookProblems($db, $row['draft'], $now); if ($problems === []) $after = bookFrozen($db, $row['draft']); }
    else {
        foreach (bookVersions($db, $id) as $v) if ($v['id'] === $version) $after = $v['body'];
        if ($after === null) throw new InvalidArgumentException(m2L('هذه النسخة غير موجودة.', 'There is no such version.'));
        if (bookOver($after, $now)) $problems[] = m2L('انتهى تاريخ إذن النشر في هذه النسخة.', 'The permission in this version has ended.');
        // An old version comes back only with the very files it had.
        try { if (bookFile($db, $after['file']['asset'])['sha256'] !== $after['file']['sha256'] || ($after['cover'] !== null && bookCover($db, $after['cover']['asset'])['sha256'] !== $after['cover']['sha256'])) $problems[] = m2L('ملفات هذه النسخة تغيّرت.', 'The files of this version changed.'); }
        catch (InvalidArgumentException $e) { $problems[] = $e->getMessage(); }
    }
    if ($after !== null && $before !== null && m4PreviewCanonical($before) === m4PreviewCanonical($after)) $problems[] = m2L('هذه النسخة عند المستخدمين بالفعل.', 'Readers already have this version.');
    $payload = booksPayload($db, $now, $after === null && $mode !== 'withdraw' ? [] : [$id => $after]);
    if (strlen(encode($payload)) > 3 * 1048576) $problems[] = m2L('قائمة الكتب كبرت عن حد التطبيق. قصّر الأوصاف أو اسحب كتابًا.', 'The list of books is over what the app takes. Shorten descriptions or withdraw a book.');
    $parts = ['revision' => ['book' => $id, 'mode' => $mode, 'revision' => $row['revision'], 'version' => $version, 'body' => hash('sha256', m4PreviewCanonical($after))],
        'assets' => $after === null ? [] : [$after['file']['sha256'], $after['cover']['sha256'] ?? ''], 'dependencies' => ['books' => array_map(static fn (array $b): int => $b['version'], booksLive($db))],
        'liveBase' => (string) ($live['version'] ?? 0), 'renderer' => ['id' => BOOKS_RENDERER, 'visualChange' => false], 'audience' => ['target' => 'app', 'readers' => ['newer-app'], 'locales' => ['ar', 'en']], 'schedule' => null];
    return ['id' => $id, 'mode' => $mode, 'version' => $version, 'row' => $row, 'before' => $before, 'after' => $after, 'problems' => array_values(array_unique($problems)), 'payload' => $payload, 'parts' => $parts];
}

/** The page in front of a publication. The confirmation is there only when it can be done. */
function bookPreview(PDO $db, array $user, string $id, string $mode, int $version = 0, ?int $now = null): array
{
    $actor = booksOwner($user);
    $plan = bookPlan($db, $id, $mode, $version, $now);
    $verdict = m4PreviewVerdict($db, $actor, BOOKS_DOMAIN, $id, $mode, $plan['parts'], $now);
    return $plan + ['publication' => $verdict, 'confirmation' => $plan['problems'] === [] && $verdict['allowed'] ? m4PreviewIssue($db, $actor, BOOKS_DOMAIN, $id, $mode, $plan['parts'], $now) : null];
}

/** Does exactly what the confirmation describes. */
function bookConfirm(PDO $db, array $user, string $id, string $mode, string $token, int $version = 0, ?int $now = null): array
{
    $actor = booksOwner($user);
    booksTables($db);
    return locked($db, static function () use ($db, $actor, $id, $mode, $token, $version, $now): array {
        $plan = bookPlan($db, $id, $mode, $version, $now);
        if ($plan['problems'] !== []) throw new InvalidArgumentException(implode(' ', $plan['problems']));
        m4PreviewConsume($db, $actor, $token, BOOKS_DOMAIN, $id, $mode, $plan['parts'], $now);
        $at = $now ?? time();
        if ($mode === 'withdraw') { $db->prepare('DELETE FROM books_live WHERE book = ?')->execute([$id]); return $plan; }
        if ($mode === 'publish') {
            $json = m4PreviewCanonical($plan['after']);
            $db->prepare('INSERT INTO book_versions(book, body, sha, actor, at) VALUES(?, ?, ?, ?, ?)')->execute([$id, $json, hash('sha256', $json), $actor, $at]);
            $version = (int) $db->lastInsertId();
        }
        $db->prepare('INSERT INTO books_live(book, version, first_at, at) VALUES(?, ?, ?, ?) ON CONFLICT(book) DO UPDATE SET version = excluded.version, at = excluded.at')->execute([$id, $version, $at, $at]);
        return $plan;
    });
}

/** For the media centre: a file of a book readers have cannot be put away; one of a draft or an old version is named as such. */
function booksMediaRefs(PDO $db): array
{
    if (!mediaTableExists($db, 'books')) return [];
    booksTables($db);
    $refs = [];
    $note = static function (?string $asset, string $id, string $title, string $state) use ($db, &$refs): void {
        $row = $asset === null ? null : mediaAsset($db, $asset);
        if ($row !== null) $refs[] = ['store' => $row['store'], 'key' => $row['asset_key'], 'domain' => 'books', 'label' => 'كتاب: ' . ($title === '' ? $id : $title), 'link' => 'section=books&id=' . rawurlencode($id), 'state' => $state];
    };
    $live = booksLive($db);
    foreach (booksAll($db) as $b) {
        foreach (['file', 'cover'] as $part) $note($b['draft'][$part], $b['id'], $b['draft']['title']['ar'], 'draft');
        foreach (bookVersions($db, $b['id']) as $v) foreach (['file', 'cover'] as $part) $note($v['body'][$part]['asset'] ?? null, $b['id'], $v['body']['title']['ar'], ($live[$b['id']]['version'] ?? 0) === $v['id'] ? 'published' : 'retained');
    }
    return $refs;
}
