<?php
declare(strict_types=1);

use Madar\PublicWeb\{Help, Legal, Site, SourceLink};

/*
 * M6-04: help, contact and the legal texts. Help and contact are drafts and versions like any other part of the website. A legal text is different: each
 * approval is a row of its own with who, when, the reference and the day it takes effect. Nothing here changes or deletes an approved text.
 */

const SITE_TEXT_PAGES = ['help' => 'help', 'contact' => 'contact', 'legal-terms' => 'terms'];
const SITE_LEGAL = ['legal-privacy' => ['سياسة الخصوصية', 'Privacy policy'], 'legal-terms' => ['شروط الاستخدام', 'Terms of use']];
const SITE_MAX_CATEGORIES = 12;
const SITE_MAX_QUESTIONS = 120;
const SITE_MAX_WAYS = 8;
const SITE_WAYS = ['form' => ['نموذج الرسائل في التطبيق', 'The message form in the app'], 'email' => ['بريد إلكتروني', 'E-mail'], 'link' => ['رابط', 'Link']];
/** Approved texts the website's file carries: the one in force, those to come, and enough before them. */
const SITE_LEGAL_KEPT = 8;
const SITE_LEGAL_AHEAD = 3;

function siteLegalTable(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS site_legal(version INTEGER PRIMARY KEY, record TEXT NOT NULL, effective TEXT NOT NULL, reference TEXT NOT NULL, approved_by TEXT NOT NULL, approved_at INTEGER NOT NULL, withdrawn_by TEXT, withdrawn_at INTEGER)');
}

/** The policy as it was before M6. */
function siteBuiltPolicy(): array { return require __DIR__ . '/privacy-text.php'; }

function siteContentStart(string $id): array
{
    $t = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
    $none = $t('', '');
    if ($id === 'help') {
        $q = static fn (string $id, string $category, array $title, array $text, string $target = ''): array => ['id' => $id, 'category' => $category, 'hidden' => false, 'title' => $title, 'text' => $text, 'target' => $target];
        return ['title' => $t('المساعدة', 'Help'), 'text' => $t('إجابات قصيرة عن مدار الهدى. ابحث بكلمة، أو تصفّح الأقسام.', 'Short answers about Madar Al-Huda. Search for a word, or look through the topics.'),
            'categories' => [['id' => 'c-start', 'title' => $t('البداية', 'Getting started')], ['id' => 'c-account', 'title' => $t('الحساب والبيانات', 'Account and data')]],
            'questions' => [
                $q('q-free', 'c-start', $t('هل مدار الهدى مجاني؟', 'Is Madar Al-Huda free?'), $t('نعم، مجاني وبلا إعلانات.', 'Yes. It is free, with no ads.')),
                $q('q-browser', 'c-start', $t('هل يعمل بلا تنزيل؟', 'Does it work without a download?'), $t('نعم، من المتصفح على الهاتف أو الكمبيوتر.', 'Yes, in the browser on a phone or a computer.'), 'app:/home'),
                $q('q-account', 'c-account', $t('هل أحتاج إلى حساب؟', 'Do I need an account?'), $t('لا. الحساب اختياري، وفائدته حفظ تقدمك ونقله بين أجهزتك.', 'No. An account is optional; it keeps your progress and moves it between your devices.')),
                $q('q-privacy', 'c-account', $t('ماذا تحفظون من بياناتي؟', 'What do you keep about me?'), $t('سياسة الخصوصية تشرح ذلك بالتفصيل، وفيها نموذج لطلب بياناتك أو حذفها.', 'The privacy policy explains it in detail, with a form to ask for your data or its deletion.'), 'site:/privacy/')]];
    }
    if ($id === 'contact') return ['title' => $t('تواصل معنا', 'Contact us'), 'text' => $t('رأيك يحسّن مدار الهدى. اختر الطريقة التي تناسبك.', 'What you tell us makes Madar Al-Huda better. Choose the way that suits you.'),
        'methods' => [['id' => 'w-form', 'type' => 'form', 'address' => '', 'label' => $t('رسالة من التطبيق', 'A message from the app'), 'note' => $t('ملاحظة أو مشكلة أو اقتراح. لا تحتاج إلى حساب.', 'A note, a problem or an idea. You do not need an account.'), 'down' => false, 'hidden' => false]]];
    if ($id === 'legal-privacy') return ['effective' => '', 'reference' => ''] + array_intersect_key(siteBuiltPolicy(), ['title' => 1, 'text' => 1]);
    return ['effective' => '', 'reference' => '', 'title' => $none, 'text' => $none];
}

