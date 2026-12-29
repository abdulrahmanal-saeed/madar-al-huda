<?php
declare(strict_types=1);

/* What the home page shows: what waits for this person, what is coming, and where work usually starts. Only the pages the person may open are named. */

/** Kind of event => the words on its button. */
const HOME_ACTIONS = [
    'health' => ['افتح الصحة', 'Open health'], 'readings_old' => ['افحص الآن', 'Check now'], 'deploy' => ['قارن الملفات', 'Compare the files'], 'publication' => ['افتح الموعد', 'Open the schedule'],
    'notification' => ['افتح الإشعار', 'Open it'], 'cloud_job' => ['راجع النسخ', 'Check the backups'], 'upload' => ['أكمل الرفع', 'Finish the upload'], 'lesson_file' => ['ارفع البديل', 'Upload it'],
    'review_fiqh' => ['راجعها', 'Review them'], 'app_errors' => ['راجع الأخطاء', 'See the errors'],
];
const HOME_ROWS = 6;

/** One line under the title: what is not published yet, and when the library was last published. */
function homeStateLine(PDO $db, array $user, int $changes, string $lang): string
{
    $digits = static fn (int $n): string => $lang === 'en' ? (string) $n : arabicDigits((string) $n);
    $line = [$changes === 0
        ? m2L('كل تعديلات المكتبة منشورة في التطبيق.', 'Every library change is published in the app.')
        : m2L('تعديلات محفوظة لم تصل للتطبيق بعد: ', 'Saved changes that are not in the app yet: ') . $digits($changes) . '.'];
    if (canSee($user, 'history')) {
        $last = $db->query('SELECT published_at FROM publications ORDER BY revision DESC LIMIT 1')->fetchColumn();
        if ($last !== false && $last !== null) {
            $when = $lang === 'en' ? (new DateTimeImmutable('@' . (int) $last))->setTimezone(new DateTimeZone('Asia/Dubai'))->format('Y-m-d H:i') : publishedLabel((int) $last);
            $line[] = m2L('آخر نشر: ', 'Last published: ') . "\u{2066}{$when}\u{2069}";
        }
    }
    return implode(' ', $line);
}

/**
 * What waits for this person, the most pressing first.
 *
 * @return array{rows: list<array{tone: string, title: string, note: string, href: string, action: string}>, more: int, unread: bool}
 */
