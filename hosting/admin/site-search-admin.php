<?php
declare(strict_types=1);

use Madar\PublicWeb\{Seo, Site};

/* M6-05: the part «الظهور في البحث» of the page «الموقع». site-search.php does the work. */

/** The posted form of one part of the record, on top of the draft. */
function siteSearchPosted(PDO $db, string $action, array $doc): array
{
    if ($action === 'site_search_page') {
        $id = field('page');
        if (!siteSearchable($id)) throw new InvalidArgumentException(m2L('هذه الصفحة ليست من صفحات الموقع.', 'This is not a page of the website.'));
        siteRecord($db, $id);
        $doc['pages'][$id] = ['hide' => field('hide') !== '', 'reason' => field('reason'), 'title' => sitePair('title'), 'description' => sitePair('description')];
        return $doc;
    }
    if ($action === 'site_search_articles') {
        $on = field('on') !== '';
        if ($on && field('rights_ok') === '') throw new InvalidArgumentException(m2L('علّم على إقرار حق النشر أولًا. لم يتغير شيء.', 'Tick the rights statement first. Nothing was changed.'));
        $ids = array_values(array_unique(array_filter(is_array($_POST['article'] ?? null) ? $_POST['article'] : [], 'is_string')));
        return siteSearchConfirmArticles($db, $doc, $ids, $on, field('reference'));
    }
    $doc['crawlers'] = ['GPTBot' => field('gptbot') !== '', 'Google-Extended' => field('google_extended') !== ''];
    $doc['fiqh'] = ['on' => field('fiqh') !== '', 'reference' => field('fiqh_reference')];
    return $doc;
}

function siteSearchBadge(string $state): string
{
    [$tone, $ar, $en] = ['listed' => ['published', 'مسموح بها', 'Allowed'], 'excluded' => ['warn', 'مستبعدة', 'Kept out'], 'private' => ['', 'لا تُفتح للزوار', 'Not open to visitors']][$state];
    return '<span class="badge ' . $tone . '">' . e(m2L($ar, $en)) . '</span>';
}