function siteContentShape(PDO $db, string $kind, array $doc): array
{
    $seen = [];
    $key = static function (mixed $v, string $prefix) use (&$seen): string {
        $id = is_string($v) && preg_match('/^[a-z]-[a-z0-9-]{1,20}$/D', $v) === 1 && !isset($seen[$v]) ? $v : $prefix . '-' . bin2hex(random_bytes(4));
        $seen[$id] = true;
        return $id;
    };
    $rows = static fn (string $name): array => array_values(array_filter(is_array($doc[$name] ?? null) ? $doc[$name] : [], is_array(...)));
    $title = m2L('العنوان', 'Title');
    if ($kind === 'legal') {
        $effective = is_string($doc['effective'] ?? null) ? $doc['effective'] : '';
        if ($effective !== '' && !siteLegalDay($effective)) throw new InvalidArgumentException(m2L('تاريخ السريان غير صحيح.', 'The effective date is not valid.'));
        $reference = is_string($doc['reference'] ?? null) ? $doc['reference'] : '';
        return ['effective' => $effective, 'reference' => siteText(['ar' => $reference], 200, m2L('مرجع الاعتماد', 'Approval reference'))['ar'], 'title' => siteText($doc['title'] ?? null, 120, $title), 'text' => siteText($doc['text'] ?? null, 40000, m2L('النص', 'Text'))];
    }
    $out = ['title' => siteText($doc['title'] ?? null, 80, $title), 'text' => siteText($doc['text'] ?? null, 300, m2L('المقدمة', 'Introduction'))];
    if ($kind === 'contact') {
        $ways = $rows('methods');
        if (count($ways) > SITE_MAX_WAYS) throw new InvalidArgumentException(m2L('الحد ' . SITE_MAX_WAYS . ' وسائل.', 'At most ' . SITE_MAX_WAYS . ' ways.'));
        $out['methods'] = [];
        foreach ($ways as $w) {
            $type = is_string($w['type'] ?? null) && isset(SITE_WAYS[$w['type']]) ? $w['type'] : throw new InvalidArgumentException(m2L('اختر نوع الوسيلة.', 'Choose the kind of contact.'));
            $address = $type === 'form' || !is_string($w['address'] ?? null) ? '' : trim($w['address']);
            if ($address !== '' && ($why = siteAddressProblem($db, $type, $address)) !== null) throw new InvalidArgumentException($why);
            $out['methods'][] = ['id' => $key($w['id'] ?? null, 'w'), 'type' => $type, 'address' => $address, 'label' => siteText($w['label'] ?? null, 60, m2L('اسم الوسيلة', 'Name')), 'note' => siteText($w['note'] ?? null, 300, m2L('شرح الوسيلة', 'Description')), 'down' => ($w['down'] ?? false) === true, 'hidden' => ($w['hidden'] ?? false) === true];
        }
        // The form is the way that is always there to fall back on, so it cannot be removed.
        if (count(array_keys(array_column($out['methods'], 'type'), 'form', true)) !== 1) throw new InvalidArgumentException(m2L('نموذج الرسائل موجود مرة واحدة دائمًا. أخفه إن أردت.', 'The message form is always there once. Hide it if you like.'));
        return $out;
    }
    [$categories, $questions] = [$rows('categories'), $rows('questions')];
    if (count($categories) > SITE_MAX_CATEGORIES || count($questions) > SITE_MAX_QUESTIONS) throw new InvalidArgumentException(m2L('الحد ' . SITE_MAX_CATEGORIES . ' قسمًا و' . SITE_MAX_QUESTIONS . ' سؤالًا.', 'At most ' . SITE_MAX_CATEGORIES . ' topics and ' . SITE_MAX_QUESTIONS . ' questions.'));
    $out += ['categories' => [], 'questions' => []];
    foreach ($categories as $c) $out['categories'][] = ['id' => $key($c['id'] ?? null, 'c'), 'title' => siteText($c['title'] ?? null, 60, m2L('اسم القسم', 'Topic name'))];
    $known = array_column($out['categories'], 'id');
    foreach ($questions as $q) {
        if (!in_array($q['category'] ?? null, $known, true)) throw new InvalidArgumentException(m2L('اختر قسمًا لكل سؤال. لحذف قسم، انقل أسئلته أولًا.', 'Choose a topic for each question. To remove a topic, move its questions first.'));
        $out['questions'][] = ['id' => $key($q['id'] ?? null, 'q'), 'category' => $q['category'], 'hidden' => ($q['hidden'] ?? false) === true, 'title' => siteText($q['title'] ?? null, 200, m2L('السؤال', 'Question')), 'text' => siteText($q['text'] ?? null, 3000, m2L('الجواب', 'Answer')), 'target' => siteTarget($db, $q['target'] ?? '')];
    }
    return $out;
}