function homeWaiting(PDO $db, array $user, int $requests, int $now): array
{
    $rows = [];
    $unread = false;
    if ($requests > 0) {
        $rows[] = ['tone' => 'warn', 'title' => m2L('طلبات نشر تنتظر قرارك: ', 'Publication requests wait for you: ') . $requests, 'note' => m2L('أرسلها ChatGPT أو Claude.', 'Sent by ChatGPT or Claude.'), 'href' => adminNavHref('chatgpt'), 'action' => m2L('راجعها', 'Review them')];
    }
    if (canSee($user, 'reports')) {
        reportsTable($db);
        $open = (int) $db->query('SELECT COUNT(*) FROM reports WHERE done = 0')->fetchColumn();
        if ($open > 0) $rows[] = ['tone' => 'warn', 'title' => m2L('رسائل من المستخدمين لم تُعالج: ', 'Messages from users not dealt with: ') . $open, 'note' => m2L('بلاغات واقتراحات من التطبيق.', 'Reports and suggestions from the app.'), 'href' => adminNavHref('reports'), 'action' => m2L('اقرأها', 'Read them')];
    }
    if (canSee($user, 'season_dates')) {
        $published = json_decode((string) library($db)['published'], true);
        $late = is_array($published) ? seasonDatesLate($published, campaignToday($now)) : null;
        if ($late !== null) $rows[] = ['tone' => 'urgent', 'title' => m2L('التاريخ الهجري في التطبيق يحتاج أن يتغيّر الآن', 'The Hijri date in the app has to change now'), 'note' => m2L('حتى يطابق مواعيد رمضان والعيد التي حددتها. افتح الصفحة، احفظ، ثم انشر.', 'So that it follows the Ramadan and Eid days you set. Open the page, save, then publish.'), 'href' => adminNavHref('season_dates'), 'action' => m2L('افتح المواعيد', 'Open the days')];
    }
    if (opsEnabled()) {
        try {
            // The requests and the messages are counted above, as they are now.
            $events = array_filter(opsEvents($db, $user, opsFilterClean([]), $now), static fn (array $e): bool => !in_array($e['kind'], ['review_agent', 'tickets'], true));
            $urgent = [];
            foreach ($events as $e) {
                [$title, $means, $step] = opsEventText($e);
                $row = ['tone' => $e['severity'] === 'urgent' ? 'urgent' : ($e['severity'] === 'attention' ? 'warn' : ''), 'title' => $title, 'note' => trim((preg_match('/\d$/', $means) === 1 ? "{$means}." : $means) . " {$step}"),
                    'href' => opsEventTarget($db, $e)[0], 'action' => m2L(...(HOME_ACTIONS[$e['kind']] ?? ['افتح', 'Open']))];
                if ($e['severity'] === 'urgent') $urgent[] = $row; else $rows[] = $row;
            }
            $rows = [...$urgent, ...$rows];
        } catch (Throwable $failure) {
            // The home page always opens; it says that this part could not be read.
            error_log('Madar home: ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
            $unread = true;
        }
    }
    return ['rows' => array_slice($rows, 0, HOME_ROWS), 'more' => max(0, count($rows) - HOME_ROWS), 'unread' => $unread];
}

/** What happens next by itself: scheduled publications, and the look of the coming seasons. @return list<array{day: string, title: string, href: string}> */
function homeComing(PDO $db, array $user, int $now): array
{
    $out = [];
    $today = campaignToday($now);
    if (canSee($user, 'publication')) {
        foreach (publicationOpenJobs($db) as $job) {
            if ($job['status'] !== 'scheduled') continue;
            $out[] = ['day' => campaignToday((int) $job['start_at']), 'title' => m2L('نشر: ', 'Publish: ') . $job['label'], 'href' => adminNavHref('publication')];
        }
    }
    if (canSee($user, 'campaigns')) {
        try {
            // What a phone from Google Play will show, as the campaigns page says it.
            $live = m3Enabled() ? campaignLive($db, 'play/android')['campaigns'] : [];
            $names = array_column($live, 'name', 'id');
            $last = campaignShown($live, $today);
            for ($i = 1, $found = 0; $i < 400 && $found < 2; $i++) {
                $shown = campaignShown($live, $day = defaultsAddDays($today, $i));
                if ($shown === $last) continue;
                $last = $shown;
                if ($shown['kind'] === 'ordinary') continue;
                $found++;
                $out[] = ['day' => $day, 'title' => $shown['kind'] === 'campaign' ? m2L(...array_values($names[$shown['id']])) : m2L(...['ramadan' => ['مظهر رمضان يبدأ وحده', 'The Ramadan look starts by itself'], 'eid' => ['مظهر العيد يبدأ وحده', 'The Eid look starts by itself']][$shown['id']]), 'href' => adminNavHref('campaigns')];
            }
        } catch (Throwable $failure) {
            error_log('Madar home: ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
        }
    }
    usort($out, static fn (array $a, array $b): int => $a['day'] <=> $b['day']);
    return array_slice($out, 0, 5);
}

/** Where work usually starts. @return list<array{label: string, href: string}> */
function homeStarts(array $sections, array $user): array
{
    $out = [];
    foreach ([
        ['articles', ['edit' => 'new'], 'مقال جديد', 'New article'], ['daily', [], 'أذكار اليوم', 'Daily adhkar'], ['minbar', [], 'خطبة الجمعة', 'Friday sermon'], ['academy', ['tab' => 'lessons'], 'دروس الأكاديمية', 'Academy lessons'],
        ['stories', [], 'القصص', 'Stories'], ['hadith_editor', [], 'الحديث', 'Hadith'], ['notifications', [], 'إشعار جديد', 'New notification'], ['app_look', [], 'ألوان التطبيق', 'App colors'],
    ] as [$section, $query, $ar, $en]) {
        if (isset($sections[$section]) && canSee($user, $section)) $out[] = ['label' => m2L($ar, $en), 'href' => adminNavHref($section, $query)];
    }
    return $out;
}
