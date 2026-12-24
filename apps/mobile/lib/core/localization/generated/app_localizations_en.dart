// ignore: unused_import
import 'package:intl/intl.dart' as intl;

import 'app_localizations.dart';

// ignore_for_file: type=lint

/// The translations for English (`en`).
class AppLocalizationsEn extends AppLocalizations {
  AppLocalizationsEn([String locale = 'en']) : super(locale);

  @override
  String get adhkarHubTitle => 'Adhkar & Duas';

  @override
  String get adhkarToday => 'Today’s adhkar';

  @override
  String get adhkarResume => 'Continue where you left off';

  @override
  String get adhkarFind => 'Search adhkar and duas';

  @override
  String adhkarPosition(String current, String total) {
    return '$current of $total';
  }

  @override
  String adhkarVariant(String counts) {
    return 'Narration · $counts';
  }

  @override
  String get adhkarPrevious => 'Previous';

  @override
  String get adhkarNext => 'Next';

  @override
  String get adhkarCompleted => 'Completed';

  @override
  String get adhkarMarkRead => 'Mark as read';

  @override
  String get adhkarReset => 'Reset counter';

  @override
  String get adhkarReturnToToday => 'Back to adhkar';

  @override
  String get adhkarCountOnce => 'Count one repetition';

  @override
  String get adhkarThreeSurahCycle => 'Count one recitation of each surah';

  @override
  String get adhkarBedtimeCycle => 'Count one recitation and wiping cycle';

  @override
  String get adhkarTasbih => 'Count one tasbih';

  @override
  String get adhkarTahmid => 'Count one tahmid';

  @override
  String get adhkarTakbir => 'Count one takbir';

  @override
  String get adhkarTahlil => 'Count the closing tahlil';