/** Why an address may not be shown to everyone. Nothing is opened or sent to find out: only its shape and the private addresses the dashboard knows are looked at. */
function siteAddressProblem(PDO $db, string $type, string $address): ?string
{
    if ($type === 'email') {
        if (strlen($address) > 200 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) return m2L('البريد غير صحيح: ', 'This e-mail address is not valid: ') . mb_strimwidth($address, 0, 60, '…');
        $private = [adminSetting($db, 'report_email'), ...$db->query('SELECT username FROM users')->fetchAll(PDO::FETCH_COLUMN)];
        if (function_exists('cloudConfig')) $private[] = (string) (cloudConfig()['account_email'] ?? '');
        if (in_array(strtolower($address), array_map(static fn (mixed $v): string => strtolower(trim((string) $v)), $private), true)) return m2L('هذا بريد خاص تستخدمه لوحة التحكم، فلا يظهر للناس. استخدم بريدًا مخصصًا للتواصل.', 'This is a private address the dashboard uses, so it is not shown to people. Use one kept for contact.');
        $host = substr((string) strrchr($address, '@'), 1);
    } else {
        if (strlen($address) > 500 || SourceLink::fromHttps('link', $address) === null) return m2L('اكتب عنوان https كاملًا: ', 'Write a full https address: ') . mb_strimwidth($address, 0, 60, '…');
        $parts = parse_url($address);
        if (isset($parts['port'])) return m2L('الرابط العام لا يحتوي رقم منفذ.', 'A public link has no port number.');
        $host = (string) ($parts['host'] ?? '');
        if (preg_match('#^/admin(?:/|$)#i', (string) ($parts['path'] ?? '')) === 1 && strcasecmp($host, MEDIA_SITE_HOST) === 0) return m2L('رابط لوحة التحكم لا يظهر للناس.', 'The dashboard’s address is not shown to people.');
    }
    $host = strtolower(trim($host, '[].'));
    return filter_var($host, FILTER_VALIDATE_IP) !== false || preg_match('/^[0-9.]+$/D', $host) === 1 || !str_contains($host, '.') || preg_match('/\.(?:local|localhost|internal|lan|home|corp|test|invalid|example)$/D', $host) === 1
        ? m2L('هذا عنوان داخلي لا يفتح عند الناس: ', 'This is an internal address that does not open for people: ') . $host : null;
}

