<?php
if (!defined('MADAR_ADMIN')) { http_response_code(404); exit; }
minbarSchema($db);
$mbCan = static fn(string $what): bool => allowedAction($user,'minbar_'.$what,'minbar');
$mbEnabled = $db->query('SELECT code,enabled FROM minbar_sources')->fetchAll(PDO::FETCH_KEY_PAIR);
$mbRow = ctype_digit($edit) ? minbarFind($db,(int)$edit) : [];
$mbFailed = isset($error) && $error && ($_POST['action']??'')==='minbar_save';
$mbValue = static function(string $key) use ($mbFailed,$mbRow): string {
    $value=$mbFailed ? ($_POST[$key]??'') : ($mbRow[$key]??'');
    return is_string($value)?$value:'';
};
$mbStale = $mbFailed && (string)($mbRow['revision']??0)!==($_POST['version']??'');
$mbIdentity = static function () use ($mbRow,$mbStale): void { ?>
  <input type="hidden" name="id" value="<?= (int)($mbRow['id']??0) ?>">
  <input type="hidden" name="version" value="<?= $mbStale ? -1 : (int)($mbRow['revision']??0) ?>">
<?php };
?>
<section class="panel" dir="rtl">
  <?php foreach ([''=>'الخطب','sources'=>'المصادر','import'=>'الاستيراد'] as $key=>$label): ?>
    <a class="button <?= ($key===$edit || (!$key && ($mbRow || $edit==='new'))) ? '' : 'quiet' ?>" href="<?= e(route('minbar','',$key)) ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
  <p>الاعتماد داخلي. النشر خطوة مستقلة للمالك. تعديل المنشور أو أرشفته يسحبه من التطبيق.</p>
</section>
<?php if ($edit==='sources'): ?>
<section class="panel">
  <h2>مصادر منبر الجمعة</h2>
  <p>إيقاف المصدر يمنع إضافة الخطب وتعديلها واعتمادها، ويحتفظ بالسجلات القديمة.</p>
  <?php foreach (MINBAR_SOURCES as $code=>[$name,$site]): ?>
    <div class="entry">
      <a href="<?= e($site) ?>" target="_blank" rel="noopener noreferrer"><?= e($name) ?></a>
      <span><?= $mbEnabled[$code]?'نشط':'متوقف' ?></span>
      <?php if ($mbCan('source')): ?>
      <form method="post"><?php controls('minbar_source'); ?>
        <input type="hidden" name="source" value="<?= e($code) ?>">
        <input type="hidden" name="enabled" value="<?= $mbEnabled[$code]?0:1 ?>">
        <button class="quiet"><?= $mbEnabled[$code]?'إيقاف':'تفعيل' ?></button>
      </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
<?php elseif ($edit==='import'): ?>
<section class="panel">
  <h2>المتابعة التلقائية</h2>
  <p>تُحفظ الخطب الجديدة كمسودات. التحديثات تحتاج مراجعة ولا تستبدل النص المحفوظ.</p>
  <?php
  $mbLabels=['added'=>'مسودة جديدة','same'=>'لم تتغير','changed'=>'تغيّر النص الأصلي','disabled'=>'متوقف','conflict'=>'تعارض مع سجل موجود','archive'=>'تعذّر الوصول للأرشيف','format'=>'راجع تنسيق النص أو التاريخ','download'=>'تعذّر تحميل الخطبة'];
  $mbReports=$db->query('SELECT source,checked_at,report FROM minbar_sync')->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
  foreach (['eg','ae'] as $code):
    $last=$mbReports[$code]??null; ?>
    <div class="entry"><strong><?= e(MINBAR_SOURCES[$code][0]) ?></strong>
    <span><?= !$mbEnabled[$code]?'متوقف':(!$last?'لم يُسجّل فحص بعد':e(gmdate('Y-m-d H:i',$last['checked_at']).' UTC · '.implode('، ',array_map(static fn($key)=>$mbLabels[$key],json_decode($last['report'],true))))) ?></span></div>
  <?php endforeach; ?>
  <?php foreach ($db->query('SELECT s.id,s.title FROM minbar_sermons s JOIN minbar_origin o ON o.sermon_id=s.id WHERE o.pending IS NOT NULL') as $r): ?>
    <a class="entry" href="<?= e(route('minbar','',(string)$r['id'])) ?>">مراجعة تغيير · <?= e($r['title']) ?></a>
  <?php endforeach; ?>
