// ignore: unused_import
import 'package:intl/intl.dart' as intl;

import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for Arabic (`ar`).
class AppLocalizationsAr extends AppLocalizations {
  AppLocalizationsAr([String locale = 'ar']) : super(locale);

  @override
  String get adhkarHubTitle => 'الأذكار والأدعية';

  @override
  String get adhkarToday => 'أذكار اليوم';

  @override
  String get adhkarResume => 'استكمل من مكانك';

  @override
  String get adhkarFind => 'بحث في الأذكار والأدعية';

  @override
  String adhkarPosition(String current, String total) {
    return '$current من $total';
  }

  @override
  String adhkarVariant(String counts) {
    return 'الرواية، $counts';
  }

  @override
  String get adhkarPrevious => 'السابق';

  @override
  String get adhkarNext => 'التالي';

  @override
  String get adhkarCompleted => 'تمّت';

  @override
  String get adhkarMarkRead => 'سجّل القراءة';

  @override
  String get adhkarReset => 'إعادة العدّاد';

  @override
  String get adhkarReturnToToday => 'العودة إلى الأذكار';

  @override
  String get adhkarCountOnce => 'سجّل تكرارًا';

  @override
  String get adhkarThreeSurahCycle => 'سجّل قراءة السور الثلاث';

  @override
  String get adhkarBedtimeCycle => 'سجّل دورة القراءة والمسح';

  @override
  String get adhkarTasbih => 'سجّل تسبيحة';

  @override
  String get adhkarTahmid => 'سجّل تحميدة';

  @override
  String get adhkarTakbir => 'سجّل تكبيرة';

  @override
  String get adhkarTahlil => 'سجّل التهليل الختامي';

