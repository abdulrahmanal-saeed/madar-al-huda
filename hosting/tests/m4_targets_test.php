<?php
declare(strict_types=1);
require __DIR__ . '/../admin/m4-preview.php';

/*
 * M4-R04-CORRECTIONS item 6: a preview renderer must be registered, must say honestly what it can prove, and a change
 * that needs a claim the renderer cannot prove is refused at confirmation AND at execution. No data is touched.
 */
function mt(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function mtRejects(callable $f, string $c, string $label): void
{
    try { $f(); } catch (InvalidArgumentException $e) { mt(str_contains($e->getMessage(), $c), "$label: wrong reason: " . $e->getMessage()); return; }
    throw new RuntimeException("FAILED: expected a refusal: $label");
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$base = ['revision' => 'r1', 'assets' => [], 'dependencies' => [], 'liveBase' => null, 'audience' => 'all', 'schedule' => null];
$issueFor = static fn (string $domain, string $action, array $renderer) => m4PreviewIssue($db, 'user:1', $domain, 'subject', $action, ['renderer' => $renderer] + $base);
$issue = static fn (array $renderer) => m4PreviewIssue($db, 'user:1', ($renderer['id'] ?? '') === 'academy-certificates/1' ? 'academy.certificate' : 'academy.lifecycle', 'subject', 'publish', ['renderer' => $renderer] + $base);

// Every registered target is honest: no server page claims layout, nobody claims "proven" without a proof list, and the proof files exist.
$root = dirname(__DIR__, 2);
// The website's own pages are the one exception: this server is what draws them for visitors too (site_http_test.php compares the two, letter by letter).
$ownPages = ['site-page/1'];
foreach (m4PreviewTargets() as $id => $target) {
    $own = in_array($id, $ownPages, true);
    mt(($target['kind'] ?? '') === ($own ? 'public-page' : ''), "$id: only the website's pages are called pages of this server");
    mt($own || ($target['claims']['layout'] ?? '') === 'not-claimed', "$id does not claim layout parity from a server page");
    foreach ($target['claims'] as $claim => $state) {
        mt(in_array($claim, M4_CLAIMS, true) && in_array($state, ['proven', 'partial', 'not-claimed'], true), "$id: $claim has a known state");
        if ($state === 'proven' || $state === 'partial') mt(!empty($target['proof'][$claim]), "$id: $claim is claimed with a proof");
    }
    foreach ($target['proof'] as $claim => $files) foreach ($files as $file) {
        $path = str_starts_with($file, 'hosting/') ? $root . '/' . $file : $root . '/apps/mobile/' . $file;
        mt(is_file($path), "$id: the proof of $claim exists: $file");
    }
    $descriptor = m4PreviewRendererDescriptor($id);
    mt($own ? $descriptor['kind'] === 'public-page' && $descriptor['flutterParity'] === 'not-applicable' : $descriptor['kind'] === 'server-simulation' && $descriptor['flutterParity'] === 'not-claimed', "$id says what it is");
}

// An unregistered renderer cannot get a confirmation, however it is spelled.
foreach (['made-up/1', '', 'academy-lifecycle/2', ['kind' => 'server-simulation'], ['id' => 'nope/1'], 42] as $unknown) {
    mtRejects(fn () => $issue(is_array($unknown) ? $unknown : (is_string($unknown) ? ['id' => $unknown] : ['id' => null])), 'غير مسجَّل', 'unregistered renderer');
}
// Proven claims go through; the server never claims layout; a partial claim is not enough when the change needs "proven".
$token = $issue(['id' => 'academy-certificates/1', 'requires' => ['data', 'wording']]);
mt(strlen($token['token']) === 48, 'a proven data+wording claim is issued');
foreach ([['layout'], ['behaviour'], ['data', 'layout']] as $needs) {
    mtRejects(fn () => $issue(['id' => 'academy-certificates/1', 'requires' => $needs]), 'غير مُثبَت', 'unproven claim ' . implode('+', $needs));
}
mtRejects(fn () => $issue(['id' => 'academy-lifecycle/1', 'requires' => ['wording']]), 'غير مُثبَت', 'a renderer without a wording proof');
mtRejects(fn () => $issue(['id' => 'academy-lifecycle/1', 'requires' => ['pixels']]), 'نوع إثبات غير معروف', 'unknown kind of claim');

// The same gate runs at execution: parts that changed their mind after the confirmation are refused before anything is consumed.
$ok = ['id' => 'academy-lifecycle/1', 'requires' => ['data']];
$t = $issue($ok);
mtRejects(fn () => m4PreviewConsume($db, 'user:1', $t['token'], 'academy.lifecycle', 'subject', 'publish', ['renderer' => ['id' => 'academy-lifecycle/1', 'requires' => ['layout']]] + $base), 'غير مُثبَت', 'consume with an unproven claim');
mtRejects(fn () => m4PreviewConsume($db, 'user:1', $t['token'], 'academy.lifecycle', 'subject', 'publish', ['renderer' => ['id' => 'ghost/1']] + $base), 'غير مسجَّل', 'consume with an unregistered renderer');
$row = $db->prepare('SELECT consumed_at FROM m4_preview_confirmations WHERE token_hash = ?');
$row->execute([hash('sha256', $t['token'])]);
mt($row->fetchColumn() === null, 'the refused executions did not use the token up');
m4PreviewConsume($db, 'user:1', $t['token'], 'academy.lifecycle', 'subject', 'publish', ['renderer' => $ok] + $base);

// No draft or preview is reachable from a public route: nothing outside admin/ and tests/ loads the preview code or reads its table.
$leaks = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    if (!str_ends_with($path, '.php') || str_contains($path, '/admin/') || str_contains($path, '/tests/')) continue;
    $source = (string) file_get_contents($path);
    foreach (['m4-preview', 'm4-targets', 'academy-lifecycle', 'review-queue-m4', 'm4_preview_confirmations', 'journey_setting_drafts'] as $needle) {
        if (str_contains($source, $needle)) $leaks[] = "$path: $needle";
    }
}
mt($leaks === [], 'a public file touches the preview or draft machinery: ' . implode('; ', $leaks));

// ---- M4-R05 item 4: the proofs an action needs are the SERVER's, not the caller's.
$policy = m4PreviewPolicy();
$registeredDomains = array_unique(array_map(fn ($k) => explode('|', $k)[0], array_keys($policy)));
foreach ($policy as $key => $entry) {
    mt(isset(m4PreviewTargets()[$entry['renderer']]), "$key uses a registered renderer");
    mt(in_array('data', $entry['requires'], true), "$key always needs the data claim");
    mt(in_array(explode('|', $key)[1], M4_PREVIEW_ACTIONS, true), "$key is a known action");
    mt($entry['proves'] !== '' && $entry['type'] !== '' && $entry['remaining'] !== '', "$key states what it proves, its type and what remains");
}
$ok = ['revision' => 'r', 'assets' => [], 'dependencies' => [], 'liveBase' => null, 'audience' => 'all', 'schedule' => null];
// A caller that asks for nothing still gets the table's requirements: weaken a renderer in a copy of the registry and see it refused.
$weak = m4PreviewTargets();
$weak['academy-certificates/1']['claims']['wording'] = 'partial';
$certificate = ['renderer' => 'academy-certificates/1'] + $ok;
mt(m4PreviewPublication('academy.certificate', 'publish', $certificate)['allowed'] === true, 'the shipped registry lets the certificate publish (wording proven)');
$verdict = m4PreviewPublication('academy.certificate', 'publish', $certificate, null, $weak);
mt(!$verdict['allowed'] && $verdict['missing'] === ['wording'], 'with wording no longer proven, the table alone blocks it although the caller asked for nothing');
$weak['academy-lifecycle/1']['claims']['data'] = 'partial';
mt(!m4PreviewPublication('academy.lifecycle', 'publish', ['renderer' => 'academy-lifecycle/1'] + $ok, null, $weak)['allowed'], 'data not proven blocks every action that needs it');
// A caller can only ask for MORE.
mtRejects(fn () => $issueFor('academy.lifecycle', 'publish', ['id' => 'academy-lifecycle/1', 'requires' => ['layout']]), 'غير مُثبَت', 'a caller may add layout');
// An action of a registered domain that the table does not list is refused, and so is a domain the table does not know (M4-09: refused by default).
mt(!m4PreviewPublication('journeys.control', 'schedule', ['renderer' => 'journeys-control/1'] + $ok)['allowed'], 'an unlisted action of a registered domain is refused');
mt(m4PreviewPublication('test.domain', 'publish', ['renderer' => 'academy-lifecycle/1'] + $ok)['allowed'] === false, 'an unregistered domain is refused');
mtRejects(fn () => $issueFor('test.domain', 'publish', ['id' => 'academy-lifecycle/1']), 'غير مسجَّل', 'an unregistered domain gets no confirmation');
// A registered domain needs its own renderer and one that is registered.
mt(!m4PreviewPublication('journeys.control', 'publish', ['renderer' => 'academy-lifecycle/1'] + $ok)['allowed'], 'the wrong renderer for an action is refused');
mt(!m4PreviewPublication('journeys.control', 'publish', ['renderer' => null] + $ok)['allowed'], 'no renderer for a registered action is refused');
// A visual change needs layout; withdrawals and rollbacks never wait for it; a non-visual change is not blocked.
$plain = ['renderer' => ['id' => 'journeys-control/1', 'visualChange' => false]] + $ok;
$visual = ['renderer' => ['id' => 'journeys-control/1', 'visualChange' => true]] + $ok;
mt(m4PreviewPublication('journeys.control', 'publish', $plain)['allowed'] && !m4PreviewPublication('journeys.control', 'publish', $plain)['visual'], 'a change with no visual effect publishes');
$blocked = m4PreviewPublication('journeys.control', 'publish', $visual);
mt(!$blocked['allowed'] && $blocked['visual'] && $blocked['missing'] === ['layout'] && str_contains((string) $blocked['reason'], 'تغيير بصري'), 'a visual change without proven layout is not finally publishable, and says why');
mt(!m4PreviewPublication('journeys.control', 'bulk', $visual)['allowed'], 'the same for "only this journey"');
mt(m4PreviewPublication('journeys.control', 'rollback', $visual)['allowed'] && m4PreviewPublication('journeys.control', 'withdraw', $visual)['allowed'], 'a rollback or withdrawal is never blocked by the layout rule');
mt(m4PreviewPublication('academy.lifecycle', 'publish', ['renderer' => ['id' => 'academy-lifecycle/1', 'visualChange' => true]] + $ok)['allowed'], 'a domain whose table says "never visual" ignores a caller-typed visual flag');
// The revert exemption is the rule itself, not an accident of the table: a withdrawal flagged "declared" is still never blocked.
$custom = ['x.domain|withdraw' => ['renderer' => 'journeys-control/1', 'type' => 't', 'proves' => 'p', 'requires' => ['data'], 'visual' => 'declared', 'revert' => true, 'remaining' => 'r', 'release' => ''],
           'x.domain|publish' => ['renderer' => 'journeys-control/1', 'type' => 't', 'proves' => 'p', 'requires' => ['data'], 'visual' => 'declared', 'revert' => false, 'remaining' => 'r', 'release' => '']];
mt(m4PreviewPublication('x.domain', 'withdraw', $visual, $custom)['allowed'] && !m4PreviewPublication('x.domain', 'publish', $visual, $custom)['allowed'], 'a declared-visual withdrawal is allowed, the same publication is not');
// Drafts, saving and simulation never go through this gate: only Issue and Consume do.
mtRejects(fn () => $issueFor('journeys.control', 'publish', ['id' => 'journeys-control/1', 'visualChange' => true]), 'تغيير بصري', 'Issue refuses a visual change');
mt(m4PreviewIssue($db, 'user:1', 'journeys.control', 'apply:x', 'publish', ['renderer' => ['id' => 'journeys-control/1', 'visualChange' => false]] + $base)['token'] !== '', 'Issue accepts the same change without a visual effect');
// The table the owner reads is generated from the policy: one row per action, no gaps.
$rows = m4PreviewActionTable();
mt(count($rows) === count($policy) && count(array_filter($rows, fn ($r) => $r['type'] === '' || $r['proves'] === '' || $r['remaining'] === '')) === 0, 'the action table has one complete row per action');
mt(count($registeredDomains) === 24, 'twenty-four domains are registered: the books (M7-06), the notification centre (M6-06), the website (M6-01), screens (M5-06), campaigns (M5-05), scheduled publication (M5-04), the media centre (M5-02), the curriculum builder (M4-10), fiqh, hadith, tafsir, relationships, lesson attachments, notifications (M4-09), lifecycle, curriculum, assessment, certificate, journeys control, journeys lesson, library content, library article, library story, review queue');
// ---- M4-R05 item 5: one list of what waits for a compatible app release; every guard names a proof that exists.
$needs = m4ReleaseNeeds();
mt(array_column($needs, 'id') === ['optional-units', 'academy-catalog', 'certificate-template', 'progression-prerequisites', 'attempt-limits', 'episode-order', 'series-covers', 'series-aliases', 'single-language-articles', 'hadith-provider-choice', 'quran-edition-availability', 'quran-new-edition', 'quran-audio-sources', 'reciter-details', 'translation-catalog', 'quran-font-activation', 'signed-font-bundles', 'reader-defaults', 'regional-prayer-defaults', 'qibla-guidance', 'reminder-defaults', 'calendar-overrides', 'zakat-presets', 'tasbih-khatma-defaults', 'layout-preview'], 'the release-needs list names every capability (batches 04 to 11)');
foreach ($needs as $need) {
    foreach (['capability', 'shippedToday', 'needs', 'guard', 'proof'] as $field) mt($need[$field] !== '', $need['id'] . " states $field");
    $path = str_starts_with($need['proof'], 'hosting/') ? $root . '/' . $need['proof'] : $root . '/apps/mobile/' . $need['proof'];
    mt(is_file($path), $need['id'] . ' guard proof exists: ' . $need['proof']);
    if ($need['reader'] !== '') mt(is_file($root . '/apps/mobile/' . $need['reader']), $need['id'] . ' app reader test exists: ' . $need['reader']);
}
mt(array_column(array_filter($needs, static fn (array $need): bool => $need['reader'] === ''), 'id') === ['quran-font-activation', 'signed-font-bundles'], 'only the fonts have no reader in the coming release');
foreach (m4PreviewActionTable() as $row) mt(!str_contains($row['release'], 'قراءة التطبيق لدرجة'), 'no action claims a release is needed for something the shipped app already reads');
echo "m4 targets (item 6 and R05 item 4): all checks passed\n";