  @override
  String adhkarRepetitionTarget(String phrase, int count, String number) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$number times',
      one: 'once',
    );
    return '$phrase · $_temp0';
  }

  @override
  String get adhkarIstighfarPhrase => 'Astaghfirullah';

  @override
  String get adhkarTasbihPhrase => 'Subhan Allah';

  @override
  String get adhkarTahmidPhrase => 'Alhamdulillah';

  @override
  String get adhkarTakbirPhrase => 'Allahu akbar';

  @override
  String get adhkarTahlilPhrase => 'La ilaha illa Allah';

  @override
  String get adhkarEachSurahPhrase => 'Each surah';

  @override
  String get adhkarWipingPhrase => 'Recitation and wiping';

  @override
  String get adhkarIstighfar => 'Count one istighfar';

  @override
  String get adhkarSavedProgress => 'Your progress is saved on this device';

  @override
  String adhkarWirdToday(String day) {
    return 'Today’s wird · $day';
  }

  @override
  String get adhkarWirdGroups => 'Choose your sets';

  @override
  String get adhkarAddToWird => 'Add to my wird';

  @override
  String get adhkarRemoveFromWird => 'Remove from my wird';

  @override
  String get adhkarHisnSubtitle => 'Adhkar and duas for everyday situations';

  @override
  String get adhkarNothingFound => 'No matching entries';

  @override
  String get adhkarAddFavorite => 'Add to favorites';

  @override
  String get adhkarRemoveFavorite => 'Remove from favorites';

  @override
  String adhkarHadithNumber(String number) {
    return 'Hadith $number';
  }

  @override
  String get adhkarMerit => 'Reported virtue';

  @override
  String get adhkarDraftMeaning => 'Draft English meaning';

  @override
  String get adhkarHadithSource => 'Source and virtue';

  @override
  String get adhkarRetrySource => 'Try loading the source again';

  @override
  String get adhkarBukhari6324 => 'Sahih al-Bukhari 6324';

  @override
  String get adhkarUsePeriodWording =>
      'Read the wording for this time in the narration below.';

  @override
  String get appTitle => 'Madar Al-Huda';

  @override
  String get appTagline => 'Quran, Knowledge & Worship in One Place';

  @override
  String get appDedication => 'An ongoing charity in memory of my father';

  @override
  String get splashContinue => 'Enter the app';

  @override
  String get navHome => 'Today';

  @override
  String get navQuran => 'Quran';

  @override
  String get navWorship => 'Worship';

  @override
  String get navLibrary => 'Library';

  @override
  String get navLearning => 'Learning';

  @override
  String get openSettings => 'Settings';

  @override
  String get homeGreeting => 'Assalamu alaikum';

  @override
  String get homeTodayLabel => 'Today';

  @override
  String get homeQuickAccess => 'Quick access';

  @override
  String get homePreviewTitle => 'Early development preview';

  @override
  String get homePreviewBody =>
      'Religious content appears only after its source, license and any required scholarly review are verified. Sections still awaiting verification are clearly marked.';

  @override
  String get homePromiseTitle => 'Free, private, ad-free';

  @override
  String get homePromiseBody =>
      'No ads, no subscriptions and no account required. Your preferences stay on this device.';

  @override
  String get quranHubIntro => 'Read, listen and reflect.';

  @override
  String get worshipHubIntro => 'Your companion for daily worship.';

  @override
  String get libraryHubIntro => 'Islamic knowledge with clear sources.';

  @override
  String get learningHubIntro => 'Learn step by step.';

  @override
  String get sectionMushafTitle => 'Read the Quran';

  @override
  String get sectionMushafSubtitle =>
      'Surah index, search, bookmarks and last read position';

  @override
  String get sectionRecitationsTitle => 'Recitations';

  @override
  String get sectionRecitationsSubtitle =>
      'Listen to recitations by selected reciters';

  @override
  String get sectionTafsirTitle => 'Tafsir';

  @override
  String get sectionTafsirSubtitle => 'Al-Tabari and Ibn Kathir';

  @override
  String get sectionPrayerTimesTitle => 'Prayer Times';

  @override
  String get sectionPrayerTimesSubtitle =>
      'Based on your location or a city you choose';

  @override
  String get sectionQiblaTitle => 'Qibla';

  @override
  String get sectionQiblaSubtitle =>
      'Direction of the Kaaba from where you are';

  @override
  String get sectionAdhkarTitle => 'Adhkar & Dua';

  @override
  String get sectionAdhkarSubtitle => 'Morning, evening and daily remembrance';

  @override
  String get sectionHadithTitle => 'Hadith';

  @override
  String get sectionHadithSubtitle =>
      'Narrations with their sources and gradings';

  @override
  String get sectionFiqhTitle => 'Comparative Fiqh';

  @override
  String get sectionFiqhSubtitle =>
      'Hanafi, Maliki, Shafi\'i and Hanbali views';

  @override
  String get sectionArticlesTitle => 'Articles';

  @override
  String get sectionArticlesSubtitle =>
      'Reviewed articles in Arabic and English';

  @override
  String get sectionLessonsTitle => 'Lessons & Quizzes';

  @override
  String get sectionLessonsSubtitle =>
      'Structured paths in fiqh, aqidah and sirah';

  @override
  String get sectionStoriesTitle => 'Stories of the Prophets';

  @override
  String get sectionStoriesSubtitle =>
      'Told from the Quran and Sunnah, with sources';

  @override
  String learningEpisodeCount(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText episodes',
      one: '1 episode',
    );
    return '$_temp0';
  }

  @override
  String learningEpisodeNumber(String number) {
    return 'Episode $number';
  }

  @override
  String get learningNoEpisodes =>
      'Episodes will appear here when they’re added.';

  @override
  String get learningFormatAudio => 'Audio';

  @override
  String get learningFormatVideo => 'Video';

  @override
  String get learningPlaySeries => 'Play playlist';

  @override
  String get learningDownload => 'Download episode';

  @override
  String get learningDownloaded => 'Available offline';

  @override
  String get learningRemoveDownload => 'Remove download';

  @override
  String get learningMediaUnavailable =>
      'Episode media is currently unavailable.';

  @override
  String get learningPlaybackFailed => 'Unable to play this episode.';

  @override
  String get learningDownloadFailed => 'Unable to update the download.';

  @override
  String get learningRetry => 'Retry';

  @override
  String get learningPreviousEpisode => 'Previous episode';

  @override
  String get learningNextEpisode => 'Next episode';

  @override
  String get statusAwaitingSourceTitle => 'Awaiting source verification';

  @override
  String get statusAwaitingSourceBody =>
      'This section will show content only after its source edition and usage rights have been verified.';

  @override
  String get statusAwaitingAudioTitle => 'Awaiting audio rights';

  @override
  String get statusAwaitingAudioBody =>
      'Recitations will become available once streaming permission is confirmed for each reciter.';

  @override
  String get statusAwaitingScholarlyTitle => 'Awaiting scholarly review';

  @override
  String get statusAwaitingScholarlyBody =>
      'This content is published only after review and approval by a qualified scholar.';

  @override
  String get statusAwaitingEditorialTitle => 'Awaiting editorial review';

  @override
  String get statusAwaitingEditorialBody =>
      'Articles and lessons are published only after their sources and text have been reviewed.';

  @override
  String get statusAwaitingValidationTitle => 'Calculation under validation';

  @override
  String get statusAwaitingValidationBody =>
      'Prayer times will appear once the calculation has been validated against official references for the UAE and Egypt.';

  @override
  String get statusInDevelopmentTitle => 'In development';

  @override
  String get statusInDevelopmentBody =>
      'This feature is being built and will be available in an upcoming version.';

  @override
  String get settingsTitle => 'Settings';

  @override
  String get settingsLanguage => 'Language';

  @override
  String get languageSystem => 'Device language';

  @override
  String get languageArabic => 'العربية';

  @override
  String get languageEnglish => 'English';

  @override
  String get settingsAppearance => 'Appearance';

  @override
  String get themeSystem => 'System';

  @override
  String get themeLight => 'Light';

  @override
  String get themeDark => 'Dark';

  @override
  String get settingsReduceMotion => 'Reduce motion';

  @override
  String get settingsReduceMotionSubtitle =>
      'Minimize animations and screen transitions';

  @override
  String get settingsSeasonal => 'Seasonal decorations';

  @override
  String get settingsSeasonalSubtitle =>
      'Colours and garlands of Ramadan, Eid and other seasons';

  @override
  String get settingsAccount => 'Account';

  @override
  String get settingsGuestMode => 'Guest mode';

  @override
  String get settingsGuestModeBody =>
      'No account needed. Your preferences are stored only on this device.';

  @override
  String get settingsGoogleSignIn => 'Sign in with Google';

  @override
  String get settingsGoogleAccount => 'Google account';

  @override
  String get settingsGoogleSignOut => 'Sign out';

  @override
  String get settingsGoogleSignInError =>
      'Couldn’t sign in with Google. Try again.';

  @override
  String get settingsGoogleSignOutError => 'Couldn’t sign out. Try again.';

  @override
  String get settingsAbout => 'About';

  @override
  String get settingsAboutBody =>
      'Free forever, with no ads and no subscriptions.';

  @override
  String get settingsLicenses => 'Open-source licenses';

  @override
  String get settingsSaveError =>
      'Couldn\'t save your preference. Please try again.';

  @override
  String get notFoundTitle => 'Page not found';

  @override
  String get notFoundBody => 'The page you were looking for doesn\'t exist.';

  @override
  String get notFoundAction => 'Back to home';

  @override
  String get cityDubai => 'Dubai';

  @override
  String get cityAbuDhabi => 'Abu Dhabi';

  @override
  String get cityCairo => 'Cairo';

  @override
  String get cityAlexandria => 'Alexandria';

  @override
  String get chooseCity => 'Choose a city';

  @override
  String get startupLocationTitle => 'Set up your location';

  @override
  String get startupLocationExplanation =>
      'Use your location for prayer times and Qibla. You can also choose a city in Prayer Times or Qibla.';

  @override
  String get startupLocationLater => 'Later';

  @override
  String get useLocation => 'Use my location';

  @override
  String get deviceLocation => 'Device location';

  @override
  String get locationDenied =>
      'Location permission was declined. You can choose a city.';

  @override
  String get locationUnavailable =>
      'Location is unavailable. Check location services or choose a city.';

  @override
  String get locationLoading => 'Finding your location…';

  @override
  String get localSaveFailed => 'Could not save on this device.';

  @override
  String get prayerPreview =>
      'Calculated times for testing while local references are being verified.';

  @override
  String get prayerEgyptMethod => 'Calculation method · Egypt';

  @override
  String get prayerDubaiMethod => 'Calculation method · Dubai';

  @override
  String get hanafiAsr => 'Asr calculation';

  @override
  String get asrHanafi => 'Hanafi';

  @override
  String get asrStandard => 'Standard';

  @override
  String get nextPrayer => 'Next prayer';

  @override
  String get prayerFajr => 'Fajr';

  @override
  String get prayerSunrise => 'Sunrise';

  @override
  String get prayerDhuhr => 'Dhuhr';

  @override
  String get prayerAsr => 'Asr';

  @override
  String get prayerMaghrib => 'Maghrib';

  @override
  String get prayerIsha => 'Isha';

  @override
  String trueBearing(String degrees) {
    return '$degrees° from true north';
  }

  @override
  String get cityBearingApproximate =>
      'Approximate direction from the selected city centre.';

  @override
  String get compassHoldFlat => 'Hold your phone flat and away from metal.';

  @override
  String get compassCalibrate =>
      'Compass signal is weak. Move your phone in a figure eight away from metal.';

  @override
  String get compassWaiting => 'Waiting for the compass…';

  @override
  String get compassUnavailable => 'A live compass reading is unavailable.';

  @override
  String get readerSurahs => 'Surahs';

  @override
  String get readerGoToVerse => 'Go to verse';

  @override
  String readerVerseLabel(String verse) {
    return 'Verse $verse';
  }

  @override
  String get readerVerseNumber => 'Verse number';

  @override
  String readerVerseInvalid(String count) {
    return 'Enter a verse number from 1 to $count.';
  }

  @override
  String get readerGo => 'Go';

  @override
  String get readerCancel => 'Cancel';

  @override
  String get readerTafsir => 'Tafsir';

  @override
  String readerTafsirFor(String verse) {
    return 'Tafsir · verse $verse';
  }

  @override
  String get readerReciter => 'Reciter';

  @override
  String get readerTanzil => 'Quran text by Tanzil Project';

  @override
  String get readerQuranFoundation => 'Quran Foundation';

  @override
  String get readerRetry => 'Retry';

  @override
  String get readerLoadFailed => 'Could not load the Quran text.';

  @override
  String get readerResourcesUnavailable =>
      'Tafsir and recitations are currently unavailable.';

  @override
  String get readerTafsirUnavailable => 'Tafsir is unavailable for this verse.';

  @override
  String get readerAudioUnavailable => 'Could not load this recitation.';

  @override
  String get readerPlay => 'Play surah';

  @override
  String get readerPause => 'Pause recitation';

  @override
  String get readerResume => 'Resume recitation';

  @override
  String get readerStop => 'Stop recitation';

  @override
  String get readerTafsirLoading => 'Loading tafsir…';

  @override
  String get readerPreliveCoverage =>
      'Recitation is available for Al-Fatihah and Al-Baqarah in this preview.';

  @override
  String get readerIndex => 'Quran index';

  @override
  String get readerJuzs => 'Parts';

  @override
  String get readerHizbs => 'Hizbs';

  @override
  String get readerPages => 'Pages';

  @override
  String get readerBookmarks => 'Bookmarks';

  @override
  String get readerSearch => 'Search';

  @override
  String get readerSearchHint =>
      'Search Arabic text, a surah, or a verse like 2:255';

  @override
  String get readerNoResults => 'No verses found';

  @override
  String get readerNoBookmarks => 'No bookmarks yet';

  @override
  String get readerPageActions => 'Choose a verse for tafsir or bookmarking';

  @override
  String get readerAddBookmark => 'Add bookmark';

  @override
  String get readerRemoveBookmark => 'Remove bookmark';

  @override
  String readerJuzLabel(String number) {
    return 'Juz $number';
  }

  @override
  String readerHizbLabel(String number) {
    return 'Hizb $number';
  }

  @override
  String readerPageLabel(String number) {
    return 'Page $number';
  }

  @override
  String get duaTitle => 'Quranic supplications';

  @override
  String get duaOpenVerse => 'Open in the Quran';

  @override
  String get duaTranslationUnavailable =>
      'English meaning is temporarily unavailable.';

  @override
  String get duaTopics => 'All topics';

  @override
  String get duaTopicForgiveness => 'Forgiveness and mercy';

  @override
  String get duaTopicGuidance => 'Guidance and knowledge';

  @override
  String get duaTopicFamily => 'Family and community';

  @override
  String get duaTopicHardship => 'Patience and relief';

  @override
  String get duaTopicGratitude => 'Gratitude and provision';

  @override
  String get duaTopicWorship => 'Worship and good deeds';

  @override
  String get duaTopicHereafter => 'The Hereafter';

  @override
  String get duaTopicProtection => 'Protection';

  @override
  String get duaTranslationSource =>
      'English meaning · Rowwad Translation Center via QuranEnc';

  @override
  String get radioTitle => 'Cairo Quran Radio';

  @override
  String get radioOpen => 'Open the official live player in the app';

  @override
  String get radioOpenFailed => 'Could not open the official broadcast site.';

  @override
  String get readerEnglishMeaning => 'English meaning';

  @override
  String get hadithSearchTopics => 'Search hadith topics';

  @override
  String get hadithNoTopics => 'No matching topics';

  @override
  String get hadithPrevious => 'Previous hadith';

  @override
  String get hadithNext => 'Next hadith';

  @override
  String hadithProviderGrade(String grade) {
    return 'Grade from HadeethEnc · $grade';
  }

  @override
  String get hadithUnavailable => 'Hadith content is temporarily unavailable.';

  @override
  String get duaSearch => 'Search by verse text, surah or reference';

  @override
  String get duaShowSaved => 'Show saved supplications';

  @override
  String get duaShowAll => 'Show all supplications';

  @override
  String get duaNoResults => 'No matching supplications';

  @override
  String get duaQuranCom => 'More topics on Quran.com';

  @override
  String get radioOpenInBrowser => 'Open browser';

  @override
  String get dailyReadingTitle => 'Daily Quran reading';

  @override
  String get dailyReadingEdit => 'Change daily goal';

  @override
  String get dailyReadingPaceLabel => 'Pages per session';

  @override
  String get dailyReadingPaceRange => 'Enter a number between 1 and 604.';

  @override
  String get dailyReadingSave => 'Save goal';

  @override
  String dailyReadingProgress(String read, String total) {
    return 'Pages read: $read of $total';
  }

  @override
  String dailyReadingRange(String start, String end) {
    return 'Read pages $start–$end';
  }

  @override
  String dailyReadingRemaining(String count) {
    return 'Sessions remaining: $count';
  }

  @override
  String get dailyReadingCompleted => 'You’ve finished this reading plan.';

  @override
  String get dailyReadingRestart => 'Start a new plan';

  @override
  String get dailyReadingOpen => 'Open in Mushaf';

  @override
  String get dailyReadingMarkRead => 'Mark this session read';

  @override
  String get navAdhkar => 'Adhkar';

  @override
  String get navPrayer => 'Prayer';

  @override
  String get navAcademy => 'Academy';

  @override
  String get sectionAcademyTitle => 'Academy';

  @override
  String get sectionAcademySubtitle =>
      'A free, structured path of Islamic learning in three levels';

  @override
  String get academyNothingPublished =>
      'No lessons are published yet. The curriculum will appear here once it has been reviewed and approved.';

  @override
  String get prayerCalculationMethod => 'Calculation method';

  @override
  String get prayerAsrCalculation => 'Asr calculation';

  @override
  String prayerMinutesLeft(String minutes) {
    return 'In $minutes min';
  }

  @override
  String prayerHoursLeft(String hours, String minutes) {
    return 'In $hours h $minutes min';
  }

  @override
  String get compassAligned => 'Facing the Qibla';

  @override
  String compassTurnRight(String angle) {
    return 'Turn right · $angle°';
  }

  @override
  String compassTurnLeft(String angle) {
    return 'Turn left · $angle°';
  }

  @override
  String compassPhoneHeading(String angle) {
    return 'Phone heading $angle°';
  }

  @override
  String get readerLastPosition => 'Last reading position';

  @override
  String readerPosition(String surah, String verse, String page) {
    return '$surah · verse $verse · p. $page';
  }

  @override
  String readerPageMeta(String juz, String hizb, String page, String total) {
    return '$juz · $hizb · $page of $total';
  }

  @override
  String get readerPageInput => 'Page number (1–604)';

  @override
  String get readerPageInvalid => 'Enter a page from 1 to 604.';

  @override
  String get readerIndexScroll => 'Scroll vertically between pages.';

  @override
  String readerIndexVerseCount(String count) {
    return '$count verses';
  }

  @override
  String get readerCopy => 'Copy verse';

  @override
  String get readerCopied => 'Verse copied';

  @override
  String get readerShare => 'Share verse';

  @override
  String get readerShareFailed => 'Could not share the verse.';

  @override
  String get readerListenChapter => 'Listen to the surah';

  @override
  String get readerListenFromVerse => 'Listen from this verse';

  @override
  String get readerVerseAudioUnavailable =>
      'This recording has no timing for the selected verse.';

  @override
  String get readerSources => 'More options';

  @override
  String get homeContinueReading => 'Continue reading';

  @override
  String homeOpenPage(String number) {
    return 'Open page $number';
  }

  @override
  String get homeReadQuran => 'Open the Mushaf';

  @override
  String get listeningDuasTitle => 'Listen to duas';

  @override
  String get listeningDuasSubtitle => 'Quran supplications, recited';

  @override
  String get homeDuaOfDay => 'Dua of the day';

  @override
  String get homeMorning => 'Morning adhkar';

  @override
  String get homeWird => 'Reading plan';

  @override
  String get homeOpenPrayer => 'Set your prayer location';

  @override
  String get radioLive => 'Live';

  @override
  String get radioCairo => 'Live from Cairo';

  @override
  String get hadithGradeTitle => 'Grade';

  @override
  String get hadithSourceTitle => 'Source';

  @override
  String get hadithExplanationTitle => 'Explanation';

  @override
  String get hadithAddFavorite => 'Add to favorites';

  @override
  String get hadithRemoveFavorite => 'Remove from favorites';

  @override
  String get hadithFavoritesTitle => 'Favorite hadiths';

  @override
  String get hadithNoFavorites => 'You have no favorite hadiths yet.';

  @override
  String get libraryAcademy => 'Academy';

  @override
  String get libraryStories => 'Stories of the prophets';

  @override
  String get libraryMore => 'View all';

  @override
  String get dailyReadingCurrentPlan => 'Current reading plan';

  @override
  String dailyReadingNextPage(String page) {
    return 'Open next page · $page';
  }

  @override
  String get dailyReadingTodaysWird => 'Today’s reading';

  @override
  String get decreaseReadingPace => 'Fewer pages per session';

  @override
  String get increaseReadingPace => 'More pages per session';

  @override
  String get homeApproximateHijriDate => 'Hijri date, Umm al-Qura calendar';

  @override
  String get radioPlay => 'Play live radio';

  @override
  String get radioStop => 'Stop live radio';

  @override
  String get radioConnecting => 'Connecting to the live broadcast…';

  @override
  String get radioStreamFailed =>
      'The broadcast is unavailable. Try again or open the official player.';

  @override
  String compassApproximateHeading(String angle) {
    return 'Approximate phone heading $angle°';
  }

  @override
  String get recitationDownload => 'Download recitation';

  @override
  String get recitationDownloadMushaf => 'Download full Mushaf';

  @override
  String get recitationDownloadAvailable => 'Download all available surahs';

  @override
  String recitationDownloadSurahs(String count) {
    return 'Download surahs ($count)';
  }

  @override
  String get recitationDownloading => 'Downloading recitation';

  @override
  String get recitationDownloads => 'Downloaded recitations';

  @override
  String get recitationNoDownloads => 'Download a surah to listen offline.';

  @override
  String get recitationPlayOffline => 'Play downloaded recitation';

  @override
  String get recitationRemoveDownload => 'Remove download';

  @override
  String get recitationDownloadFailed =>
      'Could not save or access this download.';

  @override
  String get contentLoadFailed =>
      'Couldn\'t check for new content. Check your connection and try again.';

  @override
  String get contentRetry => 'Retry';

  @override
  String get homeNowLabel => 'Now';

  @override
  String get homeNowMorning => 'After Fajr · time for the morning remembrance';

  @override
  String get homeNowAfterPrayer => 'Right after the prayer';

  @override
  String get homeNowEvening =>
      'After Maghrib · time for the evening remembrance';

  @override
  String get homeNowBedtime => 'Before you sleep';

  @override
  String get homeNowStart => 'Start';

  @override
  String get homeNowContinue => 'Continue';

  @override
  String get remindersTitle => 'Reminders';

  @override
  String get remindersSettingsSubtitle =>
      'Prayer, remembrance and supplications';

  @override
  String get remindersIntro =>
      'Reminders are calculated on your device from your prayer times and keep working offline.';

  @override
  String get remindersPrayerSection => 'Prayer';

  @override
  String get remindersAdhan => 'At prayer time';

  @override
  String get remindersAdhanSubtitle => 'The five daily prayers';

  @override
  String get remindersAdhanOverSilent => 'Adhan on a silent phone';

  @override
  String get remindersFajrOverSilent => 'Fajr adhan on a silent phone';

  @override
  String get remindersOverSilentOn =>
      'Heard at alarm volume, even when the phone is silent.';

  @override
  String get remindersOverSilentOff =>
      'Follows the ringtone: same volume, and quiet when the phone is silent or on vibrate.';

  @override
  String get remindersBeforePrayer => 'Before the prayer';

  @override
  String remindersBeforePrayerSubtitle(String minutes) {
    return '$minutes minutes before';
  }

  @override
  String get remindersAdhkarSection => 'Remembrance';

  @override
  String get remindersMorning => 'Morning remembrance';

  @override
  String get remindersMorningSubtitle => '30 minutes after Fajr';

  @override
  String get remindersEvening => 'Evening remembrance';

  @override
  String get remindersEveningSubtitle => '15 minutes after Maghrib';

  @override
  String get remindersAfterPrayer => 'Remembrance after prayer';

  @override
  String get remindersAfterPrayerSubtitle => '10 minutes after each prayer';

  @override
  String get remindersBedtime => 'Bedtime remembrance';

  @override
  String remindersBedtimeSubtitle(String time) {
    return 'At $time';
  }

  @override
  String get remindersBedtimeChange => 'Change bedtime';

  @override
  String get remindersKahf => 'Surat Al-Kahf';

  @override
  String remindersKahfSubtitle(String time) {
    return 'Fridays at $time';
  }

  @override
  String get remindersDuaSection => 'Supplication';

  @override
  String get remindersDailyDua => 'Supplication of the day';

  @override
  String remindersDailyDuaSubtitle(String time) {
    return 'Every day at $time';
  }

  @override
  String get remindersDuaEvery => 'A supplication every';

  @override
  String get remindersDuaOff => 'Off';

  @override
  String remindersDuaHours(String hours) {
    return '$hours hours';
  }

  @override
  String remindersQuietHours(String start, String end) {
    return 'No supplication reminders from $start to $end.';
  }

  @override
  String get remindersPermissionDenied =>
      'Notifications are off for Madar Al-Huda. Allow them in Android settings.';

  @override
  String get remindersExactAlarm =>
      'For reminders on time, allow “Alarms & reminders”.';

  @override
  String get remindersExactAlarmAllow => 'Allow';

  @override
  String get exactAlarmPromptTitle => 'Get reminders on time';

  @override
  String get exactAlarmPromptBody =>
      'Android asks for a separate permission called “Alarms & reminders”. Without it, the adhan, reminders and the Fajr alarm may be late.\n\nIts page opens in your phone’s settings: turn it on, then come back to the app.';

  @override
  String get remindersNeedsLocation =>
      'Choose your location first so prayer times can be calculated.';

  @override
  String reminderAdhanTitle(String prayer) {
    return 'It\'s time for $prayer';
  }

  @override
  String get reminderPrayerBody => 'Tap to see today\'s prayer times.';

  @override
  String reminderBeforeTitle(String prayer, String minutes) {
    return '$prayer in $minutes minutes';
  }

  @override
  String reminderAfterTitle(String prayer) {
    return 'Remembrance after $prayer';
  }

  @override
  String get reminderAfterBody =>
      'Take a minute for the remembrance after prayer.';

  @override
  String get reminderAdhkarBody => 'Tap to open the remembrance.';

  @override
  String get reminderKahfTitle => 'Friday: Surat Al-Kahf';

  @override
  String get reminderKahfBody => 'A reminder to read Surat Al-Kahf today.';

  @override
  String get reminderDuaTitle => 'A supplication';

  @override
  String get downloadsTitle => 'Download center';

  @override
  String get downloadsSettingsSubtitle => 'Use the app without internet';

  @override
  String get downloadsOnDevice => 'On your device';

  @override
  String downloadsUsed(String size) {
    return '$size used by downloads';
  }

  @override
  String get downloadsAlwaysOffline => 'Always available offline';

  @override
  String get downloadsRecitations => 'Recitations';

  @override
  String get downloadsNoReciters =>
      'No recitation is available for download yet.';

  @override
  String downloadsReciterProgress(String saved, String total) {
    return '$saved of $total surahs saved';
  }

  @override
  String get downloadsAll => 'Download all';

  @override
  String get downloadsRemoveAll => 'Remove downloads';

  @override
  String downloadsRemoveConfirm(String name) {
    return 'Remove the downloaded files of $name? You can download them again later.';
  }

  @override
  String get downloadsCancel => 'Cancel';

  @override
  String get downloadsConfirmRemove => 'Remove';

  @override
  String get downloadsStories => 'Stories and lessons';

  @override
  String downloadsEpisodeProgress(String saved, String total) {
    return '$saved of $total audio episodes saved';
  }

  @override
  String get downloadsLibrary => 'Library texts';

  @override
  String get downloadsLibraryBody =>
      'Remembrance, supplications, articles and lessons';

  @override
  String get downloadsLibrarySaved => 'Saved on this device';

  @override
  String get downloadsLibraryMissing => 'Not saved yet';

  @override
  String get downloadsUpdate => 'Update';

  @override
  String get downloadsOnlineOnly => 'Online only';

  @override
  String get downloadsOnlineOnlyBody =>
      'Offered for download once its publishing rights allow it.';

  @override
  String get librarySectionEmpty => 'Nothing has been added here yet.';

  @override
  String get librarySectionOpenFailed => 'Couldn\'t open the link.';

  @override
  String get ramadanTitle => 'Ramadan';

  @override
  String get ramadanGreeting => 'Ramadan Kareem';

  @override
  String ramadanDay(String day) {
    return 'Day $day of Ramadan';
  }

  @override
  String get ramadanUntilIftar => 'Until iftar';

  @override
  String get ramadanUntilImsak => 'Until imsak';

  @override
  String ramadanMaghrib(String time) {
    return 'Maghrib at $time';
  }

  @override
  String ramadanImsak(String time) {
    return 'Imsak at $time';
  }

  @override
  String get ramadanImsakiya => 'Imsakiya';

  @override
  String get ramadanImsakNote =>
      'Imsak is 10 minutes before Fajr. Days follow the Umm al-Qura calendar and may differ by a day from local moon sighting.';

  @override
  String get ramadanColumnDay => 'Day';

  @override
  String get ramadanColumnImsak => 'Imsak';

  @override
  String get ramadanKhatma => 'Ramadan khatma';

  @override
  String ramadanKhatmaToday(String juz) {
    return 'Today\'s portion: juz $juz';
  }

  @override
  String get ramadanOpenJuz => 'Open';

  @override
  String get ramadanLastTen => 'The last ten nights';

  @override
  String ramadanLastTenIn(String days) {
    return 'They begin in $days days';
  }

  @override
  String get ramadanLastTenNow => 'Seek Laylat al-Qadr in these nights';

  @override
  String ramadanNotNow(String date) {
    return 'Ramadan is expected to begin around $date.';
  }

  @override
  String get remindersRamadanSection => 'Ramadan';

  @override
  String get remindersSuhoor => 'Suhoor';

  @override
  String get remindersSuhoorSubtitle =>
      '30 minutes before imsak, during Ramadan';

  @override
  String get remindersIftar => 'Iftar';

  @override
  String get remindersIftarSubtitle => 'At Maghrib, during Ramadan';

  @override
  String get reminderSuhoorTitle => 'Time for suhoor';

  @override
  String get reminderSuhoorBody => 'Imsak is in 30 minutes.';

  @override
  String get reminderIftarTitle => 'Time to break your fast';

  @override
  String get reminderIftarBody => 'May Allah accept your fast.';

  @override
  String get readerAppearance => 'Reading settings';

  @override
  String get readerFontSize => 'Text size';

  @override
  String get readerSmaller => 'Smaller text';

  @override
  String get readerLarger => 'Larger text';

  @override
  String get readerPaper => 'Page';

  @override
  String get readerPaperAuto => 'Auto';

  @override
  String get readerPaperLight => 'Light';

  @override
  String get readerPaperWarm => 'Warm';

  @override
  String get readerPaperNight => 'Night';

  @override
  String get tasbihTitle => 'Tasbih';

  @override
  String get tasbihTap => 'Tap anywhere to count';

  @override
  String tasbihCount(String count) {
    return '$count counted';
  }

  @override
  String get tasbihNoGoal => 'Open';

  @override
  String get tasbihReset => 'Start again';

  @override
  String tasbihToday(String count) {
    return 'Today: $count';
  }

  @override
  String get tasbihDone => 'Goal reached';

  @override
  String get tasbihFree => 'Free count';

  @override
  String get remindersFastingSection => 'Voluntary fasting';

  @override
  String get remindersFastMonThu => 'Mondays and Thursdays';

  @override
  String get remindersFastWhiteDays => 'The white days (13–15 of each month)';

  @override
  String get remindersFastOccasions => 'Arafah, Tasu’a and Ashura';

  @override
  String remindersFastingSubtitle(String time) {
    return 'The evening before, at $time';
  }

  @override
  String get reminderFastMonday => 'Tomorrow is Monday';

  @override
  String get reminderFastThursday => 'Tomorrow is Thursday';

  @override
  String get reminderFastWhiteDay => 'Tomorrow is one of the white days';

  @override
  String get reminderFastArafah => 'Tomorrow is the Day of Arafah';

  @override
  String get reminderFastTasua => 'Tomorrow is Tasu’a';

  @override
  String get reminderFastAshura => 'Tomorrow is Ashura';

  @override
  String get reminderFastBody => 'A reminder for anyone who wishes to fast.';

  @override
  String get playerSpeed => 'Speed';

  @override
  String get playerSleep => 'Sleep timer';

  @override
  String get playerSleepOff => 'Off';

  @override
  String playerSleepMinutes(String minutes) {
    return '$minutes min';
  }

  @override
  String playerSleepUntil(String time) {
    return 'Playback stops at $time';
  }

  @override
  String get playerBack => 'Back 10 seconds';

  @override
  String get playerForward => 'Forward 10 seconds';

  @override
  String get verseShareTitle => 'Share verses';

  @override
  String get verseSharePicture => 'Picture';

  @override
  String get verseSharePage => 'Page';

  @override
  String get verseShareText => 'Text';

  @override
  String get verseShareFrom => 'From verse';

  @override
  String get verseShareTo => 'To verse';

  @override
  String get verseShareLook => 'Card style';

  @override
  String get verseShareLight => 'Paper';

  @override
  String get verseShareBrand => 'Violet';

  @override
  String get verseShareNight => 'Night';

  @override
  String get verseShareStory => 'Story size';

  @override
  String get verseShareTafsir => 'With the tafsir';

  @override
  String get verseShareScan => 'Scan to open the verse';

  @override
  String get readerShareImage => 'Share as image';

  @override
  String get locationChange => 'Change';

  @override
  String get locationChooseTitle => 'Choose your location';

  @override
  String get locationChooseHint =>
      'Prayer times and the Qibla follow it, anywhere in the world.';

  @override
  String get locationFromDevice => 'Your current location';

  @override
  String get locationChosenCity => 'City you chose';

  @override
  String get locationSearchHint => 'Search for a city or country';

  @override
  String get locationNoResults => 'No city matches that name.';

  @override
  String get locationLargestWorld => 'Largest cities';

  @override
  String get locationCitiesLoading => 'Loading cities…';

  @override
  String get prayerMethodAuto => 'Automatic for your country';

  @override
  String get prayerMethodPick => 'Calculation method';

  @override
  String locationCountryCities(String country) {
    return 'Cities in $country';
  }

  @override
  String prayerMethodName(String method) {
    String _temp0 = intl.Intl.selectLogic(method, {
      'egyptian': 'Egyptian General Authority of Survey',
      'ummAlQura': 'Umm al-Qura, Makkah',
      'dubai': 'Dubai',
      'qatar': 'Qatar',
      'kuwait': 'Kuwait',
      'gulfRegion': 'Gulf region',
      'jordan': 'Jordan\'s Ministry of Awqaf',
      'morocco': 'Morocco\'s Ministry of Habous',
      'algerian': 'Algeria\'s Ministry of Religious Affairs',
      'tunisia': 'Tunisia\'s Ministry of Religious Affairs',
      'turkiye': 'Diyanet, Türkiye',
      'karachi': 'University of Islamic Sciences, Karachi',
      'singapore': 'Singapore and Malaysia',
      'indonesian': 'Indonesia\'s Ministry of Religious Affairs',
      'northAmerica': 'Islamic Society of North America',
      'moonsightingCommittee': 'Moonsighting Committee',
      'france': 'France (12°)',
      'russia': 'Spiritual Administration of Muslims of Russia',
      'muslimWorldLeague': 'Muslim World League',
      'other': 'Muslim World League',
    });
    return '$_temp0';
  }

  @override
  String get hadithTopicsTitle => 'Topics';

  @override
  String get hadithSubtopics => 'Subtopics';

  @override
  String get hadithBenefits => 'Lessons from the hadith';

  @override
  String get hadithWords => 'Word meanings';

  @override
  String get hadithTranslation => 'Translation';

  @override
  String get hadithCopy => 'Copy';

  @override
  String get hadithCopied => 'Hadith copied';

  @override
  String get hadithShare => 'Share';

  @override
  String get hadithOpenSource => 'View on HadeethEnc';

  @override
  String get hadithSourceNote =>
      'Explanation, benefits and translation: Encyclopedia of Translated Prophetic Hadiths (HadeethEnc.com)';

  @override
  String get hadithTranslationCredit => 'Translation: HadeethEnc.com';

  @override
  String get hadithLoadMoreFailed => 'Couldn\'t load more hadiths.';

  @override
  String get hadithSearchHint => 'Search topics, e.g. prayer, fasting, manners';

  @override
  String hadithCount(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText hadiths',
      one: '1 hadith',
    );
    return '$_temp0';
  }

  @override
  String hadithAllIn(String topic) {
    return 'All hadiths in “$topic”';
  }

  @override
  String hadithPosition(String index, String total) {
    return '$index of $total';
  }

  @override
  String get learningStoriesIntro =>
      'The prophets\' stories, peace be upon them, to listen to or watch, in order from Adam.';

  @override
  String get learningDownloadAllStories => 'Download all stories';

  @override
  String get learningAudioAndVideo => 'Audio and video';

  @override
  String get learningNowPlaying => 'Now playing';

  @override
  String get learningFullscreen => 'Full screen';

  @override
  String get learningExitFullscreen => 'Exit full screen';

  @override
  String get learningEpisodeOptions => 'Episode options';

  @override
  String get learningSoon => 'Episodes coming soon';

  @override
  String learningFileSize(String size) {
    return '$size MB';
  }

  @override
  String get recitationReciter => 'Reciter';

  @override
  String get recitationSearchReciter => 'Search reciters';

  @override
  String get homeRadio => 'Radio';

  @override
  String get nightTimesTitle => 'Night and disapproved times';

  @override
  String get nightMiddle => 'Middle of the night';

  @override
  String get nightLastThird => 'Last third';

  @override
  String get disapprovedTitle => 'When voluntary prayer is not offered';

  @override
  String get disapprovedAfterSunrise => 'As the sun rises';

  @override
  String get disapprovedMidday => 'Just before Dhuhr';

  @override
  String get disapprovedBeforeSunset => 'As the sun sets';

  @override
  String get disapprovedNow => 'Now';

  @override
  String get disapprovedNote =>
      'Sahih Muslim 831. The minutes are estimates. It also covers the time after the Fajr prayer until the sun has risen, and after the Asr prayer until sunset (Al-Bukhari 586). A missed obligatory prayer is made up at any time.';

  @override
  String get prayerSettingsRow => 'Times and iqama settings';

  @override
  String get prayerMonthTitle => 'Monthly prayer times';

  @override
  String get prayerMonthSubtitle =>
      'A Gregorian or Hijri table to read and share';

  @override
  String get prayerMonthShare => 'Share the table';

  @override
  String get prayerMonthPrevious => 'Previous month';

  @override
  String get prayerMonthNext => 'Next month';

  @override
  String get calendarGregorian => 'Gregorian';

  @override
  String get calendarHijri => 'Hijri';

  @override
  String get prayerPreviousDay => 'Previous day';

  @override
  String get prayerNextDay => 'Next day';

  @override
  String get prayerToday => 'Today';

  @override
  String get prayerNextBadge => 'Next';

  @override
  String get qiblaAngle => 'Qibla angle';

  @override
  String get qiblaDistanceLabel => 'To Makkah';

  @override
  String get qiblaPhoneLabel => 'Phone heading';

  @override
  String qiblaKilometres(String km) {
    return '$km km';
  }

  @override
  String get libraryBrowse => 'Browse';

  @override
  String get libraryLive => 'Live';

  @override
  String get khatmaGoalTitle => 'Khatma goal';

  @override
  String get khatmaGoalHint =>
      'Choose how many days to finish the Quran in; the daily wird follows.';

  @override
  String get khatmaCancel => 'Remove goal';

  @override
  String get khatmaTodayDone => 'Today\'s share is done. May Allah bless you.';

  @override
  String get khatmaNoStreak => 'Read a page today to start a streak';

  @override
  String khatmaDays(String n, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$n days',
      one: '1 day',
    );
    return '$_temp0';
  }

  @override
  String khatmaStreak(String n, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$n days in a row',
      one: '1 day in a row',
    );
    return '$_temp0';
  }

  @override
  String khatmaEndsOn(String date) {
    return 'You finish on $date';
  }

  @override
  String khatmaToday(String target, String read) {
    return 'Today: $target pages · read $read';
  }

  @override
  String get readerPaperAmber => 'Warm night';

  @override
  String get readerFullscreen => 'Full screen';

  @override
  String get readerExitFullscreen => 'Exit full screen';

  @override
  String get searchTitle => 'Search';

  @override
  String get searchHint => 'Search the Quran, adhkar, hadith…';

  @override
  String get searchIntro =>
      'Search surahs and verses, adhkar, hadith topics and the app\'s sections, even without internet. Type 2:255 to open a verse.';

  @override
  String get searchTry => 'Try';

  @override
  String get searchNoResults => 'Nothing matches that. Try another word.';

  @override
  String get searchSections => 'In the app';

  @override
  String get searchSurahs => 'Surahs';

  @override
  String get searchVerses => 'Verses';

  @override
  String get searchHadithTopics => 'Hadith topics';

  @override
  String searchVerseCount(String count) {
    return '$count verses';
  }

  @override
  String searchShowAll(String count) {
    return 'Show all $count';
  }

  @override
  String homePrayerMinutes(int count, String number) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$number minutes',
      one: '1 minute',
    );
    return '$_temp0';
  }

  @override
  String homePrayerHours(String hours, String minutes) {
    return '$hours h $minutes min';
  }

  @override
  String get memorizeTitle => 'Memorize';

  @override
  String get memorizeIntro =>
      'Choose a surah and a range, repeat each verse, then hide the text and recite it from memory.';

  @override
  String get memorizeFindSurah => 'Find a surah';

  @override
  String get memorizeFrom => 'From verse';

  @override
  String get memorizeTo => 'to';

  @override
  String get memorizeShow => 'Show';

  @override
  String get memorizeFirstWord => 'First word';

  @override
  String get memorizeHide => 'Hide';

  @override
  String get memorizeRepeatEach => 'Repeat each verse';

  @override
  String get memorizeTapToReveal => 'Recite it, then tap to check';

  @override
  String get memorizeDone => 'Memorized';

  @override
  String get memorizeMarkRange => 'Mark the range memorized';

  @override
  String get memorizeClearRange => 'Clear the range';

  @override
  String memorizeOverall(String done, String total) {
    return '$done of $total verses memorized';
  }

  @override
  String memorizeRepeated(String count, String target) {
    return 'Repeated $count of $target';
  }

  @override
  String get statsTitle => 'My statistics';

  @override
  String get statsPrivate => 'Worked out on your phone from your own progress.';

  @override
  String get statsReading => 'Quran reading';

  @override
  String get statsToday => 'pages today';

  @override
  String get statsWeek => 'pages this week';

  @override
  String get statsMonth => 'pages in 30 days';

  @override
  String get statsStreak => 'days in a row';

  @override
  String get statsBestStreak => 'best streak';

  @override
  String get statsKhatma => 'of the khatma';

  @override
  String get statsLast30 => 'Last 30 days';

  @override
  String get statsMemorize => 'Memorization';

  @override
  String get statsVerses => 'verses memorized';

  @override
  String get statsSurahsStarted => 'surahs started';

  @override
  String get statsRemembrance => 'Remembrance';

  @override
  String get statsAdhkarDays => 'days with adhkar (30)';

  @override
  String get statsTasbihToday => 'tasbih today';

  @override
  String get statsTasbihTotal => 'tasbih in all';

  @override
  String get zakatTitle => 'Zakat calculator';

  @override
  String get zakatSubtitle => 'An estimate for money, gold and trade';

  @override
  String get zakatNeedPrice =>
      'Enter the price of a gram to work out the nisab';

  @override
  String get zakatDue => 'Zakat due (2.5%)';

  @override
  String get zakatBelowNisab => 'Below the nisab: no zakat due';

  @override
  String get zakatPrices => 'Today\'s prices and nisab';

  @override
  String get zakatBasisGold => 'Gold nisab (85 g)';

  @override
  String get zakatBasisSilver => 'Silver nisab (595 g)';

  @override
  String get zakatGoldPrice => 'Price of 1 g of 24k gold';

  @override
  String get zakatSilverPrice => 'Price of 1 g of silver';

  @override
  String get zakatAssets => 'What you own';

  @override
  String get zakatCash => 'Cash and bank balances';

  @override
  String get zakatCashHint => 'Held for a full lunar year';

  @override
  String get zakatSilver => 'Silver (grams)';

  @override
  String get zakatTrade => 'Trade goods';

  @override
  String get zakatTradeHint => 'At today\'s selling value';

  @override
  String get zakatOwed => 'Money owed to you, expected back';

  @override
  String get zakatLiabilities => 'What you owe';

  @override
  String get zakatDebts => 'Debts due now';

  @override
  String get zakatDebtsHint => 'Deducted from your wealth';

  @override
  String get zakatDisclaimer =>
      'A simplified estimate, not a fatwa. Scholars differ on details such as worn jewellery and the nisab; ask a scholar you trust about your case. Nothing you type is saved.';

  @override
  String zakatWealth(String amount) {
    return 'Zakatable wealth: $amount';
  }

  @override
  String zakatNisab(String amount) {
    return 'Nisab: $amount';
  }

  @override
  String zakatGold(String karat) {
    return 'Gold ${karat}k (grams)';
  }

  @override
  String get prayerRemaining => 'Time left';

  @override
  String prayerIn(String time) {
    return 'in $time';
  }

  @override
  String prayerSince(String time) {
    return '$time ago';
  }

  @override
  String get offlineBanner => 'You\'re offline. Saved content still works.';

  @override
  String get errorReportTitle => 'Error report';

  @override
  String get errorReportNone => 'No errors recorded';

  @override
  String get errorReportPrivacy =>
      'Kept on this phone only. Share it with the developer if you want; nothing is sent by itself.';

  @override
  String get errorReportShare => 'Share the report';

  @override
  String get errorReportClear => 'Clear';

  @override
  String errorReportCount(String count) {
    return '$count recorded on this phone';
  }

  @override
  String get downloadsStoriesTab => 'Stories';

  @override
  String get downloadsLibraryTab => 'Library';

  @override
  String get firstRunAccountTitle => 'Welcome to Madar Al-Huda';

  @override
  String get firstRunAccountBody =>
      'Sign in to keep your prayer, Academy and khatma progress and take it to any device. You can start as a guest and sign in later.';

  @override
  String get firstRunContinueAsGuest => 'Continue as a guest';

  @override
  String get firstRunGoogleOpening => 'Opening Google sign-in…';

  @override
  String get firstRunLookTitle => 'Choose your language and look';

  @override
  String get firstRunNext => 'Next';

  @override
  String get firstRunNotificationsTitle => 'Notifications';

  @override
  String get firstRunNotificationsBody =>
      'Choose reminders for prayer times, adhkar, and more. They’re scheduled on your phone, and you can change them any time in Settings.';

  @override
  String get firstRunNotificationsAllow => 'Enable reminders and start';

  @override
  String get firstRunLocationBody =>
      'Your location gives exact prayer times and the qibla wherever you are. It stays on your phone. You can also pick a city later.';

  @override
  String get firstRunSelectAll => 'Select all';

  @override
  String get firstRunClearAll => 'Clear all';

  @override
  String get firstRunStart => 'Start';

  @override
  String get feedbackTitle => 'Report a problem or suggest';

  @override
  String get feedbackSettingsSubtitle =>
      'Tell us what is wrong or what you would like';

  @override
  String get feedbackIntro =>
      'Your message goes straight to the app\'s team. Thank you for helping improve Madar Al-Huda.';

  @override
  String get feedbackProblem => 'Problem';

  @override
  String get feedbackSuggestion => 'Suggestion';

  @override
  String get feedbackProblemHint => 'What happened, and where in the app?';

  @override
  String get feedbackSuggestionHint => 'What would you like to see?';

  @override
  String get feedbackContact => 'Email or phone for a reply (optional)';

  @override
  String get feedbackPrivacy =>
      'Only what you write and the app\'s build number are sent.';

  @override
  String get feedbackSend => 'Send';

  @override
  String get feedbackThanks => 'Thank you, your message arrived.';

  @override
  String get feedbackDone => 'Done';

  @override
  String get feedbackTooShort => 'Write a little more first.';

  @override
  String get feedbackTooMany =>
      'You\'ve sent several messages recently. Try again in an hour.';

  @override
  String get feedbackFailed =>
      'Couldn\'t send. Check the connection and try again.';

  @override
  String get namesTitle => 'The Beautiful Names of Allah';

  @override
  String get namesSubtitle => 'The names, their meanings and evidence';

  @override
  String get namesSearch => 'Search a name or a meaning';

  @override
  String get namesComingSoon =>
      'The names and their explanation will be added soon.';

  @override
  String get namesVerseReference => 'Al-A\'raf 7:180';

  @override
  String get namesMeaning => 'Meaning';

  @override
  String get namesEvidence => 'Evidence';

  @override
  String get namesSource => 'Source';

  @override
  String get namesDescription => 'Explanation';

  @override
  String get namesImpact => 'Living by this name';

  @override
  String get namesDua => 'Supplication';

  @override
  String namesPosition(String number, String total) {
    return 'Name $number of $total';
  }

  @override
  String get namesCopied => 'Copied';

  @override
  String recitationResumeVerse(String surah, String ayah) {
    return 'Continue $surah from verse $ayah';
  }

  @override
  String recitationResumeTime(String surah, String time) {
    return 'Continue $surah from $time';
  }

  @override
  String iqamaOf(String prayer) {
    return '$prayer iqama';
  }

  @override
  String iqamaIn(String time) {
    return 'Iqama in $time';
  }

  @override
  String iqamaAt(String time) {
    return 'Iqama $time';
  }

  @override
  String get iqamaSettingsTitle => 'Time between adhan and iqama';

  @override
  String get iqamaSettingsHint =>
      'Defaults follow your country; change any prayer. Friday prayer has no iqama countdown.';

  @override
  String iqamaMinutes(String minutes) {
    return '$minutes min';
  }

  @override
  String get iqamaNone => 'No iqama';

  @override
  String get iqamaReset => 'Restore defaults';

  @override
  String get remindersBeforeIqama => 'Before the iqama';

  @override
  String get remindersBeforeIqamaSubtitle => '2 minutes before';

  @override
  String reminderIqamaTitle(String prayer) {
    return '$prayer iqama in 2 minutes';
  }

  @override
  String get reminderIqamaBody => 'Get ready for the prayer';

  @override
  String get learningFormatRead => 'Read';

  @override
  String get learningReadSeries => 'Start reading';

  @override
  String get hadithBooksTitle => 'Books';

  @override
  String get hadithContinueReading => 'Continue reading';

  @override
  String get hadithChapterVerses => 'Verses mentioned';

  @override
  String hadithVerseRef(int count, String surah, String range) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$surah $range',
      one: '$surah $range',
    );
    return '$_temp0';
  }

  @override
  String get hadithChaptersTitle => 'Chapters';

  @override
  String get hadithAllHadiths => 'All hadiths';

  @override
  String hadithChapterCount(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText chapters',
      one: '1 chapter',
    );
    return '$_temp0';
  }

  @override
  String hadithReadProgress(String read, String total) {
    return '$read of $total read';
  }

  @override
  String get hadithBookSearchHint => 'Search in this book';

  @override
  String get hadithBookNotInstalled =>
      'This book is not installed on this device.';

  @override
  String get hadithDownloadsTitle => 'Hadith downloads';

  @override
  String get hadithDownloadsIntro =>
      'Installed books open without an internet connection. Your favorites and progress stay when you update or remove a book.';

  @override
  String get hadithDownloadsEmpty => 'No books are available to download yet.';

  @override
  String get hadithDownloadsOffline =>
      'The list of books could not be loaded. Check your connection.';

  @override
  String get hadithDownload => 'Download';

  @override
  String get hadithUpdate => 'Update';

  @override
  String get hadithRemoveBook => 'Remove';

  @override
  String hadithRemoveBookTitle(String title) {
    return 'Remove “$title”?';
  }

  @override
  String get hadithRemoveBookBody =>
      'The book is removed from this device. Your favorites and progress are kept.';

  @override
  String hadithPackageSize(String size) {
    return 'Download size: $size';
  }

  @override
  String hadithInstalledVersion(String version) {
    return 'Installed · version $version';
  }

  @override
  String hadithNewVersion(String version) {
    return 'New version $version available';
  }

  @override
  String get hadithDownloadFailed =>
      'The download failed. Check your connection and try again.';

  @override
  String hadithDownloading(String percent) {
    return 'Downloading… $percent';
  }

  @override
  String hadithSourceVersion(String version) {
    return 'version $version';
  }

  @override
  String get hadithSearchTitle => 'Search hadiths';

  @override
  String get hadithSearchTextsHint => 'Text, narrator, number, explanation…';

  @override
  String hadithSearchInTexts(String query) {
    return 'Search hadith texts for “$query”';
  }

  @override
  String get hadithSearchNoResults =>
      'No matching hadiths in the installed books.';

  @override
  String get hadithSearchNoBooks => 'Install a book to search hadith texts.';

  @override
  String get hadithSearchMore => 'Show more';

  @override
  String get hadithFilterBook => 'Book';

  @override
  String get hadithFilterAllBooks => 'All books';

  @override
  String get hadithFilterGrade => 'Grade';

  @override
  String get hadithFilterAuthentic => 'Authentic';

  @override
  String get hadithFilterGood => 'Good';

  @override
  String get hadithFilterWeak => 'Weak';

  @override
  String get hadithFilterFavorites => 'Favorites only';

  @override
  String hadithResultCount(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText results',
      one: '1 result',
    );
    return '$_temp0';
  }

  @override
  String hadithRecordNumber(String number) {
    return 'Hadith $number';
  }

  @override
  String hadithNarrator(String name) {
    return 'Narrator: $name';
  }

  @override
  String get hadithGradesTitle => 'Grading';

  @override
  String hadithGradedBy(String scholar) {
    return 'Graded by $scholar';
  }

  @override
  String get hadithGradesDiffer =>
      'Scholars differ on the grade of this hadith.';

  @override
  String get hadithReferencesTitle => 'References';

  @override
  String get hadithAlsoIn => 'Also in';

  @override
  String get hadithRelatedTitle => 'Related hadiths';

  @override
  String get hadithBookmark => 'Bookmark';

  @override
  String get hadithRemoveBookmark => 'Remove bookmark';

  @override
  String get hadithMarkRead => 'Mark as read';

  @override
  String get hadithMarkedRead => 'Read';

  @override
  String get hadithMarkMemorized => 'Mark as memorized';

  @override
  String get hadithMemorized => 'Memorized';

  @override
  String get hadithTextSize => 'Text size';

  @override
  String get hadithReportError => 'Report an error';

  @override
  String hadithReportPrefill(String id) {
    return 'About hadith $id: ';
  }

  @override
  String get hadithRecordUnavailable =>
      'This hadith is not available on this device.';

  @override
  String get hadithEditorNote => 'Editor\'s note';

  @override
  String get hadithOfTheDay => 'Hadith of the day';

  @override
  String hadithDayAbout(String subject) {
    return 'About $subject';
  }

  @override
  String get hadithLearningTitle => 'Learning and review';

  @override
  String hadithDueToday(String countText, int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$countText hadiths to review today',
      one: '1 hadith to review today',
    );
    return '$_temp0';
  }

  @override
  String get hadithReviewStart => 'Start review';

  @override
  String get hadithSectionToMemorize => 'I want to memorize';

  @override
  String get hadithSectionLearning => 'Memorizing now';

  @override
  String get hadithSectionMemorized => 'Memorized';

  @override
  String get hadithSectionRead => 'Recently read';

  @override
  String get hadithLearningEmpty =>
      'Nothing here yet. Choose a hadith to memorize from its page.';

  @override
  String get hadithMemorizeMenu => 'Memorization';

  @override
  String get hadithMemoNone => 'Not memorizing';

  @override
  String get hadithMemoPlanned => 'I want to memorize it';

  @override
  String get hadithMemoLearning => 'I\'m memorizing it';

  @override
  String get hadithMemoMemorized => 'I have memorized it';

  @override
  String hadithNextReview(String date) {
    return 'Next review: $date';
  }

  @override
  String get hadithRecallTitle => 'Recall';

  @override
  String get hadithRecallPrompt =>
      'Say the hadith from memory, then check yourself.';

  @override
  String hadithRecallHint(String words) {
    return 'It begins: $words';
  }

  @override
  String get hadithRecallShow => 'Show the hadith';

  @override
  String get hadithRecallRemembered => 'I remembered it';

  @override
  String get hadithRecallForgot => 'I need to review it';

  @override
  String get hadithRecallDone => 'No more reviews today.';

  @override
  String get hadithRecallNone => 'Nothing is due for review.';

  @override
  String get hadithNotAvailable =>
      'This hadith is not available on this device.';

  @override
  String get hadithRecallSaveFailed =>
      'Your answer could not be saved. Please try again.';

  @override
  String get hadithRecallLoadFailed => 'This hadith could not be opened.';

  @override
  String get hadithRecallRetry => 'Try again';

  @override
  String get hadithOpenFull => 'Open the hadith';

  @override
  String get hadithCitedInFiqh => 'Cited in comparative fiqh';

  @override
  String get remindersHadithOfDay => 'Hadith of the day';

  @override
  String remindersHadithOfDaySubtitle(String time) {
    return 'A hadith from your installed books at $time';
  }

  @override
  String get hadithTabBooks => 'Hadith Books';

  @override
  String get hadithTabTopics => 'Topics';

  @override
  String get hadithBookOffline => 'Available offline';

  @override
  String get hadithBookOnlineOnly => 'Read online';

  @override
  String get hadithBookUpdateAvailable => 'Update available';

  @override
  String get hadithBooksOfflineNote =>
      'You\'re offline. Only downloaded books are shown.';

  @override
  String get hadithBooksEmpty => 'No published books yet.';

  @override
  String get hadithReadingOnlineNote =>
      'You are reading this book online. Download it to read without a connection.';

  @override
  String get hadithBookNoDownload =>
      'No download is available for this book yet.';

  @override
  String hadithLastRead(String number) {
    return 'Last read: hadith $number';
  }

  @override
  String get hadithErrorEmpty =>
      'This download contains no hadiths, so it was not installed.';

  @override
  String get hadithErrorChecksum =>
      'The downloaded file is damaged or incomplete. Try again.';

  @override
  String get hadithErrorIncomplete =>
      'The download was interrupted. It will resume when you try again.';

  @override
  String get hadithErrorInvalid =>
      'This book file is not valid, so it was not installed. Your installed version was kept.';

  @override
  String get hadithErrorUnsupported =>
      'This book needs a newer version of the app.';

  @override
  String get hadithErrorMismatch =>
      'The file is not the book that was listed. It was not installed.';

  @override
  String get hadithErrorBase =>
      'This update needs a different installed version. Download the full book.';

  @override
  String get hadithErrorNetwork =>
      'No connection. Check your internet and try again.';

  @override
  String get hadithRelatedContent => 'Related content';

  @override
  String get hadithRelationExactNarration => 'Same narration';

  @override
  String get hadithRelationExcerpt => 'Excerpt';

  @override
  String get hadithRelationRelatedNarration => 'Related narration';

  @override
  String get hadithRelationSupportingEvidence => 'Supporting evidence';

  @override
  String get hadithRelationThematic => 'Same theme';

  @override
  String get hadithTargetQuranVerse => 'Quran verse';

  @override
  String get hadithTargetTafsir => 'Tafsir';

  @override
  String get hadithTargetFiqhIssue => 'Comparative fiqh';

  @override
  String get hadithTargetAdhkar => 'Adhkar';

  @override
  String get hadithTargetHisn => 'Hisn al-Muslim';

  @override
  String get hadithTargetMerit => 'Merit of remembrance';

  @override
  String get hadithTargetArticle => 'Article';

  @override
  String get hadithTargetLesson => 'Lesson';

  @override
  String get hadithTargetQuiz => 'Quiz';

  @override
  String get hadithTargetNameOfAllah => 'Name of Allah';

  @override
  String get hadithTargetSeerahEpisode => 'Seerah episode';

  @override
  String get hadithTargetCompanionStory => 'Companion story';

  @override
  String get hadithTargetHadith => 'Hadith';

  @override
  String get hadithRelationUnavailableOffline =>
      'Available when you are online or the book is installed.';

  @override
  String hadithRelationEvidence(String text) {
    return 'Evidence: $text';
  }

  @override
  String get hadithRelationNotOnDevice =>
      'This item is not available on this device right now.';

  @override
  String hadithWithdrawnNotice(String titles) {
    return '“$titles” was withdrawn by the publisher and removed from this device. Your favorites and progress are kept.';
  }

  @override
  String get hadithWithdrawnDismiss => 'Dismiss';

  @override
  String get hadithWithdrawnReplaced =>
      'A corrected version is available to download.';

  @override
  String get hadithNarratorOnly => 'Narrator only';

  @override
  String get hadithEditorialNarrators => 'Editorial narrator attributions';

  @override
  String get hadithEditorialGlossary => 'Editorial glossary';

  @override
  String get hadithEditorialEnrichment => 'Editorial annotations';

  @override
  String get hadithEditorialExplanation => 'Editorial explanation';

  @override
  String get hadithEditorialBenefit => 'Editorial benefit';

  @override
  String get hadithEditorialParallel => 'Parallel narration';

  @override
  String get hadithEditorialTakhrij => 'Editorial takhrij';

  @override
  String get hadithEditorialCollectionGrading =>
      'Scholarly grading of the collection’s chain';

  @override
  String get hadithEditorialParallelGrading =>
      'Scholarly grading of the parallel narration';

  @override
  String get hadithEditorialParallelNarrators =>
      'Narrators of the parallel report';

  @override
  String get hadithEditorialTranslationClarification =>
      'Translation clarification';

  @override
  String get hadithEditorialWarnings => 'Editorial warnings';

  @override
  String get hadithNarratorCompanion => 'Companion';

  @override
  String get hadithNarratorTransmitter => 'Subsequent transmitter';

  @override
  String get hadithNarrationVariant => 'Narration variant';

  @override
  String get hadithWarningDisputedAuthenticity => 'Disputed authenticity';

  @override
  String get hadithWarningAttribution => 'Attribution discrepancy';

  @override
  String get hadithWarningTranslation => 'Translation discrepancy';

  @override
  String get hadithWarningQudsi =>
      'Classification as Hadith Qudsi is unverified';

  @override
  String get academyContinue => 'Continue learning';

  @override
  String get academyLevelFND => 'Foundation';

  @override
  String get academyLevelINT => 'Intermediate';

  @override
  String get academyLevelADV => 'Advanced';

  @override
  String academyLessonsProgress(int done, int total) {
    String _temp0 = intl.Intl.pluralLogic(
      total,
      locale: localeName,
      other: '$total lessons',
      one: '1 lesson',
    );
    return '$done of $_temp0';
  }

  @override
  String academyLessonCount(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count lessons',
      one: '1 lesson',
    );
    return '$_temp0';
  }

  @override
  String get academyTrackAQD => 'Creed';

  @override
  String get academyTrackPUR => 'Purification';

  @override
  String get academyTrackSAL => 'Prayer';

  @override
  String get academyTrackFST => 'Fasting';

  @override
  String get academyTrackZAK => 'Zakat';

  @override
  String get academyTrackHAJ => 'Hajj and Umrah';

  @override
  String get academyTrackETH => 'Ethics and manners';

  @override
  String get academyTrackQUR => 'Quran sciences';

  @override
  String get academyTrackHAD => 'Hadith sciences';

  @override
  String get academyTrackUSL => 'Principles of jurisprudence';

  @override
  String get academyNoLessonsYet =>
      'No lessons are published in this part yet.';

  @override
  String get academyMarkComplete => 'Mark lesson as complete';

  @override
  String get academyLessonCompleted => 'Completed';

  @override
  String get academyNextLesson => 'Next lesson';

  @override
  String get academyPreviousLesson => 'Previous lesson';

  @override
  String get academyTextSize => 'Text size';

  @override
  String get academyLessonUnavailable =>
      'This lesson is not available. It may have been withdrawn or not downloaded yet.';

  @override
  String get academyCouldNotLoad =>
      'The Academy could not be loaded. Check your connection and try again.';

  @override
  String get academyTakeQuiz => 'Take the lesson quiz';

  @override
  String get academyQuizTitle => 'Lesson quiz';

  @override
  String get academySubmitAnswers => 'Submit answers';

  @override
  String academyScoreLine(int score, int total) {
    return 'Score: $score of $total';
  }

  @override
  String academyPassMarkLine(int mark) {
    return 'Pass mark: $mark';
  }

  @override
  String get academyPassed => 'Passed';

  @override
  String get academyNotPassed => 'Not passed yet';

  @override
  String get academyAnswerCorrect => 'Correct';

  @override
  String get academyAnswerWrong => 'Not correct';

  @override
  String get academyUnanswered => 'Not answered';

  @override
  String academyCorrectAnswerIs(String answer) {
    return 'Correct answer: $answer';
  }

  @override
  String get academyTryAgain => 'Try again';

  @override
  String academyQuestionsSkipped(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other:
          '$count questions need a format this version cannot show yet and were left out.',
      one: '1 question needs a format this version cannot show yet and was left out.',
    );
    return '$_temp0';
  }

  @override
  String get academyBySkill => 'By skill';

  @override
  String get academyByLevel => 'By level';

  @override
  String get academyByTrack => 'By track';

  @override
  String get academyExamsHeading => 'Exams';

  @override
  String get academyStartExam => 'Start exam';

  @override
  String academyExamIntro(int count, int mark) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count questions',
      one: '1 question',
    );
    return '$_temp0. Pass mark $mark. Taking the exam needs an internet connection; your result is kept with your progress.';
  }

  @override
  String get academyExamOffline =>
      'The exam needs an internet connection. Your answers are kept on this device; connect and try again.';

  @override
  String get academyExamUnavailable => 'The exam is not available right now.';

  @override
  String get academyExamRejected =>
      'The answers could not be accepted. Please check them and submit again.';

  @override
  String get academyViewProgress => 'My progress';

  @override
  String get academyProgressTitle => 'My progress';

  @override
  String academyLessonsCompletedLine(int done, int total) {
    return '$done of $total published lessons completed';
  }

  @override
  String academyQuizzesPassedLine(int count) {
    return 'Quizzes passed: $count';
  }

  @override
  String academyExamsPassedLine(int count) {
    return 'Exams passed: $count';
  }

  @override
  String get academyAchievementsHeading => 'Achievements';

  @override
  String get academyAchievementfirstlesson => 'First lesson completed';

  @override
  String get academyAchievementtenlessons => '10 lessons completed';

  @override
  String get academyAchievementfiftylessons => '50 lessons completed';

  @override
  String get academyAchievementfirstquizpassed => 'First quiz passed';

  @override
  String get academyAchievementfirsttrackcomplete => 'First track completed';

  @override
  String get academyAchievementfirstlevelcomplete => 'First level completed';

  @override
  String get academyAchievementfirstexampassed => 'First exam passed';

  @override
  String get academyNoAchievementsYet => 'Achievements appear as you study.';

  @override
  String get academyCertificatesHeading => 'Certificates';

  @override
  String get academyNoCertificatesYet =>
      'Pass an exam to be able to issue a certificate.';

  @override
  String academyCertificateTrack(String name) {
    return 'Track: $name';
  }

  @override
  String academyCertificateLevel(String name) {
    return 'Level: $name';
  }

  @override
  String get academyCertificateAcademy => 'The full curriculum';

  @override
  String get academyIssueCertificate => 'Issue certificate';

  @override
  String get academyCertificateNameLabel =>
      'Name on the certificate (optional)';

  @override
  String academyCertificateIssuedOn(String date) {
    return 'Issued $date';
  }

  @override
  String get academyCertificateLocalNote =>
      'Issued on this device. It is a self-study record, not an ijazah, not accredited and not a fatwa, and it cannot be verified centrally.';

  @override
  String get academyCancel => 'Cancel';

  @override
  String get academyShareCertificate => 'Share or save PDF';

  @override
  String get academyPreviewCertificate => 'View certificate';

  @override
  String get academyCertificateIssueFailed =>
      'Could not issue the certificate. Try again.';

  @override
  String get academyShareFailed =>
      'Could not share the certificate on this device.';

  @override
  String get academyLessonUpdated => 'Updated since you read it';

  @override
  String get academyOfflineTitle => 'Academy offline copy';

  @override
  String get academyOfflineBody =>
      'Opened lessons are saved. Download all lessons, activities and practice quizzes to study offline. Exams and recordings need a connection.';

  @override
  String academyCacheSize(String size) {
    return 'Saved copy: $size';
  }

  @override
  String get academyRefreshNow => 'Download all lessons';

  @override
  String get academyClearCopy => 'Delete saved copy';

  @override
  String get academyClearConfirm =>
      'Delete the saved copy of the Academy? Your progress stays. Without a connection the lessons will not open until you reconnect.';

  @override
  String get academyCopyCleared => 'Saved copy deleted.';

  @override
  String get academyMediaTitle => 'Listen and watch';

  @override
  String get academyMediaAudio => 'Audio';

  @override
  String get academyMediaVideo => 'Video';

  @override
  String get academyMediaPlay => 'Play';

  @override
  String get academyMediaSave => 'Save for offline';

  @override
  String get academyMediaRemove => 'Remove saved copy';

  @override
  String get academyMediaFailed =>
      'Could not play this file. Check your connection and try again.';

  @override
  String get academyMediaSaveFailed => 'Could not save this file.';

  @override
  String get academyLinksTitle => 'Related';

  @override
  String academyLinkQuran(String ref) {
    return 'Qur\'an $ref';
  }

  @override
  String academyLinkHadith(String ref) {
    return 'Hadith $ref';
  }

  @override
  String academyLinkFiqh(String ref) {
    return 'Fiqh issue $ref';
  }

  @override
  String academyLinkAdhkar(String ref) {
    return 'Remembrance $ref';
  }

  @override
  String academyLinkArticle(String ref) {
    return 'Article $ref';
  }

  @override
  String academyLinkStory(String ref) {
    return 'Story $ref';
  }

  @override
  String get academyActivitiesHeading => 'Practice';

  @override
  String get academyActivityPick => 'Choose…';

  @override
  String get academyActivityCheck => 'Check my answers';

  @override
  String academyStepsDone(int done, int total) {
    return '$done of $total done';
  }

  @override
  String academyActivityResult(int correct, int total) {
    return '$correct of $total correct';
  }

  @override
  String get academyActivityNotGraded =>
      'Practice only: it is not graded and never counts toward a certificate.';

  @override
  String get academyActivityShowKey => 'Show the model answer';

  @override
  String get academyActivityMarkDone => 'Mark as done';

  @override
  String get academyActivityDone => 'Done';

  @override
  String get academyMediaSubtitles => 'Subtitles';

  @override
  String get academyActivityDragHint =>
      'Drag each item onto its group, or choose its group from the menu under it.';

  @override
  String get academyActivityOrderHint =>
      'Drag the items into order, or move them with the arrow.';

  @override
  String get academyActivityMoveUp => 'Move up';

  @override
  String get academyActivityRetry => 'Try again';

  @override
  String get academyActivityYourAnswer => 'Your answer';

  @override
  String get academyActivityReflectionPrivate =>
      'This stays on this screen only: it is not saved or sent anywhere.';

  @override
  String get academyActivityOpenNote =>
      'Open activity: there is no automatic grading. Write your answer, then mark it done.';

  @override
  String get academyActivityOpenNoteModel =>
      'Open activity: there is no automatic grading. Write your answer, then compare it with the model answer.';

  @override
  String get academyActivitySavedOnDevice =>
      'What you write is saved on this device, and in your account if you keep your progress there.';

  @override
  String get academyActivityHideKey => 'Hide the model answer';

  @override
  String get academyActivityModelHeading => 'Model answer';

  @override
  String get academyActivityFillHint =>
      'Write the missing word or phrase in each box.';

  @override
  String get academyActivityRight => 'Right';

  @override
  String get academyActivityWrong => 'Not right yet';

  @override
  String academyActivityAnswerNumber(int number) {
    return 'Your answer to question $number';
  }

  @override
  String get academyReviewTile => 'Daily review';

  @override
  String academyReviewDue(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count cards due today',
      one: '1 card due today',
      zero: 'Nothing due today',
    );
    return '$_temp0';
  }

  @override
  String get academyReviewTitle => 'Daily review';

  @override
  String get academyReviewShowAnswer => 'Show the answer';

  @override
  String get academyReviewRemembered => 'I remembered';

  @override
  String get academyReviewForgot => 'I forgot';

  @override
  String academyReviewProgress(int index, int total) {
    return 'Card $index of $total';
  }

  @override
  String get academyReviewFinished =>
      'Review finished for today. Cards you missed come back soonest.';

  @override
  String get academyReviewNothing => 'No cards are due today.';

  @override
  String get academyReviewNeedsApp =>
      'Daily review keeps its schedule on this device, so it needs the app. It is not available in the browser.';

  @override
  String get academyExamTooMany =>
      'Too many exam requests from this connection. Please wait a few minutes and try again.';

  @override
  String get academyTrackStatusDone => 'Completed';

  @override
  String get academyTrackStatusByExam => 'Passed by exam';

  @override
  String get academyTrackStatusCurrent => 'You are here';

  @override
  String get academyTrackStatusOpen => 'Open';

  @override
  String get academyTrackStatusLocked => 'Locked';

  @override
  String academyLevelPathHeading(String level) {
    return '$level path';
  }

  @override
  String get academyInOrder => 'In order';

  @override
  String academyTracksCleared(String done, String total) {
    return '$done of $total tracks';
  }

  @override
  String academyLessonOf(String index, String total) {
    return 'Lesson $index of $total';
  }

  @override
  String academyLessonNumber(String index) {
    return 'Lesson $index';
  }

  @override
  String get academyContinueLesson => 'Continue the lesson';

  @override
  String academySkipByExamLink(String track) {
    return 'Know it already? Take the $track exam to skip it';
  }

  @override
  String get academySkipTrackTitle => 'Skip the track with the exam';

  @override
  String academySkipTrackBody(String track, String next) {
    return 'Pass the $track exam and $next opens right away.';
  }

  @override
  String academySkipTrackBodyLast(String track) {
    return 'Pass the $track exam to clear this track.';
  }

  @override
  String academyLessonLockedTitle(String index) {
    return 'Lesson $index is locked';
  }

  @override
  String get academyLessonLockedBody =>
      'Lessons open in order. Complete the lesson before it, or pass its short quiz, and this one opens.';

  @override
  String get academyNeededNow => 'Needed now';

  @override
  String academyGoToLesson(String index) {
    return 'Go to lesson $index';
  }

  @override
  String get academyOrTakeTrackExam => 'Or take the track exam to skip it';

  @override
  String academyTrackLockedTitle(String track) {
    return '$track is locked';
  }

  @override
  String academyTrackLockedBody(String track, String previous) {
    return '$track opens after $previous, in one of two ways:';
  }

  @override
  String academyWayFinishLessons(String track) {
    return 'Complete the $track lessons';
  }

  @override
  String academyWayPassExam(String track) {
    return 'Or pass the $track exam';
  }

  @override
  String academyContinueTrack(String track) {
    return 'Continue $track';
  }

  @override
  String academyTakeTrackExam(String track) {
    return 'Take the $track exam';
  }

  @override
  String academyLevelLockedBody(String level, String previous) {
    return '$level opens once every track of $previous is cleared, by its lessons or by its exam.';
  }

  @override
  String get academyExamLockedNote =>
      'This exam opens with its track. Clear the track before it first.';

  @override
  String get academyExamIfPassTitle => 'If you pass';

  @override
  String get academyExamIfPass =>
      'This track counts as cleared and the next one opens at once. Its lessons all stay open to read.';

  @override
  String get academyExamIfFailTitle => 'If you do not pass';

  @override
  String get academyExamIfFail =>
      'You lose nothing: your lesson progress stays as it is, and you can try again right away.';

  @override
  String get academyOpenedNow => 'Opened now';

  @override
  String get academyExamProgressKept =>
      'Your lesson progress is kept. Try again whenever you are ready.';

  @override
  String get academyNextLockedHint =>
      'Complete this lesson or pass its short quiz to open the next one.';

  @override
  String get academyFinalLocked => 'Opens after the three levels';

  @override
  String academyTrackPosition(String level, String index, String total) {
    return '$level · track $index of $total';
  }

  @override
  String get academyLevelShortFND => 'Foundation';

  @override
  String get academyLevelShortINT => 'Intermediate';

  @override
  String get academyLevelShortADV => 'Advanced';

  @override
  String get homeContinueTitle => 'Continue where you left off';

  @override
  String get adhkarSectionsTitle => 'Sections';

  @override
  String get tasbihStatToday => 'Today';

  @override
  String get tasbihStatTotal => 'All time';

  @override
  String get searchFilterAll => 'All';

  @override
  String get searchFilterQuran => 'Quran';

  @override
  String get academyAccountPromptTitle => 'Sign in to your account';

  @override
  String get academyAccountPromptBody =>
      'Sign in with Google to keep your lessons, results and certificates and find them on any device. Nothing is uploaded until you agree.';

  @override
  String get academyAccountPromptLater => 'Not now';

  @override
  String academyTrackExamName(String track) {
    return '$track track exam';
  }

  @override
  String academyLevelFinalName(String level) {
    return '$level: final exam';
  }

  @override
  String get academyFinalName => 'Academy final exam';

  @override
  String get academyExamGenericName => 'Exam';

  @override
  String get academyQuizCompletesLesson =>
      'Pass it and the lesson is completed';

  @override
  String get academyRetakeQuiz => 'Retake the lesson quiz';

  @override
  String get academyLessonDoneNote => 'Well done, you finished this lesson';

  @override
  String get academyMarkCompleteHint => 'Once you have read and listened';

  @override
  String get academyStartExamHint => 'Needs an internet connection';

  @override
  String get loadingLabel => 'Loading';

  @override
  String get academyMediaSaved => 'Saved on this device';

  @override
  String get academyExamNotFound => 'This exam is not available in the app.';

  @override
  String get academyExamNotPublished => 'This exam is not open at the moment.';

  @override
  String get academyExamVersionGone =>
      'This exam was updated and the version you were answering is no longer available. Start a new attempt.';

  @override
  String get academyExamNotReady =>
      'This exam is still being prepared and cannot be taken yet.';

  @override
  String get academyExamAttemptGone =>
      'This attempt can no longer be submitted: it expired or was not recognised. Start a new attempt.';

  @override
  String get academyExamAlreadySubmitted =>
      'This attempt was already submitted. Start a new attempt to try again.';

  @override
  String get academyExamServerError =>
      'Something went wrong on the server. Your answers are kept on this device; try again shortly.';

  @override
  String get academyExamResumed =>
      'You are continuing an attempt you started earlier. Your answers were kept on this device.';

  @override
  String get academyChooseAllThatApply => 'Choose every correct answer.';

  @override
  String get academyPutInOrder => 'Put the items in the right order.';

  @override
  String get academyMatchItems => 'Match each item with its pair.';

  @override
  String get academyMoveUp => 'Move up';

  @override
  String get academyMoveDown => 'Move down';

  @override
  String get academyKeepThisOrder => 'Keep this order as my answer';

  @override
  String get academyChooseMatch => 'Choose';

  @override
  String get reminderActionPrayerTimes => 'Prayer times';

  @override
  String get reminderActionOpenMushaf => 'Open the Mushaf';

  @override
  String get reminderActionLater => 'Later';

  @override
  String get reminderActionContinueReading => 'Continue reading';

  @override
  String get reminderActionStartReview => 'Start reviewing';

  @override
  String get reminderWirdTitle => 'Your daily reading';

  @override
  String reminderWirdBody(String pages) {
    return '$pages pages left for today';
  }

  @override
  String get reminderReviewTitle => 'Time to review';

  @override
  String reminderReviewBody(String cards) {
    return '$cards cards are due today';
  }

  @override
  String reminderStreakTitle(String days) {
    return 'Your streak: $days days';
  }

  @override
  String get reminderStreakBody => 'Read a page today so it doesn\'t break.';

  @override
  String get reminderAyahTitle => 'Verse of the day';

  @override
  String get remindersQuranSection => 'Quran';

  @override
  String get remindersWird => 'Daily reading';

  @override
  String remindersWirdSubtitle(String time) {
    return 'At $time, if today\'s pages are not read yet';
  }

  @override
  String get remindersWirdChange => 'Change the reading time';

  @override
  String get remindersAyahOfDay => 'Verse of the day';

  @override
  String remindersAyahOfDaySubtitle(String time) {
    return 'Every morning at $time';
  }

  @override
  String get remindersLearningSection => 'Learning';

  @override
  String get remindersReview => 'Review cards';

  @override
  String remindersReviewSubtitle(String time) {
    return 'At $time when cards are due';
  }

  @override
  String get remindersStreak => 'Keep the streak';

  @override
  String remindersStreakSubtitle(String time) {
    return 'At $time if nothing is read yet';
  }

  @override
  String get reminderJumuahTitle => 'The Friday prayer in an hour';

  @override
  String get reminderJumuahBody => 'Get ready for the Friday prayer.';

  @override
  String get reminderFridayHourTitle => 'Before Maghrib on Friday';

  @override
  String get reminderFridayHourBody => 'A few minutes for supplication.';

  @override
  String get reminderQiyamTitle => 'The last third of the night';

  @override
  String get reminderQiyamBody => 'A time for night prayer and supplication.';

  @override
  String get reminderDuhaTitle => 'The Duha prayer';

  @override
  String get reminderDuhaBody => 'Its time lasts until shortly before Dhuhr.';

  @override
  String get reminderSeasonDhulHijjahTitle => 'The ten days of Dhul-Hijjah';

  @override
  String get reminderSeasonDhulHijjahBody =>
      'The first ten days of Dhul-Hijjah begin today.';

  @override
  String get reminderSeasonArafahTitle => 'The day of Arafah';

  @override
  String get reminderSeasonArafahBody =>
      'A reminder to make supplication today.';

  @override
  String get reminderSeasonEidFitrTitle => 'Eid al-Fitr Mubarak';

  @override
  String get reminderSeasonEidAdhaTitle => 'Eid al-Adha Mubarak';

  @override
  String get reminderSeasonEidBody =>
      'Check the Eid prayer time at your mosque.';

  @override
  String get reminderSeasonLastTenTitle => 'An odd night of the last ten';

  @override
  String get reminderSeasonLastTenBody =>
      'A night for prayer and supplication.';

  @override
  String get reminderSeasonRamadanTitle => 'Ramadan is near';

  @override
  String get reminderSeasonRamadanBody =>
      'Get ready for the month of fasting and the Quran.';

  @override
  String get remindersWorshipSection => 'Friday and night';

  @override
  String get remindersFriday => 'Friday';

  @override
  String get remindersFridaySubtitle =>
      'An hour before the prayer, and before Maghrib';

  @override
  String get remindersQiyam => 'The last third of the night';

  @override
  String get remindersQiyamSubtitle =>
      'Worked out from Maghrib and Fajr each night';

  @override
  String get remindersDuha => 'Duha prayer';

  @override
  String get remindersDuhaSubtitle => 'Halfway between sunrise and Dhuhr';

  @override
  String get remindersSeasons => 'Islamic seasons';

  @override
  String get remindersSeasonsSubtitle =>
      'Dhul-Hijjah, Arafah, the two Eids and the last ten of Ramadan, by the Umm al-Qura calendar';

  @override
  String get widgetStyleTitle => 'Home-screen widget style';

  @override
  String get widgetStyleViolet => 'Violet';

  @override
  String get widgetStyleAdaptive => 'Follow the system';

  @override
  String get widgetOfTime => 'of the time';

  @override
  String get widgetVerseOfDay => 'Verse of the day';

  @override
  String get widgetTapVerse => 'Tap to open the verse in the Mushaf';

  @override
  String get widgetFeaturedContent => 'Featured today';

  @override
  String get widgetOpenContent => 'View content';

  @override
  String get widgetOpenLink => 'Open link';

  @override
  String get widgetContentEmpty => 'There’s no featured content right now.';

  @override
  String get widgetShortcutMushaf => 'Mushaf';

  @override
  String get widgetShortcutQibla => 'Qibla';

  @override
  String get widgetShortcutAdhkar => 'Adhkar';

  @override
  String get widgetShortcutAcademy => 'Academy';

  @override
  String get tafsirChoose => 'Tafsir';

  @override
  String get tafsirCompare => 'Compare';

  @override
  String get tafsirCompareWith => 'Compare with';

  @override
  String get tafsirCloseCompare => 'Close comparison';

  @override
  String get tafsirNotDownloaded => 'Not downloaded; reading online';

  @override
  String get tafsirDownload => 'Download';

  @override
  String get tafsirUpdate => 'Update';

  @override
  String get tafsirRemoveDownload => 'Delete download';

  @override
  String tafsirDownloading(String percent) {
    return 'Downloading $percent';
  }

  @override
  String get tafsirPause => 'Pause';

  @override
  String get tafsirResume => 'Resume';

  @override
  String get tafsirRetry => 'Retry';

  @override
  String get tafsirCancel => 'Cancel';

  @override
  String tafsirPassage(String from, String to) {
    return 'This passage covers verses $from–$to';
  }

  @override
  String get tafsirEdited => 'Edited by the publisher';

  @override
  String tafsirSource(String source) {
    return 'Source: $source';
  }

  @override
  String get tafsirPreviousVerse => 'Previous verse';

  @override
  String get tafsirShare => 'Share the tafsir';

  @override
  String get tafsirNextVerse => 'Next verse';

  @override
  String get tafsirSearch => 'Search in this tafsir';

  @override
  String get tafsirSearchHint => 'At least two letters';

  @override
  String get tafsirSearchEmpty => 'No match in this tafsir.';

  @override
  String tafsirSearchTotal(String count) {
    return '$count results';
  }

  @override
  String get tafsirManagerTitle => 'Tafsir downloads';

  @override
  String get tafsirManagerIntro =>
      'Download a tafsir once and read it without a connection. Nothing is bundled inside the app.';

  @override
  String tafsirSize(String size, String unpacked) {
    return 'Download $size · $unpacked after unpacking';
  }

  @override
  String tafsirInstalledVersion(String version) {
    return 'Installed version $version';
  }

  @override
  String get tafsirWifiOnly => 'Download over Wi-Fi only';

  @override
  String get tafsirNotEnoughSpace => 'Not enough free space for this tafsir.';

  @override
  String get tafsirChecksumFailed =>
      'The downloaded file did not match its checksum; nothing was installed.';

  @override
  String get tafsirCorruptFile =>
      'The downloaded database is damaged; the previous copy is still in use.';

  @override
  String get tafsirOpenManager => 'Manage tafsir downloads';

  @override
  String get tafsirContinue => 'Continue tafsir reading';

  @override
  String get tafsirNoBooks => 'No tafsir is published yet.';

  @override
  String get tafsirTextSmaller => 'Smaller text';

  @override
  String get tafsirTextLarger => 'Larger text';

  @override
  String lessonReadingTime(int count, String countText) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'About $countText min read',
      one: 'About 1 min read',
    );
    return '$_temp0';
  }

  @override
  String lessonSessionContext(String journey, String number) {
    return '$journey · Session $number';
  }

  @override
  String get lessonNotesAndSources => 'Notes and sources';

  @override
  String get storySources => 'For parents: where the story comes from';

  @override
  String get storyTryAgain => 'Close! Try again.';

  @override
  String get storyMarkRead => 'We read the story';

  @override
  String get storyRead => 'Story read';

  @override
  String get lessonBackToText => 'Back to the text';

  @override
  String lessonNoteLabel(String number) {
    return 'Note $number';
  }

  @override
  String get lessonQuranFallback => 'Qur\'an';

  @override
  String get lessonRelatedHeading =>
      'Related material (optional, after the lesson)';

  @override
  String get academyMadeHeading => 'More to study';

  @override
  String academyMadeSubjects(String level) {
    return 'More subjects in $level';
  }

  @override
  String get academyMadeOptional => 'Optional';

  @override
  String academyMadeLockedTitle(String name) {
    return '$name is locked';
  }

  @override
  String get academyMadeLockedBody => 'Finish these first, and it opens:';

  @override
  String academyMadeAlso(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'And $count more',
      one: 'And 1 more',
    );
    return '$_temp0';
  }

  @override
  String academyMadeMinutes(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count minutes',
      one: '1 minute',
    );
    return '$_temp0';
  }

  @override
  String academyMadeMinLessons(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'Complete any $count lessons',
      one: 'Complete any 1 lesson',
    );
    return '$_temp0';
  }

  @override
  String get academyMadeSources => 'Sources';

  @override
  String academyExamTimeLimit(String time) {
    return 'Time limit: $time. It starts when you start the exam.';
  }

  @override
  String academyExamTimeLeft(String time) {
    return 'Time left: $time';
  }

  @override
  String get academyExamTimeOver => 'The time is over. Send your answers now.';

  @override
  String get academyExamExpired =>
      'The time of this attempt was over before the answers arrived. Start a new attempt.';

  @override
  String academyExamAttemptsLeft(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count attempts left',
      one: '1 attempt left',
    );
    return '$_temp0';
  }

  @override
  String academyExamRetryAt(String time) {
    return 'You have used your attempts. You can try again on $time.';
  }

  @override
  String get occasionsTitle => 'Coming occasions';

  @override
  String get occasionsNote =>
      'Dates are calculated and may differ by a day or two with the moon sighting where you live.';

  @override
  String get occasionSighted => 'After sighting';

  @override
  String occasionInDays(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: 'In $count days',
      one: 'Tomorrow',
      zero: 'Today',
    );
    return '$_temp0';
  }

  @override
  String zakatReference(String price) {
    return 'Reference price per gram: $price';
  }

  @override
  String zakatReferenceSource(String source, String date) {
    return 'Source: $source, as of $date';
  }

  @override
  String zakatReferenceOld(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count days',
      one: '1 day',
    );
    return 'This price is $_temp0 old. Type the current one.';
  }

  @override
  String get zakatReferenceUse => 'Use this price';

  @override
  String get zakatReferenceOpen => 'Open the source';

  @override
  String get logProgressTitle => 'My progress';

  @override
  String get logTodayTitle => 'Today\'s prayers';

  @override
  String get logPrivate =>
      'What you note here is yours alone and is kept on your phone.';

  @override
  String get logUnavailable => 'The tracker is not available on this device.';

  @override
  String get logToday => 'Today';

  @override
  String get logDayBefore => 'Previous day';

  @override
  String get logDayAfter => 'Next day';

  @override
  String get logMonthBefore => 'Previous month';

  @override
  String get logMonthAfter => 'Next month';

  @override
  String get logMonthTitle => 'Month';

  @override
  String get logOnTime => 'On time';

  @override
  String get logCongregation => 'In congregation';

  @override
  String get logLate => 'Late';

  @override
  String get logMissed => 'Missed';

  @override
  String get logNotNoted => 'Not noted';

  @override
  String get logNotYet => 'Not yet due';

  @override
  String get logClear => 'Remove the note';

  @override
  String get logMissedSaved => 'Noted. Add it to the ones to make up?';

  @override
  String get logAddToQada => 'Add to make up';

  @override
  String get logMakeUpSaved => 'Noted. Take a day off the ones to make up?';

  @override
  String get logTakeFromQada => 'Take a day off';

  @override
  String get logSunnahHeading => 'Voluntary prayers (optional)';

  @override
  String get logFastHeading => 'Fasting';

  @override
  String get logFastRecommended => 'Fasting is recommended on this day.';

  @override
  String logFastDays(String count) {
    return 'Days fasted: $count';
  }

  @override
  String logDayPrayers(String count) {
    return 'Prayers noted: $count';
  }

  @override
  String get logExcused => 'Excused day';

  @override
  String get logExcusedHint =>
      'Its prayers are not counted as missed. Stays on this device.';

  @override
  String get logExcusedToday => 'Today is an excused day.';

  @override
  String logAcademyLessons(int count, String number) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$number lessons completed',
      one: '1 lesson completed',
      zero: 'No lessons completed yet',
    );
    return '$_temp0';
  }

  @override
  String get qadaTitle => 'To make up';

  @override
  String get qadaFast => 'Fasting';

  @override
  String get qadaPrayers => 'Prayers';

  @override
  String get qadaMadeUp => 'Made one up';

  @override
  String get qadaAddOne => 'Add one';

  @override
  String get qadaCalculator => 'Estimate calculator';

  @override
  String get qadaYears => 'Years';

  @override
  String get qadaMonths => 'Months';

  @override
  String get qadaExcusedDays => 'Excused days a month';

  @override
  String qadaLess(String label) {
    return 'Less: $label';
  }

  @override
  String qadaMore(String label) {
    return 'More: $label';
  }

  @override
  String get qadaPrayerAmount => 'Number for each of the five prayers';

  @override
  String get qadaFastAmount => 'Number of days';

  @override
  String get qadaEstimateNote =>
      'This only estimates the number, and you can change it before adding. For the ruling in your case, ask a scholar.';

  @override
  String get fastRamadan => 'Ramadan';

  @override
  String get fastVoluntary => 'Voluntary';

  @override
  String get fastMakeUp => 'Make-up';

  @override
  String get fastMissed => 'Did not fast';

  @override
  String get sunnahNowTitle => 'Sunnahs of this time';

  @override
  String get sunnahDone => 'Done';

  @override
  String sunnahFastDay(String day) {
    return 'Fasting on $day';
  }

  @override
  String get sunnahFajrRawatib => 'Sunnah of Fajr';

  @override
  String get sunnahDuha => 'Duha prayer';

  @override
  String get sunnahDhuhrRawatib => 'Sunnah of Dhuhr';

  @override
  String get sunnahMaghribRawatib => 'Sunnah of Maghrib';

  @override
  String get sunnahIshaRawatib => 'Sunnah of Isha';

  @override
  String get sunnahWitr => 'Witr';

  @override
  String get sunnahNightPrayer => 'Night prayer';

  @override
  String get sunnahKahf => 'Surah Al-Kahf';

  @override
  String get reminderActionLogPrayer => 'Note the prayer';

  @override
  String get toolsTitle => 'All tools';

  @override
  String get toolsAll => 'All tools';

  @override
  String get toolsSearch => 'Search for a tool or page';

  @override
  String get toolsNothing => 'Nothing found. Try another word.';

  @override
  String get toolsPrayer => 'Prayer and fasting';

  @override
  String get toolsLearning => 'Learning';

  @override
  String get toolsMore => 'More';

  @override
  String get travelTitle => 'Travel mode';

  @override
  String get travelOn => 'I am travelling';

  @override
  String get travelHint =>
      'You switch it on and off. The app does not follow your location or decide that you are a traveller.';

  @override
  String get travelHere => 'Where you are';

  @override
  String get travelHome => 'Home';

  @override
  String get travelSetHome => 'Set this place as home';

  @override
  String get travelDuas => 'Travel supplications';

  @override
  String get travelLogHint =>
      'When you note a prayer in My progress you can say that you shortened or joined it.';

  @override
  String get travelShortened => 'Shortened';

  @override
  String get travelJoined => 'Joined';

  @override
  String get fajrAlarmTitle => 'Fajr alarm';

  @override
  String get fajrAlarmOn => 'Turn the alarm on';

  @override
  String get fajrAlarmHint =>
      'It rings at alarm volume until you stop it, and is separate from the adhan reminder.';

  @override
  String fajrAlarmNext(String when) {
    return 'Next alarm: $when';
  }

  @override
  String get fajrAlarmNoDays => 'Choose at least one day.';

  @override
  String get fajrAlarmWhen => 'Alarm time';

  @override
  String get fajrAlarmAtFajr => 'At Fajr';

  @override
  String get fajrAlarmBeforeFajr => 'Before Fajr';

  @override
  String get fajrAlarmBeforeSunrise => 'Before sunrise';

  @override
  String fajrAlarmMinutes(String count) {
    return '$count minutes earlier';
  }

  @override
  String get fajrAlarmDays => 'Days';

  @override
  String get fajrAlarmSound => 'Sound';

  @override
  String get fajrAlarmLoud => 'Loud alarm';

  @override
  String get fajrAlarmFullVolume => 'Ring at full volume';

  @override
  String get fajrAlarmFullVolumeHint =>
      'Rings at the loudest level even when the phone is on silent, then puts your volume back. Do Not Disturb may block it if it doesn’t allow alarms.';

  @override
  String get fajrAlarmTone => 'A short repeating tone';

  @override
  String get fajrAlarmAdhanFajr => 'Fajr adhan, Malmö Mosque';

  @override
  String get fajrAlarmPreview => 'Listen';

  @override
  String get fajrAlarmStopPreview => 'Stop listening';

  @override
  String get fajrAlarmGradual => 'Grow louder gradually';

  @override
  String get fajrAlarmGradualHint => 'Over half a minute';

  @override
  String get fajrAlarmTask => 'How to stop it';

  @override
  String get fajrAlarmTaskNone => 'A stop button';

  @override
  String get fajrAlarmTaskMaths => 'A sum';

  @override
  String get fajrAlarmTaskShake => 'Shake the phone';

  @override
  String get fajrAlarmTaskPhrase => 'Type a short dhikr';

  @override
  String get fajrAlarmTaskNote =>
      'After a minute of ringing a plain stop button always appears.';

  @override
  String get fajrAlarmSnoozes => 'Snoozes allowed';

  @override
  String get fajrAlarmSnoozeNone => 'None';

  @override
  String fajrAlarmSnoozeHint(String count) {
    return 'Each snooze lasts $count minutes';
  }

  @override
  String get fajrAlarmAwakeCheck => 'Ask me after I stop it';

  @override
  String get fajrAlarmAwakeCheckHint =>
      'Asks after 5 minutes whether you are up, and rings once more if you do not answer within 3 minutes.';

  @override
  String get fajrAlarmTry => 'Try the alarm now';

  @override
  String get fajrAlarmTryHint =>
      'It rings on this phone for one minute at most.';

  @override
  String get fajrAlarmNeedsCity =>
      'Choose your city so the time of Fajr is known.';

  @override
  String get fajrAlarmNeedsNotices =>
      'Notifications are off for the app, so the alarm\'s screen will not appear.';

  @override
  String get fajrAlarmNeedsExact =>
      'The alarm needs “Alarms & reminders” access: without it, it may be very late or not ring while the phone is locked.';

  @override
  String get fajrAlarmNeedsScreen =>
      'Without full-screen access the alarm shows as a notice with sound and does not open over the lock.';

  @override
  String get fajrAlarmNoVolume =>
      'The phone\'s alarm volume is zero, so you will not hear it. Raise it in the sound settings.';

  @override
  String get fajrAlarmAllow => 'Allow';

  @override
  String get fajrAlarmRingingBody => 'Prayer is better than sleep';

  @override
  String get fajrAlarmStop => 'Stop the alarm';

  @override
  String get fajrAlarmOpenTask => 'Open the alarm';

  @override
  String fajrAlarmSnoozeFor(String count) {
    return 'Snooze for $count minutes';
  }

  @override
  String get fajrAlarmStopAnyway => 'Stop without the task';

  @override
  String get fajrAlarmTryAgain => 'Try again';

  @override
  String get fajrAlarmDelete => 'Delete a digit';

  @override
  String get fajrAlarmConfirm => 'Confirm';

  @override
  String get fajrAlarmShakeHint =>
      'Shake the phone until the number reaches zero';

  @override
  String get fajrAlarmWriteHint => 'Type';

  @override
  String get fajrAlarmPhrase => 'La ilaha illa Allah';

  @override
  String get fajrAlarmQuestion => 'Are you up?';

  @override
  String get fajrAlarmQuestionBody =>
      'If you do not answer within 3 minutes the alarm rings again.';

  @override
  String get fajrAlarmAwake => 'Yes, I am up';

  @override
  String get accountBackupTitle => 'Keep your progress in your account';

  @override
  String get accountBackupBody =>
      'Find your progress again on a new phone or a second device. Nothing is uploaded until you agree, and you can stop or delete it at any time.';

  @override
  String get accountBackupKept => 'Kept in your account';

  @override
  String get accountBackupWorship =>
      'The prayers, fasts, sunnahs and make-ups you note';

  @override
  String get accountBackupAcademy =>
      'Academy: lessons, your answers and what you wrote in them, exam results and certificates';

  @override
  String get accountBackupQuran =>
      'Quran: bookmarks and their notes, last position, khatma and memorization';

  @override
  String get accountBackupAdhkar =>
      'Your progress in adhkar, tasbih and journeys';

  @override
  String get accountBackupReading =>
      'Hadith, fiqh and articles: favorites, what you read and what you memorize';

  @override
  String get accountBackupName => 'Your name as shown in the app';

  @override
  String get accountBackupNever => 'Never uploaded';

  @override
  String get accountBackupNeverBody =>
      'Your location and city, reminders and alarm, downloads, and display settings.';

  @override
  String get accountBackupExcuse => 'Keep excused days too';

  @override
  String get accountBackupExcuseHint =>
      'They stay on this phone unless you turn this on.';

  @override
  String get accountBackupProtection =>
      'Each account sees only its own data, and it is encrypted on the way. It is not end-to-end encrypted: the app\'s operator could technically reach it.';

  @override
  String get accountBackupOther =>
      'This phone\'s progress was kept in another account. If you agree, it is added to this one.';

  @override
  String get accountBackupAgree => 'Keep my progress';

  @override
  String get accountBackupLater => 'Not now';

  @override
  String get accountPrivacyPolicy => 'Privacy policy';

  @override
  String get accountSyncOn => 'Your progress is kept in your account';

  @override
  String get accountSyncOff => 'Your progress is on this phone only';

  @override
  String get accountSyncOffHint => 'Tap to keep it in your account.';

  @override
  String get accountSyncRunning => 'Saving…';

  @override
  String get accountSyncNever => 'Not saved yet.';

  @override
  String accountSyncLast(String when) {
    return 'Last saved: $when';
  }

  @override
  String get accountSyncFailed =>
      'Couldn’t save now. Your progress is on your phone and we will try again.';

  @override
  String get accountSyncNow => 'Save now';

  @override
  String get accountSyncStop => 'Stop keeping it in the account';

  @override
  String get accountSyncStopHint =>
      'What was saved before stays in your account.';

  @override
  String get accountExcuseFailed =>
      'Couldn’t reach your account, so nothing changed. Try again.';

  @override
  String get accountNameTitle => 'Your name';

  @override
  String get accountNameHint =>
      'Shown in the greeting and suggested on your certificates.';

  @override
  String get accountNameSave => 'Save';

  @override
  String get accountDelete => 'Delete account and data';

  @override
  String get accountDeleteTitle => 'Delete your account for good?';

  @override
  String get accountDeleteBody =>
      'Your account and everything kept in it are deleted. This cannot be undone. Your progress stays on this phone.';

  @override
  String get accountDeleteConfirm => 'Delete for good';

  @override
  String get accountDeleteDone => 'Your account and what it held are deleted.';

  @override
  String get accountDeleteFailed =>
      'Couldn’t delete the account. Check your connection and try again.';

  @override
  String get accountCancel => 'Cancel';

  @override
  String get accountInviteTitle => 'Don’t lose your progress with your phone';

  @override
  String get accountInviteBody =>
      'Keep it in your Google account. It is optional, and everything works without it.';

  @override
  String homeGreetingName(String name) {
    return 'Peace be upon you, $name';
  }

  @override
  String get logPrivateAccount =>
      'What you note here is yours alone. It is kept on your phone and in your account.';

  @override
  String get logExcusedHintAccount =>
      'Its prayers are not counted as missed. Kept in your account, as you chose.';

  @override
  String get booksTitle => 'Books';

  @override
  String get booksSubtitle => 'PDF books to read offline';

  @override
  String get booksSearch => 'Search by title or author';

  @override
  String get booksAll => 'All';

  @override
  String get booksNone => 'There are no books now.';

  @override
  String get booksNoMatch => 'No matching book.';

  @override
  String get booksUnavailable =>
      'The list of books could not be loaded. Connect to the internet, then try again.';

  @override
  String get booksRetry => 'Try again';

  @override
  String get booksPhoneOnly => 'Books are available in the phone app.';

  @override
  String get booksGone => 'This book is no longer available.';

  @override
  String get booksSaved => 'Saved on this phone';

  @override
  String get booksRead => 'Read';

  @override
  String booksContinue(String page) {
    return 'Continue from page $page';
  }

  @override
  String booksDownload(String size) {
    return 'Download and read ($size)';
  }

  @override
  String booksDownloading(String percent) {
    return 'Downloading: $percent%';
  }

  @override
  String get booksStop => 'Stop';

  @override
  String get booksRemove => 'Remove from this phone';

  @override
  String get booksRemoveBody =>
      'The file is removed. Your place in it stays saved.';

  @override
  String get booksCancel => 'Cancel';

  @override
  String booksPages(String pages) {
    return '$pages pages';
  }

  @override
  String get booksLanguageAr => 'In Arabic';

  @override
  String get booksLanguageEn => 'In English';

  @override
  String booksRights(String holder) {
    return 'Rights: $holder';
  }

  @override
  String booksPage(String page, String pages) {
    return 'Page $page of $pages';
  }

  @override
  String get booksGoTo => 'Go to page';

  @override
  String get booksPageFailed => 'This page could not be shown.';

  @override
  String get booksDamaged =>
      'The saved file is damaged. Remove it and download it again.';

  @override
  String get booksReload => 'Remove and download again';

  @override
  String get booksNoSpace => 'There is not enough space on this phone.';

  @override
  String get booksBadDownload =>
      'The file arrived damaged and was not kept. Try again.';

  @override
  String get booksNoConnection =>
      'The download was interrupted. Try again and it goes on from there.';

  @override
  String get booksBusy => 'Wait for the present download to finish.';

  @override
  String get accountEmailSignIn => 'Sign in with email';

  @override
  String get accountEmailAccount => 'Email account';

  @override
  String get accountEmail => 'Email';

  @override
  String get accountPassword => 'Password';

  @override
  String get accountPasswordHint => 'At least 8 characters.';

  @override
  String get accountPasswordMissing => 'Enter your password.';

  @override
  String get accountPasswordShow => 'Show password';

  @override
  String get accountPasswordHide => 'Hide password';

  @override
  String get accountEnter => 'Sign in';

  @override
  String get accountCreate => 'Create account';

  @override
  String get accountHaveOne => 'I have an account';

  @override
  String get accountNeedOne => 'I don’t have an account';

  @override
  String get accountForgot => 'Forgot your password?';

  @override
  String get accountResetSent =>
      'If this email has an account, you will get a message to choose a new password. Check your spam folder too.';

  @override
  String get accountWrongDetails =>
      'The email or password is not right. If you sign in with Google, use the Google button.';

  @override
  String get accountEmailTaken =>
      'This email already has an account. Sign in with it.';

  @override
  String get accountBadEmail => 'Enter a valid email.';

  @override
  String get accountWeakPassword =>
      'Choose a password of at least 8 characters that is hard to guess.';

  @override
  String get accountOffline => 'You are offline. Try again.';

  @override
  String get accountTooManyTries =>
      'Too many tries. Wait a little and try again.';

  @override
  String get accountProblem => 'That did not work. Try again.';

  @override
  String get accountConfirmTitle => 'Confirm your email';

  @override
  String get accountConfirmBody =>
      'We sent you a message with a link. Open it, then come back to the app. Nothing is kept in your account before that.';

  @override
  String get accountConfirmDone => 'I confirmed it';

  @override
  String get accountConfirmAgain => 'Send the message again';

  @override
  String get accountConfirmSent =>
      'The message was sent. Check your spam folder too.';

  @override
  String get accountNotConfirmed =>
      'Your email is not confirmed yet. Open the link in the message first.';

  @override
  String get accountDeletePassword => 'Enter your password to confirm.';

  @override
  String get accountDeleteGoogle =>
      'Google will ask you to choose your account again first.';

  @override
  String get firstRunWithEmail => 'Continue with email';

  @override
  String get firstRunOtherWays => 'Other ways';

  @override
  String get adhkarWirdEmpty =>
      'No sets chosen yet. Turn one on below to start your wird.';

  @override
  String get adhkarWirdChoose => 'Choose your sets';

  @override
  String dailyReadingMorePages(String count) {
    return 'More pages (+$count)';
  }

  @override
  String academyLinkVerse(String surah, String ayah) {
    return 'Surah $surah, verse $ayah';
  }

  @override
  String durationMinutes(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count minutes',
      one: '1 minute',
    );
    return '$_temp0';
  }

  @override
  String durationHours(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count hours',
      one: '1 hour',
    );
    return '$_temp0';
  }

  @override
  String durationBoth(String hours, String minutes) {
    return '$hours $minutes';
  }

  @override
  String prayerTomorrow(String prayer) {
    return '$prayer tomorrow';
  }

  @override
  String get sunnahHintFajr => 'Two rak\'ahs before Fajr';

  @override
  String get sunnahHintDuha => 'Two rak\'ahs or more, after sunrise';

  @override
  String get sunnahHintDhuhr => 'Four before Dhuhr, two after';

  @override
  String get sunnahHintMaghrib => 'Two rak\'ahs after Maghrib';

  @override
  String get sunnahHintIsha => 'Two rak\'ahs after Isha';

  @override
  String get sunnahHintWitr => 'Your last prayer of the night';

  @override
  String get sunnahHintNight => 'The last third of the night';

  @override
  String get sunnahHintKahf => 'On Friday';

  @override
  String get sunnahSourceTitle => 'Source';

  @override
  String get sourcesTitle => 'Sources and licences';

  @override
  String get sourcesSubtitle =>
      'Where the text, recitations and recordings come from';

  @override
  String get sourcesAdhan => 'Adhan recordings';

  @override
  String get academyStartLesson => 'Start the lesson';

  @override
  String academyStartTrack(String track) {
    return 'Start $track';
  }

  @override
  String get academyRotateCertificate => 'Rotate';

  @override
  String get duaSubtitle => 'Supplications from the Qur’an';

  @override
  String ramadanDaysLeft(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count days to Ramadan',
      one: '1 day to Ramadan',
    );
    return '$_temp0';
  }

  @override
  String get ramadanQadaTitle => 'Make-up fasts';

  @override
  String ramadanQadaOwed(int count) {
    String _temp0 = intl.Intl.pluralLogic(
      count,
      locale: localeName,
      other: '$count days to make up',
      one: '1 day to make up',
    );
    return '$_temp0';
  }

  @override
  String get ramadanQadaNone => 'Record the days you owe and follow them';

  @override
  String get ramadanNextImsakiya => 'Next Ramadan’s imsakiya';

  @override
  String get prayerWaitPassed => 'passed';

  @override
  String get progressLogTab => 'My record';

  @override
  String get logLegendPrayers => 'Ring: prayers noted';

  @override
  String get logLegendFast => 'Dot: fasting';

  @override
  String get logLegendSelected => 'Fill: chosen day';

  @override
  String get statsLast30Key =>
      'Each square is a day. The darker it is, the more pages you read.';
}