</section>
<section class="panel">
  <h2>استيراد مسودة واحدة</h2>
  <?php if ($mbCan('import')): ?>
    <p>الصق بيانات JSON. استخدم eg لمصر، ae للإمارات، makkah للمسجد الحرام، madinah للمسجد النبوي.</p>
    <details><summary>قالب البيانات</summary><pre dir="ltr"><?= e(json_encode(array_fill_keys(['source','friday','title','preacher','url','transcript_url','first_part','second_part'],''), JSON_PRETTY_PRINT)) ?></pre></details>
    <form method="post" enctype="multipart/form-data"><?php controls('minbar_import'); ?>
      <label>ملف JSON حتى ١ ميجابايت<input type="file" name="minbar_file" accept=".json,application/json"></label>
      <label>أو الصق بيانات الخطبة<textarea name="record" rows="12" dir="ltr"><?= e(is_string($_POST['record']??null)?$_POST['record']:'') ?></textarea></label>
      <button>استيراد كمسودة</button>
    </form>
  <?php endif; ?>
  <h3>آخر عمليات الاستيراد الناجحة</h3>
  <?php $imports=$db->query("SELECT h.at,s.title,s.id FROM minbar_history h JOIN minbar_sermons s ON s.id=h.sermon_id WHERE h.action='minbar_import' ORDER BY h.at DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
  if (!$imports): ?><p>لا توجد عمليات استيراد بعد.</p><?php endif; ?>
  <?php foreach ($imports as $r): ?><a class="entry" href="<?= e(route('minbar','',(string)$r['id'])) ?>"><?= e($r['title']) ?> · <?= e(date('Y-m-d H:i',$r['at'])) ?></a><?php endforeach; ?>
</section>
<?php else: ?>
<div class="editor-grid">
<section class="panel">
  <h2>خطب الجمعة</h2>
  <?php if ($mbCan('save')): ?><a class="button" href="<?= e(route('minbar','','new')) ?>">إضافة خطبة</a><?php endif; ?>
  <?php $mbList=$db->query('SELECT id,title,friday,source,state FROM minbar_sermons ORDER BY friday DESC,id DESC')->fetchAll(PDO::FETCH_ASSOC);
  if (!$mbList): ?><p>لم تُضف خطب بعد.</p><?php endif; ?>
  <?php foreach ($mbList as $r): ?>
    <a class="entry" href="<?= e(route('minbar','',(string)$r['id'])) ?>">
      <strong><?= e($r['title']) ?></strong>
      <span><?= e(MINBAR_SOURCES[$r['source']][0]) ?> · <?= e($r['friday']) ?> · <?= e(MINBAR_STATES[$r['state']]) ?></span>
    </a>
  <?php endforeach; ?>
</section>
<section class="panel">
<?php if ($edit==='new' || $mbRow || $mbFailed): ?>
  <h2><?= $mbRow ? e(MINBAR_STATES[$mbRow['state']]).' · نسخة '.(int)$mbRow['revision'] : 'خطبة جديدة' ?></h2>
  <form method="post"><?php controls('minbar_save'); $mbIdentity(); ?>
    <?php if ($mbRow):
      $origin=$db->prepare('SELECT pending FROM minbar_origin WHERE sermon_id=?');
      $origin->execute([$mbRow['id']]);
      if ($pendingJson=$origin->fetchColumn()):
        $pendingText=json_decode($pendingJson,true,8,JSON_THROW_ON_ERROR); ?>
        <details open><summary>تغيّر النص في المصدر · <?= e($pendingText['title']) ?></summary>
          <?php foreach (['first_part'=>'الأولى','second_part'=>'الثانية'] as $part=>$partName): ?>
            <label>النسخة الواردة · <?= e($partName) ?><textarea readonly rows="5" dir="rtl"><?= e($pendingText[$part]) ?></textarea></label>
          <?php endforeach; ?>
          <label><input type="checkbox" name="review_change" value="<?= e(hash('sha256',$pendingJson)) ?>"> راجعت التغيير واخترت النص في حقول التحرير أدناه</label>
        </details>
    <?php endif; endif; ?>
    <label>المصدر<select name="source" required><option value="">اختر المصدر</option>
      <?php foreach (MINBAR_SOURCES as $code=>[$name]): ?>
        <option value="<?= e($code) ?>" <?= $code===$mbValue('source')?'selected':'' ?> <?= $mbEnabled[$code]?'':'disabled' ?>><?= e($name) ?></option>
      <?php endforeach; ?>
    </select></label>
    <label>تاريخ الجمعة<input type="date" name="friday" required value="<?= e($mbValue('friday')) ?>"></label>
    <label>عنوان الخطبة<input name="title" required maxlength="240" value="<?= e($mbValue('title')) ?>"></label>
    <label>الخطيب (اختياري)<input name="preacher" maxlength="240" value="<?= e($mbValue('preacher')) ?>"></label>
    <label>رابط الخطبة الرسمي<input type="url" name="url" dir="ltr" required value="<?= e($mbValue('url')) ?>"></label>
    <label>رابط النص المساند إن وجد<input type="url" name="transcript_url" dir="ltr" value="<?= e($mbValue('transcript_url')) ?>"></label>
    <p>لخطبة متاحة بالفيديو فقط، اترك الجزأين فارغين.</p>
    <?php foreach (['first_part'=>'الخطبة الأولى','second_part'=>'الخطبة الثانية'] as $key=>$label): ?>
      <label><?= e($label) ?><textarea rows="9" dir="rtl" name="<?= e($key) ?>"><?= e($mbValue($key)) ?></textarea></label>
    <?php endforeach; ?>
    <?php if ($mbStale): ?>
    <p>احتفظ بنسخة من تعديلاتك ثم افتح آخر نسخة من القائمة وقارن التغييرات.</p>
    <?php elseif ($mbCan('save') && (!$mbRow || $mbEnabled[$mbRow['source']])): ?>
    <button><?= $mbRow && $mbRow['state']!=='draft'?'إعادة إلى المسودات وحفظ التعديل':'حفظ المسودة' ?></button>
    <?php endif; ?>
  </form>
  <?php if ($mbRow && !$mbFailed): ?>
  <h3>النسخة المحفوظة</h3>
  <a target="_blank" rel="noopener noreferrer" href="<?= e($mbRow['url']) ?>">فتح الأصل</a>
  <?php if ($mbRow['transcript_url']): ?><a target="_blank" rel="noopener noreferrer" href="<?= e($mbRow['transcript_url']) ?>">فتح النص المساند</a><?php endif; ?>
  <?php if ($mbRow['state']==='draft' && $mbEnabled[$mbRow['source']] && $mbCan('approve')): ?>
    <form method="post"><?php controls('minbar_approve'); $mbIdentity(); ?>
      <label><input type="checkbox" name="checked" value="yes" required> تحققت من مطابقة النسخة المحفوظة للمصدر ومن حقوق الاستخدام.</label>
      <button><?= $mbRow['first_part']!==''?'اعتماد النسخة المحفوظة':'اعتماد الرابط فقط' ?></button>
    </form>
  <?php endif; ?>
  <?php if ($mbRow['state']==='approved'):
    $live=$db->prepare('SELECT released_at FROM minbar_releases WHERE sermon_id=? AND revision=?');
    $live->execute([$mbRow['id'],$mbRow['revision']]);
    if ($live->fetchColumn()): ?>
      <p><?= !$mbEnabled[$mbRow['source']] || $pendingJson ? 'متوقف مؤقتًا' : 'منشور في التطبيق' ?></p>
    <?php elseif ($mbCan('publish') && $mbEnabled[$mbRow['source']] && !$pendingJson): ?>
      <form method="post"><?php controls('minbar_publish'); $mbIdentity(); ?>
        <label><input type="checkbox" name="rights" value="yes" required> اكتملت المراجعة وأملك حق إتاحة هذه النسخة للمستخدمين.</label>
        <button>نشر في التطبيق</button>
      </form>
    <?php endif; endif; ?>
  <?php if ($mbRow['state']!=='archived' && $mbCan('archive')): ?>
    <form method="post"><?php controls('minbar_archive'); $mbIdentity(); ?><button class="quiet">أرشفة الخطبة</button></form>
  <?php endif; ?>
  <?php endif; ?>
<?php else: ?><p>اختر خطبة لعرضها أو أضف خطبة جديدة.</p><?php endif; ?>
</section>
</div>
<?php endif; ?>