function siteContentProblems(PDO $db, string $id, array $doc, ?int $now = null): array
{
    $why = [];
    $langs = ['ar' => m2L('العربية', 'Arabic'), 'en' => m2L('الإنجليزية', 'English')];
    $missing = static function (array $text, string $what) use (&$why, $langs): void { foreach ($langs as $l => $name) if ($text[$l] === '') $why[] = m2L("ناقص بلغة {$name}: ", "Missing in {$name}: ") . $what; };
    if (siteKind($id) === 'legal') {
        $missing($doc['title'], m2L('العنوان', 'title'));
        $missing($doc['text'], m2L('النص', 'text'));
        if ($doc['reference'] === '') $why[] = m2L('اكتب مرجع الاعتماد: من راجع النص ومتى.', 'Write the approval reference: who reviewed the text, and when.');
        $today = Legal::today($now);
        if ($doc['effective'] === '') $why[] = m2L('اختر تاريخ السريان.', 'Choose the day it takes effect.');
        elseif ($doc['effective'] < $today) $why[] = m2L('تاريخ السريان فات. اختر اليوم أو يومًا بعده.', 'The effective date has passed. Choose today or a later day.');
        elseif ($doc['effective'] > Legal::today(($now ?? time()) + 400 * 86400)) $why[] = m2L('أبعد تاريخ بعد 400 يوم.', 'The furthest date is 400 days ahead.');
        if (count(array_filter(siteLegalVersions($db, $id), static fn (array $v): bool => $v['effective'] > $today)) >= SITE_LEGAL_AHEAD) $why[] = m2L('توجد ' . SITE_LEGAL_AHEAD . ' نسخ معتمدة تنتظر تاريخها. اسحب واحدة أولًا.', SITE_LEGAL_AHEAD . ' approved versions already wait for their day. Withdraw one first.');
        foreach ($langs as $l => $name) foreach (Legal::badLinks($doc['text'][$l]) as $link) $why[] = m2L("رابط غير صالح في النص بلغة {$name}: ", "A link that is not valid in the {$name} text: ") . mb_strimwidth($link, 0, 80, '…');
        return $why;
    }
    $missing($doc['title'], m2L('العنوان', 'title'));
    $missing($doc['text'], m2L('المقدمة', 'introduction'));
    if ($id === 'contact') {
        $works = 0;
        foreach ($doc['methods'] as $w) {
            if ($w['hidden']) continue;
            $name = m2L(...SITE_WAYS[$w['type']]);
            $missing($w['label'], $name);
            if (implode('', $w['note']) !== '') $missing($w['note'], m2L('شرح ', 'description of ') . $name);
            if ($w['type'] !== 'form' && $w['address'] === '') $why[] = m2L('اكتب عنوان الوسيلة: ', 'Write the address of: ') . $name;
            elseif ($w['type'] !== 'form' && ($bad = siteAddressProblem($db, $w['type'], $w['address'])) !== null) $why[] = $bad;
            elseif (!$w['down']) $works++;
        }
        if ($works === 0) $why[] = m2L('لا توجد وسيلة ظاهرة تعمل. أظهر نموذج الرسائل على الأقل.', 'No way that shows is working. Show the message form at least.');
        return array_values(array_unique($why));
    }
    $pages = siteProjection($db)['pages'];
    $shown = array_filter($doc['questions'], static fn (array $q): bool => !$q['hidden']);
    if ($shown === []) $why[] = m2L('أضف سؤالًا ظاهرًا واحدًا على الأقل.', 'Add at least one question that shows.');
    foreach ($doc['categories'] as $c) if (in_array($c['id'], array_column($shown, 'category'), true)) $missing($c['title'], m2L('اسم قسم', 'a topic’s name'));
    foreach ($shown as $q) {
        $name = '«' . mb_strimwidth(m2L($q['title']['ar'] ?: $q['title']['en'], $q['title']['en'] ?: $q['title']['ar']), 0, 60, '…') . '»';
        $missing($q['title'], m2L('السؤال ', 'the question ') . $name);
        $missing($q['text'], m2L('جواب ', 'the answer to ') . $name);
        if (($bad = siteLeadProblem($db, $q['target'], ['ar', 'en'], $pages, $id)) !== null) $why[] = $bad . $name;
    }
    return array_values(array_unique($why));
}

/** Why a link leads nowhere now, or null. [$from] is the part that holds it: one that links to itself is there once it is published. */
function siteLeadProblem(PDO $db, string $target, array $locales, array $pages, string $from = ''): ?string
{
    if (preg_match('#^site:/(help|contact|terms)/$#D', $target, $m) === 1) {
        $id = (string) array_search($m[1], SITE_TEXT_PAGES, true);
        return $id === $from || isset($pages[$id]) ? null : m2L('رابط لصفحة لم تُنشر بعد («' . siteRecordTitle($id) . '»): ', 'A link to a page that is not published yet (“' . siteRecordTitle($id) . '”): ');
    }
    if ($target === 'site:/articles/') {
        $a = siteLive($db)['search']['body']['articles'] ?? null;
        return ($a['on'] ?? false) && array_filter($locales, static fn (string $l): bool => $a['entries'][$l] === []) === [] ? null : m2L('رابط للمقالات قبل فتحها من «الظهور في البحث»: ', 'A link to the articles before they are opened in “Search”: ');
    }
    if (!str_starts_with($target, 'page:')) return null;
    $page = $pages[substr($target, 5)] ?? null;
    if ($page === null) return m2L('رابط لصفحة غير منشورة: ', 'A link to a page that is not published: ');
    return array_diff($locales, $page['locales']) === [] ? null : m2L('رابط لصفحة ليست بكل لغات هذه الصفحة: ', 'A link to a page that lacks one of these languages: ');
}

