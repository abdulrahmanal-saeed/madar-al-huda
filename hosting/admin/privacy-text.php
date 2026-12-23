<?php
declare(strict_types=1);

/* The privacy policy as it was approved before M6, word for word. It is what visitors read until the owner approves another version, and whenever that one cannot be read.
 * It is never edited here: a new version is made in the dashboard. The marks are described in Legal.php. */
return [
    'effective' => '2026-12-23',
    'title' => ['ar' => 'سياسة الخصوصية', 'en' => 'Privacy Policy'],
    'text' => [
        'ar' => 'توضح هذه السياسة كيفية التعامل مع البيانات عند استخدام تطبيق مدار الهدى (Madar Al-Huda)، ومعرّف نسخة المتجر `com.abdulrahmanalsaeed.madaralhuda`، وموقعه وخدماته المرتبطة. يدير التطبيق مطوّر مدار الهدى. التطبيق مجاني ولا يحتوي على إعلانات تجارية أو أدوات تتبع إعلاني مدمجة، ولا نبيع بياناتك الشخصية.

## ١. البيانات التي نستخدمها ولماذا

- **الحساب الاختياري:** تستطيع استخدام التطبيق دون حساب. إذا اخترت تسجيل الدخول عبر Google، تعالج Google وSupabase بيانات الهوية اللازمة للمصادقة، مثل معرّف الحساب والبريد الإلكتروني وبيانات الملف الشخصي التي يتيحها مزود تسجيل الدخول ورموز الجلسة. لا نطلب كلمة مرور Google. تُستخدم هذه البيانات لإدارة حسابك وجلسة الدخول.
- **حفظ التقدم في الحساب (اختياري):** بعد تسجيل الدخول يسألك التطبيق هل تريد حفظ تقدمك في حسابك، ولا يرفع شيئًا قبل موافقتك. إذا وافقت، نحفظ على Supabase: ما تسجله من صلوات وصيام وقضاء وسنن؛ ودروس الأكاديمية وإجاباتك وما كتبته فيها ونتائج الاختبارات والشهادات؛ وعلامات القرآن وملاحظاتها وآخر موضع والختمة والحفظ؛ وتقدمك في الأذكار والتسبيح والرحلات؛ ومفضلة الأحاديث والفقه والمقالات وما قرأته وما تحفظه؛ والاسم الذي تختاره. نستخدمها لغرض واحد: أن تجد تقدمك على أي جهاز تسجل الدخول منه. ولأن بعض هذه البيانات يدل على ممارستك الدينية فنحن نعاملها كبيانات حساسة: لا نحللها ولا نعرضها على أحد ولا نستخدمها لأي غرض آخر. أيام العذر لا تُرفع إلا إذا فعّلت مفتاحها وحدها، وإيقافه يحذفها من الحساب. لا يُرفع أبدًا الموقع والمدينة، ولا التذكيرات والمنبه، ولا التنزيلات، ولا إعدادات العرض.
- **الموقع:** عند السماح بموقع الجهاز، يُستخدم لحساب مواقيت الصلاة واتجاه القبلة محليًا. يحتفظ التطبيق بآخر موقع مقرب على الجهاز للعمل دون اتصال؛ لا يرسل إحداثيات هذا الموقع إلى خادم مدار الهدى لهذه الحسابات. يمكنك اختيار مدينة يدويًا أو إلغاء إذن الموقع من إعدادات النظام.
- **البيانات المحلية:** تُحفظ إعدادات اللغة والمظهر، وموضع القراءة، والمفضلة، وتفضيلات العبادة والتنبيهات والتقدم والملفات المنزلة على جهازك بحسب الميزة. ويبقى التقدم على جهازك وحده ما لم توافق على حفظه في حسابك كما سبق. تُحفظ سجلات الأخطاء محليًا، ويمكنك اختيار مشاركتها بنفسك؛ لا تُرسل تلقائيًا إلى خدمة تحليلات.
- **البلاغات والاقتراحات:** عند الإرسال، نستقبل نوع البلاغ ونصه ووسيلة التواصل التي تدخلها اختيارًا، ورقم بناء التطبيق، والصورة التي تختار إرفاقها (إن وجدت). تُحفظ البلاغات في لوحة الإدارة الخاصة، وقد يُرسل نصها إلى البريد المخصص للدعم. نستخدم بصمة مجزأة ومملحة لعنوان الاتصال للحد من إساءة الاستخدام. لا نصل إلى معرض الصور كاملًا؛ اختر فقط لقطة خالية من البيانات الحساسة. تُستخدم البلاغات للتواصل وحل المشكلات وتحسين التطبيق.
- **إشعارات أخبار المحتوى:** إذا كانت مفعّلة، يسأل التطبيق خادم مدار الهدى من وقت لآخر عن الجديد ثم يعرض الإشعار من جهازك، ولا يرسل معه حسابك أو تقدمك. يمكنك إيقافها من الإعدادات. أما تذكيرات الصلاة والأذكار والمنبه فتُضبط على جهازك دون خادم.
- **طلبات الشبكة:** عند تحميل المكتبة أو التفسير أو التلاوات أو الأحاديث أو القصص أو الإذاعة أو بيانات التحديث، تتلقى الخوادم ومزودو المحتوى معلومات الاتصال المعتادة مثل عنوان IP وتوقيت الطلب والمورد المطلوب، وقد يحتفظون بسجلات تشغيل وأمان وفق سياساتهم.

## ٢. مشاركة البيانات ومزودو الخدمة

نستخدم Hostinger لاستضافة الموقع والبلاغات والمحتوى، وSupabase للمصادقة وخدمات الخادم وحفظ التقدم لمن وافق عليه، وGoogle لتسجيل الدخول الاختياري. قد يتصل التطبيق بمزودي المحتوى مثل Quran Foundation وQuranEnc وHadeethEnc ومصادر البث والتسجيلات عند استخدام الميزة. تُستخدم المعلومات اللازمة لتقديم الخدمة وتأمينها، أو للامتثال لالتزام قانوني واجب. لا نشارك البيانات بغرض الإعلانات الموجهة. تخضع الروابط الخارجية أيضًا لسياسات الجهات التي تديرها.

## ٣. الأمان والاحتفاظ والحذف

تُنقل الطلبات عبر HTTPS، وتخزن بيانات البلاغات خارج المجلد العام للموقع، ويقتصر الاطلاع عليها على الحسابات المخولة. قاعدة بيانات التقدم لا تسمح لأي حساب إلا ببياناته، وتُنقل مشفرة، لكنها ليست مشفرة من طرف إلى طرف، أي إن مشغّل التطبيق يستطيع تقنيًا الوصول إليها. تبقى البيانات المحلية على الجهاز إلى أن تحذفها أو تمسح بيانات التطبيق. يُحتفظ ببيانات الحساب والتقدم المحفوظ فيه ما دام الحساب قائمًا، وحذف الحساب من التطبيق يزيلها فورًا من قاعدة البيانات، وبالبلاغات وطلبات الدعم ما دامت لازمة لمعالجتها ومتابعتها وحماية الخدمة. يمكن طلب حذفها؛ وقد تبقى نسخ احتياطية أو سجلات محدودة للمدة اللازمة للأمان أو الالتزامات القانونية إلى أن تُستبدل أو تُزال. لا يدّعي التطبيق وجود حذف تلقائي للبلاغات بعد مدة ثابتة.

## ٤. خياراتك وحقوقك

يمكنك استخدام وضع الضيف، وإلغاء أذونات الموقع والتنبيهات، وإزالة صورة قبل إرسال البلاغ، ومسح بيانات التطبيق من إعدادات Android. تسجيل الخروج أو إيقاف الحفظ لا يحذف ما في الحساب. لحذف الحساب وكل ما حُفظ فيه فورًا: الإعدادات ← حذف الحساب والبيانات. وإذا لم يعد التطبيق لديك، أو لطلب الوصول إلى بياناتك أو تصحيحها أو حذف حساب مدار الهدى والبيانات المرتبطة به دون التطبيق، استخدم [نموذج طلبات الخصوصية والحذف](#request) أدناه. نحتاج إلى التحقق من ملكيتك للحساب قبل تنفيذ الحذف؛ لا ترسل كلمة مرور أو رمز تحقق. حذف حساب مدار الهدى لا يحذف حساب Google نفسه.

## ٥. الأطفال والتغييرات

إذا كنت ولي أمر وتعتقد أن طفلًا أرسل بيانات شخصية، تواصل معنا عبر النموذج أدناه لطلب مراجعتها وحذفها عند الاقتضاء. سنحدّث هذه السياسة عند تغيير طريقة معالجة البيانات، مع تعديل تاريخ آخر تحديث.',
        'en' => 'This policy explains how Madar Al-Huda (مدار الهدى), store package **com.abdulrahmanalsaeed.madaralhuda**, its website and related services handle data. The service is operated by the developer of Madar Al-Huda. The app is free, contains no commercial ads or integrated advertising trackers, and we do not sell personal data.

## 1. Information we use and why

- **Optional account:** You can use the app without an account. If you choose Google sign-in, Google and Supabase process authentication information such as your account identifier, email, profile information provided by the sign-in provider and session tokens. We do not ask for your Google password. This information is used to manage your account and sign-in session.
- **Keeping progress in your account (optional):** After you sign in, the app asks whether to keep your progress in your account, and uploads nothing until you agree. If you agree, we store on Supabase: the prayers, fasts, sunnahs and make-ups you note; Academy lessons, your answers and what you wrote in them, exam results and certificates; Quran bookmarks and their notes, last position, khatma and memorization; your progress in adhkar, tasbih and journeys; hadith, fiqh and article favorites, what you read and what you memorize; and the name you choose. We use it for one purpose: so you find your progress on any device you sign in from. Because some of it reveals your religious practice, we treat it as sensitive: we do not analyze it, show it to anyone or use it for anything else. Excused days are uploaded only if you turn on their own switch, and turning it off removes them from the account. Your location and city, reminders and alarm, downloads and display settings are never uploaded.
- **Location:** If you permit device location, it is used to calculate prayer times and Qibla direction locally. The app keeps the last rounded location on your device for offline use; it does not send those coordinates to Madar Al-Huda\'s server for these calculations. You can select a city manually or revoke location permission in system settings.
- **Local data:** Depending on the feature, language, appearance, reading position, favorites, worship and reminder preferences, progress and downloaded files are kept on your device. Progress stays only there unless you agree to keep it in your account as described above. Error logs are local and may be shared by your choice; they are not automatically submitted to an analytics service.
- **Feedback and suggestions:** When you submit feedback, we receive its type, message, any optional contact information you enter, app build number and any image you explicitly attach. Reports are stored in the private admin dashboard and their text may be emailed to the designated support mailbox. A salted hash of the connection address helps prevent abuse. We do not access your entire photo library. Choose screenshots without sensitive information. We use feedback to respond, troubleshoot and improve the app.
- **Content news notifications:** When they are on, the app asks Madar Al-Huda\'s server from time to time for what is new and shows the notification from your device. It does not send your account or your progress with that request. You can turn them off in Settings. Prayer and adhkar reminders and the alarm are scheduled on your device without a server.
- **Network requests:** When you fetch the library, tafsir, recitations, hadith, stories, radio streams or update information, servers and content providers receive ordinary connection information such as IP address, request time and requested resource, and may retain operational and security logs under their policies.

## 2. Sharing and service providers

We use Hostinger for hosting, reports and content, Supabase for authentication, server services and storing progress for those who agreed, and Google for optional sign-in. Depending on the feature, the app may contact content providers such as Quran Foundation, QuranEnc, HadeethEnc and streaming or recording sources. Information is used as necessary to provide and secure services, or to meet a binding legal obligation. We do not share data for targeted advertising. External links are also subject to the policies of their operators.

## 3. Security, retention and deletion

Requests use HTTPS. Report data is stored outside the public web directory and access is restricted to authorized accounts. The progress database lets each account reach only its own data, which is encrypted in transit but not end-to-end encrypted: the operator could technically reach it. Local data stays on your device until you delete it or clear app data. Account data and the progress kept in it are retained while the account exists, and deleting the account in the app removes them from the database at once; feedback and support requests are retained while needed for handling, follow-up and service protection. You may request deletion. Limited backups or records may remain as necessary for security or legal obligations until rotated or removed. There is no fixed automatic report deletion schedule.

## 4. Your choices and rights

You can use guest mode, revoke location and notification permissions, remove an image before submitting feedback, or clear app data in Android settings. Signing out, or stopping the account copy, does not delete what the account holds. To delete the account and everything in it at once: Settings → Delete account and data. If you no longer have the app, or to request access, correction, or deletion of your Madar Al-Huda account and associated data, use the [privacy and deletion request form](#request) below. We need to verify account ownership before deleting it; never send a password or verification code. Deleting a Madar Al-Huda account does not delete your Google account.

## 5. Children and changes

If you are a parent or guardian and believe a child submitted personal information, contact us using the form below to request review and deletion where appropriate. We update this policy when our data handling changes and revise the last-updated date.',
    ],
];