function siteSearchView(PDO $db, array $record, string $page): void
{
    if ($page !== '' && siteSearchable($page)) { siteSearchPageView($db, $record, $page); return; }
    $doc = $record['draft'];
    $live = siteLive($db);
    $now = siteProjection($db);
    ?>
    <section class="panel"><h2><?= e(m2L('صفحات الموقع في البحث', 'The website’s pages in search')) ?></h2>
      <p class="muted"><?= e(m2L('هذه حالة كل صفحة عند الزوار الآن. «مسموح بها» تعني أن محركات البحث تقدر تضيفها، ولا تعني أنها أضافتها. النشر وحقوق النص أقوى من اختيارك هنا: ما لم يُنشر لا يُفتح أصلًا. ولا أحد يضمن ترتيبًا في نتائج البحث.', 'How each page stands for visitors now. “Allowed” means search engines may list it, not that they have. Publication and rights come before your choice here: what is not published does not open at all. Nobody can promise a place in the results.')) ?></p>
      <div class="table-wrap site-table"><table><thead><tr><th><?= e(m2L('الصفحة', 'Page')) ?></th><th><?= e(m2L('الحالة', 'State')) ?></th><th><?= e(m2L('السبب', 'Why')) ?></th><th></th></tr></thead><tbody>
      <?php foreach (siteSearchRows($db, $now, $live['search']['body'] ?? siteSearchStart()) as $r): ?><tr><td><strong><bdi><?= e($r['name']) ?></bdi></strong><br><bdi dir="ltr" class="muted"><?= e(implode(' · ', $r['paths'])) ?></bdi></td><td><?= siteSearchBadge($r['state']) ?><?php if (m4PreviewCanonical($doc['pages'][$r['id']] ?? []) !== m4PreviewCanonical($live['search']['body']['pages'][$r['id']] ?? [])): ?> <span class="badge warn"><?= e(m2L('في المسودة تعديل', 'Changed in the draft')) ?></span><?php endif; ?></td>
        <td><?= e($r['why']) ?><?php if ($r['at'] !== null): ?><br><small class="muted"><?= e(m2L('آخر تغيير: ', 'Last change: ') . publicationWhen($r['at'])) ?></small><?php endif; ?></td><td><a class="button quiet" href="<?= e(siteLink(['record' => 'search', 'page' => $r['id']])) ?>"><?= e(m2L('عدّل ظهورها', 'Edit')) ?></a></td></tr><?php endforeach; ?>
      <tr><td><strong><?= e(m2L('سياسة الخصوصية', 'Privacy policy')) ?></strong><br><bdi dir="ltr" class="muted">/privacy/</bdi></td><td><?= siteSearchBadge('listed') ?></td><td><?= e(m2L('صفحة واحدة باللغتين، فلا تدخل خريطة الموقع. يصل إليها البحث من روابط الصفحات.', 'One page for both languages, so it is not in the sitemap. Search reaches it through the pages’ links.')) ?></td><td></td></tr>
      <?php foreach (SITE_NOT_ON_WEB as [$name, $why]): ?><tr><td><?= e(m2L(...$name)) ?></td><td><?= siteSearchBadge('private') ?></td><td><?= e(m2L(...$why)) ?></td><td></td></tr><?php endforeach; ?></tbody></table></div></section>
    <?php siteSearchArticlesView($db, $record); ?>
    <section class="panel"><h2><?= e(m2L('الفقه المقارن وروبوتات التدريب', 'Comparative fiqh and training crawlers')) ?></h2>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => 'search'])) ?>"><?php siteHiddenFields($record, 'site_search_save'); ?>
        <label class="check"><input type="checkbox" name="fiqh" value="1" <?= $doc['fiqh']['on'] ? 'checked' : '' ?>> <?= e(m2L('أدخل صفحات الفقه المنشورة في خريطة الموقع', 'Put the published fiqh pages in the sitemap')) ?></label>
        <p class="muted"><?= e(m2L('لها صفحاتها الكاملة من قبل على /admin/fiqh/، فلا نكررها على عنوان آخر. بدون هذا الاختيار تُطلب من محركات البحث ألا تفهرسها.', 'They already have full pages at /admin/fiqh/, so they are not repeated at another address. Without this choice, search engines are asked not to index them.')) ?> <?= e(siteShared($db)->fiqh() ? m2L('صفحات الفقه مفتوحة الآن.', 'The fiqh pages are open now.') : m2L('صفحات الفقه مغلقة الآن، فلن يظهر شيء قبل فتحها.', 'The fiqh pages are closed now, so nothing appears until they are opened.')) ?></p>
        <label><?= e(m2L('مرجع حق النشر على الويب (لا يظهر للزوار)', 'Reference for the web rights (visitors do not see it)')) ?> <input name="fiqh_reference" value="<?= e($doc['fiqh']['reference']) ?>" maxlength="200"></label>
        <?php foreach (['gptbot' => ['GPTBot', 'OpenAI'], 'google_extended' => ['Google-Extended', 'Google']] as $name => [$agent, $who]): ?><label class="check"><input type="checkbox" name="<?= $name ?>" value="1" <?= $doc['crawlers'][$agent] ? 'checked' : '' ?>> <?= e(m2L("اسمح لـ {$who} بالتدريب على نصوص الموقع", "Let {$who} train on the website’s texts")) ?> <bdi dir="ltr" class="muted">(<?= $agent ?>)</bdi></label><?php endforeach; ?>
        <p class="muted"><?= e(m2L('منع التدريب لا يمنع ظهور الموقع في البحث العادي. وهو طلب مكتوب في robots.txt تحترمه الشركات المعروفة، وليس قفلًا.', 'Refusing training does not keep the website out of ordinary search. It is a request in robots.txt that the known companies respect, not a lock.')) ?></p>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php $map = siteSearchMap($db, $now); $at = is_file(siteFolder() . '/live.json') ? (int) filemtime(siteFolder() . '/live.json') : null; ?>
    <section class="panel"><h2><?= e(m2L('خريطة الموقع الآن', 'The sitemap now')) ?></h2>
      <p><?= e(m2L('عناوينها: ', 'Addresses: ') . count($map['urls'])) ?><?php if ($map['others'] !== []): ?> · <?= e(m2L('ومعها خريطة الفقه', 'and the fiqh sitemap')) ?><?php endif; ?> · <?= e($at === null ? m2L('لم يُنشر شيء بعد', 'nothing is published yet') : m2L('آخر نشر تُبنى منه: ', 'Built from the publication of ') . publicationWhen($at)) ?></p>
      <p class="muted"><?= e(m2L('لا تُحفظ في ملف. تُكتب من جديد عند كل طلب من آخر نشر، فلا تبقى فيها صفحة سُحبت.', 'It is not kept in a file. It is written at each request from the last publication, so a withdrawn page never stays in it.')) ?></p>
      <details><summary><?= e(m2L('العناوين', 'The addresses')) ?></summary><ul class="site-urls" dir="ltr"><?php foreach ($map['urls'] as $u): ?><li><?= e(substr($u, strlen(Seo::ORIGIN))) ?></li><?php endforeach; ?></ul></details>
      <details><summary>robots.txt</summary><pre dir="ltr"><?= e($map['robots']) ?></pre></details></section>
    <?php
}