function siteRecordTitle(string $id): string { return m2L(...(['help' => ['المساعدة', 'Help'], 'contact' => ['التواصل', 'Contact']] + SITE_LEGAL)[$id]); }

/** Help, contact and terms as pages of the website, and the versions of the policy for /privacy/. @param array<string, ?array> $change */
function siteContentProjection(PDO $db, array $live, array $change, int $now, callable $shown, array $pages): array
{
    $out = ['pages' => [], 'legal' => []];
    $page = static fn (string $slug, array $title, array $text, array $block, int $first, int $at): array => ['slug' => $slug, 'locales' => ['ar', 'en'], 'title' => $title, 'description' => $text, 'share' => null, 'blocks' => [['id' => $slug, 'type' => $slug === 'terms' ? 'legal' : $slug] + $block], 'publishedAt' => $first, 'modifiedAt' => $at];
    if (isset($live['help'])) {
        $doc = $live['help']['body'];
        $items = array_map(static function (array $q) use ($pages): array {
            $name = str_starts_with($q['target'], 'https://') ? ['ar' => 'افتح الرابط', 'en' => 'Open the link'] : siteTargetName($q['target'], $pages);
            return $q + ['label' => $name];
        }, $shown($doc['questions']));
        $out['pages']['help'] = $page('help', $doc['title'], $doc['text'], ['title' => $doc['title'], 'text' => $doc['text'], 'categories' => $doc['categories'], 'items' => $items], $live['help']['first_at'], $live['help']['at']);
    }
    if (isset($live['contact'])) {
        $doc = $live['contact']['body'];
        $out['pages']['contact'] = $page('contact', $doc['title'], $doc['text'], ['title' => $doc['title'], 'text' => $doc['text'], 'items' => $shown($doc['methods'])], $live['contact']['first_at'], $live['contact']['at']);
    }
    foreach (array_keys(SITE_LEGAL) as $id) {
        $versions = siteLegalVersions($db, $id);
        if (array_key_exists($id, $change)) {
            if ($change[$id] === null) array_pop($versions);
            else $versions[] = ['body' => $change[$id], 'approved_at' => $now];
        }
        if ($versions === []) continue;
        $texts = array_map(static fn (array $v): array => array_intersect_key($v['body'], ['effective' => 1, 'title' => 1, 'text' => 1]), array_slice($versions, -SITE_LEGAL_KEPT));
        if ($id === 'legal-privacy') $out['legal']['privacy'] = $texts;
        else $out['pages'][$id] = $page('terms', ['ar' => SITE_LEGAL[$id][0], 'en' => SITE_LEGAL[$id][1]], ['ar' => 'شروط استخدام مدار الهدى، بتاريخ سريانها.', 'en' => 'The terms of use of Madar Al-Huda, with the day they take effect.'], ['versions' => $texts], $versions[0]['approved_at'], $versions[count($versions) - 1]['approved_at']);
    }
    return $out;
}

// ---- Legal texts ---------------------------------------------------------------------------------------------------------------------------

function siteLegalDay(string $day): bool { $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day); return $d !== false && $d->format('Y-m-d') === $day; }

/** Every approval of a text in the order they were given. Those taken back are left out unless [$all]. @return list<array> */
function siteLegalVersions(PDO $db, string $id, bool $all = false): array
{
    siteLegalTable($db);
    $q = $db->prepare('SELECT l.*, v.body, v.sha FROM site_legal l JOIN site_versions v ON v.id = l.version WHERE l.record = ?' . ($all ? '' : ' AND l.withdrawn_at IS NULL') . ' ORDER BY l.version');
    $q->execute([$id]);
    return array_map(static fn (array $r): array => ['version' => (int) $r['version'], 'approved_at' => (int) $r['approved_at'], 'withdrawn_at' => $r['withdrawn_at'] === null ? null : (int) $r['withdrawn_at'], 'body' => json_decode((string) $r['body'], true, 32, JSON_THROW_ON_ERROR)] + $r, $q->fetchAll(PDO::FETCH_ASSOC));
}

