<?php
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}
/* M6-07: where a sender follows a report or a privacy request with its number and secret code. The page itself holds nothing about anyone. */
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; font-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
header('Strict-Transport-Security: max-age=31536000');
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
$supportEn = ($_GET['lang'] ?? '') === 'en';
$supportT = static fn (string $ar, string $en): string => htmlspecialchars($supportEn ? $en : $ar, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$supportV = static fn (string $path): string => (string) (int) @filemtime(__DIR__ . '/' . $path);
?><!doctype html>
<html lang="<?= $supportEn ? 'en' : 'ar' ?>" dir="<?= $supportEn ? 'ltr' : 'rtl' ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= $supportT('متابعة بلاغ أو طلب | مدار الهدى', 'Follow a report or request | Madar Al-Huda') ?></title>
  <meta name="theme-color" content="#161123">
  <link rel="stylesheet" href="/madar-web/brand.css?v=<?= $supportV('../madar-web/brand.css') ?>">
  <link rel="stylesheet" href="/admin/privacy.css?v=<?= $supportV('privacy.css') ?>">
  <script src="/admin/support.js?v=<?= $supportV('support.js') ?>" defer></script>
</head>
<body>
<header class="mast"><div><strong><?= $supportT('مدار الهدى', 'Madar Al-Huda') ?></strong><nav><a href="/admin/?support=1<?= $supportEn ? '' : '&amp;lang=en' ?>" lang="<?= $supportEn ? 'ar' : 'en' ?>" id="other-language"><?= $supportEn ? 'العربية' : 'English' ?></a> <a href="/privacy/"><?= $supportT('سياسة الخصوصية', 'Privacy policy') ?></a></nav></div></header>
<main>
<section>
  <h1><?= $supportT('تابع بلاغك أو طلبك', 'Follow your report or request') ?></h1>
  <p><?= $supportT('اكتب رقم المتابعة والرمز السري اللذين ظهرا لك بعد الإرسال. لا تحتاج إلى حساب.', 'Enter the follow-up number and the secret code you were shown after sending. No account is needed.') ?></p>
  <form id="follow">
    <label for="follow-ref"><?= $supportT('رقم المتابعة', 'Follow-up number') ?></label>
    <input id="follow-ref" dir="ltr" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="MD-XXXX-XXXX">
    <label for="follow-code"><?= $supportT('الرمز السري', 'Secret code') ?></label>
    <input id="follow-code" dir="ltr" required maxlength="30" autocomplete="off" autocapitalize="characters" spellcheck="false">
    <button type="submit"><?= $supportT('اعرض الحالة', 'Show the state') ?></button>
  </form>
  <p id="follow-status" role="status" aria-live="polite"></p>
  <noscript><?= $supportT('فعّل JavaScript لعرض حالة طلبك.', 'Enable JavaScript to see the state of your request.') ?></noscript>
  <p class="date"><?= $supportT('إن ضاع الرمز فلا يمكن استعادته، لأننا لا نحتفظ به. أرسل بلاغًا جديدًا.', 'A lost code cannot be recovered, because we do not keep it. Send a new report.') ?></p>
</section>
<section id="ticket" hidden tabindex="-1">
  <h2><bdi dir="ltr" id="ticket-ref"></bdi></h2>
  <p><strong id="ticket-state"></strong></p>
  <ol id="ticket-lines"></ol>
  <form id="ticket-verify" hidden>
    <label for="verify-code"><?= $supportT('أرسلنا رمزًا إلى بريد الحساب. اكتبه هنا لتأكيد أنه لك', 'We sent a code to the account’s e-mail. Enter it here to confirm that it is yours') ?></label>
    <input id="verify-code" dir="ltr" required maxlength="20" autocomplete="one-time-code">
    <button type="submit"><?= $supportT('أكّد', 'Confirm') ?></button>
  </form>
  <form id="ticket-answer" hidden>
    <label for="answer-text"><?= $supportT('إجابتك (لا تكتب كلمات مرور)', 'Your answer (never include passwords)') ?></label>
    <textarea id="answer-text" rows="4" maxlength="1500" required></textarea>
    <button type="submit"><?= $supportT('أرسل الإجابة', 'Send the answer') ?></button>
  </form>
</section>
</main>
<footer><?= $supportT('مدار الهدى', 'Madar Al-Huda') ?></footer>
</body>
</html>
<?php
exit;