function siteSearchArticlesView(PDO $db, array $record): void
{
    $a = $record['draft']['articles'];
    ['rows' => $rows, 'gone' => $gone] = siteSearchArticleStates($db, $a['entries']);
    $count = array_count_values(array_column($rows, 'state')) + ['new' => 0, 'changed' => 0, 'confirmed' => 0];
    $first = $a['entries'] === ['ar' => [], 'en' => []];
    ?><section class="panel" id="site-articles"><h2><?= e(m2L('المقالات في الموقع', 'Articles on the website')) ?></h2>
      <p class="muted"><?= e(m2L('لكل مقال مؤكد صفحة على /ar/articles/ و/en/articles/. التأكيد لنص المقال كما هو الآن: لو تغيّر النص بعدها، تختفي صفحته من الموقع حتى تؤكده من جديد. ولو سُحب المقال من التطبيق تختفي صفحته معه.', 'Each confirmed article has a page under /ar/articles/ and /en/articles/. The confirmation is for the words as they are now: if the text changes, its page leaves the website until you confirm it again. An article withdrawn from the app leaves with it.')) ?></p>
      <?php if ($rows === []): ?><p><?= e(m2L('لا توجد مقالات منشورة بمراجعها يمكن أن تكون لها صفحة.', 'There are no published articles with references that could have a page.')) ?></p><?php else: ?>
      <p><?= e(m2L("مؤكد: {$count['confirmed']} · تغيّر نصه: {$count['changed']} · غير مؤكد: {$count['new']}", "Confirmed: {$count['confirmed']} · text changed: {$count['changed']} · not confirmed: {$count['new']}")) ?><?= $gone === 0 ? '' : e(m2L(" · لم يعد منشورًا: {$gone}", " · no longer published: {$gone}")) ?></p>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => 'search'])) ?>#site-articles"><?php siteHiddenFields($record, 'site_search_articles'); ?>
        <label class="check"><input type="checkbox" name="on" value="1" <?= $a['on'] ? 'checked' : '' ?>> <?= e(m2L('افتح صفحات المقالات المختارة وأدخلها البحث', 'Open pages for the chosen articles, and let search list them')) ?></label>
        <details<?= $count['changed'] > 0 ? ' open' : '' ?>><summary><?= e(m2L('اختر المقالات', 'Choose the articles')) ?> (<?= count($rows) ?>)</summary><div class="site-choices"><?php foreach ($rows as $id => $r): ?>
          <label class="check"><input type="checkbox" name="article[]" value="<?= e((string) $id) ?>" <?= $first || $r['state'] !== 'new' ? 'checked' : '' ?>> <bdi><?= e(m2L($r['title']['ar'] ?? $r['title']['en'], $r['title']['en'] ?? $r['title']['ar'])) ?></bdi> <span class="badge <?= $r['state'] === 'changed' ? 'warn' : ($r['state'] === 'confirmed' ? 'published' : '') ?>"><?= e(['new' => m2L('غير مؤكد', 'Not confirmed'), 'changed' => m2L('تغيّر نصه', 'Text changed'), 'confirmed' => m2L('مؤكد', 'Confirmed')][$r['state']]) ?></span><?php if (count($r['sha']) === 1): ?> <small class="muted"><?= e(isset($r['sha']['ar']) ? m2L('بالعربية فقط', 'Arabic only') : m2L('بالإنجليزية فقط', 'English only')) ?></small><?php endif; ?></label><?php endforeach; ?></div></details>
        <label><?= e(m2L('مرجع حق النشر على الويب: من أكده ومتى (لا يظهر للزوار)', 'Reference for the web rights: who confirmed them and when (visitors do not see it)')) ?> <input name="reference" value="<?= e($a['reference']) ?>" maxlength="200"></label>
        <label class="check"><input type="checkbox" name="rights_ok" value="1"> <?= e(m2L('أقر أن لنا حق نشر هذه النصوص على الويب، وأنها رُوجعت بلغاتها', 'I confirm we have the right to publish these texts on the web, and that they were reviewed in their languages')) ?></label>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form><?php endif; ?></section><?php
}