  @override
  String adhkarRepetitionTarget(String phrase, int count, String number) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$number مرة',
      few: '$number مرات',
      two: 'مرتين',
      one: 'مرة واحدة',
    );
    return '$phrase، $_temp0';
  }

  @override
  String get adhkarIstighfarPhrase => 'أستغفر الله';

  @override
  String get adhkarTasbihPhrase => 'سبحان الله';

  @override
  String get adhkarTahmidPhrase => 'الحمد لله';

  @override
  String get adhkarTakbirPhrase => 'الله أكبر';

  @override
  String get adhkarTahlilPhrase => 'لا إله إلا الله';

  @override
  String get adhkarEachSurahPhrase => 'كل سورة';

  @override
  String get adhkarWipingPhrase => 'القراءة والمسح';

  @override
  String get adhkarIstighfar => 'سجّل استغفارة';

  @override
  String get adhkarSavedProgress => 'تقدّمك محفوظ على الجهاز';

  @override
  String adhkarWirdToday(String day) {
    return 'ورد اليوم، $day';
  }

  @override
  String get adhkarWirdGroups => 'اختَر مجموعات وردك';

  @override
  String get adhkarAddToWird => 'أضف إلى وردي';

  @override
  String get adhkarRemoveFromWird => 'أزل من وردي';

  @override
  String get adhkarHisnSubtitle => 'أذكار وأدعية حسب الموقف';

  @override
  String get adhkarNothingFound => 'لا توجد نتائج مطابقة';

  @override
  String get adhkarAddFavorite => 'أضف إلى المفضلة';

  @override
  String get adhkarRemoveFavorite => 'أزل من المفضلة';

  @override
  String adhkarHadithNumber(String number) {
    return 'حديث $number';
  }

  @override
  String get adhkarMerit => 'الفضل الوارد';

  @override
  String get adhkarDraftMeaning => 'معنى إنجليزي أولي';

  @override
  String get adhkarHadithSource => 'المصدر والفضل';

  @override
  String get adhkarRetrySource => 'أعد تحميل المصدر';

  @override
  String get adhkarBukhari6324 => 'صحيح البخاري ٦٣٢٤';

  @override
  String get adhkarUsePeriodWording => 'اقرأ صيغة هذا الوقت من الحديث أدناه.';

  @override
  String get appTitle => 'مدار الهدى';

  @override
  String get appTagline => 'القرآن والعلم والعبادة في مكان واحد';

  @override
  String get appDedication => 'صدقة جارية على روح أبي';

  @override
  String get splashContinue => 'الدخول إلى التطبيق';

  @override
  String get navHome => 'اليوم';

  @override
  String get navQuran => 'المصحف';

  @override
  String get navWorship => 'العبادات';

  @override
  String get navLibrary => 'المكتبة';

  @override
  String get navLearning => 'التعلّم';

  @override
  String get openSettings => 'الإعدادات';

  @override
  String get homeGreeting => 'السلام عليكم';

  @override
  String get homeTodayLabel => 'اليوم';

  @override
  String get homeQuickAccess => 'وصول سريع';

  @override
  String get homePreviewTitle => 'نسخة تطويرية أولية';

  @override
  String get homePreviewBody =>
      'لا يظهر المحتوى الديني إلا بعد التحقق من مصدره وترخيصه واستكمال المراجعة الشرعية اللازمة. الأقسام التي لم يُعتمد محتواها بعدُ موضّحة بعلامة واضحة.';

  @override
  String get homePromiseTitle => 'مجاني، خاص، بلا إعلانات';

  @override
  String get homePromiseBody =>
      'لا إعلانات ولا اشتراكات ولا حاجة إلى حساب. تبقى تفضيلاتك على هذا الجهاز.';

  @override
  String get quranHubIntro => 'اقرأ واستمع وتدبّر.';

  @override
  String get worshipHubIntro => 'رفيقك في عباداتك اليومية.';

  @override
  String get libraryHubIntro => 'علم شرعي واضح المصادر.';

  @override
  String get learningHubIntro => 'تعلّم خطوة بخطوة.';

  @override
  String get sectionMushafTitle => 'قراءة القرآن';

  @override
  String get sectionMushafSubtitle =>
      'فهرس السور والبحث والعلامات وآخر موضع قراءة';

  @override
  String get sectionRecitationsTitle => 'التلاوات';

  @override
  String get sectionRecitationsSubtitle => 'استمع إلى تلاوات قرّاء مختارين';

  @override
  String get sectionTafsirTitle => 'التفسير';

  @override
  String get sectionTafsirSubtitle => 'الطبري وابن كثير';

  @override
  String get sectionPrayerTimesTitle => 'مواقيت الصلاة';

  @override
  String get sectionPrayerTimesSubtitle => 'حسب موقعك أو مدينة تختارها';

  @override
  String get sectionQiblaTitle => 'القبلة';

  @override
  String get sectionQiblaSubtitle => 'اتجاه الكعبة المشرّفة من مكانك';

  @override
  String get sectionAdhkarTitle => 'الأذكار والأدعية';

  @override
  String get sectionAdhkarSubtitle => 'أذكار الصباح والمساء واليوم والليلة';

  @override
  String get sectionHadithTitle => 'الحديث';

  @override
  String get sectionHadithSubtitle => 'أحاديث بمصادرها ودرجاتها';

  @override
  String get sectionFiqhTitle => 'الفقه المقارن';

  @override
  String get sectionFiqhSubtitle =>
      'أقوال الحنفية والمالكية والشافعية والحنابلة';

  @override
  String get sectionArticlesTitle => 'المقالات';

  @override
  String get sectionArticlesSubtitle => 'مقالات مراجَعة بالعربية والإنجليزية';

  @override
  String get sectionLessonsTitle => 'الدروس والاختبارات';

  @override
  String get sectionLessonsSubtitle =>
      'مسارات متدرجة في الفقه والعقيدة والسيرة';

  @override
  String get sectionStoriesTitle => 'قصص الأنبياء';

  @override
  String get sectionStoriesSubtitle => 'من القرآن والسنة مع ذكر المصادر';

  @override
  String learningEpisodeCount(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText حلقة',
      few: '$countText حلقات',
      two: 'حلقتان',
      one: 'حلقة واحدة',
    );
    return '$_temp0';
  }

  @override
  String learningEpisodeNumber(String number) {
    return 'الحلقة $number';
  }

  @override
  String get learningNoEpisodes => 'هتظهر الحلقات هنا عند إضافتها.';

  @override
  String get learningFormatAudio => 'صوت';

  @override
  String get learningFormatVideo => 'فيديو';

  @override
  String get learningPlaySeries => 'تشغيل القائمة';

  @override
  String get learningDownload => 'تنزيل الحلقة';

  @override
  String get learningDownloaded => 'متاحة دون إنترنت';

  @override
  String get learningRemoveDownload => 'حذف التنزيل';

  @override
  String get learningMediaUnavailable => 'وسائط الحلقات غير متاحة حاليًا.';

  @override
  String get learningPlaybackFailed => 'تعذّر تشغيل الحلقة.';

  @override
  String get learningDownloadFailed => 'تعذّر حفظ التنزيل أو حذفه.';

  @override
  String get learningRetry => 'أعد المحاولة';

  @override
  String get learningPreviousEpisode => 'الحلقة السابقة';

  @override
  String get learningNextEpisode => 'الحلقة التالية';

  @override
  String get statusAwaitingSourceTitle => 'بانتظار التحقق من المصدر';

  @override
  String get statusAwaitingSourceBody =>
      'لن يعرض هذا القسم أي محتوى إلا بعد التحقق من طبعة المصدر وحقوق استخدامه.';

  @override
  String get statusAwaitingAudioTitle => 'بانتظار حقوق التلاوات';

  @override
  String get statusAwaitingAudioBody =>
      'ستتاح التلاوات بعد تأكيد إذن البث لكل قارئ.';

  @override
  String get statusAwaitingScholarlyTitle => 'بانتظار المراجعة الشرعية';

  @override
  String get statusAwaitingScholarlyBody =>
      'لا يُنشر هذا المحتوى إلا بعد مراجعته واعتماده من مختص شرعي مؤهل.';

  @override
  String get statusAwaitingEditorialTitle => 'بانتظار المراجعة التحريرية';

  @override
  String get statusAwaitingEditorialBody =>
      'لا تُنشر المقالات والدروس إلا بعد مراجعة مصادرها ونصوصها.';

  @override
  String get statusAwaitingValidationTitle => 'الحساب قيد التحقق';

  @override
  String get statusAwaitingValidationBody =>
      'ستظهر المواقيت بعد التحقق من دقة الحساب مقارنةً بالمراجع الرسمية في الإمارات ومصر.';

  @override
  String get statusInDevelopmentTitle => 'قيد التطوير';

  @override
  String get statusInDevelopmentBody =>
      'هذه الميزة قيد البناء وستتاح في إصدار قادم.';

  @override
  String get settingsTitle => 'الإعدادات';

  @override
  String get settingsLanguage => 'اللغة';

  @override
  String get languageSystem => 'لغة الجهاز';

  @override
  String get languageArabic => 'العربية';

  @override
  String get languageEnglish => 'English';

  @override
  String get settingsAppearance => 'المظهر';

  @override
  String get themeSystem => 'حسب النظام';

  @override
  String get themeLight => 'فاتح';

  @override
  String get themeDark => 'داكن';

  @override
  String get settingsReduceMotion => 'تقليل الحركة';

  @override
  String get settingsReduceMotionSubtitle =>
      'تقليل الرسوم المتحركة وانتقالات الشاشات';

  @override
  String get settingsSeasonal => 'الزينة الموسمية';

  @override
  String get settingsSeasonalSubtitle => 'ألوان وزينة رمضان والأعياد والمواسم';

  @override
  String get settingsAccount => 'الحساب';

  @override
  String get settingsGuestMode => 'وضع الضيف';

  @override
  String get settingsGuestModeBody =>
      'لا حاجة إلى حساب. تُحفظ تفضيلاتك على هذا الجهاز فقط.';

  @override
  String get settingsGoogleSignIn => 'تسجيل الدخول باستخدام Google';

  @override
  String get settingsGoogleAccount => 'حساب Google';

  @override
  String get settingsGoogleSignOut => 'تسجيل الخروج';

  @override
  String get settingsGoogleSignInError =>
      'تعذّر تسجيل الدخول باستخدام Google. حاول مرة أخرى.';

  @override
  String get settingsGoogleSignOutError => 'تعذّر تسجيل الخروج. حاول مرة أخرى.';

  @override
  String get settingsAbout => 'عن التطبيق';

  @override
  String get settingsAboutBody => 'مجاني دائمًا، بلا إعلانات ولا اشتراكات.';

  @override
  String get settingsLicenses => 'تراخيص البرمجيات مفتوحة المصدر';

  @override
  String get settingsSaveError => 'تعذّر حفظ التفضيل. حاول مرة أخرى.';

  @override
  String get notFoundTitle => 'الصفحة غير موجودة';

  @override
  String get notFoundBody => 'الصفحة التي تبحث عنها غير موجودة.';

  @override
  String get notFoundAction => 'العودة إلى الرئيسية';

  @override
  String get cityDubai => 'دبي';

  @override
  String get cityAbuDhabi => 'أبوظبي';

  @override
  String get cityCairo => 'القاهرة';

  @override
  String get cityAlexandria => 'الإسكندرية';

  @override
  String get chooseCity => 'اختر مدينة';

  @override
  String get startupLocationTitle => 'إعداد الموقع';

  @override
  String get startupLocationExplanation =>
      'استخدم موقعك لحساب مواقيت الصلاة وتحديد القبلة. يمكنك أيضًا اختيار مدينة من شاشة الصلاة أو القبلة.';

  @override
  String get startupLocationLater => 'لاحقًا';

  @override
  String get useLocation => 'استخدم موقعي';

  @override
  String get deviceLocation => 'موقع الجهاز';

  @override
  String get locationDenied => 'تم رفض إذن الموقع. يمكنك اختيار مدينة.';

  @override
  String get locationUnavailable =>
      'تعذّر تحديد الموقع. تحقق من خدمة الموقع أو اختر مدينة.';

  @override
  String get locationLoading => 'جارٍ تحديد موقعك…';

  @override
  String get localSaveFailed => 'تعذّر الحفظ على هذا الجهاز.';

  @override
  String get prayerPreview =>
      'مواقيت محسوبة للاختبار خلال التحقق من المراجع المحلية.';

  @override
  String get prayerEgyptMethod => 'طريقة الحساب، مصر';

  @override
  String get prayerDubaiMethod => 'طريقة الحساب، دبي';

  @override
  String get hanafiAsr => 'حساب العصر';

  @override
  String get asrHanafi => 'حنفي';

  @override
  String get asrStandard => 'قياسي';

  @override
  String get nextPrayer => 'الصلاة القادمة';

  @override
  String get prayerFajr => 'الفجر';

  @override
  String get prayerSunrise => 'الشروق';

  @override
  String get prayerDhuhr => 'الظهر';

  @override
  String get prayerAsr => 'العصر';

  @override
  String get prayerMaghrib => 'المغرب';

  @override
  String get prayerIsha => 'العشاء';

  @override
  String trueBearing(String degrees) {
    return '$degrees° من الشمال الجغرافي';
  }

  @override
  String get cityBearingApproximate => 'اتجاه تقريبي من مركز المدينة المختارة.';

  @override
  String get compassHoldFlat => 'أمسك الهاتف أفقيًا وأبعده عن المعادن.';

  @override
  String get compassCalibrate =>
      'قراءة البوصلة ضعيفة. حرّك الهاتف على شكل رقم ثمانية بعيدًا عن المعادن.';

  @override
  String get compassWaiting => 'في انتظار قراءة البوصلة…';

  @override
  String get compassUnavailable => 'قراءة البوصلة المباشرة غير متاحة.';

  @override
  String get readerSurahs => 'السور';

  @override
  String get readerGoToVerse => 'انتقل إلى آية';

  @override
  String readerVerseLabel(String verse) {
    return 'الآية $verse';
  }

  @override
  String get readerVerseNumber => 'رقم الآية';

  @override
  String readerVerseInvalid(String count) {
    return 'أدخل رقم آية من ١ إلى $count.';
  }

  @override
  String get readerGo => 'انتقل';

  @override
  String get readerCancel => 'إلغاء';

  @override
  String get readerTafsir => 'التفسير';

  @override
  String readerTafsirFor(String verse) {
    return 'التفسير، الآية $verse';
  }

  @override
  String get readerReciter => 'القارئ';

  @override
  String get readerTanzil => 'نص القرآن من مشروع تنزيل';

  @override
  String get readerQuranFoundation => 'مؤسسة القرآن';

  @override
  String get readerRetry => 'إعادة المحاولة';

  @override
  String get readerLoadFailed => 'تعذّر تحميل نص القرآن.';

  @override
  String get readerResourcesUnavailable =>
      'التفسير والتلاوات غير متاحين حاليًا.';

  @override
  String get readerTafsirUnavailable => 'التفسير غير متاح لهذه الآية.';

  @override
  String get readerAudioUnavailable => 'تعذّر تحميل هذه التلاوة.';

  @override
  String get readerPlay => 'تشغيل السورة';

  @override
  String get readerPause => 'إيقاف التلاوة مؤقتًا';

  @override
  String get readerResume => 'استئناف التلاوة';

  @override
  String get readerStop => 'إيقاف التلاوة';

  @override
  String get readerTafsirLoading => 'جارٍ تحميل التفسير…';

  @override
  String get readerPreliveCoverage =>
      'التلاوة متاحة في نسخة الاختبار للفاتحة والبقرة فقط.';

  @override
  String get readerIndex => 'فهرس المصحف';

  @override
  String get readerJuzs => 'الأجزاء';

  @override
  String get readerHizbs => 'الأحزاب';

  @override
  String get readerPages => 'الصفحات';

  @override
  String get readerBookmarks => 'العلامات المرجعية';

  @override
  String get readerSearch => 'بحث';

  @override
  String get readerSearchHint =>
      'ابحث في النص أو باسم السورة أو برقم مثل ٢:٢٥٥';

  @override
  String get readerNoResults => 'مفيش آيات مطابقة';

  @override
  String get readerNoBookmarks => 'لا توجد علامات مرجعية';

  @override
  String get readerPageActions => 'اختر آية للتفسير أو لحفظ علامة';

  @override
  String get readerAddBookmark => 'أضف علامة مرجعية';

  @override
  String get readerRemoveBookmark => 'احذف العلامة المرجعية';

  @override
  String readerJuzLabel(String number) {
    return 'الجزء $number';
  }

  @override
  String readerHizbLabel(String number) {
    return 'الحزب $number';
  }

  @override
  String readerPageLabel(String number) {
    return 'صفحة $number';
  }

  @override
  String get duaTitle => 'أدعية من القرآن';

  @override
  String get duaOpenVerse => 'افتح في المصحف';

  @override
  String get duaTranslationUnavailable => 'المعنى الإنجليزي غير متاح مؤقتًا.';

  @override
  String get duaTopics => 'كل الموضوعات';

  @override
  String get duaTopicForgiveness => 'المغفرة والرحمة';

  @override
  String get duaTopicGuidance => 'الهداية والعلم';

  @override
  String get duaTopicFamily => 'الأهل والمجتمع';

  @override
  String get duaTopicHardship => 'الصبر والفرج';

  @override
  String get duaTopicGratitude => 'الشكر والرزق';

  @override
  String get duaTopicWorship => 'العبادة والعمل الصالح';

  @override
  String get duaTopicHereafter => 'الآخرة';

  @override
  String get duaTopicProtection => 'الاستعاذة والحفظ';

  @override
  String get duaTranslationSource =>
      'المعنى بالإنجليزية، مركز روّاد الترجمة عبر QuranEnc';

  @override
  String get radioTitle => 'إذاعة القرآن الكريم من القاهرة';

  @override
  String get radioOpen => 'افتح مشغّل البث الرسمي داخل التطبيق';

  @override
  String get radioOpenFailed => 'تعذّر فتح موقع الإذاعة الرسمي.';

  @override
  String get readerEnglishMeaning => 'المعنى بالإنجليزية';

  @override
  String get hadithSearchTopics => 'ابحث في موضوعات الحديث';

  @override
  String get hadithNoTopics => 'لا توجد موضوعات مطابقة';

  @override
  String get hadithPrevious => 'الحديث السابق';

  @override
  String get hadithNext => 'الحديث التالي';

  @override
  String hadithProviderGrade(String grade) {
    return 'الدرجة من موسوعة الحديث، $grade';
  }

  @override
  String get hadithUnavailable => 'محتوى الحديث غير متاح مؤقتًا.';

  @override
  String get duaSearch => 'ابحث بنص الآية أو اسم السورة أو رقمها';

  @override
  String get duaShowSaved => 'عرض الأدعية المحفوظة';

  @override
  String get duaShowAll => 'عرض كل الأدعية';

  @override
  String get duaNoResults => 'لا توجد أدعية مطابقة';

  @override
  String get duaQuranCom => 'المزيد من الموضوعات على Quran.com';

  @override
  String get radioOpenInBrowser => 'افتح المتصفح';

  @override
  String get dailyReadingTitle => 'الورد اليومي';

  @override
  String get dailyReadingEdit => 'تعديل الورد';

  @override
  String get dailyReadingPaceLabel => 'عدد الصفحات في الورد';

  @override
  String get dailyReadingPaceRange => 'أدخل عددًا من ١ إلى ٦٠٤.';

  @override
  String get dailyReadingSave => 'حفظ الورد';

  @override
  String dailyReadingProgress(String read, String total) {
    return 'الصفحات المقروءة: $read من $total';
  }

  @override
  String dailyReadingRange(String start, String end) {
    return 'اقرأ من الصفحة $start إلى $end';
  }

  @override
  String dailyReadingRemaining(String count) {
    return 'الأوراد المتبقية: $count';
  }

  @override
  String get dailyReadingCompleted => 'أكملت هذه الختمة.';

  @override
  String get dailyReadingRestart => 'ابدأ ختمة جديدة';

  @override
  String get dailyReadingOpen => 'افتح في المصحف';

  @override
  String get dailyReadingMarkRead => 'سجّل قراءة الورد';

  @override
  String get navAdhkar => 'الأذكار';

  @override
  String get navPrayer => 'الصلاة';

  @override
  String get navAcademy => 'الأكاديمية';

  @override
  String get sectionAcademyTitle => 'الأكاديمية';

  @override
  String get sectionAcademySubtitle =>
      'تَعَلَّمْ دِينَكَ، وَافْهَمْهُ، وَاعْمَلْ بِهِ';

  @override
  String get academyNothingPublished =>
      'لم تُنشر دروس بعد. سيظهر المنهج هنا بعد مراجعته واعتماده.';

  @override
  String get prayerCalculationMethod => 'طريقة الحساب';

  @override
  String get prayerAsrCalculation => 'حساب العصر';

  @override
  String prayerMinutesLeft(String minutes) {
    return 'بعد $minutes د';
  }

  @override
  String prayerHoursLeft(String hours, String minutes) {
    return 'بعد $hours س $minutes د';
  }

  @override
  String get compassAligned => 'أنت باتجاه القبلة';

  @override
  String compassTurnRight(String angle) {
    return 'لِف لليمين، $angle°';
  }

  @override
  String compassTurnLeft(String angle) {
    return 'لِف لليسار، $angle°';
  }

  @override
  String compassPhoneHeading(String angle) {
    return 'اتجاه الهاتف $angle°';
  }

  @override
  String get readerLastPosition => 'آخر موضع قراءة';

  @override
  String readerPosition(String surah, String verse, String page) {
    return '$surah، الآية $verse، ص $page';
  }

  @override
  String readerPageMeta(String juz, String hizb, String page, String total) {
    return '$juz، $hizb، $page من $total';
  }

  @override
  String get readerPageInput => 'رقم الصفحة (١–٦٠٤)';

  @override
  String get readerPageInvalid => 'أدخل رقم صفحة من ١ إلى ٦٠٤.';

  @override
  String get readerIndexScroll => 'صفحات المصحف متصلة رأسيًا.';

  @override
  String readerIndexVerseCount(String count) {
    return '$count آية';
  }

  @override
  String get readerCopy => 'نسخ الآية';

  @override
  String get readerCopied => 'تم نسخ الآية';

  @override
  String get readerShare => 'مشاركة الآية';

  @override
  String get readerShareFailed => 'تعذّرت مشاركة الآية.';

  @override
  String get readerListenChapter => 'استمع للسورة';

  @override
  String get readerListenFromVerse => 'استمع من هنا';

  @override
  String get readerVerseAudioUnavailable =>
      'التوقيت غير متاح لهذه الآية في هذه التلاوة.';

  @override
  String get readerSources => 'خيارات أخرى';

  @override
  String get homeContinueReading => 'استكمل القراءة';

  @override
  String homeOpenPage(String number) {
    return 'افتح الصفحة $number';
  }

  @override
  String get homeReadQuran => 'افتح المصحف';

  @override
  String get listeningDuasTitle => 'أدعية مسموعة';

  @override
  String get listeningDuasSubtitle => 'أدعية القرآن بصوت القارئ';

  @override
  String get homeDuaOfDay => 'دعاء اليوم';

  @override
  String get homeMorning => 'أذكار الصباح';

  @override
  String get homeWird => 'الورد';

  @override
  String get homeOpenPrayer => 'حدّد موقعك للصلاة';

  @override
  String get radioLive => 'مباشر';

  @override
  String get radioCairo => 'من القاهرة، بث مباشر';

  @override
  String get hadithGradeTitle => 'الدرجة';

  @override
  String get hadithSourceTitle => 'المصدر';

  @override
  String get hadithExplanationTitle => 'الشرح';

  @override
  String get hadithAddFavorite => 'أضف إلى المفضلة';

  @override
  String get hadithRemoveFavorite => 'إزالة من المفضلة';

  @override
  String get hadithFavoritesTitle => 'الأحاديث المفضلة';

  @override
  String get hadithNoFavorites => 'مفيش أحاديث في المفضلة لسه.';

  @override
  String get libraryAcademy => 'الأكاديمية';

  @override
  String get libraryStories => 'قصص الأنبياء';

  @override
  String get libraryMore => 'الكل';

  @override
  String get dailyReadingCurrentPlan => 'الختمة الحالية';

  @override
  String dailyReadingNextPage(String page) {
    return 'افتح الصفحة التالية، $page';
  }

  @override
  String get dailyReadingTodaysWird => 'ورد اليوم';

  @override
  String get decreaseReadingPace => 'تقليل عدد الصفحات';

  @override
  String get increaseReadingPace => 'زيادة عدد الصفحات';

  @override
  String get homeApproximateHijriDate => 'التاريخ الهجري بتقويم أم القرى';

  @override
  String get radioPlay => 'شغّل البث المباشر';

  @override
  String get radioStop => 'أوقف البث المباشر';

  @override
  String get radioConnecting => 'جاري الاتصال بالبث المباشر…';

  @override
  String get radioStreamFailed =>
      'تعذّر تشغيل البث. جرّب تاني أو افتح المشغّل الرسمي.';

  @override
  String compassApproximateHeading(String angle) {
    return 'اتجاه الهاتف التقريبي $angle°';
  }

  @override
  String get recitationDownload => 'نزّل التلاوة';

  @override
  String get recitationDownloadMushaf => 'تنزيل المصحف كاملًا';

  @override
  String get recitationDownloadAvailable => 'تنزيل كل السور المتاحة';

  @override
  String recitationDownloadSurahs(String count) {
    return 'تنزيل السور ($count)';
  }

  @override
  String get recitationDownloading => 'جاري تنزيل التلاوة';

  @override
  String get recitationDownloads => 'التلاوات المحمّلة';

  @override
  String get recitationNoDownloads => 'نزّل تلاوة سورة عشان تسمعها من غير نت.';

  @override
  String get recitationPlayOffline => 'شغّل التلاوة المحمّلة';

  @override
  String get recitationRemoveDownload => 'احذف التلاوة المحمّلة';

  @override
  String get recitationDownloadFailed =>
      'تعذّر حفظ التلاوة أو الوصول للملف المحمّل.';

  @override
  String get contentLoadFailed =>
      'تعذّر التحقق من وجود محتوى جديد. تحقّق من اتصالك بالإنترنت ثم أعد المحاولة.';

  @override
  String get contentRetry => 'إعادة المحاولة';

  @override
  String get homeNowLabel => 'الآن';

  @override
  String get homeNowMorning => 'بعد الفجر، وقت أذكار الصباح';

  @override
  String get homeNowAfterPrayer => 'بعد الصلاة مباشرة';

  @override
  String get homeNowEvening => 'بعد المغرب، وقت أذكار المساء';

  @override
  String get homeNowBedtime => 'قبل النوم';

  @override
  String get homeNowStart => 'ابدأ';

  @override
  String get homeNowContinue => 'أكمل';

  @override
  String get remindersTitle => 'التذكيرات';

  @override
  String get remindersSettingsSubtitle => 'الصلاة والأذكار والأدعية';

  @override
  String get remindersIntro =>
      'تُحسب التذكيرات على جهازك من مواقيت صلاتك، وتعمل دون اتصال بالإنترنت.';

  @override
  String get remindersPrayerSection => 'الصلاة';

  @override
  String get remindersAdhan => 'عند دخول وقت الصلاة';

  @override
  String get remindersAdhanSubtitle => 'الصلوات الخمس';

  @override
  String get remindersAdhanOverSilent => 'الأذان والهاتف صامت';

  @override
  String get remindersFajrOverSilent => 'أذان الفجر والهاتف صامت';

  @override
  String get remindersOverSilentOn =>
      'يُسمع بصوت المنبّه حتى لو كان الهاتف صامتًا.';

  @override
  String get remindersOverSilentOff =>
      'يتبع رنّة الهاتف: بمستواها، ويسكت إذا كان الهاتف صامتًا أو على الاهتزاز.';

  @override
  String get remindersBeforePrayer => 'قبل الصلاة';

  @override
  String remindersBeforePrayerSubtitle(String minutes) {
    return 'قبلها بـ $minutes دقيقة';
  }

  @override
  String get remindersAdhkarSection => 'الأذكار';

  @override
  String get remindersMorning => 'أذكار الصباح';

  @override
  String get remindersMorningSubtitle => 'بعد الفجر بـ ٣٠ دقيقة';

  @override
  String get remindersEvening => 'أذكار المساء';

  @override
  String get remindersEveningSubtitle => 'بعد المغرب بـ ١٥ دقيقة';

  @override
  String get remindersAfterPrayer => 'أذكار بعد الصلاة';

  @override
  String get remindersAfterPrayerSubtitle => 'بعد كل صلاة بـ ١٠ دقائق';

  @override
  String get remindersBedtime => 'أذكار النوم';

  @override
  String remindersBedtimeSubtitle(String time) {
    return 'الساعة $time';
  }

  @override
  String get remindersBedtimeChange => 'غيّر موعد النوم';

  @override
  String get remindersKahf => 'سورة الكهف';

  @override
  String remindersKahfSubtitle(String time) {
    return 'يوم الجمعة الساعة $time';
  }

  @override
  String get remindersDuaSection => 'الدعاء';

  @override
  String get remindersDailyDua => 'دعاء اليوم';

  @override
  String remindersDailyDuaSubtitle(String time) {
    return 'كل يوم الساعة $time';
  }

  @override
  String get remindersDuaEvery => 'دعاء كل';

  @override
  String get remindersDuaOff => 'إيقاف';

  @override
  String remindersDuaHours(String hours) {
    return '$hours ساعات';
  }

  @override
  String remindersQuietHours(String start, String end) {
    return 'لا تذكير بالدعاء من $start إلى $end.';
  }

  @override
  String get remindersPermissionDenied =>
      'الإشعارات متوقفة لتطبيق مدار الهدى. فعّلها من إعدادات Android.';

  @override
  String get remindersExactAlarm =>
      'لتصل التذكيرات في موعدها، اسمح بـ «المنبّهات والتذكيرات».';

  @override
  String get remindersExactAlarmAllow => 'السماح';

  @override
  String get exactAlarmPromptTitle => 'لتصل التنبيهات في وقتها';

  @override
  String get exactAlarmPromptBody =>
      'يطلب أندرويد إذنًا منفصلًا اسمه «المنبّهات والتذكيرات». بدونه قد يتأخر الأذان والتذكيرات ومنبه الفجر.\n\nستُفتح صفحته في إعدادات الهاتف: فعّله، ثم ارجع إلى التطبيق.';

  @override
  String get remindersNeedsLocation =>
      'اختر موقعك أولًا حتى تُحسب مواقيت الصلاة.';

  @override
  String reminderAdhanTitle(String prayer) {
    return 'حان الآن وقت صلاة $prayer';
  }

  @override
  String get reminderPrayerBody => 'اضغط لعرض مواقيت اليوم.';

  @override
  String reminderBeforeTitle(String prayer, String minutes) {
    return 'باقي $minutes دقيقة على صلاة $prayer';
  }

  @override
  String reminderAfterTitle(String prayer) {
    return 'أذكار بعد صلاة $prayer';
  }

  @override
  String get reminderAfterBody => 'خذ دقيقة لأذكار ما بعد الصلاة.';

  @override
  String get reminderAdhkarBody => 'اضغط لفتح الأذكار.';

  @override
  String get reminderKahfTitle => 'الجمعة: سورة الكهف';

  @override
  String get reminderKahfBody => 'تذكير بقراءة سورة الكهف اليوم.';

  @override
  String get reminderDuaTitle => 'دعاء';

  @override
  String get downloadsTitle => 'مركز التحميل';

  @override
  String get downloadsSettingsSubtitle => 'استخدم التطبيق دون اتصال بالإنترنت';

  @override
  String get downloadsOnDevice => 'على جهازك';

  @override
  String downloadsUsed(String size) {
    return 'المساحة المستخدمة للتحميلات: $size';
  }

  @override
  String get downloadsAlwaysOffline => 'متاح دائمًا دون اتصال';

  @override
  String get downloadsRecitations => 'التلاوات';

  @override
  String get downloadsNoReciters => 'لا توجد تلاوة متاحة للتحميل بعد.';

  @override
  String downloadsReciterProgress(String saved, String total) {
    return '$saved من $total سورة محفوظة';
  }

  @override
  String get downloadsAll => 'تحميل الكل';

  @override
  String get downloadsRemoveAll => 'حذف التحميلات';

  @override
  String downloadsRemoveConfirm(String name) {
    return 'هل تريد حذف الملفات المحمّلة لـ $name؟ يمكنك تحميلها مرة أخرى لاحقًا.';
  }

  @override
  String get downloadsCancel => 'إلغاء';

  @override
  String get downloadsConfirmRemove => 'حذف';

  @override
  String get downloadsStories => 'القصص والدروس';

  @override
  String downloadsEpisodeProgress(String saved, String total) {
    return '$saved من $total حلقة صوتية محفوظة';
  }

  @override
  String get downloadsLibrary => 'نصوص المكتبة';

  @override
  String get downloadsLibraryBody => 'الأذكار والأدعية والمقالات والدروس';

  @override
  String get downloadsLibrarySaved => 'محفوظة على هذا الجهاز';

  @override
  String get downloadsLibraryMissing => 'لم تُحفظ بعد';

  @override
  String get downloadsUpdate => 'تحديث';

  @override
  String get downloadsOnlineOnly => 'عبر الإنترنت فقط';

  @override
  String get downloadsOnlineOnlyBody =>
      'سيُتاح للتحميل عندما تسمح حقوق نشره بذلك.';

  @override
  String get librarySectionEmpty => 'لم يُضف محتوى هنا بعد.';

  @override
  String get librarySectionOpenFailed => 'تعذّر فتح الرابط.';

  @override
  String get ramadanTitle => 'رمضان';

  @override
  String get ramadanGreeting => 'رمضان كريم';

  @override
  String ramadanDay(String day) {
    return 'اليوم $day من رمضان';
  }

  @override
  String get ramadanUntilIftar => 'باقي على الإفطار';

  @override
  String get ramadanUntilImsak => 'باقي على الإمساك';

  @override
  String ramadanMaghrib(String time) {
    return 'المغرب الساعة $time';
  }

  @override
  String ramadanImsak(String time) {
    return 'الإمساك الساعة $time';
  }

  @override
  String get ramadanImsakiya => 'الإمساكية';

  @override
  String get ramadanImsakNote =>
      'الإمساك قبل الفجر بعشر دقائق. الأيام حسب تقويم أم القرى، وقد تختلف يومًا عن رؤية الهلال المحلية.';

  @override
  String get ramadanColumnDay => 'اليوم';

  @override
  String get ramadanColumnImsak => 'الإمساك';

  @override
  String get ramadanKhatma => 'ختمة رمضان';

  @override
  String ramadanKhatmaToday(String juz) {
    return 'ورد اليوم: الجزء $juz';
  }

  @override
  String get ramadanOpenJuz => 'افتح';

  @override
  String get ramadanLastTen => 'العشر الأواخر';

  @override
  String ramadanLastTenIn(String days) {
    return 'تبدأ بعد $days أيام';
  }

  @override
  String get ramadanLastTenNow => 'تحرَّ ليلة القدر في هذه الليالي';

  @override
  String ramadanNotNow(String date) {
    return 'يُتوقع أن يبدأ رمضان في حدود $date.';
  }

  @override
  String get remindersRamadanSection => 'رمضان';

  @override
  String get remindersSuhoor => 'السحور';

  @override
  String get remindersSuhoorSubtitle => 'قبل الإمساك بـ ٣٠ دقيقة، في رمضان';

  @override
  String get remindersIftar => 'الإفطار';

  @override
  String get remindersIftarSubtitle => 'عند المغرب، في رمضان';

  @override
  String get reminderSuhoorTitle => 'حان وقت السحور';

  @override
  String get reminderSuhoorBody => 'الإمساك بعد ٣٠ دقيقة.';

  @override
  String get reminderIftarTitle => 'حان وقت الإفطار';

  @override
  String get reminderIftarBody => 'تقبّل الله صيامك.';

  @override
  String get readerAppearance => 'إعدادات القراءة';

  @override
  String get readerFontSize => 'حجم الخط';

  @override
  String get readerSmaller => 'تصغير الخط';

  @override
  String get readerLarger => 'تكبير الخط';

  @override
  String get readerPaper => 'الصفحة';

  @override
  String get readerPaperAuto => 'تلقائي';

  @override
  String get readerPaperLight => 'فاتح';

  @override
  String get readerPaperWarm => 'دافئ';

  @override
  String get readerPaperNight => 'ليلي';

  @override
  String get tasbihTitle => 'السبحة';

  @override
  String get tasbihTap => 'اضغط في أي مكان للعدّ';

  @override
  String tasbihCount(String count) {
    return 'العدد $count';
  }

  @override
  String get tasbihNoGoal => 'مفتوح';

  @override
  String get tasbihReset => 'ابدأ من جديد';

  @override
  String tasbihToday(String count) {
    return 'اليوم: $count';
  }

  @override
  String get tasbihDone => 'اكتمل العدد';

  @override
  String get tasbihFree => 'عدّ حر';

  @override
  String get remindersFastingSection => 'صيام التطوع';

  @override
  String get remindersFastMonThu => 'الإثنين والخميس';

  @override
  String get remindersFastWhiteDays => 'الأيام البيض (١٣–١٥ من كل شهر)';

  @override
  String get remindersFastOccasions => 'يوم عرفة وتاسوعاء وعاشوراء';

  @override
  String remindersFastingSubtitle(String time) {
    return 'في الليلة السابقة الساعة $time';
  }

  @override
  String get reminderFastMonday => 'غدًا الإثنين';

  @override
  String get reminderFastThursday => 'غدًا الخميس';

  @override
  String get reminderFastWhiteDay => 'غدًا من الأيام البيض';

  @override
  String get reminderFastArafah => 'غدًا يوم عرفة';

  @override
  String get reminderFastTasua => 'غدًا تاسوعاء';

  @override
  String get reminderFastAshura => 'غدًا عاشوراء';

  @override
  String get reminderFastBody => 'تذكير لمن أراد الصيام.';

  @override
  String get playerSpeed => 'السرعة';

  @override
  String get playerSleep => 'مؤقت النوم';

  @override
  String get playerSleepOff => 'إيقاف';

  @override
  String playerSleepMinutes(String minutes) {
    return '$minutes د';
  }

  @override
  String playerSleepUntil(String time) {
    return 'يتوقف التشغيل الساعة $time';
  }

  @override
  String get playerBack => 'رجوع ١٠ ثوانٍ';

  @override
  String get playerForward => 'تقديم ١٠ ثوانٍ';

  @override
  String get verseShareTitle => 'مشاركة الآيات';

  @override
  String get verseSharePicture => 'صورة';

  @override
  String get verseSharePage => 'الصفحة';

  @override
  String get verseShareText => 'نص';

  @override
  String get verseShareFrom => 'من آية';

  @override
  String get verseShareTo => 'إلى آية';

  @override
  String get verseShareLook => 'شكل الكارت';

  @override
  String get verseShareLight => 'ورقي';

  @override
  String get verseShareBrand => 'بنفسجي';

  @override
  String get verseShareNight => 'ليلي';

  @override
  String get verseShareStory => 'مقاس الحالة (ستوري)';

  @override
  String get verseShareTafsir => 'مع التفسير';

  @override
  String get verseShareScan => 'امسح الكود لفتح الآية';

  @override
  String get readerShareImage => 'مشاركة كصورة';

  @override
  String get locationChange => 'تغيير';

  @override
  String get locationChooseTitle => 'اختر موقعك';

  @override
  String get locationChooseHint =>
      'تُحسب مواقيت الصلاة والقبلة حسبه، في أي مكان في العالم.';

  @override
  String get locationFromDevice => 'موقعك الحالي';

  @override
  String get locationChosenCity => 'مدينة اخترتها';

  @override
  String get locationSearchHint => 'ابحث عن مدينة أو دولة';

  @override
  String get locationNoResults => 'لا توجد مدينة بهذا الاسم.';

  @override
  String get locationLargestWorld => 'أكبر المدن';

  @override
  String get locationCitiesLoading => 'جارٍ تحميل المدن…';

  @override
  String get prayerMethodAuto => 'تلقائي حسب بلدك';

  @override
  String get prayerMethodPick => 'طريقة الحساب';

  @override
  String locationCountryCities(String country) {
    return 'مدن $country';
  }

  @override
  String prayerMethodName(String method) {
    String _temp0 = intl.Intl.selectLogic(method, {
      'egyptian': 'الهيئة المصرية العامة للمساحة',
      'ummAlQura': 'تقويم أم القرى بمكة المكرمة',
      'dubai': 'دبي',
      'qatar': 'قطر',
      'kuwait': 'الكويت',
      'gulfRegion': 'منطقة الخليج',
      'jordan': 'وزارة الأوقاف الأردنية',
      'morocco': 'وزارة الأوقاف المغربية',
      'algerian': 'وزارة الشؤون الدينية الجزائرية',
      'tunisia': 'وزارة الشؤون الدينية التونسية',
      'turkiye': 'رئاسة الشؤون الدينية التركية',
      'karachi': 'جامعة العلوم الإسلامية بكراتشي',
      'singapore': 'سنغافورة وماليزيا',
      'indonesian': 'وزارة الشؤون الدينية الإندونيسية',
      'northAmerica': 'الجمعية الإسلامية لأمريكا الشمالية',
      'moonsightingCommittee': 'لجنة رؤية الهلال',
      'france': 'فرنسا (١٢°)',
      'russia': 'الإدارة الدينية لمسلمي روسيا',
      'muslimWorldLeague': 'رابطة العالم الإسلامي',
      'other': 'رابطة العالم الإسلامي',
    });
    return '$_temp0';
  }

  @override
  String get hadithTopicsTitle => 'الموضوعات';

  @override
  String get hadithSubtopics => 'الموضوعات الفرعية';

  @override
  String get hadithBenefits => 'من فوائد الحديث';

  @override
  String get hadithWords => 'معاني الكلمات';

  @override
  String get hadithTranslation => 'الترجمة';

  @override
  String get hadithCopy => 'نسخ';

  @override
  String get hadithCopied => 'تم نسخ الحديث';

  @override
  String get hadithShare => 'مشاركة';

  @override
  String get hadithOpenSource => 'عرض في موسوعة الأحاديث';

  @override
  String get hadithSourceNote =>
      'الشرح والفوائد ومعاني الكلمات: موسوعة الأحاديث النبوية (HadeethEnc.com)';

  @override
  String get hadithTranslationCredit => 'الترجمة: HadeethEnc.com';

  @override
  String get hadithLoadMoreFailed => 'تعذّر تحميل المزيد من الأحاديث.';

  @override
  String get hadithSearchHint =>
      'ابحث في الموضوعات، مثل: الصلاة، الصيام، الأخلاق';

  @override
  String hadithCount(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText حديثًا',
      few: '$countText أحاديث',
      two: 'حديثان',
      one: 'حديث واحد',
      zero: 'لا أحاديث',
    );
    return '$_temp0';
  }

  @override
  String hadithAllIn(String topic) {
    return 'كل أحاديث «$topic»';
  }

  @override
  String hadithPosition(String index, String total) {
    return '$index من $total';
  }

  @override
  String get learningStoriesIntro =>
      'قصص الأنبياء عليهم السلام بالصوت والفيديو، بالترتيب من سيدنا آدم.';

  @override
  String get learningDownloadAllStories => 'تنزيل كل القصص';

  @override
  String get learningAudioAndVideo => 'الصوت والفيديو';

  @override
  String get learningNowPlaying => 'يُشغَّل الآن';

  @override
  String get learningFullscreen => 'ملء الشاشة';

  @override
  String get learningExitFullscreen => 'الخروج من ملء الشاشة';

  @override
  String get learningEpisodeOptions => 'خيارات الحلقة';

  @override
  String get learningSoon => 'الحلقات قريبًا';

  @override
  String learningFileSize(String size) {
    return '$size م.ب';
  }

  @override
  String get recitationReciter => 'القارئ';

  @override
  String get recitationSearchReciter => 'ابحث عن قارئ';

  @override
  String get homeRadio => 'الإذاعة';

  @override
  String get nightTimesTitle => 'أوقات الليل والنهي';

  @override
  String get nightMiddle => 'منتصف الليل';

  @override
  String get nightLastThird => 'الثلث الأخير';

  @override
  String get disapprovedTitle => 'أوقات النهي عن صلاة التطوع';

  @override
  String get disapprovedAfterSunrise => 'عند شروق الشمس';

  @override
  String get disapprovedMidday => 'قبيل الظهر';

  @override
  String get disapprovedBeforeSunset => 'عند غروب الشمس';

  @override
  String get disapprovedNow => 'الآن';

  @override
  String get disapprovedNote =>
      'صحيح مسلم 831. والدقائق تقديرية. ويمتد النهي أيضًا من بعد صلاة الفجر إلى ارتفاع الشمس، ومن بعد صلاة العصر إلى الغروب (البخاري 586). أما الفريضة الفائتة فتُقضى في أي وقت.';

  @override
  String get prayerSettingsRow => 'إعدادات المواقيت والإقامة';

  @override
  String get prayerMonthTitle => 'مواقيت الشهر';

  @override
  String get prayerMonthSubtitle => 'جدول ميلادي أو هجري للقراءة والمشاركة';

  @override
  String get prayerMonthShare => 'مشاركة الجدول';

  @override
  String get prayerMonthPrevious => 'الشهر السابق';

  @override
  String get prayerMonthNext => 'الشهر التالي';

  @override
  String get calendarGregorian => 'ميلادي';

  @override
  String get calendarHijri => 'هجري';

  @override
  String get prayerPreviousDay => 'اليوم السابق';

  @override
  String get prayerNextDay => 'اليوم التالي';

  @override
  String get prayerToday => 'اليوم';

  @override
  String get prayerNextBadge => 'التالية';

  @override
  String get qiblaAngle => 'زاوية القبلة';

  @override
  String get qiblaDistanceLabel => 'المسافة إلى مكة';

  @override
  String get qiblaPhoneLabel => 'اتجاه الهاتف';

  @override
  String qiblaKilometres(String km) {
    return '$km كم';
  }

  @override
  String get libraryBrowse => 'تصفّح المكتبة';

  @override
  String get libraryLive => 'بث مباشر';

  @override
  String get khatmaGoalTitle => 'هدف الختمة';

  @override
  String get khatmaGoalHint =>
      'اختر عدد الأيام التي تختم فيها القرآن، ويُحسب وردك اليومي تلقائيًا.';

  @override
  String get khatmaCancel => 'إلغاء الهدف';

  @override
  String get khatmaTodayDone => 'أتممت ورد اليوم، بارك الله فيك.';

  @override
  String get khatmaNoStreak => 'اقرأ صفحة اليوم لتبدأ سلسلة أيامك';

  @override
  String khatmaDays(String n, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$n يومًا',
      few: '$n أيام',
      two: 'يومان',
      one: 'يوم واحد',
    );
    return '$_temp0';
  }

  @override
  String khatmaStreak(String n, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$n يومًا متتاليًا',
      few: '$n أيام متتالية',
      two: 'يومان متتاليان',
      one: 'يوم واحد متواصل',
    );
    return '$_temp0';
  }

  @override
  String khatmaEndsOn(String date) {
    return 'تختم بإذن الله يوم $date';
  }

  @override
  String khatmaToday(String target, String read) {
    return 'ورد اليوم: $target صفحة، قرأت $read';
  }

  @override
  String get readerPaperAmber => 'ليلي دافئ';

  @override
  String get readerFullscreen => 'ملء الشاشة';

  @override
  String get readerExitFullscreen => 'الخروج من ملء الشاشة';

  @override
  String get searchTitle => 'بحث';

  @override
  String get searchHint => 'ابحث في القرآن والأذكار والحديث…';

  @override
  String get searchIntro =>
      'ابحث في السور والآيات والأذكار وموضوعات الحديث وأقسام التطبيق، حتى من غير إنترنت. اكتب ٢:٢٥٥ لتفتح آية.';

  @override
  String get searchTry => 'جرّب';

  @override
  String get searchNoResults => 'لا توجد نتائج. جرّب كلمة أخرى.';

  @override
  String get searchSections => 'في التطبيق';

  @override
  String get searchSurahs => 'السور';

  @override
  String get searchVerses => 'الآيات';

  @override
  String get searchHadithTopics => 'موضوعات الحديث';

  @override
  String searchVerseCount(String count) {
    return '$count آية';
  }

  @override
  String searchShowAll(String count) {
    return 'عرض الكل ($count)';
  }

  @override
  String homePrayerMinutes(int count, String number) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$number دقيقة',
      few: '$number دقائق',
      two: 'دقيقتان',
      one: 'دقيقة',
    );
    return '$_temp0';
  }

  @override
  String homePrayerHours(String hours, String minutes) {
    return '$hours س $minutes د';
  }

  @override
  String get memorizeTitle => 'التحفيظ';

  @override
  String get memorizeIntro =>
      'اختر سورة ومقطعًا، كرّر كل آية، ثم أخفِ النص وسمّع من حفظك.';

  @override
  String get memorizeFindSurah => 'ابحث عن سورة';

  @override
  String get memorizeFrom => 'من آية';

  @override
  String get memorizeTo => 'إلى';

  @override
  String get memorizeShow => 'إظهار';

  @override
  String get memorizeFirstWord => 'أول كلمة';

  @override
  String get memorizeHide => 'إخفاء';

  @override
  String get memorizeRepeatEach => 'كرّر كل آية';

  @override
  String get memorizeTapToReveal => 'سمّعها ثم اضغط للتأكد';

  @override
  String get memorizeDone => 'حفظتها';

  @override
  String get memorizeMarkRange => 'تعليم المقطع كمحفوظ';

  @override
  String get memorizeClearRange => 'إلغاء تعليم المقطع';

  @override
  String memorizeOverall(String done, String total) {
    return 'حفظت $done من $total آية';
  }

  @override
  String memorizeRepeated(String count, String target) {
    return 'كرّرتها $count من $target';
  }

  @override
  String get statsTitle => 'إحصائياتي';

  @override
  String get statsPrivate => 'محسوبة على هاتفك من تقدمك أنت.';

  @override
  String get statsReading => 'قراءة القرآن';

  @override
  String get statsToday => 'صفحة اليوم';

  @override
  String get statsWeek => 'صفحة هذا الأسبوع';

  @override
  String get statsMonth => 'صفحة في ٣٠ يومًا';

  @override
  String get statsStreak => 'أيام متتالية';

  @override
  String get statsBestStreak => 'أطول سلسلة';

  @override
  String get statsKhatma => 'من الختمة';

  @override
  String get statsLast30 => 'آخر ٣٠ يومًا';

  @override
  String get statsMemorize => 'الحفظ';

  @override
  String get statsVerses => 'آية محفوظة';

  @override
  String get statsSurahsStarted => 'سورة بدأت حفظها';

  @override
  String get statsRemembrance => 'الذكر';

  @override
  String get statsAdhkarDays => 'يوم أذكار (٣٠ يومًا)';

  @override
  String get statsTasbihToday => 'تسبيحة اليوم';

  @override
  String get statsTasbihTotal => 'تسبيحة إجمالًا';

  @override
  String get zakatTitle => 'حاسبة الزكاة';

  @override
  String get zakatSubtitle => 'تقدير زكاة المال والذهب والتجارة';

  @override
  String get zakatNeedPrice => 'أدخل سعر الجرام لحساب النصاب';

  @override
  String get zakatDue => 'الزكاة الواجبة (٢٫٥٪)';

  @override
  String get zakatBelowNisab => 'أقل من النصاب: لا زكاة';

  @override
  String get zakatPrices => 'أسعار اليوم والنصاب';

  @override
  String get zakatBasisGold => 'نصاب الذهب (٨٥ جم)';

  @override
  String get zakatBasisSilver => 'نصاب الفضة (٥٩٥ جم)';

  @override
  String get zakatGoldPrice => 'سعر جرام الذهب عيار ٢٤';

  @override
  String get zakatSilverPrice => 'سعر جرام الفضة';

  @override
  String get zakatAssets => 'ما تملكه';

  @override
  String get zakatCash => 'النقد والأرصدة البنكية';

  @override
  String get zakatCashHint => 'ما مرّ عليه حول هجري كامل';

  @override
  String get zakatSilver => 'الفضة (بالجرام)';

  @override
  String get zakatTrade => 'عروض التجارة';

  @override
  String get zakatTradeHint => 'بقيمة البيع اليوم';

  @override
  String get zakatOwed => 'ديون لك مرجوّة السداد';

  @override
  String get zakatLiabilities => 'ما عليك';

  @override
  String get zakatDebts => 'ديون حالّة عليك';

  @override
  String get zakatDebtsHint => 'تُخصم من المال';

  @override
  String get zakatDisclaimer =>
      'تقدير مبسّط وليس فتوى. في بعض المسائل خلاف بين العلماء، كزكاة الحليّ المستعمل وتقدير النصاب؛ فاسأل من تثق في علمه عن حالتك. لا يُحفظ شيء مما تكتبه.';

  @override
  String zakatWealth(String amount) {
    return 'المال الخاضع للزكاة: $amount';
  }

  @override
  String zakatNisab(String amount) {
    return 'النصاب: $amount';
  }

  @override
  String zakatGold(String karat) {
    return 'ذهب عيار $karat (بالجرام)';
  }

  @override
  String get prayerRemaining => 'الوقت المتبقي';

  @override
  String prayerIn(String time) {
    return 'بعد $time';
  }

  @override
  String prayerSince(String time) {
    return 'منذ $time';
  }

  @override
  String get offlineBanner => 'أنت غير متصل. المحتوى المحفوظ يعمل كالمعتاد.';

  @override
  String get errorReportTitle => 'تقرير الأخطاء';

  @override
  String get errorReportNone => 'لم تُسجَّل أخطاء';

  @override
  String get errorReportPrivacy =>
      'محفوظ على هاتفك فقط. شاركه مع المطوّر إن أردت؛ لا يُرسل شيء تلقائيًا.';

  @override
  String get errorReportShare => 'مشاركة التقرير';

  @override
  String get errorReportClear => 'مسح';

  @override
  String errorReportCount(String count) {
    return '$count مسجّلة على هاتفك';
  }

  @override
  String get downloadsStoriesTab => 'القصص';

  @override
  String get downloadsLibraryTab => 'المكتبة';

  @override
  String get firstRunAccountTitle => 'مرحبًا بك في مدار الهدى';

  @override
  String get firstRunAccountBody =>
      'سجّل الدخول لتحفظ تقدّمك في الصلاة والأكاديمية والختمة وتنقله إلى أي جهاز. يمكنك البدء كضيف وتسجيل الدخول لاحقًا.';

  @override
  String get firstRunContinueAsGuest => 'المتابعة كضيف';

  @override
  String get firstRunGoogleOpening => 'جارٍ فتح تسجيل الدخول باستخدام Google…';

  @override
  String get firstRunLookTitle => 'اختر اللغة والمظهر';

  @override
  String get firstRunNext => 'التالي';

  @override
  String get firstRunNotificationsTitle => 'التنبيهات';

  @override
  String get firstRunNotificationsBody =>
      'اختر تذكيرات الصلاة والأذكار وغيرها. تُضبط التذكيرات على هاتفك ويمكنك تغييرها في أي وقت من الإعدادات.';

  @override
  String get firstRunNotificationsAllow => 'فعّل التذكيرات وابدأ';

  @override
  String get firstRunLocationBody =>
      'موقعك يعطيك مواقيت صلاة دقيقة واتجاه القبلة أينما كنت، ويبقى على هاتفك فقط. ويمكنك اختيار مدينة لاحقًا بدلًا منه.';

  @override
  String get firstRunSelectAll => 'تحديد الكل';

  @override
  String get firstRunClearAll => 'إلغاء الكل';

  @override
  String get firstRunStart => 'ابدأ';

  @override
  String get feedbackTitle => 'أبلغ عن مشكلة أو اقترح';

  @override
  String get feedbackSettingsSubtitle =>
      'أخبرنا بما لا يعمل أو بما تتمنى إضافته';

  @override
  String get feedbackIntro =>
      'تصل رسالتك مباشرة إلى فريق التطبيق. شكرًا لمساعدتك في تحسين «مدار الهدى».';

  @override
  String get feedbackProblem => 'مشكلة';

  @override
  String get feedbackSuggestion => 'اقتراح';

  @override
  String get feedbackProblemHint => 'ماذا حدث، وفي أي شاشة؟';

  @override
  String get feedbackSuggestionHint => 'ما الذي تتمنى أن تراه؟';

  @override
  String get feedbackContact => 'بريدك أو رقمك للرد (اختياري)';

  @override
  String get feedbackPrivacy => 'لا يُرسل إلا ما تكتبه ورقم نسخة التطبيق.';

  @override
  String get feedbackSend => 'إرسال';

  @override
  String get feedbackThanks => 'شكرًا لك، وصلت رسالتك.';

  @override
  String get feedbackDone => 'تم';

  @override
  String get feedbackTooShort => 'اكتب تفاصيل أكثر قليلًا أولًا.';

  @override
  String get feedbackTooMany =>
      'أرسلت عدة رسائل مؤخرًا. حاول مرة أخرى بعد ساعة.';

  @override
  String get feedbackFailed => 'تعذّر الإرسال. تحقق من الاتصال وحاول مرة أخرى.';

  @override
  String get namesTitle => 'أسماء الله الحسنى';

  @override
  String get namesSubtitle => 'الأسماء ومعانيها وأدلتها';

  @override
  String get namesSearch => 'ابحث عن اسم أو معنى';

  @override
  String get namesComingSoon => 'سيُضاف شرح الأسماء الحسنى قريبًا.';

  @override
  String get namesVerseReference => 'الأعراف ١٨٠';

  @override
  String get namesMeaning => 'المعنى';

  @override
  String get namesEvidence => 'الدليل';

  @override
  String get namesSource => 'المصدر';

  @override
  String get namesDescription => 'الشرح';

  @override
  String get namesImpact => 'أثر الإيمان بالاسم';

  @override
  String get namesDua => 'الدعاء';

  @override
  String namesPosition(String number, String total) {
    return 'الاسم $number من $total';
  }

  @override
  String get namesCopied => 'تم النسخ';

  @override
  String recitationResumeVerse(String surah, String ayah) {
    return 'أكمل سورة $surah من الآية $ayah';
  }

  @override
  String recitationResumeTime(String surah, String time) {
    return 'أكمل سورة $surah من $time';
  }

  @override
  String iqamaOf(String prayer) {
    return 'إقامة $prayer';
  }

  @override
  String iqamaIn(String time) {
    return 'الإقامة بعد $time';
  }

  @override
  String iqamaAt(String time) {
    return 'الإقامة $time';
  }

  @override
  String get iqamaSettingsTitle => 'الفرق بين الأذان والإقامة';

  @override
  String get iqamaSettingsHint =>
      'القيم الافتراضية حسب بلدك، ويمكنك تعديل كل صلاة. صلاة الجمعة بلا عدّاد إقامة.';

  @override
  String iqamaMinutes(String minutes) {
    return '$minutes دقيقة';
  }

  @override
  String get iqamaNone => 'بلا إقامة';

  @override
  String get iqamaReset => 'استعادة القيم الافتراضية';

  @override
  String get remindersBeforeIqama => 'قبل الإقامة';

  @override
  String get remindersBeforeIqamaSubtitle => 'قبلها بدقيقتين';

  @override
  String reminderIqamaTitle(String prayer) {
    return 'إقامة $prayer بعد دقيقتين';
  }

  @override
  String get reminderIqamaBody => 'استعد للصلاة';

  @override
  String get learningFormatRead => 'اقرأ';

  @override
  String get learningReadSeries => 'ابدأ القراءة';

  @override
  String get hadithBooksTitle => 'كتب الحديث';

  @override
  String get hadithContinueReading => 'متابعة القراءة';

  @override
  String get hadithChapterVerses => 'الآيات المذكورة';

  @override
  String hadithVerseRef(int count, String surah, String range) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$surah، الآيات $range',
      one: '$surah، الآية $range',
    );
    return '$_temp0';
  }

  @override
  String get hadithChaptersTitle => 'الأبواب';

  @override
  String get hadithAllHadiths => 'كل الأحاديث';

  @override
  String hadithChapterCount(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText أبواب',
      one: 'باب واحد',
    );
    return '$_temp0';
  }

  @override
  String hadithReadProgress(String read, String total) {
    return 'قُرئ $read من $total';
  }

  @override
  String get hadithBookSearchHint => 'ابحث في هذا الكتاب';

  @override
  String get hadithBookNotInstalled => 'هذا الكتاب غير مثبّت على هذا الجهاز.';

  @override
  String get hadithDownloadsTitle => 'تنزيلات الحديث';

  @override
  String get hadithDownloadsIntro =>
      'الكتب المثبّتة تُفتح دون اتصال بالإنترنت. تبقى مفضلتك وتقدمك عند تحديث الكتاب أو حذفه.';

  @override
  String get hadithDownloadsEmpty => 'لا توجد كتب متاحة للتنزيل بعد.';

  @override
  String get hadithDownloadsOffline =>
      'تعذّر تحميل قائمة الكتب. تحقق من الاتصال.';

  @override
  String get hadithDownload => 'تنزيل';

  @override
  String get hadithUpdate => 'تحديث';

  @override
  String get hadithRemoveBook => 'حذف';

  @override
  String hadithRemoveBookTitle(String title) {
    return 'حذف «$title»؟';
  }

  @override
  String get hadithRemoveBookBody =>
      'يُحذف الكتاب من هذا الجهاز. تبقى مفضلتك وتقدمك.';

  @override
  String hadithPackageSize(String size) {
    return 'حجم التنزيل: $size';
  }

  @override
  String hadithInstalledVersion(String version) {
    return 'مثبّت، الإصدار $version';
  }

  @override
  String hadithNewVersion(String version) {
    return 'إصدار جديد $version متاح';
  }

  @override
  String get hadithDownloadFailed =>
      'تعذّر التنزيل. تحقق من الاتصال وحاول مرة أخرى.';

  @override
  String hadithDownloading(String percent) {
    return 'جارٍ التنزيل… $percent';
  }

  @override
  String hadithSourceVersion(String version) {
    return 'الإصدار $version';
  }

  @override
  String get hadithSearchTitle => 'البحث في الأحاديث';

  @override
  String get hadithSearchTextsHint => 'النص أو الراوي أو الرقم أو الشرح…';

  @override
  String hadithSearchInTexts(String query) {
    return 'ابحث في نصوص الأحاديث عن «$query»';
  }

  @override
  String get hadithSearchNoResults =>
      'لا توجد أحاديث مطابقة في الكتب المثبّتة.';

  @override
  String get hadithSearchNoBooks => 'ثبّت كتابًا للبحث في نصوص الأحاديث.';

  @override
  String get hadithSearchMore => 'عرض المزيد';

  @override
  String get hadithFilterBook => 'الكتاب';

  @override
  String get hadithFilterAllBooks => 'كل الكتب';

  @override
  String get hadithFilterGrade => 'الدرجة';

  @override
  String get hadithFilterAuthentic => 'صحيح';

  @override
  String get hadithFilterGood => 'حسن';

  @override
  String get hadithFilterWeak => 'ضعيف';

  @override
  String get hadithFilterFavorites => 'المفضلة فقط';

  @override
  String hadithResultCount(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText نتيجة',
      one: 'نتيجة واحدة',
    );
    return '$_temp0';
  }

  @override
  String hadithRecordNumber(String number) {
    return 'الحديث $number';
  }

  @override
  String hadithNarrator(String name) {
    return 'الراوي: $name';
  }

  @override
  String get hadithGradesTitle => 'درجة الحديث';

  @override
  String hadithGradedBy(String scholar) {
    return 'حكم عليه: $scholar';
  }

  @override
  String get hadithGradesDiffer => 'اختلف العلماء في درجة هذا الحديث.';

  @override
  String get hadithReferencesTitle => 'التخريج والمصادر';

  @override
  String get hadithAlsoIn => 'ورد أيضًا في';

  @override
  String get hadithRelatedTitle => 'أحاديث ذات صلة';

  @override
  String get hadithBookmark => 'إشارة مرجعية';

  @override
  String get hadithRemoveBookmark => 'إزالة الإشارة المرجعية';

  @override
  String get hadithMarkRead => 'تعليم كمقروء';

  @override
  String get hadithMarkedRead => 'مقروء';

  @override
  String get hadithMarkMemorized => 'تعليم كمحفوظ';

  @override
  String get hadithMemorized => 'محفوظ';

  @override
  String get hadithTextSize => 'حجم الخط';

  @override
  String get hadithReportError => 'الإبلاغ عن خطأ';

  @override
  String hadithReportPrefill(String id) {
    return 'بخصوص الحديث $id: ';
  }

  @override
  String get hadithRecordUnavailable => 'هذا الحديث غير متاح على هذا الجهاز.';

  @override
  String get hadithEditorNote => 'ملاحظة المحرر';

  @override
  String get hadithOfTheDay => 'حديث اليوم';

  @override
  String hadithDayAbout(String subject) {
    return 'عن $subject';
  }

  @override
  String get hadithLearningTitle => 'التعلم والمراجعة';

  @override
  String hadithDueToday(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText أحاديث للمراجعة اليوم',
      one: 'حديث واحد للمراجعة اليوم',
    );
    return '$_temp0';
  }

  @override
  String get hadithReviewStart => 'ابدأ المراجعة';

  @override
  String get hadithSectionToMemorize => 'أريد حفظها';

  @override
  String get hadithSectionLearning => 'قيد الحفظ';

  @override
  String get hadithSectionMemorized => 'المحفوظة';

  @override
  String get hadithSectionRead => 'قرأتها مؤخرًا';

  @override
  String get hadithLearningEmpty =>
      'لا شيء هنا بعد. اختر حديثًا للحفظ من صفحته.';

  @override
  String get hadithMemorizeMenu => 'الحفظ';

  @override
  String get hadithMemoNone => 'لا أحفظه';

  @override
  String get hadithMemoPlanned => 'أريد حفظه';

  @override
  String get hadithMemoLearning => 'أحفظه الآن';

  @override
  String get hadithMemoMemorized => 'حفظته';

  @override
  String hadithNextReview(String date) {
    return 'المراجعة التالية: $date';
  }

  @override
  String get hadithRecallTitle => 'الاسترجاع';

  @override
  String get hadithRecallPrompt => 'اذكر الحديث من حفظك، ثم تحقق من نفسك.';

  @override
  String hadithRecallHint(String words) {
    return 'يبدأ بـ: $words';
  }

  @override
  String get hadithRecallShow => 'إظهار الحديث';

  @override
  String get hadithRecallRemembered => 'تذكّرته';

  @override
  String get hadithRecallForgot => 'أحتاج إلى مراجعته';

  @override
  String get hadithRecallDone => 'لا مراجعات أخرى اليوم.';

  @override
  String get hadithRecallNone => 'لا مراجعات مستحقة الآن.';

  @override
  String get hadithNotAvailable => 'هذا الحديث غير متاح على هذا الجهاز.';

  @override
  String get hadithRecallSaveFailed => 'تعذّر حفظ إجابتك. حاول مرة أخرى.';

  @override
  String get hadithRecallLoadFailed => 'تعذّر فتح هذا الحديث.';

  @override
  String get hadithRecallRetry => 'إعادة المحاولة';

  @override
  String get hadithOpenFull => 'فتح الحديث';

  @override
  String get hadithCitedInFiqh => 'مذكور في الفقه المقارن';

  @override
  String get remindersHadithOfDay => 'حديث اليوم';

  @override
  String remindersHadithOfDaySubtitle(String time) {
    return 'حديث من الكتب المثبّتة عندك الساعة $time';
  }

  @override
  String get hadithTabBooks => 'كتب الحديث';

  @override
  String get hadithTabTopics => 'الموضوعات';

  @override
  String get hadithBookOffline => 'متاح بلا إنترنت';

  @override
  String get hadithBookOnlineOnly => 'للقراءة عبر الإنترنت';

  @override
  String get hadithBookUpdateAvailable => 'تحديث متاح';

  @override
  String get hadithBooksOfflineNote =>
      'لا يوجد اتصال. تُعرض الكتب المحمّلة فقط.';

  @override
  String get hadithBooksEmpty => 'لا توجد كتب منشورة بعد.';

  @override
  String get hadithReadingOnlineNote =>
      'تقرأ هذا الكتاب عبر الإنترنت. نزّله لتقرأه بلا اتصال.';

  @override
  String get hadithBookNoDownload => 'لا يوجد تنزيل متاح لهذا الكتاب بعد.';

  @override
  String hadithLastRead(String number) {
    return 'آخر قراءة: حديث $number';
  }

  @override
  String get hadithErrorEmpty =>
      'هذا التنزيل لا يحتوي على أي حديث، لذلك لم يُثبَّت.';

  @override
  String get hadithErrorChecksum =>
      'الملف المنزَّل تالف أو غير مطابق. حاول مرة أخرى.';

  @override
  String get hadithErrorIncomplete =>
      'انقطع التنزيل وسيُستأنف عند المحاولة مرة أخرى.';

  @override
  String get hadithErrorInvalid =>
      'ملف الكتاب غير صالح فلم يُثبَّت، وبقيت نسختك المثبتة كما هي.';

  @override
  String get hadithErrorUnsupported =>
      'يحتاج هذا الكتاب إلى إصدار أحدث من التطبيق.';

  @override
  String get hadithErrorMismatch => 'الملف ليس الكتاب المعلن عنه فلم يُثبَّت.';

  @override
  String get hadithErrorBase =>
      'يحتاج هذا التحديث إلى نسخة مثبتة مختلفة. نزّل الكتاب كاملًا.';

  @override
  String get hadithErrorNetwork =>
      'لا يوجد اتصال. تحقق من الإنترنت وحاول مرة أخرى.';

  @override
  String get hadithRelatedContent => 'محتوى مرتبط';

  @override
  String get hadithRelationExactNarration => 'الرواية نفسها';

  @override
  String get hadithRelationExcerpt => 'جزء من حديث';

  @override
  String get hadithRelationRelatedNarration => 'رواية قريبة';

  @override
  String get hadithRelationSupportingEvidence => 'دليل مساند';

  @override
  String get hadithRelationThematic => 'موضوع مشترك';

  @override
  String get hadithTargetQuranVerse => 'آية قرآنية';

  @override
  String get hadithTargetTafsir => 'تفسير';

  @override
  String get hadithTargetFiqhIssue => 'مسألة في الفقه المقارن';

  @override
  String get hadithTargetAdhkar => 'أذكار';

  @override
  String get hadithTargetHisn => 'حصن المسلم';

  @override
  String get hadithTargetMerit => 'فضل الذكر';

  @override
  String get hadithTargetArticle => 'مقال';

  @override
  String get hadithTargetLesson => 'درس';

  @override
  String get hadithTargetQuiz => 'اختبار';

  @override
  String get hadithTargetNameOfAllah => 'اسم من أسماء الله';

  @override
  String get hadithTargetSeerahEpisode => 'حلقة من السيرة';

  @override
  String get hadithTargetCompanionStory => 'قصة صحابي';

  @override
  String get hadithTargetHadith => 'حديث';

  @override
  String get hadithRelationUnavailableOffline =>
      'يتوفر عند الاتصال بالإنترنت أو بتثبيت الكتاب.';

  @override
  String hadithRelationEvidence(String text) {
    return 'الدليل: $text';
  }

  @override
  String get hadithRelationNotOnDevice =>
      'هذا المحتوى غير متاح على هذا الجهاز الآن.';

  @override
  String hadithWithdrawnNotice(String titles) {
    return 'سُحب «$titles» من قِبل الناشر وأُزيل من هذا الجهاز. تبقى مفضلتك وتقدمك كما هما.';
  }

  @override
  String get hadithWithdrawnDismiss => 'إخفاء';

  @override
  String get hadithWithdrawnReplaced => 'نسخة مصحَّحة متاحة للتنزيل.';

  @override
  String get hadithNarratorOnly => 'الراوي فقط';

  @override
  String get hadithEditorialNarrators => 'نَسْب الروايات تحريريًا';

  @override
  String get hadithEditorialGlossary => 'المعجم التحريري';

  @override
  String get hadithEditorialEnrichment => 'إضافات تحريرية';

  @override
  String get hadithEditorialExplanation => 'شرح تحريري';

  @override
  String get hadithEditorialBenefit => 'فائدة تحريرية';

  @override
  String get hadithEditorialParallel => 'رواية موازية';

  @override
  String get hadithEditorialTakhrij => 'تخريج تحريري';

  @override
  String get hadithEditorialCollectionGrading =>
      'حكم العالم على إسناد المجموعة';

  @override
  String get hadithEditorialParallelGrading =>
      'حكم العالم على الرواية الموازية';

  @override
  String get hadithEditorialParallelNarrators => 'رواة الرواية الموازية';

  @override
  String get hadithEditorialTranslationClarification => 'إيضاح الترجمة';

  @override
  String get hadithEditorialWarnings => 'تنبيهات تحريرية';

  @override
  String get hadithNarratorCompanion => 'صحابي';

  @override
  String get hadithNarratorTransmitter => 'راوٍ من طبقة لاحقة';

  @override
  String get hadithNarrationVariant => 'طريق الرواية';

  @override
  String get hadithWarningDisputedAuthenticity => 'خلاف في صحة الحديث';

  @override
  String get hadithWarningAttribution => 'اختلاف في النسبة';

  @override
  String get hadithWarningTranslation => 'اختلاف في الترجمة';

  @override
  String get hadithWarningQudsi => 'لم يُتحقق من تصنيفه حديثًا قدسيًا';

  @override
  String get academyContinue => 'أكمل التعلّم';

  @override
  String get academyLevelFND => 'المستوى التأسيسي';

  @override
  String get academyLevelINT => 'المستوى المتوسط';

  @override
  String get academyLevelADV => 'المستوى المتقدم';

  @override
  String academyLessonsProgress(int done, int total) {
    String _temp0 = intl.Intl.pluralLogic(
      total,
      locale: localeName,
      other: '$total درسًا',
      few: '$total دروس',
      two: 'درسين',
      one: 'درس واحد',
    );
    return '$done من $_temp0';
  }

  @override
  String academyLessonCount(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count درسًا',
      few: '$count دروس',
      two: 'درسان',
      one: 'درس واحد',
    );
    return '$_temp0';
  }

  @override
  String get academyTrackAQD => 'العقيدة';

  @override
  String get academyTrackPUR => 'الطهارة';

  @override
  String get academyTrackSAL => 'الصلاة';

  @override
  String get academyTrackFST => 'الصيام';

  @override
  String get academyTrackZAK => 'الزكاة';

  @override
  String get academyTrackHAJ => 'الحج والعمرة';

  @override
  String get academyTrackETH => 'الآداب والأخلاق';

  @override
  String get academyTrackQUR => 'علوم القرآن';

  @override
  String get academyTrackHAD => 'علوم الحديث';

  @override
  String get academyTrackUSL => 'أصول الفقه';

  @override
  String get academyNoLessonsYet => 'لا توجد دروس منشورة في هذا القسم بعد.';

  @override
  String get academyMarkComplete => 'تحديد الدرس كمكتمل';

  @override
  String get academyLessonCompleted => 'مكتمل';

  @override
  String get academyNextLesson => 'الدرس التالي';

  @override
  String get academyPreviousLesson => 'الدرس السابق';

  @override
  String get academyTextSize => 'حجم النص';

  @override
  String get academyLessonUnavailable =>
      'هذا الدرس غير متاح. ربما سُحب أو لم يُنزَّل بعد.';

  @override
  String get academyCouldNotLoad =>
      'تعذّر تحميل الأكاديمية. تحقق من الاتصال وحاول مرة أخرى.';

  @override
  String get academyTakeQuiz => 'ابدأ اختبار الدرس';

  @override
  String get academyQuizTitle => 'اختبار الدرس';

  @override
  String get academySubmitAnswers => 'تسليم الإجابات';

  @override
  String academyScoreLine(int score, int total) {
    return 'الدرجة: $score من $total';
  }

  @override
  String academyPassMarkLine(int mark) {
    return 'درجة النجاح: $mark';
  }

  @override
  String get academyPassed => 'ناجح';

  @override
  String get academyNotPassed => 'لم تنجح بعد';

  @override
  String get academyAnswerCorrect => 'إجابة صحيحة';

  @override
  String get academyAnswerWrong => 'إجابة غير صحيحة';

  @override
  String get academyUnanswered => 'لم تُجَب';

  @override
  String academyCorrectAnswerIs(String answer) {
    return 'الإجابة الصحيحة: $answer';
  }

  @override
  String get academyTryAgain => 'حاول مرة أخرى';

  @override
  String academyQuestionsSkipped(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count سؤالًا يحتاج صيغة لا يعرضها هذا الإصدار بعد، فاستُبعدت.',
      few: '$count أسئلة تحتاج صيغة لا يعرضها هذا الإصدار بعد، فاستُبعدت.',
      two: 'سؤالان يحتاجان صيغة لا يعرضها هذا الإصدار بعد، فاستُبعدا.',
      one: 'سؤال واحد يحتاج صيغة لا يعرضها هذا الإصدار بعد، فاستُبعد.',
    );
    return '$_temp0';
  }

  @override
  String get academyBySkill => 'حسب المهارة';

  @override
  String get academyByLevel => 'حسب المستوى';

  @override
  String get academyByTrack => 'حسب المسار';

  @override
  String get academyExamsHeading => 'الاختبارات';

  @override
  String get academyStartExam => 'ابدأ الاختبار';

  @override
  String academyExamIntro(int count, int mark) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count سؤالًا',
      few: '$count أسئلة',
      two: 'سؤالان',
      one: 'سؤال واحد',
    );
    return '$_temp0. درجة النجاح $mark. يحتاج الاختبار إلى اتصال بالإنترنت، ونتيجتك تُحفظ مع تقدمك.';
  }

  @override
  String get academyExamOffline =>
      'يحتاج الاختبار إلى اتصال بالإنترنت. إجاباتك محفوظة على هذا الجهاز؛ اتصل وحاول مرة أخرى.';

  @override
  String get academyExamUnavailable => 'الاختبار غير متاح الآن.';

  @override
  String get academyExamRejected =>
      'تعذّر قبول الإجابات. راجعها وأرسلها مرة أخرى.';

  @override
  String get academyViewProgress => 'تقدّمي';

  @override
  String get academyProgressTitle => 'تقدّمي';

  @override
  String academyLessonsCompletedLine(int done, int total) {
    String _temp0 = intl.Intl.pluralLogic(
      total,
      locale: localeName,
      other: '$total درسًا منشورًا',
      few: '$total دروس منشورة',
      two: 'درسين منشورين',
      one: 'درس منشور',
    );
    return 'أتممتَ $done من $_temp0';
  }

  @override
  String academyQuizzesPassedLine(int count) {
    return 'اختبارات الدروس الناجحة: $count';
  }

  @override
  String academyExamsPassedLine(int count) {
    return 'الاختبارات الناجحة: $count';
  }

  @override
  String get academyAchievementsHeading => 'الإنجازات';

  @override
  String get academyAchievementfirstlesson => 'أول درس مكتمل';

  @override
  String get academyAchievementtenlessons => '10 دروس مكتملة';

  @override
  String get academyAchievementfiftylessons => '50 درسًا مكتملًا';

  @override
  String get academyAchievementfirstquizpassed => 'أول اختبار ناجح';

  @override
  String get academyAchievementfirsttrackcomplete => 'أول مسار مكتمل';

  @override
  String get academyAchievementfirstlevelcomplete => 'أول مستوى مكتمل';

  @override
  String get academyAchievementfirstexampassed =>
      'أول اختبار ناجح في الامتحانات';

  @override
  String get academyNoAchievementsYet => 'تظهر الإنجازات مع تقدّمك في الدراسة.';

  @override
  String get academyCertificatesHeading => 'الشهادات';

  @override
  String get academyNoCertificatesYet =>
      'انجح في أحد الاختبارات لتتمكن من إصدار شهادة.';

  @override
  String academyCertificateTrack(String name) {
    return 'المسار: $name';
  }

  @override
  String academyCertificateLevel(String name) {
    return 'المستوى $name';
  }

  @override
  String get academyCertificateAcademy => 'المنهج الكامل';

  @override
  String get academyIssueCertificate => 'إصدار الشهادة';

  @override
  String get academyCertificateNameLabel => 'الاسم على الشهادة (اختياري)';

  @override
  String academyCertificateIssuedOn(String date) {
    return 'صدرت في $date';
  }

  @override
  String get academyCertificateLocalNote =>
      'صدرت على هذا الجهاز. هي سجل دراسة ذاتية، وليست إجازة ولا شهادة معتمدة ولا فتوى، ولا يمكن التحقق منها مركزيًا.';

  @override
  String get academyCancel => 'إلغاء';

  @override
  String get academyShareCertificate => 'مشاركة أو حفظ PDF';

  @override
  String get academyPreviewCertificate => 'عرض الشهادة';

  @override
  String get academyCertificateIssueFailed =>
      'تعذّر إصدار الشهادة. حاول مرة أخرى.';

  @override
  String get academyShareFailed => 'تعذّرت مشاركة الشهادة على هذا الجهاز.';

  @override
  String get academyLessonUpdated => 'تم تحديث الدرس منذ قراءتك له';

  @override
  String get academyOfflineTitle => 'نسخة الأكاديمية دون اتصال';

  @override
  String get academyOfflineBody =>
      'تُحفظ الدروس عند فتحها. يمكنك تنزيل كل الدروس والأنشطة والاختبارات القصيرة للقراءة دون اتصال. تحتاج الامتحانات والتسجيلات إلى الإنترنت.';

  @override
  String academyCacheSize(String size) {
    return 'النسخة المحفوظة: $size';
  }

  @override
  String get academyRefreshNow => 'تنزيل جميع الدروس';

  @override
  String get academyClearCopy => 'حذف النسخة المحفوظة';

  @override
  String get academyClearConfirm =>
      'حذف النسخة المحفوظة من الأكاديمية؟ يبقى تقدّمك كما هو. وبدون اتصال لن تُفتح الدروس حتى تتصل من جديد.';

  @override
  String get academyCopyCleared => 'حُذفت النسخة المحفوظة.';

  @override
  String get academyMediaTitle => 'استمع وشاهد';

  @override
  String get academyMediaAudio => 'صوت';

  @override
  String get academyMediaVideo => 'فيديو';

  @override
  String get academyMediaPlay => 'تشغيل';

  @override
  String get academyMediaSave => 'حفظ للاستخدام بدون إنترنت';

  @override
  String get academyMediaRemove => 'حذف النسخة المحفوظة';

  @override
  String get academyMediaFailed =>
      'تعذّر تشغيل هذا الملف. تحقق من الاتصال وحاول مرة أخرى.';

  @override
  String get academyMediaSaveFailed => 'تعذّر حفظ هذا الملف.';

  @override
  String get academyLinksTitle => 'روابط ذات صلة';

  @override
  String academyLinkQuran(String ref) {
    return 'القرآن $ref';
  }

  @override
  String academyLinkHadith(String ref) {
    return 'حديث $ref';
  }

  @override
  String academyLinkFiqh(String ref) {
    return 'مسألة فقهية $ref';
  }

  @override
  String academyLinkAdhkar(String ref) {
    return 'ذكر $ref';
  }

  @override
  String academyLinkArticle(String ref) {
    return 'مقال $ref';
  }

  @override
  String academyLinkStory(String ref) {
    return 'قصة $ref';
  }

  @override
  String get academyActivitiesHeading => 'تدريب';

  @override
  String get academyActivityPick => 'اختر…';

  @override
  String get academyActivityCheck => 'تحقّق من إجاباتي';

  @override
  String academyStepsDone(int done, int total) {
    return 'اكتمل $done من $total';
  }

  @override
  String academyActivityResult(int correct, int total) {
    return '$correct من $total صحيحة';
  }

  @override
  String get academyActivityNotGraded =>
      'تدريب فقط: لا يُحتسب بدرجة ولا يدخل في أي شهادة.';

  @override
  String get academyActivityShowKey => 'أظهر الإجابة النموذجية';

  @override
  String get academyActivityMarkDone => 'تمّ';

  @override
  String get academyActivityDone => 'مكتمل';

  @override
  String get academyMediaSubtitles => 'ترجمة نصية';

  @override
  String get academyActivityDragHint =>
      'اسحب كل عنصر إلى مجموعته، أو اختر مجموعته من القائمة تحته.';

  @override
  String get academyActivityOrderHint =>
      'اسحب العناصر لترتيبها، أو حرّكها بزر السهم.';

  @override
  String get academyActivityMoveUp => 'تحريك لأعلى';

  @override
  String get academyActivityRetry => 'حاول مرة أخرى';

  @override
  String get academyActivityYourAnswer => 'إجابتك';

  @override
  String get academyActivityReflectionPrivate =>
      'يبقى هذا على هذه الشاشة فقط: لا يُحفظ ولا يُرسل إلى أي مكان.';

  @override
  String get academyActivityOpenNote =>
      'نشاط مفتوح: لا يُصحَّح آليًا. اكتب إجابتك ثم علِّمه مكتملًا.';

  @override
  String get academyActivityOpenNoteModel =>
      'نشاط مفتوح: لا يُصحَّح آليًا. اكتب إجابتك ثم قارنها بالإجابة النموذجية.';

  @override
  String get academyActivitySavedOnDevice =>
      'ما تكتبه يُحفظ على هذا الجهاز، وفي حسابك إذا اخترت حفظ تقدمك فيه.';

  @override
  String get academyActivityHideKey => 'أخفِ الإجابة النموذجية';

  @override
  String get academyActivityModelHeading => 'الإجابة النموذجية';

  @override
  String get academyActivityFillHint =>
      'اكتب الكلمة أو العبارة الناقصة في كل خانة.';

  @override
  String get academyActivityRight => 'صحيح';

  @override
  String get academyActivityWrong => 'ليس صحيحًا بعد';

  @override
  String academyActivityAnswerNumber(int number) {
    return 'إجابتك عن السؤال $number';
  }

  @override
  String get academyReviewTile => 'المراجعة اليومية';

  @override
  String academyReviewDue(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count بطاقات مستحقة اليوم',
      one: 'بطاقة واحدة مستحقة اليوم',
      zero: 'لا بطاقات مستحقة اليوم',
    );
    return '$_temp0';
  }

  @override
  String get academyReviewTitle => 'المراجعة اليومية';

  @override
  String get academyReviewShowAnswer => 'أظهر الجواب';

  @override
  String get academyReviewRemembered => 'تذكّرتها';

  @override
  String get academyReviewForgot => 'نسيتها';

  @override
  String academyReviewProgress(int index, int total) {
    return 'البطاقة $index من $total';
  }

  @override
  String get academyReviewFinished =>
      'انتهت مراجعة اليوم. البطاقات التي أخطأت فيها تعود أولًا.';

  @override
  String get academyReviewNothing => 'لا توجد بطاقات مستحقة اليوم.';

  @override
  String get academyReviewNeedsApp =>
      'المراجعة اليومية تحفظ جدولها على هذا الجهاز، لذلك تحتاج إلى التطبيق ولا تعمل في المتصفح.';

  @override
  String get academyExamTooMany =>
      'طلبات الاختبار من هذا الاتصال كثيرة. انتظر بضع دقائق ثم حاول مجددًا.';

  @override
  String get academyTrackStatusDone => 'مكتمل';

  @override
  String get academyTrackStatusByExam => 'اجتزته بالاختبار';

  @override
  String get academyTrackStatusCurrent => 'أنت هنا';

  @override
  String get academyTrackStatusOpen => 'مفتوح';

  @override
  String get academyTrackStatusLocked => 'مقفل';

  @override
  String academyLevelPathHeading(String level) {
    return 'مسار $level';
  }

  @override
  String get academyInOrder => 'بالترتيب';

  @override
  String academyTracksCleared(String done, String total) {
    return '$done من $total مسارات';
  }

  @override
  String academyLessonOf(String index, String total) {
    return 'الدرس $index من $total';
  }

  @override
  String academyLessonNumber(String index) {
    return 'الدرس $index';
  }

  @override
  String get academyContinueLesson => 'تابع الدرس';

  @override
  String academySkipByExamLink(String track) {
    return 'تعرف المادة؟ امتحن مسار $track لتتخطّاه';
  }

  @override
  String get academySkipTrackTitle => 'تخطَّ المسار بالاختبار';

  @override
  String academySkipTrackBody(String track, String next) {
    return 'انجح في اختبار $track ليُفتح مسار $next مباشرة.';
  }

  @override
  String academySkipTrackBodyLast(String track) {
    return 'انجح في اختبار $track لتجتاز هذا المسار.';
  }

  @override
  String academyLessonLockedTitle(String index) {
    return 'الدرس $index مقفل';
  }

  @override
  String get academyLessonLockedBody =>
      'الدروس تُفتح بالترتيب. أكمل الدرس الذي قبله أو انجح في اختباره القصير، فيُفتح هذا الدرس.';

  @override
  String get academyNeededNow => 'المطلوب الآن';

  @override
  String academyGoToLesson(String index) {
    return 'اذهب إلى الدرس $index';
  }

  @override
  String get academyOrTakeTrackExam => 'أو امتحن المسار لتتخطّاه';

  @override
  String academyTrackLockedTitle(String track) {
    return 'مسار $track مقفل';
  }

  @override
  String academyTrackLockedBody(String track, String previous) {
    return 'يُفتح مسار $track بعد مسار $previous، بإحدى طريقتين:';
  }

  @override
  String academyWayFinishLessons(String track) {
    return 'أكمل دروس $track';
  }

  @override
  String academyWayPassExam(String track) {
    return 'أو انجح في اختبار $track';
  }

  @override
  String academyContinueTrack(String track) {
    return 'تابع $track';
  }

  @override
  String academyTakeTrackExam(String track) {
    return 'امتحن مسار $track';
  }

  @override
  String academyLevelLockedBody(String level, String previous) {
    return 'يُفتح $level حين تُتم مسارات $previous كلها، بالدروس أو باختباراتها.';
  }

  @override
  String get academyExamLockedNote =>
      'يُفتح هذا الاختبار مع مساره. أكمل المسار الذي قبله أولًا.';

  @override
  String get academyExamIfPassTitle => 'إن نجحت';

  @override
  String get academyExamIfPass =>
      'يُحتسب المسار مجتازًا ويُفتح المسار التالي فورًا، وتبقى دروسه كلها مفتوحة للقراءة.';

  @override
  String get academyExamIfFailTitle => 'إن لم تنجح';

  @override
  String get academyExamIfFail =>
      'لا تخسر شيئًا: يبقى تقدّمك في الدروس كما هو، ويمكنك المحاولة مجددًا فورًا.';

  @override
  String get academyOpenedNow => 'فُتح الآن';

  @override
  String get academyExamProgressKept =>
      'تقدّمك في الدروس محفوظ. حاول مجددًا متى شئت.';

  @override
  String get academyNextLockedHint =>
      'أكمل هذا الدرس أو انجح في اختباره القصير ليُفتح الدرس التالي.';

  @override
  String get academyFinalLocked => 'يُفتح بعد المستويات الثلاثة';

  @override
  String academyTrackPosition(String level, String index, String total) {
    return '$level، المسار $index من $total';
  }

  @override
  String get academyLevelShortFND => 'التأسيسي';

  @override
  String get academyLevelShortINT => 'المتوسط';

  @override
  String get academyLevelShortADV => 'المتقدم';

  @override
  String get homeContinueTitle => 'تابع من حيث توقفت';

  @override
  String get adhkarSectionsTitle => 'الأقسام';

  @override
  String get tasbihStatToday => 'اليوم';

  @override
  String get tasbihStatTotal => 'الإجمالي';

  @override
  String get searchFilterAll => 'الكل';

  @override
  String get searchFilterQuran => 'القرآن';

  @override
  String get academyAccountPromptTitle => 'سجّل الدخول بحسابك';

  @override
  String get academyAccountPromptBody =>
      'سجّل الدخول بحساب Google لتحفظ دروسك ونتائجك وشهاداتك وتجدها على أي جهاز. لا يُرفع شيء قبل أن توافق.';

  @override
  String get academyAccountPromptLater => 'ليس الآن';

  @override
  String academyTrackExamName(String track) {
    return 'اختبار مسار $track';
  }

  @override
  String academyLevelFinalName(String level) {
    return 'الاختبار النهائي: $level';
  }

  @override
  String get academyFinalName => 'الاختبار النهائي للأكاديمية';

  @override
  String get academyExamGenericName => 'الاختبار';

  @override
  String get academyQuizCompletesLesson => 'اجتزه ويكتمل الدرس تلقائيًا';

  @override
  String get academyRetakeQuiz => 'إعادة اختبار الدرس';

  @override
  String get academyLessonDoneNote => 'أحسنت، أنهيت هذا الدرس';

  @override
  String get academyMarkCompleteHint => 'بعد أن تقرأ الدرس وتستمع إليه';

  @override
  String get academyStartExamHint => 'يحتاج إلى اتصال بالإنترنت';

  @override
  String get loadingLabel => 'جارٍ التحميل';

  @override
  String get academyMediaSaved => 'محفوظ على الجهاز';

  @override
  String get academyExamNotFound => 'هذا الامتحان غير موجود في التطبيق.';

  @override
  String get academyExamNotPublished => 'هذا الامتحان غير متاح حاليًا.';

  @override
  String get academyExamVersionGone =>
      'حُدِّث هذا الامتحان ولم تعد النسخة التي كنت تجيب عنها متاحة. ابدأ محاولة جديدة.';

  @override
  String get academyExamNotReady =>
      'هذا الامتحان قيد الإعداد ولا يمكن أداؤه بعد.';

  @override
  String get academyExamAttemptGone =>
      'لم يعد ممكنًا تسليم هذه المحاولة: انتهت مدتها أو لم يُتعرَّف عليها. ابدأ محاولة جديدة.';

  @override
  String get academyExamAlreadySubmitted =>
      'سُلِّمت هذه المحاولة من قبل. ابدأ محاولة جديدة إن أردت الإعادة.';

  @override
  String get academyExamServerError =>
      'حدث خطأ في الخادم. إجاباتك محفوظة على هذا الجهاز؛ حاول مرة أخرى بعد قليل.';

  @override
  String get academyExamResumed =>
      'تكمل محاولة بدأتها من قبل، وإجاباتك محفوظة على هذا الجهاز.';

  @override
  String get academyChooseAllThatApply => 'اختر كل الإجابات الصحيحة.';

  @override
  String get academyPutInOrder => 'رتّب العناصر بالترتيب الصحيح.';

  @override
  String get academyMatchItems => 'صِل كل عنصر بما يناسبه.';

  @override
  String get academyMoveUp => 'تحريك لأعلى';

  @override
  String get academyMoveDown => 'تحريك لأسفل';

  @override
  String get academyKeepThisOrder => 'اعتمد هذا الترتيب إجابةً';

  @override
  String get academyChooseMatch => 'اختر';

  @override
  String get reminderActionPrayerTimes => 'مواقيت الصلاة';

  @override
  String get reminderActionOpenMushaf => 'افتح المصحف';

  @override
  String get reminderActionLater => 'لاحقًا';

  @override
  String get reminderActionContinueReading => 'أكمل القراءة';

  @override
  String get reminderActionStartReview => 'ابدأ المراجعة';

  @override
  String get reminderWirdTitle => 'وردك اليومي';

  @override
  String reminderWirdBody(String pages) {
    return 'باقي $pages صفحة لورد اليوم';
  }

  @override
  String get reminderReviewTitle => 'حان موعد المراجعة';

  @override
  String reminderReviewBody(String cards) {
    return '$cards بطاقة تنتظر مراجعتك اليوم';
  }

  @override
  String reminderStreakTitle(String days) {
    return 'سلسلتك $days يومًا';
  }

  @override
  String get reminderStreakBody => 'اقرأ صفحة واحدة اليوم كي لا تنقطع السلسلة';

  @override
  String get reminderAyahTitle => 'آية اليوم';

  @override
  String get remindersQuranSection => 'القرآن';

  @override
  String get remindersWird => 'الورد اليومي';

  @override
  String remindersWirdSubtitle(String time) {
    return 'الساعة $time إن لم تُكمل صفحات اليوم';
  }

  @override
  String get remindersWirdChange => 'غيّر موعد الورد';

  @override
  String get remindersAyahOfDay => 'آية اليوم';

  @override
  String remindersAyahOfDaySubtitle(String time) {
    return 'كل صباح الساعة $time';
  }

  @override
  String get remindersLearningSection => 'التعلّم';

  @override
  String get remindersReview => 'موعد المراجعة';

  @override
  String remindersReviewSubtitle(String time) {
    return 'الساعة $time عند وجود بطاقات مستحقة';
  }

  @override
  String get remindersStreak => 'حافظ على السلسلة';

  @override
  String remindersStreakSubtitle(String time) {
    return 'الساعة $time إن لم تقرأ شيئًا بعد';
  }

  @override
  String get reminderJumuahTitle => 'صلاة الجمعة بعد ساعة';

  @override
  String get reminderJumuahBody => 'استعد لصلاة الجمعة';

  @override
  String get reminderFridayHourTitle => 'قبل مغرب الجمعة';

  @override
  String get reminderFridayHourBody => 'دقائق للدعاء';

  @override
  String get reminderQiyamTitle => 'الثلث الأخير من الليل';

  @override
  String get reminderQiyamBody => 'وقت قيام الليل والدعاء';

  @override
  String get reminderDuhaTitle => 'صلاة الضحى';

  @override
  String get reminderDuhaBody => 'وقتها ممتد حتى قُبيل الظهر';

  @override
  String get reminderSeasonDhulHijjahTitle => 'العشر من ذي الحجة';

  @override
  String get reminderSeasonDhulHijjahBody =>
      'تبدأ اليوم العشر الأوائل من ذي الحجة';

  @override
  String get reminderSeasonArafahTitle => 'يوم عرفة';

  @override
  String get reminderSeasonArafahBody => 'تذكير بالدعاء في هذا اليوم';

  @override
  String get reminderSeasonEidFitrTitle => 'عيد فطر مبارك';

  @override
  String get reminderSeasonEidAdhaTitle => 'عيد أضحى مبارك';

  @override
  String get reminderSeasonEidBody => 'تأكد من موعد صلاة العيد في مسجدك';

  @override
  String get reminderSeasonLastTenTitle => 'ليلة وترية من العشر الأواخر';

  @override
  String get reminderSeasonLastTenBody => 'ليلة للقيام والدعاء';

  @override
  String get reminderSeasonRamadanTitle => 'رمضان على الأبواب';

  @override
  String get reminderSeasonRamadanBody => 'استعد لشهر الصيام والقرآن';

  @override
  String get remindersWorshipSection => 'الجمعة والليل';

  @override
  String get remindersFriday => 'يوم الجمعة';

  @override
  String get remindersFridaySubtitle => 'قبل الصلاة بساعة، وقبل المغرب';

  @override
  String get remindersQiyam => 'الثلث الأخير من الليل';

  @override
  String get remindersQiyamSubtitle => 'يُحسب من المغرب والفجر كل ليلة';

  @override
  String get remindersDuha => 'صلاة الضحى';

  @override
  String get remindersDuhaSubtitle => 'في منتصف ما بين الشروق والظهر';

  @override
  String get remindersSeasons => 'المواسم';

  @override
  String get remindersSeasonsSubtitle =>
      'العشر من ذي الحجة، وعرفة، والعيدان، والعشر الأواخر من رمضان، بحسب تقويم أم القرى';

  @override
  String get widgetStyleTitle => 'شكل الودجت';

  @override
  String get widgetStyleViolet => 'بنفسجي';

  @override
  String get widgetStyleAdaptive => 'حسب النظام';

  @override
  String get widgetOfTime => 'من الوقت';

  @override
  String get widgetVerseOfDay => 'آية اليوم';

  @override
  String get widgetTapVerse => 'اضغط لفتح الآية في المصحف';

  @override
  String get widgetFeaturedContent => 'اختيار اليوم';

  @override
  String get widgetOpenContent => 'عرض المحتوى';

  @override
  String get widgetOpenLink => 'فتح الرابط';

  @override
  String get widgetContentEmpty => 'لا يوجد محتوى مختار الآن.';

  @override
  String get widgetShortcutMushaf => 'المصحف';

  @override
  String get widgetShortcutQibla => 'القبلة';

  @override
  String get widgetShortcutAdhkar => 'الأذكار';

  @override
  String get widgetShortcutAcademy => 'الأكاديمية';

  @override
  String get tafsirChoose => 'التفسير';

  @override
  String get tafsirCompare => 'مقارنة';

  @override
  String get tafsirCompareWith => 'قارن مع';

  @override
  String get tafsirCloseCompare => 'إغلاق المقارنة';

  @override
  String get tafsirNotDownloaded => 'غير محمّل؛ يُقرأ عبر الإنترنت';

  @override
  String get tafsirDownload => 'تحميل';

  @override
  String get tafsirUpdate => 'تحديث';

  @override
  String get tafsirRemoveDownload => 'حذف التحميل';

  @override
  String tafsirDownloading(String percent) {
    return 'جارٍ التحميل $percent';
  }

  @override
  String get tafsirPause => 'إيقاف مؤقت';

  @override
  String get tafsirResume => 'استئناف';

  @override
  String get tafsirRetry => 'إعادة المحاولة';

  @override
  String get tafsirCancel => 'إلغاء';

  @override
  String tafsirPassage(String from, String to) {
    return 'يغطي هذا التفسير الآيات $from–$to';
  }

  @override
  String get tafsirEdited => 'عدّله الناشر';

  @override
  String tafsirSource(String source) {
    return 'المصدر: $source';
  }

  @override
  String get tafsirPreviousVerse => 'الآية السابقة';

  @override
  String get tafsirShare => 'مشاركة التفسير';

  @override
  String get tafsirNextVerse => 'الآية التالية';

  @override
  String get tafsirSearch => 'البحث في هذا التفسير';

  @override
  String get tafsirSearchHint => 'حرفان على الأقل';

  @override
  String get tafsirSearchEmpty => 'لا نتيجة في هذا التفسير.';

  @override
  String tafsirSearchTotal(String count) {
    return '$count نتيجة';
  }

  @override
  String get tafsirManagerTitle => 'تحميل التفاسير';

  @override
  String get tafsirManagerIntro =>
      'حمّل التفسير مرة واحدة ثم اقرأه دون اتصال. لا تُضمَّن قواعد البيانات داخل التطبيق.';

  @override
  String tafsirSize(String size, String unpacked) {
    return 'التحميل $size، $unpacked بعد فك الضغط';
  }

  @override
  String tafsirInstalledVersion(String version) {
    return 'الإصدار المثبّت $version';
  }

  @override
  String get tafsirWifiOnly => 'التحميل عبر Wi-Fi فقط';

  @override
  String get tafsirNotEnoughSpace => 'لا توجد مساحة كافية لهذا التفسير.';

  @override
  String get tafsirChecksumFailed =>
      'الملف المحمّل لا يطابق بصمته؛ لم يُثبَّت شيء.';

  @override
  String get tafsirCorruptFile =>
      'قاعدة البيانات المحمّلة تالفة؛ النسخة السابقة ما زالت مستخدمة.';

  @override
  String get tafsirOpenManager => 'إدارة تحميل التفاسير';

  @override
  String get tafsirContinue => 'متابعة قراءة التفسير';

  @override
  String get tafsirNoBooks => 'لا يوجد تفسير منشور بعد.';

  @override
  String get tafsirTextSmaller => 'تصغير الخط';

  @override
  String get tafsirTextLarger => 'تكبير الخط';

  @override
  String lessonReadingTime(int count, String countText) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'نحو $countText دقيقة قراءة',
      few: 'نحو $countText دقائق قراءة',
      two: 'نحو دقيقتين قراءة',
      one: 'نحو دقيقة قراءة',
    );
    return '$_temp0';
  }

  @override
  String lessonSessionContext(String journey, String number) {
    return '$journey، الجلسة $number';
  }

  @override
  String get lessonNotesAndSources => 'الهوامش والمصادر';

  @override
  String get storySources => 'للأهل: مصادر الحكاية';

  @override
  String get storyTryAgain => 'قرّبت! جرّب تاني.';

  @override
  String get storyMarkRead => 'قرأنا الحكاية';

  @override
  String get storyRead => 'قرأتم هذه الحكاية';

  @override
  String get lessonBackToText => 'العودة إلى موضع الهامش';

  @override
  String lessonNoteLabel(String number) {
    return 'الهامش $number';
  }

  @override
  String get lessonQuranFallback => 'القرآن';

  @override
  String get lessonRelatedHeading => 'مواد مرتبطة (اختيارية، بعد الدرس)';

  @override
  String get academyMadeHeading => 'المزيد للدراسة';

  @override
  String academyMadeSubjects(String level) {
    return 'مواد أخرى في $level';
  }

  @override
  String get academyMadeOptional => 'اختياري';

  @override
  String academyMadeLockedTitle(String name) {
    return '$name مغلق الآن';
  }

  @override
  String get academyMadeLockedBody => 'أكمل ما يلي أولًا فيُفتح:';

  @override
  String academyMadeAlso(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'و$count غيرها',
      few: 'و$count أخرى',
      two: 'واثنان آخران',
      one: 'وواحد آخر',
    );
    return '$_temp0';
  }

  @override
  String academyMadeMinutes(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count دقيقة',
      few: '$count دقائق',
      two: 'دقيقتان',
      one: 'دقيقة واحدة',
    );
    return '$_temp0';
  }

  @override
  String academyMadeMinLessons(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'أكمل $count درسًا منها',
      few: 'أكمل $count دروس منها',
      two: 'أكمل درسين منها',
      one: 'أكمل درسًا واحدًا منها',
    );
    return '$_temp0';
  }

  @override
  String get academyMadeSources => 'المراجع';

  @override
  String academyExamTimeLimit(String time) {
    return 'مدة الامتحان: $time، وتبدأ من لحظة بدء الامتحان.';
  }

  @override
  String academyExamTimeLeft(String time) {
    return 'الوقت المتبقي: $time';
  }

  @override
  String get academyExamTimeOver => 'انتهى الوقت. أرسل إجاباتك الآن.';

  @override
  String get academyExamExpired =>
      'انتهى وقت هذه المحاولة قبل وصول الإجابات. ابدأ محاولة جديدة.';

  @override
  String academyExamAttemptsLeft(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'بقيت $count محاولة',
      few: 'بقيت $count محاولات',
      two: 'بقيت محاولتان',
      one: 'بقيت محاولة واحدة',
    );
    return '$_temp0';
  }

  @override
  String academyExamRetryAt(String time) {
    return 'استنفدت محاولاتك. يمكنك المحاولة من جديد في $time.';
  }

  @override
  String get occasionsTitle => 'المناسبات القادمة';

  @override
  String get occasionsNote =>
      'التواريخ محسوبة، وقد تختلف يومًا أو يومين حسب رؤية الهلال في بلدك.';

  @override
  String get occasionSighted => 'بعد ثبوت الرؤية';

  @override
  String occasionInDays(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'بعد $count يومًا',
      few: 'بعد $count أيام',
      two: 'بعد يومين',
      one: 'غدًا',
      zero: 'اليوم',
    );
    return '$_temp0';
  }

  @override
  String zakatReference(String price) {
    return 'سعر مرجعي للجرام: $price';
  }

  @override
  String zakatReferenceSource(String source, String date) {
    return 'المصدر: $source، بتاريخ $date';
  }

  @override
  String zakatReferenceOld(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'هذا السعر من $count يومًا',
      few: 'هذا السعر من $count أيام',
      two: 'هذا السعر من يومين',
      one: 'هذا السعر من يوم مضى',
    );
    return '$_temp0؛ اكتب السعر الحالي.';
  }

  @override
  String get zakatReferenceUse => 'استخدم هذا السعر';

  @override
  String get zakatReferenceOpen => 'افتح المصدر';

  @override
  String get logProgressTitle => 'تقدمي';

  @override
  String get logTodayTitle => 'صلوات اليوم';

  @override
  String get logPrivate => 'ما تسجله هنا لك وحدك، ويُحفظ على هاتفك.';

  @override
  String get logUnavailable => 'المتتبع غير متاح على هذا الجهاز.';

  @override
  String get logToday => 'اليوم';

  @override
  String get logDayBefore => 'اليوم السابق';

  @override
  String get logDayAfter => 'اليوم التالي';

  @override
  String get logMonthBefore => 'الشهر السابق';

  @override
  String get logMonthAfter => 'الشهر التالي';

  @override
  String get logMonthTitle => 'الشهر';

  @override
  String get logOnTime => 'في وقتها';

  @override
  String get logCongregation => 'جماعة';

  @override
  String get logLate => 'متأخرة';

  @override
  String get logMissed => 'فاتت';

  @override
  String get logNotNoted => 'لم تُسجَّل';

  @override
  String get logNotYet => 'لم يدخل وقتها';

  @override
  String get logClear => 'إزالة التسجيل';

  @override
  String get logMissedSaved => 'تم التسجيل. هل تضيفها إلى القضاء؟';

  @override
  String get logAddToQada => 'أضف إلى القضاء';

  @override
  String get logMakeUpSaved => 'تم التسجيل. هل تخصم يومًا من القضاء؟';

  @override
  String get logTakeFromQada => 'اخصم يومًا';

  @override
  String get logSunnahHeading => 'السنن والنوافل (اختياري)';

  @override
  String get logFastHeading => 'الصيام';

  @override
  String get logFastRecommended => 'هذا يوم يُستحب صيامه.';

  @override
  String logFastDays(String count) {
    return 'أيام الصيام: $count';
  }

  @override
  String logDayPrayers(String count) {
    return 'صلوات مسجلة: $count';
  }

  @override
  String get logExcused => 'يوم عذر';

  @override
  String get logExcusedHint => 'لا تُحسب صلواته فائتة، ويبقى على هذا الجهاز.';

  @override
  String get logExcusedToday => 'اليوم يوم عذر.';

  @override
  String logAcademyLessons(int count, String number) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'أكملت $number درسًا',
      few: 'أكملت $number دروس',
      two: 'أكملت درسين',
      one: 'أكملت درسًا واحدًا',
      zero: 'لم تُكمل دروسًا بعد',
    );
    return '$_temp0';
  }

  @override
  String get qadaTitle => 'القضاء';

  @override
  String get qadaFast => 'صيام';

  @override
  String get qadaPrayers => 'الصلوات';

  @override
  String get qadaMadeUp => 'قضيت واحدة';

  @override
  String get qadaAddOne => 'أضف واحدة';

  @override
  String get qadaCalculator => 'حاسبة تقديرية';

  @override
  String get qadaYears => 'سنوات';

  @override
  String get qadaMonths => 'شهور';

  @override
  String get qadaExcusedDays => 'أيام العذر في الشهر';

  @override
  String qadaLess(String label) {
    return 'إنقاص: $label';
  }

  @override
  String qadaMore(String label) {
    return 'زيادة: $label';
  }

  @override
  String get qadaPrayerAmount => 'العدد لكل صلاة من الخمس';

  @override
  String get qadaFastAmount => 'عدد الأيام';

  @override
  String get qadaEstimateNote =>
      'هذا تقدير للعدد فقط، ويمكنك تعديله قبل الإضافة. لحكم القضاء في حالتك اسأل أهل العلم.';

  @override
  String get fastRamadan => 'رمضان';

  @override
  String get fastVoluntary => 'تطوع';

  @override
  String get fastMakeUp => 'قضاء';

  @override
  String get fastMissed => 'لم أصم';

  @override
  String get sunnahNowTitle => 'سنن هذا الوقت';

  @override
  String get sunnahDone => 'تم';

  @override
  String sunnahFastDay(String day) {
    return 'صيام يوم $day';
  }

  @override
  String get sunnahFajrRawatib => 'سنة الفجر';

  @override
  String get sunnahDuha => 'صلاة الضحى';

  @override
  String get sunnahDhuhrRawatib => 'سنة الظهر';

  @override
  String get sunnahMaghribRawatib => 'سنة المغرب';

  @override
  String get sunnahIshaRawatib => 'سنة العشاء';

  @override
  String get sunnahWitr => 'الوتر';

  @override
  String get sunnahNightPrayer => 'قيام الليل';

  @override
  String get sunnahKahf => 'سورة الكهف';

  @override
  String get reminderActionLogPrayer => 'سجّل الصلاة';

  @override
  String get toolsTitle => 'كل الأدوات';

  @override
  String get toolsAll => 'كل الأدوات';

  @override
  String get toolsSearch => 'ابحث عن أداة أو صفحة';

  @override
  String get toolsNothing => 'لا نتائج. جرّب كلمة أخرى.';

  @override
  String get toolsPrayer => 'الصلاة والصيام';

  @override
  String get toolsLearning => 'التعلم';

  @override
  String get toolsMore => 'المزيد';

  @override
  String get travelTitle => 'وضع السفر';

  @override
  String get travelOn => 'أنا مسافر';

  @override
  String get travelHint =>
      'تشغّله وتوقفه بنفسك. التطبيق لا يتتبع موقعك ولا يحكم بأنك مسافر.';

  @override
  String get travelHere => 'مكانك الآن';

  @override
  String get travelHome => 'بلدك';

  @override
  String get travelSetHome => 'اجعل المكان الحالي بلدي';

  @override
  String get travelDuas => 'أدعية السفر';

  @override
  String get travelLogHint =>
      'عند تسجيل صلاة في «تقدمي» يمكنك أن تذكر أنك قصرتها أو جمعتها.';

  @override
  String get travelShortened => 'قصر';

  @override
  String get travelJoined => 'جمع';

  @override
  String get fajrAlarmTitle => 'منبه الفجر';

  @override
  String get fajrAlarmOn => 'تشغيل المنبه';

  @override
  String get fajrAlarmHint =>
      'يرن بصوت المنبه حتى توقفه، وهو منفصل عن تنبيه الأذان.';

  @override
  String fajrAlarmNext(String when) {
    return 'المنبه القادم: $when';
  }

  @override
  String get fajrAlarmNoDays => 'اختر يومًا واحدًا على الأقل.';

  @override
  String get fajrAlarmWhen => 'وقت المنبه';

  @override
  String get fajrAlarmAtFajr => 'مع أذان الفجر';

  @override
  String get fajrAlarmBeforeFajr => 'قبل الفجر';

  @override
  String get fajrAlarmBeforeSunrise => 'قبل الشروق';

  @override
  String fajrAlarmMinutes(String count) {
    return 'بـ $count دقيقة';
  }

  @override
  String get fajrAlarmDays => 'الأيام';

  @override
  String get fajrAlarmSound => 'الصوت';

  @override
  String get fajrAlarmLoud => 'منبه قوي';

  @override
  String get fajrAlarmFullVolume => 'رفع الصوت لأقصى درجة';

  @override
  String get fajrAlarmFullVolumeHint =>
      'يرن بأعلى صوت حتى لو كان الهاتف صامتًا، ثم يعود مستوى الصوت كما كان. وضع عدم الإزعاج قد يمنعه إذا لم يسمح بالمنبّهات.';

  @override
  String get fajrAlarmTone => 'نغمة قصيرة متكررة';

  @override
  String get fajrAlarmAdhanFajr => 'أذان الفجر، مسجد مالمو';

  @override
  String get fajrAlarmPreview => 'استماع';

  @override
  String get fajrAlarmStopPreview => 'إيقاف الاستماع';

  @override
  String get fajrAlarmGradual => 'يعلو الصوت تدريجيًا';

  @override
  String get fajrAlarmGradualHint => 'خلال نصف دقيقة';

  @override
  String get fajrAlarmTask => 'طريقة الإيقاف';

  @override
  String get fajrAlarmTaskNone => 'زر إيقاف';

  @override
  String get fajrAlarmTaskMaths => 'مسألة جمع';

  @override
  String get fajrAlarmTaskShake => 'هز الهاتف';

  @override
  String get fajrAlarmTaskPhrase => 'كتابة ذكر قصير';

  @override
  String get fajrAlarmTaskNote =>
      'بعد دقيقة من الرنين يظهر دائمًا زر إيقاف عادي.';

  @override
  String get fajrAlarmSnoozes => 'عدد مرات الغفوة';

  @override
  String get fajrAlarmSnoozeNone => 'بدون';

  @override
  String fajrAlarmSnoozeHint(String count) {
    return 'كل غفوة $count دقائق';
  }

  @override
  String get fajrAlarmAwakeCheck => 'اسألني بعد الإيقاف';

  @override
  String get fajrAlarmAwakeCheckHint =>
      'يسألك بعد 5 دقائق إن كنت مستيقظًا، ويرن مرة أخرى إذا لم ترد خلال 3 دقائق.';

  @override
  String get fajrAlarmTry => 'جرّب المنبه الآن';

  @override
  String get fajrAlarmTryHint => 'يرن على هذا الهاتف دقيقة واحدة على الأكثر.';

  @override
  String get fajrAlarmNeedsCity => 'اختر مدينتك ليُعرف وقت الفجر.';

  @override
  String get fajrAlarmNeedsNotices =>
      'إشعارات التطبيق متوقفة، فلن تظهر شاشة المنبه.';

  @override
  String get fajrAlarmNeedsExact =>
      'لا يعمل المنبه بدون إذن «المنبّهات والتذكيرات»: قد يتأخر كثيرًا أو لا يرن والهاتف مقفل.';

  @override
  String get fajrAlarmNeedsScreen =>
      'بدون إذن الشاشة الكاملة يظهر المنبه كإشعار مع الصوت، ولا يفتح فوق القفل.';

  @override
  String get fajrAlarmNoVolume =>
      'صوت المنبه في الهاتف صفر، فلن تسمعه. ارفعه من إعدادات الصوت.';

  @override
  String get fajrAlarmAllow => 'السماح';

  @override
  String get fajrAlarmRingingBody => 'الصلاة خير من النوم';

  @override
  String get fajrAlarmStop => 'إيقاف المنبه';

  @override
  String get fajrAlarmOpenTask => 'فتح المنبه';

  @override
  String fajrAlarmSnoozeFor(String count) {
    return 'غفوة $count دقائق';
  }

  @override
  String get fajrAlarmStopAnyway => 'إيقاف بدون المهمة';

  @override
  String get fajrAlarmTryAgain => 'حاول مرة أخرى';

  @override
  String get fajrAlarmDelete => 'مسح رقم';

  @override
  String get fajrAlarmConfirm => 'تأكيد';

  @override
  String get fajrAlarmShakeHint => 'هز الهاتف حتى يصل العدد إلى صفر';

  @override
  String get fajrAlarmWriteHint => 'اكتب';

  @override
  String get fajrAlarmPhrase => 'لا إله إلا الله';

  @override
  String get fajrAlarmQuestion => 'هل استيقظت؟';

  @override
  String get fajrAlarmQuestionBody =>
      'إذا لم ترد خلال 3 دقائق سيرن المنبه مرة أخرى.';

  @override
  String get fajrAlarmAwake => 'نعم، استيقظت';

  @override
  String get accountBackupTitle => 'احفظ تقدمك في حسابك';

  @override
  String get accountBackupBody =>
      'تجد تقدمك إذا غيّرت هاتفك أو استخدمت جهازًا آخر. لا يُرفع شيء قبل أن توافق، ويمكنك الإيقاف أو الحذف متى شئت.';

  @override
  String get accountBackupKept => 'ما يُحفظ في حسابك';

  @override
  String get accountBackupWorship => 'ما تسجله من صلوات وصيام وقضاء وسنن';

  @override
  String get accountBackupAcademy =>
      'الأكاديمية: الدروس، وإجاباتك وما كتبته فيها، ونتائج الاختبارات، والشهادات';

  @override
  String get accountBackupQuran =>
      'القرآن: العلامات وملاحظاتها، وآخر موضع، والختمة، والحفظ';

  @override
  String get accountBackupAdhkar => 'تقدمك في الأذكار والتسبيح والرحلات';

  @override
  String get accountBackupReading =>
      'الأحاديث والفقه والمقالات: المفضلة وما قرأته وما تحفظه';

  @override
  String get accountBackupName => 'اسمك كما يظهر في التطبيق';

  @override
  String get accountBackupNever => 'لا يُرفع أبدًا';

  @override
  String get accountBackupNeverBody =>
      'موقعك ومدينتك، والتذكيرات والمنبه، والتنزيلات، وإعدادات العرض.';

  @override
  String get accountBackupExcuse => 'احفظ أيام العذر أيضًا';

  @override
  String get accountBackupExcuseHint =>
      'تبقى على هذا الهاتف فقط ما لم تفعّل هذا.';

  @override
  String get accountBackupProtection =>
      'كل حساب يرى بياناته وحده، وتُنقل مشفرة. لكنها ليست مشفرة من طرف إلى طرف، أي إن مشغّل التطبيق يستطيع تقنيًا الوصول إليها.';

  @override
  String get accountBackupOther =>
      'كان تقدم هذا الهاتف محفوظًا في حساب آخر. إذا وافقت، فسيُضاف إلى هذا الحساب.';

  @override
  String get accountBackupAgree => 'احفظ تقدمي';

  @override
  String get accountBackupLater => 'ليس الآن';

  @override
  String get accountPrivacyPolicy => 'سياسة الخصوصية';

  @override
  String get accountSyncOn => 'تقدمك محفوظ في حسابك';

  @override
  String get accountSyncOff => 'تقدمك على هذا الهاتف فقط';

  @override
  String get accountSyncOffHint => 'اضغط لتحفظه في حسابك.';

  @override
  String get accountSyncRunning => 'جارٍ الحفظ…';

  @override
  String get accountSyncNever => 'لم يُحفظ بعد.';

  @override
  String accountSyncLast(String when) {
    return 'آخر حفظ: $when';
  }

  @override
  String get accountSyncFailed =>
      'تعذّر الحفظ الآن. تقدمك على هاتفك، وسنحاول مرة أخرى.';

  @override
  String get accountSyncNow => 'احفظ الآن';

  @override
  String get accountSyncStop => 'إيقاف الحفظ في الحساب';

  @override
  String get accountSyncStopHint => 'يبقى ما حُفظ من قبل في حسابك.';

  @override
  String get accountExcuseFailed =>
      'تعذّر الوصول إلى حسابك، فلم يتغير شيء. حاول مرة أخرى.';

  @override
  String get accountNameTitle => 'اسمك';

  @override
  String get accountNameHint => 'يظهر في التحية ويُقترح على شهاداتك.';

  @override
  String get accountNameSave => 'حفظ';

  @override
  String get accountDelete => 'حذف الحساب والبيانات';

  @override
  String get accountDeleteTitle => 'حذف حسابك نهائيًا؟';

  @override
  String get accountDeleteBody =>
      'يُحذف حسابك وكل ما حُفظ فيه، ولا يمكن التراجع. يبقى تقدمك على هذا الهاتف.';

  @override
  String get accountDeleteConfirm => 'احذف نهائيًا';

  @override
  String get accountDeleteDone => 'حُذف حسابك وما حُفظ فيه.';

  @override
  String get accountDeleteFailed =>
      'تعذّر حذف الحساب. تحقق من الاتصال وحاول مرة أخرى.';

  @override
  String get accountCancel => 'إلغاء';

  @override
  String get accountInviteTitle => 'لا تفقد تقدمك إذا غيّرت هاتفك';

  @override
  String get accountInviteBody =>
      'احفظه في حساب Google. اختياري، والتطبيق يعمل كاملًا من دونه.';

  @override
  String homeGreetingName(String name) {
    return 'السلام عليكم يا $name';
  }

  @override
  String get logPrivateAccount =>
      'ما تسجله هنا لك وحدك، ويُحفظ على هاتفك وفي حسابك.';

  @override
  String get logExcusedHintAccount =>
      'لا تُحسب صلواته فائتة، ويُحفظ في حسابك كما اخترت.';

  @override
  String get booksTitle => 'الكتب';

  @override
  String get booksSubtitle => 'كتب PDF للقراءة من غير نت';

  @override
  String get booksSearch => 'ابحث بالعنوان أو المؤلف';

  @override
  String get booksAll => 'الكل';

  @override
  String get booksNone => 'لا توجد كتب الآن.';

  @override
  String get booksNoMatch => 'لا يوجد كتاب مطابق.';

  @override
  String get booksUnavailable =>
      'تعذّر تحميل قائمة الكتب. اتصل بالإنترنت ثم حاول مرة أخرى.';

  @override
  String get booksRetry => 'حاول مرة أخرى';

  @override
  String get booksPhoneOnly => 'الكتب متاحة في تطبيق الهاتف.';

  @override
  String get booksGone => 'هذا الكتاب لم يعد متاحًا.';

  @override
  String get booksSaved => 'محفوظ على الهاتف';

  @override
  String get booksRead => 'اقرأ';

  @override
  String booksContinue(String page) {
    return 'أكمل من صفحة $page';
  }

  @override
  String booksDownload(String size) {
    return 'نزّل واقرأ ($size)';
  }

  @override
  String booksDownloading(String percent) {
    return 'جارٍ التنزيل: $percent٪';
  }

  @override
  String get booksStop => 'إيقاف';

  @override
  String get booksRemove => 'احذف من الهاتف';

  @override
  String get booksRemoveBody => 'يُحذف الملف ويبقى مكان القراءة محفوظًا.';

  @override
  String get booksCancel => 'إلغاء';

  @override
  String booksPages(String pages) {
    return '$pages صفحة';
  }

  @override
  String get booksLanguageAr => 'بالعربية';

  @override
  String get booksLanguageEn => 'بالإنجليزية';

  @override
  String booksRights(String holder) {
    return 'الحقوق: $holder';
  }

  @override
  String booksPage(String page, String pages) {
    return 'صفحة $page من $pages';
  }

  @override
  String get booksGoTo => 'انتقل إلى صفحة';

  @override
  String get booksPageFailed => 'تعذّر عرض هذه الصفحة.';

  @override
  String get booksDamaged =>
      'ملف الكتاب تالف على الهاتف. احذفه ونزّله من جديد.';

  @override
  String get booksReload => 'احذفه ونزّله من جديد';

  @override
  String get booksNoSpace => 'لا توجد مساحة كافية على الهاتف.';

  @override
  String get booksBadDownload => 'وصل الملف تالفًا ولم يُحفظ. حاول مرة أخرى.';

  @override
  String get booksNoConnection =>
      'انقطع التنزيل. حاول مرة أخرى وسيكمل من حيث توقف.';

  @override
  String get booksBusy => 'انتظر انتهاء التنزيل الجاري.';

  @override
  String get accountEmailSignIn => 'الدخول بالبريد الإلكتروني';

  @override
  String get accountEmailAccount => 'حساب بالبريد الإلكتروني';

  @override
  String get accountEmail => 'البريد الإلكتروني';

  @override
  String get accountPassword => 'كلمة المرور';

  @override
  String get accountPasswordHint => '8 أحرف على الأقل.';

  @override
  String get accountPasswordMissing => 'اكتب كلمة المرور.';

  @override
  String get accountPasswordShow => 'إظهار كلمة المرور';

  @override
  String get accountPasswordHide => 'إخفاء كلمة المرور';

  @override
  String get accountEnter => 'تسجيل الدخول';

  @override
  String get accountCreate => 'إنشاء الحساب';

  @override
  String get accountHaveOne => 'لدي حساب';

  @override
  String get accountNeedOne => 'ليس لدي حساب';

  @override
  String get accountForgot => 'نسيت كلمة المرور؟';

  @override
  String get accountResetSent =>
      'إذا كان لهذا البريد حساب، فستصلك رسالة لاختيار كلمة مرور جديدة. راجع البريد غير المرغوب فيه أيضًا.';

  @override
  String get accountWrongDetails =>
      'البريد أو كلمة المرور غير صحيحة. إذا كنت تدخل بحساب Google فاستخدم زر Google.';

  @override
  String get accountEmailTaken => 'لهذا البريد حساب بالفعل. سجّل الدخول به.';

  @override
  String get accountBadEmail => 'اكتب بريدًا إلكترونيًا صحيحًا.';

  @override
  String get accountWeakPassword =>
      'اختر كلمة مرور من 8 أحرف على الأقل يصعب تخمينها.';

  @override
  String get accountOffline => 'لا يوجد اتصال الآن. حاول مرة أخرى.';

  @override
  String get accountTooManyTries =>
      'محاولات كثيرة. انتظر قليلًا ثم حاول مرة أخرى.';

  @override
  String get accountProblem => 'لم يكتمل الطلب. حاول مرة أخرى.';

  @override
  String get accountConfirmTitle => 'أكّد بريدك الإلكتروني';

  @override
  String get accountConfirmBody =>
      'أرسلنا إليك رسالة فيها رابط. افتحه ثم عُد إلى التطبيق. لا يُحفظ شيء في حسابك قبل ذلك.';

  @override
  String get accountConfirmDone => 'أكّدته';

  @override
  String get accountConfirmAgain => 'إرسال الرسالة مرة أخرى';

  @override
  String get accountConfirmSent =>
      'أُرسلت الرسالة. راجع البريد غير المرغوب فيه أيضًا.';

  @override
  String get accountNotConfirmed =>
      'لم يُؤكَّد بريدك بعد. افتح الرابط الذي في الرسالة أولًا.';

  @override
  String get accountDeletePassword => 'اكتب كلمة المرور لتأكيد الحذف.';

  @override
  String get accountDeleteGoogle =>
      'سيطلب منك Google اختيار حسابك مرة أخرى قبل الحذف.';

  @override
  String get firstRunWithEmail => 'المتابعة بالبريد الإلكتروني';

  @override
  String get firstRunOtherWays => 'طرق أخرى';

  @override
  String get adhkarWirdEmpty =>
      'لم تختر مجموعات بعد. فعّل مجموعة من القائمة ليبدأ وردك.';

  @override
  String get adhkarWirdChoose => 'اختر مجموعاتك';

  @override
  String dailyReadingMorePages(String count) {
    return 'بقية الصفحات (+$count)';
  }

  @override
  String academyLinkVerse(String surah, String ayah) {
    return 'سورة $surah، الآية $ayah';
  }

  @override
  String durationMinutes(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count دقيقة',
      few: '$count دقائق',
      two: 'دقيقتين',
      one: 'دقيقة',
    );
    return '$_temp0';
  }

  @override
  String durationHours(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count ساعة',
      few: '$count ساعات',
      two: 'ساعتين',
      one: 'ساعة',
    );
    return '$_temp0';
  }

  @override
  String durationBoth(String hours, String minutes) {
    return '$hours و$minutes';
  }

  @override
  String prayerTomorrow(String prayer) {
    return '$prayer غدًا';
  }

  @override
  String get sunnahHintFajr => 'ركعتان قبل الفجر';

  @override
  String get sunnahHintDuha => 'ركعتان أو أكثر بعد الشروق';

  @override
  String get sunnahHintDhuhr => 'أربع قبل الظهر وركعتان بعدها';

  @override
  String get sunnahHintMaghrib => 'ركعتان بعد المغرب';

  @override
  String get sunnahHintIsha => 'ركعتان بعد العشاء';

  @override
  String get sunnahHintWitr => 'آخر صلاتك بالليل';

  @override
  String get sunnahHintNight => 'في الثلث الأخير من الليل';

  @override
  String get sunnahHintKahf => 'يوم الجمعة';

  @override
  String get sunnahSourceTitle => 'المصدر';

  @override
  String get sourcesTitle => 'المصادر والتراخيص';

  @override
  String get sourcesSubtitle => 'من أين جاء النص والتلاوات والتسجيلات';

  @override
  String get sourcesAdhan => 'تسجيلات الأذان';

  @override
  String get academyStartLesson => 'ابدأ الدرس';

  @override
  String academyStartTrack(String track) {
    return 'ابدأ $track';
  }

  @override
  String get academyRotateCertificate => 'تدوير';

  @override
  String get duaSubtitle => 'دعوات وردت في كتاب الله';

  @override
  String ramadanDaysLeft(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'باقي $count يومًا على رمضان',
      few: 'باقي $count أيام على رمضان',
      two: 'باقي يومان على رمضان',
      one: 'باقي يوم على رمضان',
    );
    return '$_temp0';
  }

  @override
  String get ramadanQadaTitle => 'قضاء الصيام';

  @override
  String ramadanQadaOwed(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'عليك $count يومًا',
      few: 'عليك $count أيام',
      two: 'عليك يومان',
      one: 'عليك يوم واحد',
    );
    return '$_temp0';
  }

  @override
  String get ramadanQadaNone => 'سجّل الأيام التي عليك وتابعها';

  @override
  String get ramadanNextImsakiya => 'إمساكية رمضان القادم';

  @override
  String get prayerWaitPassed => 'مضى';

  @override
  String get progressLogTab => 'سجلي';

  @override
  String get logLegendPrayers => 'الحلقة: الصلوات المسجّلة';

  @override
  String get logLegendFast => 'النقطة: صيام';

  @override
  String get logLegendSelected => 'المظلَّل: اليوم المختار';

  @override
  String get statsLast30Key => 'كل مربع يوم، وكلما غمق لونه قرأت فيه أكثر.';
}
