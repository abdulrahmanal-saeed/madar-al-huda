<?php
declare(strict_types=1);

require_once __DIR__ . '/books.php';

/* M7-06: the page «مكتبة الكتب». It works without scripts. books.php holds the rules; files are uploaded in the media centre. */

const BOOKS_ACTIONS = ['book_new', 'book_save', 'book_delete', 'book_publish_preview', 'book_withdraw_preview', 'book_rollback_preview', 'book_publish', 'book_withdraw', 'book_rollback'];

function booksHandles(string $action): bool { return in_array($action, BOOKS_ACTIONS, true); }

function booksLink(array $query = []): string { return opsLink('books', $query); }

/** @return array{notice?: string, to?: array, at?: string, preview?: array} */
function booksAction(PDO $db, array $user, string $action): array
{
    booksOwner($user);
    $id = field('id');
    $rev = static fn (): int => integer(field('rev'), 1, 2100000000);
    $version = static fn (): int => integer(field('version'), 1, PHP_INT_MAX);
    switch ($action) {
        case 'book_new': return ['notice' => m2L('كتاب جديد في المسودة. اكتب بياناته واختر ملفه.', 'A new book is in the draft. Write its details and choose its file.'), 'to' => ['id' => bookCreate($db, $user)]];
        case 'book_save':
            bookSave($db, $user, $id, $rev(), booksPosted());
            return ['notice' => m2L('حُفظت المسودة. لم يصل شيء للمستخدمين.', 'Draft saved. Nothing reached readers.'), 'to' => ['id' => $id]];
        case 'book_delete':
            bookDelete($db, $user, $id, $rev());
            return ['notice' => m2L('حُذفت المسودة. الملف باقٍ في مركز الوسائط.', 'The draft was deleted. Its file stays in the media centre.'), 'to' => []];
        case 'book_publish_preview': return ['preview' => bookPreview($db, $user, $id, 'publish')];
        case 'book_withdraw_preview': return ['preview' => bookPreview($db, $user, $id, 'withdraw')];
        case 'book_rollback_preview': return ['preview' => bookPreview($db, $user, $id, 'rollback', $version())];
        case 'book_publish':
            bookConfirm($db, $user, $id, 'publish', field('m4_token'));
            return ['notice' => m2L('نُشر الكتاب. يظهر في نسخة التطبيق التي فيها قسم الكتب.', 'The book is published. It shows in app versions that have the books section.'), 'to' => ['id' => $id]];
        case 'book_withdraw':
            bookConfirm($db, $user, $id, 'withdraw', field('m4_token'));
            return ['notice' => m2L('سُحب الكتاب. توقف تنزيله الآن، ويُحذف من كل هاتف عند أول فتح للمكتبة مع اتصال.', 'The book is withdrawn. Its download stopped now, and each phone deletes it the next time its library is opened online.'), 'to' => ['id' => $id]];
        default:
            bookConfirm($db, $user, $id, 'rollback', field('m4_token'), $version());
            return ['notice' => m2L('عادت النسخة السابقة للمستخدمين.', 'Readers have the earlier version again.'), 'to' => ['id' => $id]];
    }
}

function booksPosted(): array
{
    $pair = static fn (string $name): array => ['ar' => field($name . '_ar'), 'en' => field($name . '_en')];
    return ['title' => $pair('title'), 'author' => $pair('author'), 'about' => $pair('about'), 'category' => field('category'), 'language' => field('language'), 'file' => field('file'), 'cover' => field('cover'),
        'rights' => ['basis' => field('basis'), 'holder' => field('holder'), 'proof' => field('proof'), 'until' => field('until')]];
}