/** What readers have of a text on the day of [$now]: an approval, the policy built before M6 (version 0), or null. */
function siteLegalNow(PDO $db, string $id, ?int $now = null, bool $withoutLast = false): ?array
{
    $versions = siteLegalVersions($db, $id);
    if ($withoutLast) array_pop($versions);
    return Legal::current($versions, Legal::today($now)) ?? ($id === 'legal-privacy' ? ['version' => 0, 'body' => siteBuiltPolicy(), 'effective' => siteBuiltPolicy()['effective'], 'reference' => '', 'approved_by' => '', 'approved_at' => null, 'withdrawn_at' => null] : null);
}

/** Records an approval, or takes the last one back. The text stays among the versions either way. The caller holds the lock. */
function siteLegalPut(PDO $db, string $id, ?array $body, string $actor, int $now, int $revision): void
{
    if ($body === null) {
        $last = siteLegalVersions($db, $id);
        $last = end($last) ?: throw new InvalidArgumentException(m2L('لا توجد نسخة معتمدة لسحبها.', 'There is no approved version to withdraw.'));
        $db->prepare('UPDATE site_legal SET withdrawn_by = ?, withdrawn_at = ? WHERE version = ? AND withdrawn_at IS NULL')->execute([$actor, $now, $last['version']]);
        return;
    }
    $json = m4PreviewCanonical($body);
    $db->prepare('INSERT INTO site_versions(record, body, sha, revision, actor, created_at) VALUES(?, ?, ?, ?, ?, ?)')->execute([$id, $json, hash('sha256', $json), $revision, $actor, $now]);
    $db->prepare('INSERT INTO site_legal(version, record, effective, reference, approved_by, approved_at) VALUES(?, ?, ?, ?, ?, ?)')->execute([(int) $db->lastInsertId(), $id, $body['effective'], $body['reference'], $actor, $now]);
}

/** Things the owner should look at that do not stop an approval. */
function siteLegalNotes(PDO $db, string $id, array $doc): array
{
    $out = [];
    $count = static fn (string $text, string $mark): int => preg_match_all('/^' . preg_quote($mark, '/') . '/m', $text);
    foreach (['## ' => m2L('العناوين', 'headings'), '- ' => m2L('البنود', 'list items')] as $mark => $name) {
        [$ar, $en] = [$count($doc['text']['ar'], $mark), $count($doc['text']['en'], $mark)];
        if ($ar !== $en) $out[] = m2L("عدد {$name} مختلف بين اللغتين: {$ar} بالعربية و{$en} بالإنجليزية. تأكد أن الترجمة كاملة.", "The number of {$name} differs between the languages: {$ar} in Arabic and {$en} in English. Check that the translation is complete.");
    }
    foreach (siteLegalVersions($db, $id) as $v) if ($doc['effective'] !== '' && $v['effective'] > $doc['effective']) $out[] = m2L('توجد نسخة معتمدة تسري بعد هذه وتحل محلها: ', 'An approved version takes effect after this one and replaces it: ') . Legal::date($v['effective'], m2L('ar', 'en'));
    return $out;
}

/** Two texts line by line. @return list<array{0: string, 1: string}> '=' kept, '-' removed, '+' added */
function siteTextDiff(string $before, string $after): array
{
    $lines = static fn (string $t): array => array_values(array_filter(array_map('trim', explode("\n", $t)), static fn (string $l): bool => $l !== ''));
    [$a, $b] = [$lines($before), $lines($after)];
    [$n, $m] = [count($a), count($b)];
    if ($n * $m > 1_000_000) return [...array_map(static fn (string $l): array => ['-', $l], $a), ...array_map(static fn (string $l): array => ['+', $l], $b)];
    $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) for ($j = $m - 1; $j >= 0; $j--) $len[$i][$j] = $a[$i] === $b[$j] ? $len[$i + 1][$j + 1] + 1 : max($len[$i + 1][$j], $len[$i][$j + 1]);
    $out = [];
    for ($i = $j = 0; $i < $n || $j < $m;) {
        if ($i < $n && $j < $m && $a[$i] === $b[$j]) { $out[] = ['=', $a[$i]]; $i++; $j++; }
        elseif ($i < $n && ($j >= $m || $len[$i + 1][$j] >= $len[$i][$j + 1])) $out[] = ['-', $a[$i++]];
        else $out[] = ['+', $b[$j++]];
    }
    return $out;
}

/** The place an approval is previewed at, and the day it is read on: the first day it is in force. */
function siteLegalPreviewDay(array $plan, ?int $now = null): string { return max(Legal::today($now), $plan['after']['effective'] ?? ''); }
