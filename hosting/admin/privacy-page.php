<?php
declare(strict_types=1);

if (is_file(__DIR__ . '/site-engine.php')) require_once __DIR__ . '/site-engine.php';
else require_once __DIR__ . '/../public-web/src/bootstrap.php';

use Madar\PublicWeb\Legal;

/** The policy on [$day]: the approved version in force, or the built one. @param list<array> $versions */
function privacyInForce(array $versions, string $day): array
{
    return Legal::current($versions, $day) ?? require __DIR__ . '/privacy-text.php';
}

/** The whole page at /privacy/, in both languages, with the request form. The dashboard's preview draws it with the same function. */
function privacyPageHtml(array $versions, ?string $day = null): string
{
    $day ??= Legal::today();
    $now = privacyInForce($versions, $day);
    $next = Legal::next($versions, $day);
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $css = static fn (string $path): int => (int) @filemtime($path);
    $words = ['ar' => ['مدار الهدى', 'آخر تحديث: ', 'نسخة جديدة من هذه السياسة تسري من ', 'اقرأها الآن'], 'en' => ['Madar Al-Huda', 'Last updated: ', 'A new version of this policy takes effect on ', 'Read it now']];
    ob_start();
    ?><!doctype html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>سياسة الخصوصية | Madar Al-Huda Privacy Policy</title>
  <link rel="canonical" href="https://quran.abdulrahmanalsaeed.com/privacy/">
  <meta name="theme-color" content="#161123">
  <link rel="stylesheet" href="/madar-web/brand.css?v=<?= $css(__DIR__ . '/../madar-web/brand.css') ?>">
  <link rel="stylesheet" href="/admin/privacy.css?v=<?= $css(__DIR__ . '/privacy.css') ?>">
  <script src="/admin/privacy.js" defer></script>
</head>
<body>
<header class="mast"><div><strong>مدار الهدى · Madar Al-Huda</strong><nav><a href="#ar">العربية</a> <a href="#en" lang="en">English</a> <a href="#request">التواصل / Contact</a></nav></div></header>
<main>
<?php foreach ($words as $l => [$brand, $updated, $coming, $read]): ?><section id="<?= $l ?>" lang="<?= $l ?>" dir="<?= $l === 'ar' ? 'rtl' : 'ltr' ?>">
  <p class="eyebrow"><?= $brand ?></p>
  <h1><?= $e($now['title'][$l]) ?></h1>
  <p class="date"><?= $updated . Legal::date($now['effective'], $l) ?></p>
  <?php if ($next !== null): ?><details class="next"><summary><?= $coming . Legal::date($next['effective'], $l) ?>. <?= $read ?></summary><?= Legal::html($next['text'][$l]) ?></details><?php endif; ?>
  <?= Legal::html($now['text'][$l]) ?>

</section>
<?php endforeach; ?>
<section id="request" lang="ar" dir="rtl">
  <h2>طلبات الخصوصية وحذف الحساب / <bdi lang="en">Privacy &amp; account deletion</bdi></h2>
  <p>استخدم النموذج للتواصل مع إدارة مدار الهدى أو طلب حذف حسابك والبيانات المرتبطة به. إذا كان التطبيق لديك فالحذف أسرع من الإعدادات ← حذف الحساب والبيانات. أدخل بريدًا يمكننا التواصل معك عليه، واذكر بريد الحساب عند اختلافه. لا ترسل كلمات مرور أو رموز تحقق.</p>
  <p lang="en" dir="ltr">Use this form to contact the Madar Al-Huda developer or request deletion of your app account and associated data. If you have the app, Settings → Delete account and data is immediate. Provide a contact email and identify the account email if different. Never include passwords or verification codes.</p>
  <form id="privacy-request">
    <label for="request-kind">نوع الطلب / Request type</label>
    <select id="request-kind" required>
      <option value="account deletion">حذف الحساب والبيانات / Delete account and data</option>
      <option value="data deletion">حذف بيانات محددة / Delete specific data</option>
      <option value="privacy inquiry">استفسار أو تصحيح بيانات / Privacy inquiry or correction</option>
    </select>
    <label for="request-email">بريد التواصل / Contact email</label>
    <input id="request-email" type="email" dir="ltr" required maxlength="200" autocomplete="email">
    <label for="request-message">التفاصيل / Details</label>
    <textarea id="request-message" rows="5" maxlength="2800" required></textarea>
    <button type="submit" disabled>إرسال الطلب / Submit request</button>
    <p id="request-status" role="status" aria-live="polite"></p>
    <noscript>فعّل JavaScript لإرسال الطلب أو استخدم «أبلغ عن مشكلة أو اقترح» داخل التطبيق. Enable JavaScript or use the in-app feedback form.</noscript>
  </form>
</section>
</main>
<footer>مدار الهدى · Madar Al-Huda</footer>
</body>
</html>
    <?php
    return (string) ob_get_clean();
}