/** Files of the media centre a book may use, the newest first. The one chosen stays in the list even when it is old. */
function booksChoices(PDO $db, string $kind, ?string $chosen): array
{
    $sql = $kind === 'file' ? "lower(v.location) LIKE '%.pdf'" : "a.kind = 'image' AND lower(v.location) NOT LIKE '%.gif' AND v.bytes <= 2097152";
    $out = [];
    foreach ($db->query("SELECT a.id, a.title, v.bytes FROM media_assets a JOIN media_versions v ON v.asset_id = a.id AND v.state = 'present' WHERE a.store = 'files' AND $sql ORDER BY a.created_at DESC, a.id LIMIT 300")->fetchAll(PDO::FETCH_ASSOC) as $a)
        $out[$a['id']] = mb_strimwidth($a['title'] === '' ? $a['id'] : $a['title'], 0, 70, '…') . ' — ' . opsSize((int) $a['bytes']);
    if ($chosen !== null && !isset($out[$chosen])) $out[$chosen] = mediaAsset($db, $chosen)['title'] ?? m2L('ملف لم يعد موجودًا', 'A file that is no longer there');
    return $out;
}

function booksState(?array $live): string
{
    if ($live === null) return '<span class="badge">' . e(m2L('مسودة', 'Draft')) . '</span>';
    return bookOver($live['body']) ? '<span class="badge danger">' . e(m2L('انتهى إذنه، ولا يظهر', 'Permission ended, not shown')) . '</span>' : '<span class="badge published">' . e(m2L('عند المستخدمين', 'Published')) . '</span>';
}

function booksAdminView(PDO $db, array $user, ?array $result): void
{
    if (!opsEnabled()) { ?><section class="panel"><p class="muted"><?= e(m2L('مكتبة الكتب غير مفعّلة على هذا الخادم.', 'The book library is not turned on on this server.')) ?></p></section><?php return; }
    booksTables($db);
    if (isset($result['preview'])) { booksConfirmView($db, $result['preview']); return; }
    $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
    if ($id !== '') {
        try { $row = bookRow($db, $id); } catch (InvalidArgumentException $gone) { ?><section class="panel"><p class="alert warn" role="alert"><?= e($gone->getMessage()) ?></p><p><a class="button quiet" href="<?= e(booksLink()) ?>"><?= e(m2L('كل الكتب', 'All books')) ?></a></p></section><?php return; }
        booksEditorView($db, $row);
        return;
    }
    $live = booksLive($db);
    ?>
    <section class="panel" aria-label="<?= e(m2L('الكتب', 'Books')) ?>">
      <p><?= e(m2L('كتب PDF يقرؤها المستخدم داخل التطبيق ويحتفظ بها بلا إنترنت. القسم مخفي في التطبيق حتى تنشر أول كتاب، ولا يظهر إلا في نسخة تطبيق أحدث من 8.', 'PDF books a reader opens in the app and keeps offline. The section is hidden in the app until you publish the first book, and shows only in an app version newer than 8.')) ?></p>
      <form method="post" action="<?= e(booksLink()) ?>"><?php controls('book_new'); ?><button class="primary"><?= e(m2L('+ كتاب جديد', '+ New book')) ?></button></form>
    </section>
    <section class="panel" aria-label="<?= e(m2L('كل الكتب', 'All books')) ?>">
      <?php $all = booksAll($db); if ($all === []): ?><p class="muted"><?= e(m2L('لا توجد كتب بعد.', 'No books yet.')) ?></p><?php endif; ?>
      <ul class="pub-list"><?php foreach ($all as $b): $d = $b['draft']; $title = m2L($d['title']['ar'], $d['title']['en']); $on = $live[$b['id']] ?? null; $left = count(bookProblems($db, $d)); ?><li>
        <div><p><strong><bdi><?= e($title === '' ? m2L('كتاب بلا عنوان', 'Untitled book') : $title) ?></bdi></strong> <?= booksState($on) ?>
            <?php if ($on !== null && bookChanged($db, $d, $on['body'])): ?><span class="badge warn"><?= e(m2L('في المسودة تعديل لم يُنشر', 'Unpublished changes')) ?></span><?php endif; ?></p>
          <p class="muted"><bdi><?= e(m2L($d['author']['ar'], $d['author']['en'])) ?></bdi> · <?= e(m2L(...BOOK_CATEGORIES[$d['category']])) ?><?php if ($left > 0): ?> · <?= e(m2L("ناقص للنشر: {$left}", "Missing before publishing: {$left}")) ?><?php endif; ?></p></div>
        <div class="pub-buttons"><a class="button quiet" href="<?= e(booksLink(['id' => $b['id']])) ?>"><?= e(m2L('افتح', 'Open')) ?></a></div>
      </li><?php endforeach; ?></ul>
    </section>
    <?php
}