/** A result as a search engine may draw it. */
function siteResult(array $card, string $locale, string $title): void
{
    ?><div class="site-result" dir="<?= $locale === 'ar' ? 'rtl' : 'ltr' ?>" lang="<?= $locale ?>"><small dir="ltr"><?= e(str_replace('https://', '', $card['canonical'])) ?></small><strong><?= e(mb_strimwidth($title, 0, 64, '…')) ?></strong><p><?= e(mb_strimwidth($card['description'], 0, 160, '…')) ?></p></div><?php
}

function siteSearchPageView(PDO $db, array $record, string $id): void
{
    $doc = $record['draft'];
    try { $page = siteRecord($db, $id); } catch (InvalidArgumentException $x) { ?><p class="alert warn"><?= e($x->getMessage()) ?></p><?php return; }
    $r = $doc['pages'][$id] ?? ['hide' => false, 'reason' => '', 'title' => ['ar' => '', 'en' => ''], 'description' => ['ar' => '', 'en' => '']];
    if (field('action') === 'site_search_page') $r = ['hide' => field('hide') !== '', 'reason' => field('reason'), 'title' => sitePair('title'), 'description' => sitePair('description')];
    $projection = siteProjection($db, ['search' => $doc]);
    $shown = $projection['pages'][$id] ?? null;
    ?><section class="panel"><p><a href="<?= e(siteLink(['record' => 'search'])) ?>"><?= e(m2L('كل الصفحات', 'All pages')) ?></a></p><h2><bdi><?= e(siteSearchName($db, $id)) ?></bdi></h2>
      <form method="post" class="site-edit" action="<?= e(siteLink(['record' => 'search', 'page' => $id])) ?>"><?php siteHiddenFields($record, 'site_search_page'); ?><input type="hidden" name="page" value="<?= e($id) ?>">
        <div class="pub-form"><?php sitePairFields('title', m2L('عنوان البحث', 'Search title'), $r['title'], SITE_SEARCH_TITLE, false, m2L('فارغ: عنوان الصفحة نفسه. يظهر أيضًا عند إرسال الرابط.', 'Empty: the page’s own title. It shows when the link is sent too.')); sitePairFields('description', m2L('وصف البحث', 'Search description'), $r['description'], SITE_SEARCH_TEXT, true, m2L('فارغ: وصف الصفحة نفسه.', 'Empty: the page’s own description.')); ?></div>
        <label class="check"><input type="checkbox" name="hide" value="1" <?= $r['hide'] ? 'checked' : '' ?>> <?= e(m2L('استبعدها من البحث', 'Keep it out of search')) ?></label>
        <label><?= e(m2L('سبب الاستبعاد (لا يظهر للزوار)', 'Why (visitors do not see it)')) ?> <input name="reason" value="<?= e($r['reason']) ?>" maxlength="200"></label>
        <p class="muted"><?= e(m2L('المستبعدة تبقى مفتوحة لمن يعرف عنوانها، وتخرج من خريطة الموقع. ما ظهر منها في نتائج البحث قبل ذلك يختفي عندما يزورها المحرك من جديد، وقد يأخذ ذلك أيامًا. لإغلاق الصفحة تمامًا اسحبها من شاشتها.', 'A page kept out stays open to whoever has its address, and leaves the sitemap. What results already show of it goes away when the engine visits again, which can take days. To close the page altogether, withdraw it from its own screen.')) ?></p>
        <button class="primary"><?= e(m2L('احفظ المسودة', 'Save the draft')) ?></button></form></section>
    <?php if ($shown === null): ?><section class="panel"><p><?= e(m2L('الصفحة غير منشورة، فلا شيء منها في البحث. تظهر المعاينة هنا بعد نشرها.', 'The page is not published, so nothing of it is in search. Its preview appears here once it is.')) ?></p></section><?php return; endif;
    $cards = [];
    foreach ($shown['locales'] as $l) $cards[$l] = siteSearchCard($db, $projection, Site::path($shown['slug'], $l));
    $cards = array_filter($cards);
    ?><section class="panel"><h2><?= e(m2L('كما قد تظهر في البحث', 'As it may appear in search')) ?></h2><p class="muted"><?= e(m2L('من المسودة المحفوظة. رسم تقريبي بعنوان الصفحة ووصفها. محرك البحث قد يختار كلامًا آخر من الصفحة.', 'From the saved draft. An approximate drawing with the page’s title and description. The search engine may choose other words of the page.')) ?></p>
      <?php foreach ($cards as $l => $c): siteResult($c, $l, $c['title']); foreach (siteSearchAdvice($c, $c['title']) as $say): ?><p class="muted"><?= e(($l === 'ar' ? m2L('العربية: ', 'Arabic: ') : m2L('الإنجليزية: ', 'English: ')) . $say) ?></p><?php endforeach; endforeach; ?>
      <?php siteShareCards($projection, $id); ?></section>
    <section class="panel"><h2><?= e(m2L('ما تقوله الصفحة لمحركات البحث', 'What the page tells search engines')) ?></h2>
      <?php foreach ($cards as $l => $c): ?><details<?= $l === array_key_first($cards) ? ' open' : '' ?>><summary><?= e($l === 'ar' ? m2L('العربية', 'Arabic') : m2L('الإنجليزية', 'English')) ?></summary><div class="table-wrap site-table"><table><thead><tr><th><?= e(m2L('المعلومة', 'Fact')) ?></th><th><?= e(m2L('القيمة', 'Value')) ?></th><th><?= e(m2L('مصدرها', 'Where it comes from')) ?></th></tr></thead><tbody>
        <?php foreach ([['canonical', $c['canonical'], m2L('عنوان الصفحة الوحيد', 'the page’s one address')], ['robots', $c['robots'], m2L('حالتها في هذه الشاشة', 'its state on this screen')], ...array_map(static fn (string $k, string $v): array => ["hreflang $k", $v, m2L('لغات الصفحة المنشورة', 'the page’s published languages')], array_keys($c['alternates']), $c['alternates']), ...siteSearchFacts($c['graph'], $id)] as [$what, $value, $source]): ?><tr><td><bdi dir="ltr"><?= e($what) ?></bdi></td><td><bdi><?= e(mb_strimwidth($value, 0, 160, '…')) ?></bdi></td><td><?= e($source) ?></td></tr><?php endforeach; ?></tbody></table></div></details><?php endforeach; ?>
      <?php $pictures = sitePictures(['blocks' => array_values(array_filter($page['kind'] === 'page' ? siteLive($db)[$id]['body']['blocks'] ?? [] : [], static fn (array $b): bool => !$b['hidden']))]); ?>
      <h3><?= e(m2L('الصور ووصفها', 'Pictures and their descriptions')) ?></h3><?php if ($pictures === []): ?><p class="muted"><?= e(m2L('لا توجد صور في الصفحة.', 'The page has no pictures.')) ?></p><?php else: ?><ul class="pub-list"><?php foreach ($pictures as [$image, $alt]): ?><li><img src="<?= e($image['path']) ?>" alt="" width="64" loading="lazy"><p><?= e(implode('', $alt) === '' ? m2L('بلا وصف: يتجاهلها قارئ الشاشة كأنها زينة.', 'No description: a screen reader passes over it as decoration.') : m2L($alt['ar'] ?: $alt['en'], $alt['en'] ?: $alt['ar'])) ?></p></li><?php endforeach; ?></ul><?php endif; ?></section><?php
}