/** Is there something in the draft that readers do not have? A draft that cannot be published yet counts as different. */
function bookChanged(PDO $db, array $draft, array $live): bool
{
    try { return m4PreviewCanonical(bookFrozen($db, $draft + ['file' => null])) !== m4PreviewCanonical($live); } catch (Throwable) { return true; }
}

function booksEditorView(PDO $db, array $row): void
{
    $d = $row['draft'];
    $live = booksLive($db)[$row['id']] ?? null;
    $problems = bookProblems($db, $d);
    $versions = array_reverse(bookVersions($db, $row['id']));
    $facts = null;
    if ($d['file'] !== null) try { $facts = bookFile($db, $d['file']); } catch (InvalidArgumentException) { $facts = null; }
    $both = static function (string $name, string $label, array $value, int $max, bool $long = false): void {
        foreach (['ar' => 'rtl', 'en' => 'ltr'] as $l => $dir) { ?><label><?= e($label . ' — ' . m2L($l === 'ar' ? 'عربي' : 'إنجليزي', $l === 'ar' ? 'Arabic' : 'English')) ?><?php
            if ($long): ?><textarea name="<?= e("{$name}_$l") ?>" lang="<?= $l ?>" dir="<?= $dir ?>" rows="5" maxlength="<?= $max ?>"><?= e($value[$l]) ?></textarea><?php
            else: ?><input name="<?= e("{$name}_$l") ?>" lang="<?= $l ?>" dir="<?= $dir ?>" maxlength="<?= $max ?>" value="<?= e($value[$l]) ?>"><?php endif; ?></label><?php }
    };
    $pick = static function (string $name, string $label, array $options, string $chosen, ?string $none): void { ?><label><?= e($label) ?><select name="<?= e($name) ?>"><?php if ($none !== null): ?><option value=""><?= e($none) ?></option><?php endif; foreach ($options as $v => $t): ?><option value="<?= e((string) $v) ?>"<?= (string) $v === $chosen ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label><?php };
    $at = booksLink(['id' => $row['id']]);
    ?>
    <p><a class="button quiet" href="<?= e(booksLink()) ?>"><?= e(m2L('كل الكتب', 'All books')) ?></a></p>
    <section class="panel" aria-label="<?= e(m2L('الحالة', 'State')) ?>">
      <p><?= booksState($live) ?><?php if ($live !== null): ?> <?= e(m2L('نُشرت هذه النسخة', 'This version was published')) ?> <time datetime="<?= e(gmdate('c', $live['at'])) ?>"><bdi><?= e(gmdate('Y-m-d H:i', $live['at'])) ?> UTC</bdi></time><?php endif; ?></p>
      <?php if ($problems !== []): ?><div class="alert warn"><strong><?= e(m2L('قبل النشر:', 'Before publishing:')) ?></strong><ul><?php foreach ($problems as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
      <div class="ops-do">
        <form method="post" action="<?= e($at) ?>"><?php controls('book_publish_preview'); ?><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button class="primary"<?= $problems === [] ? '' : ' disabled' ?>><?= e(m2L('راجع قبل النشر', 'Review before publishing')) ?></button></form>
        <?php if ($live !== null): ?><form method="post" action="<?= e($at) ?>"><?php controls('book_withdraw_preview'); ?><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button class="danger"><?= e(m2L('اسحب الكتاب…', 'Withdraw the book…')) ?></button></form><?php endif; ?>
      </div>
    </section>
    <form method="post" class="panel" action="<?= e($at) ?>"><?php controls('book_save'); ?><input type="hidden" name="id" value="<?= e($row['id']) ?>"><input type="hidden" name="rev" value="<?= e((string) $row['revision']) ?>">
      <h2><?= e(m2L('بيانات الكتاب', 'About the book')) ?></h2>
      <div class="book-two">
        <?php $both('title', m2L('العنوان', 'Title'), $d['title'], 150); $both('author', m2L('المؤلف', 'Author'), $d['author'], 150);
        $pick('category', m2L('التصنيف', 'Category'), array_map(static fn (array $n): string => m2L(...$n), BOOK_CATEGORIES), $d['category'], null);
        $pick('language', m2L('لغة الكتاب', 'The book’s language'), ['ar' => m2L('العربية', 'Arabic'), 'en' => m2L('الإنجليزية', 'English')], $d['language'], null); ?>
      </div>
      <div class="book-two"><?php $both('about', m2L('الوصف', 'Description'), $d['about'], 1500, true); ?></div>
      <h2><?= e(m2L('الملف والغلاف', 'File and cover')) ?></h2>
      <p class="muted"><?= e(m2L('ارفع الملف والغلاف في', 'Upload the file and the cover in the')) ?> <a href="./?section=media_center"><?= e(m2L('مركز الوسائط', 'media centre')) ?></a><?= e(m2L('، ثم اخترهما هنا. الحد 100 ميجابايت و5000 صفحة.', ', then choose them here. The limit is 100 MB and 5000 pages.')) ?></p>
      <div class="ops-filter"><?php $pick('file', m2L('ملف PDF', 'PDF file'), booksChoices($db, 'file', $d['file']), (string) $d['file'], m2L('لم يُختر', 'None chosen')); $pick('cover', m2L('الغلاف (اختياري)', 'Cover (optional)'), booksChoices($db, 'cover', $d['cover']), (string) $d['cover'], m2L('بلا غلاف', 'No cover')); ?></div>
      <?php if ($facts !== null): ?><p><?= $facts['problem'] === '' ? '<span class="badge published">' . e(m2L('الملف سليم البناء', 'The file is well formed')) . '</span> ' . e(m2L("{$facts['pages']} صفحة، ", "{$facts['pages']} pages, ") . opsSize($facts['bytes'])) . ' · ' . e(m2L('شكل الصفحات يُراجع بفتح الملف.', 'How the pages look is checked by opening it.')) : '<span class="badge danger">' . e(bookPdfWhy($facts['problem'])) . '</span>' ?>
        <a class="button quiet" href="<?= e(bookOpenLink($db, $facts)) ?>"><?= e(m2L('نزّل الملف وراجعه', 'Download it and look')) ?></a></p><?php endif; ?>
      <h2><?= e(m2L('حق النشر', 'The right to publish')) ?></h2>
      <p class="muted"><?= e(m2L('بلا هذه الخانات لا يُنشر الكتاب. مكان الإثبات يبقى هنا ولا يصل للتطبيق.', 'Without these the book cannot be published. Where the proof is stays here and never reaches the app.')) ?></p>
      <div class="ops-filter"><?php $pick('basis', m2L('السند', 'Basis'), array_map(static fn (array $n): string => m2L(...$n), BOOK_RIGHTS), $d['rights']['basis'], m2L('اختر', 'Choose')); ?>
        <label><?= e(m2L('صاحب الحق (يظهر للقارئ)', 'Rights holder (readers see it)')) ?><input name="holder" maxlength="200" value="<?= e($d['rights']['holder']) ?>"></label>
        <label><?= e(m2L('مكان الإثبات: رقم الخطاب أو رابط الرخصة', 'Where the proof is: a letter’s number or the licence’s address')) ?><input name="proof" maxlength="500" value="<?= e($d['rights']['proof']) ?>"></label>
        <label><?= e(m2L('آخر يوم للإذن (اتركه فارغًا إن كان بلا نهاية)', 'Last day of the permission (empty when it has no end)')) ?><input type="date" name="until" value="<?= e((string) $d['rights']['until']) ?>"></label></div>
      <p><button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></p>
    </form>
    <?php if ($versions !== []): ?><section class="panel" aria-label="<?= e(m2L('النسخ المنشورة', 'Published versions')) ?>"><h2><?= e(m2L('النسخ المنشورة', 'Published versions')) ?></h2>
      <ul class="pub-list"><?php foreach ($versions as $v): ?><li><div><p><strong><bdi><?= e(m2L($v['body']['title']['ar'], $v['body']['title']['en'])) ?></bdi></strong> <?php if (($live['version'] ?? 0) === $v['id']): ?><span class="badge published"><?= e(m2L('عند المستخدمين', 'Published')) ?></span><?php endif; ?></p>
          <p class="muted"><bdi><?= e(gmdate('Y-m-d H:i', $v['at'])) ?> UTC</bdi> · <?= e(m2L("{$v['body']['file']['pages']} صفحة", "{$v['body']['file']['pages']} pages")) ?> · <bdi><?= e(substr($v['body']['file']['sha256'], 0, 12)) ?></bdi></p></div>
        <?php if (($live['version'] ?? 0) !== $v['id']): ?><div class="pub-buttons"><form method="post" action="<?= e($at) ?>"><?php controls('book_rollback_preview'); ?><input type="hidden" name="id" value="<?= e($row['id']) ?>"><input type="hidden" name="version" value="<?= e((string) $v['id']) ?>"><button class="quiet"><?= e(m2L('ارجع لهذه النسخة…', 'Go back to this version…')) ?></button></form></div><?php endif; ?></li><?php endforeach; ?></ul></section>
    <?php else: ?><form method="post" class="panel" action="<?= e(booksLink()) ?>"><?php controls('book_delete'); ?><input type="hidden" name="id" value="<?= e($row['id']) ?>"><input type="hidden" name="rev" value="<?= e((string) $row['revision']) ?>"><button class="quiet"><?= e(m2L('احذف هذه المسودة', 'Delete this draft')) ?></button> <span class="muted"><?= e(m2L('لم يصل هذا الكتاب لأحد. ملفه يبقى في مركز الوسائط.', 'Nobody ever had this book. Its file stays in the media centre.')) ?></span></form><?php endif;
}

/** The private address of the file for the signed-in owner, served by the media centre. */
function bookOpenLink(PDO $db, array $facts): string
{
    foreach (mediaAsset($db, $facts['asset'])['versions'] ?? [] as $v) if ($v['state'] === 'present') return opsLink('media_center', ['file' => $facts['asset'], 'v' => $v['id'], 'download' => 1]);
    return booksLink();
}

/** One book as a reader will find it, in one language. */
function bookCardView(PDO $db, ?array $body, string $lang): void
{
    if ($body === null) { ?><p class="muted"><?= e(m2L('لا يظهر هذا الكتاب للمستخدمين.', 'Readers do not see this book.')) ?></p><?php return; }
    $w = static fn (string $ar, string $en): string => $lang === 'ar' ? $ar : $en;
    $cover = null;
    if ($body['cover'] !== null) foreach (mediaAsset($db, $body['cover']['asset'])['versions'] ?? [] as $v) if ($v['state'] === 'present') $cover = opsLink('media_center', ['file' => $body['cover']['asset'], 'v' => $v['id']]);
    ?><article class="book-card" lang="<?= $lang ?>" dir="<?= $lang === 'ar' ? 'rtl' : 'ltr' ?>">
      <?php if ($cover !== null): ?><img src="<?= e($cover) ?>" alt="" loading="lazy"><?php else: ?><span class="book-blank" aria-hidden="true">PDF</span><?php endif; ?>
      <div><h4><?= e($body['title'][$lang]) ?></h4><p><?= e($body['author'][$lang]) ?></p>
        <p class="muted"><?= e($w(...BOOK_CATEGORIES[$body['category']])) ?> · <?= e($w("{$body['file']['pages']} صفحة", "{$body['file']['pages']} pages")) ?> · <?= e($w($body['language'] === 'ar' ? 'بالعربية' : 'بالإنجليزية', $body['language'] === 'ar' ? 'in Arabic' : 'in English')) ?></p>
        <p class="book-about"><?= nl2br(e($body['about'][$lang]), false) ?></p><p class="muted">© <?= e($body['rights']['holder']) ?></p></div>
    </article><?php
}

function booksConfirmView(PDO $db, array $p): void
{
    $withdraw = $p['mode'] === 'withdraw';
    [$title, $button, $action] = match ($p['mode']) {
        'withdraw' => [m2L('سحب الكتاب', 'Withdraw the book'), m2L('اسحبه الآن', 'Withdraw it now'), 'book_withdraw'],
        'rollback' => [m2L('الرجوع لنسخة سابقة', 'Go back to an earlier version'), m2L('ارجع لهذه النسخة', 'Go back to this version'), 'book_rollback'],
        default => [m2L('نشر الكتاب', 'Publish the book'), m2L('انشر الكتاب', 'Publish the book'), 'book_publish'],
    };
    $back = booksLink(['id' => $p['id']]);
    ?>
    <section class="panel" id="confirm-action" aria-label="<?= e(m2L('مراجعة قبل التنفيذ', 'Review before it happens')) ?>">
      <h2><?= e($title) ?></h2>
      <div class="media-compare">
        <div><h3><?= e(m2L('عند المستخدمين الآن', 'Readers have now')) ?></h3><?php foreach (['ar', 'en'] as $l) bookCardView($db, $p['before'], $l); ?></div>
        <div><h3><?= e(m2L('بعد التنفيذ', 'Afterwards')) ?></h3><?php foreach (['ar', 'en'] as $l) bookCardView($db, $p['after'], $l); ?></div>
      </div>
      <?php if ($p['after'] !== null): $r = $p['after']['rights']; ?><dl class="ops-facts"><div><dt><?= e(m2L('سند النشر', 'Right to publish')) ?></dt><dd><?= e(m2L(...BOOK_RIGHTS[$r['basis']])) ?> — <bdi><?= e($r['holder']) ?></bdi></dd></div>
        <div><dt><?= e(m2L('مكان الإثبات (لا يصل للتطبيق)', 'Where the proof is (never sent to the app)')) ?></dt><dd><bdi><?= e($r['proof']) ?></bdi></dd></div>
        <div><dt><?= e(m2L('آخر يوم', 'Last day')) ?></dt><dd><?= e($r['until'] ?? m2L('بلا نهاية', 'no end')) ?></dd></div>
        <div><dt><?= e(m2L('بصمة الملف', 'File digest')) ?></dt><dd><bdi><?= e($p['after']['file']['sha256']) ?></bdi></dd></div></dl><?php endif; ?>
      <p class="muted"><?= e($withdraw ? m2L('يتوقف التنزيل فورًا. الهاتف الذي عليه الكتاب يحذفه عند أول فتح للمكتبة مع اتصال، ويبقى عليه حتى ذلك. مكان القراءة المحفوظ على الهاتف لا يُمس.', 'The download stops at once. A phone that has the book deletes it the next time its library is opened online, and keeps it until then. The place each reader reached stays on the phone.')
          : m2L('يحتاج نسخة تطبيق أحدث من 8. النسخ 7 و8 لا تطلب هذا القسم ولا يتغير فيها شيء. شكل الشاشة على هاتف حقيقي لم يُجرَّب.', 'It needs an app version newer than 8. Versions 7 and 8 never ask for this section and nothing changes in them. How it looks on a real phone has not been tried.')) ?></p>
      <?php if ($p['problems'] !== []): ?><div class="alert warn" role="alert"><strong><?= e(m2L('لا يمكن التنفيذ:', 'It cannot be done:')) ?></strong><ul><?php foreach ($p['problems'] as $why): ?><li><?= e($why) ?></li><?php endforeach; ?></ul><p><a href="<?= e($back) ?>"><?= e(m2L('ارجع للكتاب', 'Back to the book')) ?></a></p></div>
      <?php elseif ($p['confirmation'] === null): ?><p class="alert warn" role="alert"><?= e((string) $p['publication']['reason']) ?></p>
      <?php else: ?><form method="post" class="row" action="<?= e($back) ?>"><?php controls($action); ?><input type="hidden" name="id" value="<?= e($p['id']) ?>"><?php if ($p['mode'] === 'rollback'): ?><input type="hidden" name="version" value="<?= e((string) $p['version']) ?>"><?php endif; ?><input type="hidden" name="m4_token" value="<?= e($p['confirmation']['token']) ?>">
        <button class="<?= $withdraw ? 'danger' : 'primary' ?>"><?= e($button) ?></button> <a class="button quiet" href="<?= e($back) ?>"><?= e(m2L('إلغاء', 'Cancel')) ?></a></form><?php endif; ?>
    </section>
    <?php
}