/** What a publication of the record changes: the addresses in the sitemap, the pages' lines, and robots.txt. */
function siteSearchReview(PDO $db, array $p): void
{
    [$was, $will] = [siteSearchMap($db, $p['now']), siteSearchMap($db, $p['projection'])];
    $short = static fn (array $urls): array => array_map(static fn (string $u): string => substr($u, strlen(Seo::ORIGIN)), array_values($urls));
    foreach ([[m2L('تدخل خريطة الموقع', 'Enter the sitemap'), $short(array_diff($will['urls'], $was['urls'])), true], [m2L('تخرج من خريطة الموقع', 'Leave the sitemap'), $short(array_diff($was['urls'], $will['urls'])), false]] as [$name, $urls]): ?>
      <h3><?= e($name) ?> (<?= count($urls) ?>)</h3><?php if ($urls === []): ?><p class="muted"><?= e(m2L('لا شيء.', 'Nothing.')) ?></p><?php else: ?><ul class="site-urls" dir="ltr"><?php foreach (array_slice($urls, 0, 40) as $u): ?><li><?= e($u) ?></li><?php endforeach; ?><?php if (count($urls) > 40): ?><li>… +<?= count($urls) - 40 ?></li><?php endif; ?></ul><?php endif; endforeach; ?>
    <p><?= e(m2L('عدد العناوين بعد النشر: ', 'Addresses after publishing: ') . count($will['urls'])) ?></p>
    <?php if ($p['after'] !== null && $p['after']['articles']['on']): ['rows' => $rows] = siteSearchArticleStates($db, $p['after']['articles']['entries']); $stale = array_filter($rows, static fn (array $r): bool => $r['state'] === 'changed'); if ($stale !== []): ?><p class="alert warn"><?= e(m2L('مقالات تغيّر نصها بعد التأكيد فلن تظهر: ', 'Articles whose text changed after the confirmation, so they will not appear: ') . implode('، ', array_map(siteTitle(...), array_slice(array_column($stale, 'title'), 0, 10)))) ?></p><?php endif; endif; ?>
    <?php foreach (array_keys($p['after']['pages'] ?? []) as $id): $page = $p['projection']['pages'][$id] ?? null; if ($page === null) continue; ?><h3><bdi><?= e(siteSearchName($db, (string) $id)) ?></bdi></h3><?php foreach ($page['locales'] as $l) { $c = siteSearchCard($db, $p['projection'], Site::path($page['slug'], $l)); if ($c === null) continue; if (str_starts_with($c['robots'], 'noindex')) { ?><p><?= siteSearchBadge('excluded') ?> <bdi dir="ltr"><?= e(Site::path($page['slug'], $l)) ?></bdi></p><?php } else siteResult($c, $l, $c['title']); } endforeach; ?>
    <?php if ($was['robots'] !== $will['robots']): ?><h3>robots.txt</h3><pre dir="ltr"><?= e($will['robots']) ?></pre><?php endif;
}
