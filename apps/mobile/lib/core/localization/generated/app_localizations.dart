import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:intl/intl.dart' as intl;

import 'app_localizations_ar.dart';
import 'app_localizations_en.dart';

// ignore_for_file: type=lint

/// Callers can lookup localized strings with an instance of AppLocalizations
/// returned by `AppLocalizations.of(context)`.
///
/// Applications need to include `AppLocalizations.delegate()` in their app's
/// `localizationDelegates` list, and the locales they support in the app's
/// `supportedLocales` list. For example:
///
/// ```dart
/// import 'generated/app_localizations.dart';
///
/// return MaterialApp(
///   localizationsDelegates: AppLocalizations.localizationsDelegates,
///   supportedLocales: AppLocalizations.supportedLocales,
///   home: MyApplicationHome(),
/// );
/// ```
///
/// ## Update pubspec.yaml
///
/// Please make sure to update your pubspec.yaml to include the following
/// packages:
///
/// ```yaml
/// dependencies:
///   # Internationalization support.
///   flutter_localizations:
///     sdk: flutter
///   intl: any # Use the pinned version from flutter_localizations
///
///   # Rest of dependencies
/// ```
///
/// ## iOS Applications
///
/// iOS applications define key application metadata, including supported
/// locales, in an Info.plist file that is built into the application bundle.
/// To configure the locales supported by your app, you’ll need to edit this
/// file.
///
/// First, open your project’s ios/Runner.xcworkspace Xcode workspace file.
/// Then, in the Project Navigator, open the Info.plist file under the Runner
/// project’s Runner folder.
///
/// Next, select the Information Property List item, select Add Item from the
/// Editor menu, then select Localizations from the pop-up menu.
///
/// Select and expand the newly-created Localizations item then, for each
/// locale your application supports, add a new item and select the locale
/// you wish to add from the pop-up menu in the Value field. This list should
/// be consistent with the languages listed in the AppLocalizations.supportedLocales
/// property.
abstract class AppLocalizations {
  AppLocalizations(String locale)
    : localeName = intl.Intl.canonicalizedLocale(locale.toString());

  final String localeName;

  static AppLocalizations of(BuildContext context) {
    return Localizations.of<AppLocalizations>(context, AppLocalizations)!;
  }

  static const LocalizationsDelegate<AppLocalizations> delegate =
      _AppLocalizationsDelegate();

  /// A list of this localizations delegate along with the default localizations
  /// delegates.
  ///
  /// Returns a list of localizations delegates containing this delegate along with
  /// GlobalMaterialLocalizations.delegate, GlobalCupertinoLocalizations.delegate,
  /// and GlobalWidgetsLocalizations.delegate.
  ///
  /// Additional delegates can be added by appending to this list in
  /// MaterialApp. This list does not have to be used at all if a custom list
  /// of delegates is preferred or required.
  static const List<LocalizationsDelegate<dynamic>> localizationsDelegates =
      <LocalizationsDelegate<dynamic>>[
        delegate,
        GlobalMaterialLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
      ];

  /// A list of this localizations delegate's supported locales.
  static const List<Locale> supportedLocales = <Locale>[
    Locale('ar'),
    Locale('en'),
  ];

  /// adhkar Hub Title.
  ///
  /// In en, this message translates to:
  /// **'Adhkar & Duas'**
  String get adhkarHubTitle;

  /// adhkar Today.
  ///
  /// In en, this message translates to:
  /// **'Today’s adhkar'**
  String get adhkarToday;

  /// adhkar Resume.
  ///
  /// In en, this message translates to:
  /// **'Continue where you left off'**
  String get adhkarResume;

  /// adhkar Find.
  ///
  /// In en, this message translates to:
  /// **'Search adhkar and duas'**
  String get adhkarFind;

  /// adhkar Position.
  ///
  /// In en, this message translates to:
  /// **'{current} of {total}'**
  String adhkarPosition(String current, String total);

  /// adhkar Variant.
  ///
  /// In en, this message translates to:
  /// **'Narration · {counts}'**
  String adhkarVariant(String counts);

  /// adhkar Previous.
  ///
  /// In en, this message translates to:
  /// **'Previous'**
  String get adhkarPrevious;

  /// adhkar Next.
  ///
  /// In en, this message translates to:
  /// **'Next'**
  String get adhkarNext;

  /// adhkar Completed.
  ///
  /// In en, this message translates to:
  /// **'Completed'**
  String get adhkarCompleted;

  /// adhkar Mark Read.
  ///
  /// In en, this message translates to:
  /// **'Mark as read'**
  String get adhkarMarkRead;

  /// adhkar Reset.
  ///
  /// In en, this message translates to:
  /// **'Reset counter'**
  String get adhkarReset;

  /// adhkar Return To Today.
  ///
  /// In en, this message translates to:
  /// **'Back to adhkar'**
  String get adhkarReturnToToday;

  /// adhkar Count Once.
  ///
  /// In en, this message translates to:
  /// **'Count one repetition'**
  String get adhkarCountOnce;

  /// adhkar Three Surah Cycle.
  ///
  /// In en, this message translates to:
  /// **'Count one recitation of each surah'**
  String get adhkarThreeSurahCycle;

  /// adhkar Bedtime Cycle.
  ///
  /// In en, this message translates to:
  /// **'Count one recitation and wiping cycle'**
  String get adhkarBedtimeCycle;

  /// adhkar Tasbih.
  ///
  /// In en, this message translates to:
  /// **'Count one tasbih'**
  String get adhkarTasbih;

  /// adhkar Tahmid.
  ///
  /// In en, this message translates to:
  /// **'Count one tahmid'**
  String get adhkarTahmid;

  /// adhkar Takbir.
  ///
  /// In en, this message translates to:
  /// **'Count one takbir'**
  String get adhkarTakbir;

  /// adhkar Tahlil.
  ///
  /// In en, this message translates to:
  /// **'Count the closing tahlil'**
  String get adhkarTahlil;

  /// Required count for the active dhikr step.
  ///
  /// In en, this message translates to:
  /// **'{phrase} · {count, plural, one{once} other{{number} times}}'**
  String adhkarRepetitionTarget(String phrase, int count, String number);

  /// Label for the active repetition step.
  ///
  /// In en, this message translates to:
  /// **'Astaghfirullah'**
  String get adhkarIstighfarPhrase;

  /// Label for the active repetition step.
  ///
  /// In en, this message translates to:
  /// **'Subhan Allah'**
  String get adhkarTasbihPhrase;

  /// Label for the active repetition step.
  ///
  /// In en, this message translates to:
  /// **'Alhamdulillah'**
  String get adhkarTahmidPhrase;

  /// Label for the active repetition step.
  ///
  /// In en, this message translates to:
  /// **'Allahu akbar'**
  String get adhkarTakbirPhrase;

  /// Label for the active repetition step.
  ///
  /// In en, this message translates to:
  /// **'La ilaha illa Allah'**
  String get adhkarTahlilPhrase;

  /// Label for the active repetition step.
  ///
  /// In en, this message translates to:
  /// **'Each surah'**
  String get adhkarEachSurahPhrase;

  /// Label for the active repetition step.
  ///
  /// In en, this message translates to:
  /// **'Recitation and wiping'**
  String get adhkarWipingPhrase;

  /// adhkar Istighfar.
  ///
  /// In en, this message translates to:
  /// **'Count one istighfar'**
  String get adhkarIstighfar;

  /// adhkar Saved Progress.
  ///
  /// In en, this message translates to:
  /// **'Your progress is saved on this device'**
  String get adhkarSavedProgress;

  /// adhkar Wird Today.
  ///
  /// In en, this message translates to:
  /// **'Today’s wird · {day}'**
  String adhkarWirdToday(String day);

  /// adhkar Wird Groups.
  ///
  /// In en, this message translates to:
  /// **'Choose your sets'**
  String get adhkarWirdGroups;

  /// adhkar Add To Wird.
  ///
  /// In en, this message translates to:
  /// **'Add to my wird'**
  String get adhkarAddToWird;

  /// adhkar Remove From Wird.
  ///
  /// In en, this message translates to:
  /// **'Remove from my wird'**
  String get adhkarRemoveFromWird;

  /// adhkar Hisn Subtitle.
  ///
  /// In en, this message translates to:
  /// **'Adhkar and duas for everyday situations'**
  String get adhkarHisnSubtitle;

  /// adhkar Nothing Found.
  ///
  /// In en, this message translates to:
  /// **'No matching entries'**
  String get adhkarNothingFound;

  /// adhkar Add Favorite.
  ///
  /// In en, this message translates to:
  /// **'Add to favorites'**
  String get adhkarAddFavorite;

  /// adhkar Remove Favorite.
  ///
  /// In en, this message translates to:
  /// **'Remove from favorites'**
  String get adhkarRemoveFavorite;

  /// adhkar Hadith Number.
  ///
  /// In en, this message translates to:
  /// **'Hadith {number}'**
  String adhkarHadithNumber(String number);

  /// adhkar Merit.
  ///
  /// In en, this message translates to:
  /// **'Reported virtue'**
  String get adhkarMerit;

  /// adhkar Draft Meaning.
  ///
  /// In en, this message translates to:
  /// **'Draft English meaning'**
  String get adhkarDraftMeaning;

  /// adhkar Hadith Source.
  ///
  /// In en, this message translates to:
  /// **'Source and virtue'**
  String get adhkarHadithSource;

  /// adhkar Retry Source.
  ///
  /// In en, this message translates to:
  /// **'Try loading the source again'**
  String get adhkarRetrySource;

  /// adhkar Bukhari6324.
  ///
  /// In en, this message translates to:
  /// **'Sahih al-Bukhari 6324'**
  String get adhkarBukhari6324;

  /// adhkar Use Period Wording.
  ///
  /// In en, this message translates to:
  /// **'Read the wording for this time in the narration below.'**
  String get adhkarUsePeriodWording;

  /// Brand name, transliterated. Not a literal translation.
  ///
  /// In en, this message translates to:
  /// **'Madar Al-Huda'**
  String get appTitle;

  /// Product tagline from docs/BRAND.md.
  ///
  /// In en, this message translates to:
  /// **'Quran, Knowledge & Worship in One Place'**
  String get appTagline;

  /// Dedication shown on the startup screen.
  ///
  /// In en, this message translates to:
  /// **'An ongoing charity in memory of my father'**
  String get appDedication;

  /// Accessibility label for leaving the startup screen.
  ///
  /// In en, this message translates to:
  /// **'Enter the app'**
  String get splashContinue;

  /// Bottom navigation: home tab.
  ///
  /// In en, this message translates to:
  /// **'Today'**
  String get navHome;

  /// Bottom navigation: Quran tab.
  ///
  /// In en, this message translates to:
  /// **'Quran'**
  String get navQuran;

  /// Bottom navigation: worship tab (prayer, qibla, adhkar).
  ///
  /// In en, this message translates to:
  /// **'Worship'**
  String get navWorship;

  /// Bottom navigation: Islamic library tab.
  ///
  /// In en, this message translates to:
  /// **'Library'**
  String get navLibrary;

  /// Bottom navigation: learning tab.
  ///
  /// In en, this message translates to:
  /// **'Learning'**
  String get navLearning;

  /// Tooltip for the settings button in the app bar.
  ///
  /// In en, this message translates to:
  /// **'Settings'**
  String get openSettings;

  /// Greeting at the top of the home screen.
  ///
  /// In en, this message translates to:
  /// **'Assalamu alaikum'**
  String get homeGreeting;

  /// Label preceding today's Gregorian date.
  ///
  /// In en, this message translates to:
  /// **'Today'**
  String get homeTodayLabel;

  /// Home shortcuts header.
  ///
  /// In en, this message translates to:
  /// **'Quick access'**
  String get homeQuickAccess;

  /// Title of the notice explaining that content is not yet published.
  ///
  /// In en, this message translates to:
  /// **'Early development preview'**
  String get homePreviewTitle;

  /// Body of the development-preview notice.
  ///
  /// In en, this message translates to:
  /// **'Religious content appears only after its source, license and any required scholarly review are verified. Sections still awaiting verification are clearly marked.'**
  String get homePreviewBody;

  /// Title of the product promise card.
  ///
  /// In en, this message translates to:
  /// **'Free, private, ad-free'**
  String get homePromiseTitle;

  /// Body of the product promise card.
  ///
  /// In en, this message translates to:
  /// **'No ads, no subscriptions and no account required. Your preferences stay on this device.'**
  String get homePromiseBody;

  /// Intro line on the Quran tab.
  ///
  /// In en, this message translates to:
  /// **'Read, listen and reflect.'**
  String get quranHubIntro;

  /// Intro line on the Worship tab.
  ///
  /// In en, this message translates to:
  /// **'Your companion for daily worship.'**
  String get worshipHubIntro;

  /// Intro line on the Library tab.
  ///
  /// In en, this message translates to:
  /// **'Islamic knowledge with clear sources.'**
  String get libraryHubIntro;

  /// Intro line on the Learning tab.
  ///
  /// In en, this message translates to:
  /// **'Learn step by step.'**
  String get learningHubIntro;

  /// Quran reader section title.
  ///
  /// In en, this message translates to:
  /// **'Read the Quran'**
  String get sectionMushafTitle;

  /// Quran reader section description.
  ///
  /// In en, this message translates to:
  /// **'Surah index, search, bookmarks and last read position'**
  String get sectionMushafSubtitle;

  /// Audio recitations section title.
  ///
  /// In en, this message translates to:
  /// **'Recitations'**
  String get sectionRecitationsTitle;

  /// Audio recitations section description.
  ///
  /// In en, this message translates to:
  /// **'Listen to recitations by selected reciters'**
  String get sectionRecitationsSubtitle;

  /// Quran exegesis section title.
  ///
  /// In en, this message translates to:
  /// **'Tafsir'**
  String get sectionTafsirTitle;

  /// Tafsir section description: names of the two candidate works.
  ///
  /// In en, this message translates to:
  /// **'Al-Tabari and Ibn Kathir'**
  String get sectionTafsirSubtitle;

  /// Prayer times section title.
  ///
  /// In en, this message translates to:
  /// **'Prayer Times'**
  String get sectionPrayerTimesTitle;

  /// Prayer times section description.
  ///
  /// In en, this message translates to:
  /// **'Based on your location or a city you choose'**
  String get sectionPrayerTimesSubtitle;

  /// Qibla direction section title.
  ///
  /// In en, this message translates to:
  /// **'Qibla'**
  String get sectionQiblaTitle;

  /// Qibla section description.
  ///
  /// In en, this message translates to:
  /// **'Direction of the Kaaba from where you are'**
  String get sectionQiblaSubtitle;

  /// Remembrance and supplication section title.
  ///
  /// In en, this message translates to:
  /// **'Adhkar & Dua'**
  String get sectionAdhkarTitle;

  /// Adhkar section description.
  ///
  /// In en, this message translates to:
  /// **'Morning, evening and daily remembrance'**
  String get sectionAdhkarSubtitle;

  /// Hadith library section title.
  ///
  /// In en, this message translates to:
  /// **'Hadith'**
  String get sectionHadithTitle;

  /// Hadith section description.
  ///
  /// In en, this message translates to:
  /// **'Narrations with their sources and gradings'**
  String get sectionHadithSubtitle;

  /// Comparative jurisprudence section title.
  ///
  /// In en, this message translates to:
  /// **'Comparative Fiqh'**
  String get sectionFiqhTitle;

  /// Fiqh section description: the four Sunni madhhabs.
  ///
  /// In en, this message translates to:
  /// **'Hanafi, Maliki, Shafi\'i and Hanbali views'**
  String get sectionFiqhSubtitle;

  /// Articles section title.
  ///
  /// In en, this message translates to:
  /// **'Articles'**
  String get sectionArticlesTitle;

  /// Articles section description.
  ///
  /// In en, this message translates to:
  /// **'Reviewed articles in Arabic and English'**
  String get sectionArticlesSubtitle;

  /// Lessons and quizzes section title.
  ///
  /// In en, this message translates to:
  /// **'Lessons & Quizzes'**
  String get sectionLessonsTitle;

  /// Lessons section description.
  ///
  /// In en, this message translates to:
  /// **'Structured paths in fiqh, aqidah and sirah'**
  String get sectionLessonsSubtitle;

  /// Prophet stories section title.
  ///
  /// In en, this message translates to:
  /// **'Stories of the Prophets'**
  String get sectionStoriesTitle;

  /// Prophet stories section description.
  ///
  /// In en, this message translates to:
  /// **'Told from the Quran and Sunnah, with sources'**
  String get sectionStoriesSubtitle;

  /// Number of episodes in a learning series.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 episode} other{{countText} episodes}}'**
  String learningEpisodeCount(String countText, int count);

  /// Title for a numbered episode.
  ///
  /// In en, this message translates to:
  /// **'Episode {number}'**
  String learningEpisodeNumber(String number);

  /// Empty state for a series that has no episodes yet.
  ///
  /// In en, this message translates to:
  /// **'Episodes will appear here when they’re added.'**
  String get learningNoEpisodes;

  /// Select the audio editions of the episodes.
  ///
  /// In en, this message translates to:
  /// **'Audio'**
  String get learningFormatAudio;

  /// Select the video editions of the episodes.
  ///
  /// In en, this message translates to:
  /// **'Video'**
  String get learningFormatVideo;

  /// Play the numbered episodes in order.
  ///
  /// In en, this message translates to:
  /// **'Play playlist'**
  String get learningPlaySeries;

  /// Save the episode in the selected format for offline use.
  ///
  /// In en, this message translates to:
  /// **'Download episode'**
  String get learningDownload;

  /// Status of a saved episode in the selected format.
  ///
  /// In en, this message translates to:
  /// **'Available offline'**
  String get learningDownloaded;

  /// Delete the selected format from app storage.
  ///
  /// In en, this message translates to:
  /// **'Remove download'**
  String get learningRemoveDownload;

  /// The learning media source has not been configured.
  ///
  /// In en, this message translates to:
  /// **'Episode media is currently unavailable.'**
  String get learningMediaUnavailable;

  /// Shown when an episode cannot be played.
  ///
  /// In en, this message translates to:
  /// **'Unable to play this episode.'**
  String get learningPlaybackFailed;

  /// Shown when saving or removing a media download fails.
  ///
  /// In en, this message translates to:
  /// **'Unable to update the download.'**
  String get learningDownloadFailed;

  /// Retry loading the current episode.
  ///
  /// In en, this message translates to:
  /// **'Retry'**
  String get learningRetry;

  /// Play the preceding video in the list.
  ///
  /// In en, this message translates to:
  /// **'Previous episode'**
  String get learningPreviousEpisode;

  /// Play the next video in the list.
  ///
  /// In en, this message translates to:
  /// **'Next episode'**
  String get learningNextEpisode;

  /// Content status: source/license not yet verified.
  ///
  /// In en, this message translates to:
  /// **'Awaiting source verification'**
  String get statusAwaitingSourceTitle;

  /// Explanation for the awaiting-source status.
  ///
  /// In en, this message translates to:
  /// **'This section will show content only after its source edition and usage rights have been verified.'**
  String get statusAwaitingSourceBody;

  /// Content status: recitation streaming rights not yet confirmed.
  ///
  /// In en, this message translates to:
  /// **'Awaiting audio rights'**
  String get statusAwaitingAudioTitle;

  /// Explanation for the awaiting-audio-rights status.
  ///
  /// In en, this message translates to:
  /// **'Recitations will become available once streaming permission is confirmed for each reciter.'**
  String get statusAwaitingAudioBody;

  /// Content status: needs qualified scholarly review.
  ///
  /// In en, this message translates to:
  /// **'Awaiting scholarly review'**
  String get statusAwaitingScholarlyTitle;

  /// Explanation for the awaiting-scholarly-review status.
  ///
  /// In en, this message translates to:
  /// **'This content is published only after review and approval by a qualified scholar.'**
  String get statusAwaitingScholarlyBody;

  /// Content status: needs source and editorial review.
  ///
  /// In en, this message translates to:
  /// **'Awaiting editorial review'**
  String get statusAwaitingEditorialTitle;

  /// Explanation for the awaiting-editorial-review status.
  ///
  /// In en, this message translates to:
  /// **'Articles and lessons are published only after their sources and text have been reviewed.'**
  String get statusAwaitingEditorialBody;

  /// Content status: prayer time calculation not yet validated.
  ///
  /// In en, this message translates to:
  /// **'Calculation under validation'**
  String get statusAwaitingValidationTitle;

  /// Explanation for the calculation-validation status.
  ///
  /// In en, this message translates to:
  /// **'Prayer times will appear once the calculation has been validated against official references for the UAE and Egypt.'**
  String get statusAwaitingValidationBody;

  /// Content status: feature is being built.
  ///
  /// In en, this message translates to:
  /// **'In development'**
  String get statusInDevelopmentTitle;

  /// Explanation for the in-development status.
  ///
  /// In en, this message translates to:
  /// **'This feature is being built and will be available in an upcoming version.'**
  String get statusInDevelopmentBody;

  /// Settings screen title.
  ///
  /// In en, this message translates to:
  /// **'Settings'**
  String get settingsTitle;

  /// Settings group: app language.
  ///
  /// In en, this message translates to:
  /// **'Language'**
  String get settingsLanguage;

  /// Language option: follow the device language.
  ///
  /// In en, this message translates to:
  /// **'Device language'**
  String get languageSystem;

  /// Language option: Arabic. Always shown in Arabic.
  ///
  /// In en, this message translates to:
  /// **'العربية'**
  String get languageArabic;

  /// Language option: English. Always shown in English.
  ///
  /// In en, this message translates to:
  /// **'English'**
  String get languageEnglish;

  /// Settings group: theme.
  ///
  /// In en, this message translates to:
  /// **'Appearance'**
  String get settingsAppearance;

  /// Theme option: follow the system.
  ///
  /// In en, this message translates to:
  /// **'System'**
  String get themeSystem;

  /// Theme option: light.
  ///
  /// In en, this message translates to:
  /// **'Light'**
  String get themeLight;

  /// Theme option: dark.
  ///
  /// In en, this message translates to:
  /// **'Dark'**
  String get themeDark;

  /// Accessibility toggle title.
  ///
  /// In en, this message translates to:
  /// **'Reduce motion'**
  String get settingsReduceMotion;

  /// Accessibility toggle description.
  ///
  /// In en, this message translates to:
  /// **'Minimize animations and screen transitions'**
  String get settingsReduceMotionSubtitle;

  /// Toggle title: seasonal look of the app.
  ///
  /// In en, this message translates to:
  /// **'Seasonal decorations'**
  String get settingsSeasonal;

  /// Toggle description: seasonal look of the app.
  ///
  /// In en, this message translates to:
  /// **'Colours and garlands of Ramadan, Eid and other seasons'**
  String get settingsSeasonalSubtitle;

  /// Settings group: account.
  ///
  /// In en, this message translates to:
  /// **'Account'**
  String get settingsAccount;

  /// Account status: guest (no account).
  ///
  /// In en, this message translates to:
  /// **'Guest mode'**
  String get settingsGuestMode;

  /// Explanation of guest mode.
  ///
  /// In en, this message translates to:
  /// **'No account needed. Your preferences are stored only on this device.'**
  String get settingsGuestModeBody;

  /// Action that opens Google sign-in in the browser.
  ///
  /// In en, this message translates to:
  /// **'Sign in with Google'**
  String get settingsGoogleSignIn;

  /// Label for the signed-in Google account.
  ///
  /// In en, this message translates to:
  /// **'Google account'**
  String get settingsGoogleAccount;

  /// Action that signs out on this device.
  ///
  /// In en, this message translates to:
  /// **'Sign out'**
  String get settingsGoogleSignOut;

  /// Shown when Google sign-in fails.
  ///
  /// In en, this message translates to:
  /// **'Couldn’t sign in with Google. Try again.'**
  String get settingsGoogleSignInError;

  /// Shown when sign-out fails.
  ///
  /// In en, this message translates to:
  /// **'Couldn’t sign out. Try again.'**
  String get settingsGoogleSignOutError;

  /// Settings group: about the app.
  ///
  /// In en, this message translates to:
  /// **'About'**
  String get settingsAbout;

  /// About text: product promise.
  ///
  /// In en, this message translates to:
  /// **'Free forever, with no ads and no subscriptions.'**
  String get settingsAboutBody;

  /// Opens the open-source licenses page.
  ///
  /// In en, this message translates to:
  /// **'Open-source licenses'**
  String get settingsLicenses;

  /// Shown when saving a setting fails.
  ///
  /// In en, this message translates to:
  /// **'Couldn\'t save your preference. Please try again.'**
  String get settingsSaveError;

  /// Title shown for an unknown route.
  ///
  /// In en, this message translates to:
  /// **'Page not found'**
  String get notFoundTitle;

  /// Body shown for an unknown route.
  ///
  /// In en, this message translates to:
  /// **'The page you were looking for doesn\'t exist.'**
  String get notFoundBody;

  /// Button that returns to the home screen.
  ///
  /// In en, this message translates to:
  /// **'Back to home'**
  String get notFoundAction;

  /// Dubai
  ///
  /// In en, this message translates to:
  /// **'Dubai'**
  String get cityDubai;

  /// Abu Dhabi
  ///
  /// In en, this message translates to:
  /// **'Abu Dhabi'**
  String get cityAbuDhabi;

  /// Cairo
  ///
  /// In en, this message translates to:
  /// **'Cairo'**
  String get cityCairo;

  /// Alexandria
  ///
  /// In en, this message translates to:
  /// **'Alexandria'**
  String get cityAlexandria;

  /// Choose a city
  ///
  /// In en, this message translates to:
  /// **'Choose a city'**
  String get chooseCity;

  /// Title of the initial setup dialog for the shared worship location.
  ///
  /// In en, this message translates to:
  /// **'Set up your location'**
  String get startupLocationTitle;

  /// Explains why the app asks for location access and where to set a manual city.
  ///
  /// In en, this message translates to:
  /// **'Use your location for prayer times and Qibla. You can also choose a city in Prayer Times or Qibla.'**
  String get startupLocationExplanation;

  /// Dismisses location setup while leaving the rest of the app available.
  ///
  /// In en, this message translates to:
  /// **'Later'**
  String get startupLocationLater;

  /// Use my location
  ///
  /// In en, this message translates to:
  /// **'Use my location'**
  String get useLocation;

  /// Device location
  ///
  /// In en, this message translates to:
  /// **'Device location'**
  String get deviceLocation;

  /// Location permission was declined. You can choose a city.
  ///
  /// In en, this message translates to:
  /// **'Location permission was declined. You can choose a city.'**
  String get locationDenied;

  /// Location is unavailable. Check location services or choose a city.
  ///
  /// In en, this message translates to:
  /// **'Location is unavailable. Check location services or choose a city.'**
  String get locationUnavailable;

  /// Finding your location…
  ///
  /// In en, this message translates to:
  /// **'Finding your location…'**
  String get locationLoading;

  /// Could not save on this device.
  ///
  /// In en, this message translates to:
  /// **'Could not save on this device.'**
  String get localSaveFailed;

  /// Calculated times for testing while local references are being verified.
  ///
  /// In en, this message translates to:
  /// **'Calculated times for testing while local references are being verified.'**
  String get prayerPreview;

  /// Calculation method · Egypt
  ///
  /// In en, this message translates to:
  /// **'Calculation method · Egypt'**
  String get prayerEgyptMethod;

  /// Calculation method · Dubai
  ///
  /// In en, this message translates to:
  /// **'Calculation method · Dubai'**
  String get prayerDubaiMethod;

  /// Asr calculation
  ///
  /// In en, this message translates to:
  /// **'Asr calculation'**
  String get hanafiAsr;

  /// Hanafi
  ///
  /// In en, this message translates to:
  /// **'Hanafi'**
  String get asrHanafi;

  /// Standard
  ///
  /// In en, this message translates to:
  /// **'Standard'**
  String get asrStandard;

  /// Next prayer
  ///
  /// In en, this message translates to:
  /// **'Next prayer'**
  String get nextPrayer;

  /// Fajr
  ///
  /// In en, this message translates to:
  /// **'Fajr'**
  String get prayerFajr;

  /// Sunrise
  ///
  /// In en, this message translates to:
  /// **'Sunrise'**
  String get prayerSunrise;

  /// Dhuhr
  ///
  /// In en, this message translates to:
  /// **'Dhuhr'**
  String get prayerDhuhr;

  /// Asr
  ///
  /// In en, this message translates to:
  /// **'Asr'**
  String get prayerAsr;

  /// Maghrib
  ///
  /// In en, this message translates to:
  /// **'Maghrib'**
  String get prayerMaghrib;

  /// Isha
  ///
  /// In en, this message translates to:
  /// **'Isha'**
  String get prayerIsha;

  /// {degrees}° from true north
  ///
  /// In en, this message translates to:
  /// **'{degrees}° from true north'**
  String trueBearing(String degrees);

  /// Approximate direction from the selected city centre.
  ///
  /// In en, this message translates to:
  /// **'Approximate direction from the selected city centre.'**
  String get cityBearingApproximate;

  /// Hold your phone flat and away from metal.
  ///
  /// In en, this message translates to:
  /// **'Hold your phone flat and away from metal.'**
  String get compassHoldFlat;

  /// Compass signal is weak. Move your phone in a figure eight away from metal.
  ///
  /// In en, this message translates to:
  /// **'Compass signal is weak. Move your phone in a figure eight away from metal.'**
  String get compassCalibrate;

  /// Waiting for the compass…
  ///
  /// In en, this message translates to:
  /// **'Waiting for the compass…'**
  String get compassWaiting;

  /// A live compass reading is unavailable.
  ///
  /// In en, this message translates to:
  /// **'A live compass reading is unavailable.'**
  String get compassUnavailable;

  /// Surahs
  ///
  /// In en, this message translates to:
  /// **'Surahs'**
  String get readerSurahs;

  /// Go to verse
  ///
  /// In en, this message translates to:
  /// **'Go to verse'**
  String get readerGoToVerse;

  /// Verse {verse}
  ///
  /// In en, this message translates to:
  /// **'Verse {verse}'**
  String readerVerseLabel(String verse);

  /// Verse number
  ///
  /// In en, this message translates to:
  /// **'Verse number'**
  String get readerVerseNumber;

  /// Enter a verse number from 1 to {count}.
  ///
  /// In en, this message translates to:
  /// **'Enter a verse number from 1 to {count}.'**
  String readerVerseInvalid(String count);

  /// Go
  ///
  /// In en, this message translates to:
  /// **'Go'**
  String get readerGo;

  /// Cancel
  ///
  /// In en, this message translates to:
  /// **'Cancel'**
  String get readerCancel;

  /// Tafsir
  ///
  /// In en, this message translates to:
  /// **'Tafsir'**
  String get readerTafsir;

  /// Tafsir · verse {verse}
  ///
  /// In en, this message translates to:
  /// **'Tafsir · verse {verse}'**
  String readerTafsirFor(String verse);

  /// Reciter
  ///
  /// In en, this message translates to:
  /// **'Reciter'**
  String get readerReciter;

  /// Quran text by Tanzil Project
  ///
  /// In en, this message translates to:
  /// **'Quran text by Tanzil Project'**
  String get readerTanzil;

  /// Quran Foundation
  ///
  /// In en, this message translates to:
  /// **'Quran Foundation'**
  String get readerQuranFoundation;

  /// Retry
  ///
  /// In en, this message translates to:
  /// **'Retry'**
  String get readerRetry;

  /// Could not load the Quran text.
  ///
  /// In en, this message translates to:
  /// **'Could not load the Quran text.'**
  String get readerLoadFailed;

  /// Tafsir and recitations are currently unavailable.
  ///
  /// In en, this message translates to:
  /// **'Tafsir and recitations are currently unavailable.'**
  String get readerResourcesUnavailable;

  /// Tafsir is unavailable for this verse.
  ///
  /// In en, this message translates to:
  /// **'Tafsir is unavailable for this verse.'**
  String get readerTafsirUnavailable;

  /// Could not load this recitation.
  ///
  /// In en, this message translates to:
  /// **'Could not load this recitation.'**
  String get readerAudioUnavailable;

  /// Play surah
  ///
  /// In en, this message translates to:
  /// **'Play surah'**
  String get readerPlay;

  /// Pause recitation
  ///
  /// In en, this message translates to:
  /// **'Pause recitation'**
  String get readerPause;

  /// Resume recitation
  ///
  /// In en, this message translates to:
  /// **'Resume recitation'**
  String get readerResume;

  /// Stop recitation
  ///
  /// In en, this message translates to:
  /// **'Stop recitation'**
  String get readerStop;

  /// Loading tafsir…
  ///
  /// In en, this message translates to:
  /// **'Loading tafsir…'**
  String get readerTafsirLoading;

  /// Explains the limited Quran Foundation test content on other chapters.
  ///
  /// In en, this message translates to:
  /// **'Recitation is available for Al-Fatihah and Al-Baqarah in this preview.'**
  String get readerPreliveCoverage;

  /// Quran index
  ///
  /// In en, this message translates to:
  /// **'Quran index'**
  String get readerIndex;

  /// Parts
  ///
  /// In en, this message translates to:
  /// **'Parts'**
  String get readerJuzs;

  /// Hizbs
  ///
  /// In en, this message translates to:
  /// **'Hizbs'**
  String get readerHizbs;

  /// Pages
  ///
  /// In en, this message translates to:
  /// **'Pages'**
  String get readerPages;

  /// Bookmarks
  ///
  /// In en, this message translates to:
  /// **'Bookmarks'**
  String get readerBookmarks;

  /// Search
  ///
  /// In en, this message translates to:
  /// **'Search'**
  String get readerSearch;

  /// Search Arabic text, a surah, or a verse like 2:255
  ///
  /// In en, this message translates to:
  /// **'Search Arabic text, a surah, or a verse like 2:255'**
  String get readerSearchHint;

  /// No verses found
  ///
  /// In en, this message translates to:
  /// **'No verses found'**
  String get readerNoResults;

  /// No bookmarks yet
  ///
  /// In en, this message translates to:
  /// **'No bookmarks yet'**
  String get readerNoBookmarks;

  /// Choose a verse for tafsir or bookmarking
  ///
  /// In en, this message translates to:
  /// **'Choose a verse for tafsir or bookmarking'**
  String get readerPageActions;

  /// Add bookmark
  ///
  /// In en, this message translates to:
  /// **'Add bookmark'**
  String get readerAddBookmark;

  /// Remove bookmark
  ///
  /// In en, this message translates to:
  /// **'Remove bookmark'**
  String get readerRemoveBookmark;

  /// Mushaf part label.
  ///
  /// In en, this message translates to:
  /// **'Juz {number}'**
  String readerJuzLabel(String number);

  /// Mushaf hizb label.
  ///
  /// In en, this message translates to:
  /// **'Hizb {number}'**
  String readerHizbLabel(String number);

  /// Mushaf or list page label.
  ///
  /// In en, this message translates to:
  /// **'Page {number}'**
  String readerPageLabel(String number);

  /// Quranic supplications
  ///
  /// In en, this message translates to:
  /// **'Quranic supplications'**
  String get duaTitle;

  /// Open in the Quran
  ///
  /// In en, this message translates to:
  /// **'Open in the Quran'**
  String get duaOpenVerse;

  /// English meaning is temporarily unavailable.
  ///
  /// In en, this message translates to:
  /// **'English meaning is temporarily unavailable.'**
  String get duaTranslationUnavailable;

  /// All topics
  ///
  /// In en, this message translates to:
  /// **'All topics'**
  String get duaTopics;

  /// Forgiveness and mercy
  ///
  /// In en, this message translates to:
  /// **'Forgiveness and mercy'**
  String get duaTopicForgiveness;

  /// Guidance and knowledge
  ///
  /// In en, this message translates to:
  /// **'Guidance and knowledge'**
  String get duaTopicGuidance;

  /// Family and community
  ///
  /// In en, this message translates to:
  /// **'Family and community'**
  String get duaTopicFamily;

  /// Patience and relief
  ///
  /// In en, this message translates to:
  /// **'Patience and relief'**
  String get duaTopicHardship;

  /// Gratitude and provision
  ///
  /// In en, this message translates to:
  /// **'Gratitude and provision'**
  String get duaTopicGratitude;

  /// Worship and good deeds
  ///
  /// In en, this message translates to:
  /// **'Worship and good deeds'**
  String get duaTopicWorship;

  /// The Hereafter
  ///
  /// In en, this message translates to:
  /// **'The Hereafter'**
  String get duaTopicHereafter;

  /// Protection
  ///
  /// In en, this message translates to:
  /// **'Protection'**
  String get duaTopicProtection;

  /// English meaning · Rowwad Translation Center via QuranEnc
  ///
  /// In en, this message translates to:
  /// **'English meaning · Rowwad Translation Center via QuranEnc'**
  String get duaTranslationSource;

  /// Cairo Quran Radio
  ///
  /// In en, this message translates to:
  /// **'Cairo Quran Radio'**
  String get radioTitle;

  /// Listen on the official site
  ///
  /// In en, this message translates to:
  /// **'Open the official live player in the app'**
  String get radioOpen;

  /// Could not open the official broadcast site.
  ///
  /// In en, this message translates to:
  /// **'Could not open the official broadcast site.'**
  String get radioOpenFailed;

  /// Action to show the English meaning of an ayah.
  ///
  /// In en, this message translates to:
  /// **'English meaning'**
  String get readerEnglishMeaning;

  /// Search hadith topics
  ///
  /// In en, this message translates to:
  /// **'Search hadith topics'**
  String get hadithSearchTopics;

  /// No matching topics
  ///
  /// In en, this message translates to:
  /// **'No matching topics'**
  String get hadithNoTopics;

  /// Previous page
  ///
  /// In en, this message translates to:
  /// **'Previous hadith'**
  String get hadithPrevious;

  /// Next page
  ///
  /// In en, this message translates to:
  /// **'Next hadith'**
  String get hadithNext;

  /// Grade from HadeethEnc · {grade}
  ///
  /// In en, this message translates to:
  /// **'Grade from HadeethEnc · {grade}'**
  String hadithProviderGrade(String grade);

  /// Hadith content is temporarily unavailable.
  ///
  /// In en, this message translates to:
  /// **'Hadith content is temporarily unavailable.'**
  String get hadithUnavailable;

  /// Search by verse text, surah or reference
  ///
  /// In en, this message translates to:
  /// **'Search by verse text, surah or reference'**
  String get duaSearch;

  /// Show saved supplications
  ///
  /// In en, this message translates to:
  /// **'Show saved supplications'**
  String get duaShowSaved;

  /// Show all supplications
  ///
  /// In en, this message translates to:
  /// **'Show all supplications'**
  String get duaShowAll;

  /// No matching supplications
  ///
  /// In en, this message translates to:
  /// **'No matching supplications'**
  String get duaNoResults;

  /// More topics on Quran.com
  ///
  /// In en, this message translates to:
  /// **'More topics on Quran.com'**
  String get duaQuranCom;

  /// Open browser
  ///
  /// In en, this message translates to:
  /// **'Open browser'**
  String get radioOpenInBrowser;

  /// Daily Quran reading
  ///
  /// In en, this message translates to:
  /// **'Daily Quran reading'**
  String get dailyReadingTitle;

  /// Change daily goal
  ///
  /// In en, this message translates to:
  /// **'Change daily goal'**
  String get dailyReadingEdit;

  /// Pages per session
  ///
  /// In en, this message translates to:
  /// **'Pages per session'**
  String get dailyReadingPaceLabel;

  /// Enter a number between 1 and 604.
  ///
  /// In en, this message translates to:
  /// **'Enter a number between 1 and 604.'**
  String get dailyReadingPaceRange;

  /// Save goal
  ///
  /// In en, this message translates to:
  /// **'Save goal'**
  String get dailyReadingSave;

  /// Pages read: of
  ///
  /// In en, this message translates to:
  /// **'Pages read: {read} of {total}'**
  String dailyReadingProgress(String read, String total);

  /// Read pages–
  ///
  /// In en, this message translates to:
  /// **'Read pages {start}–{end}'**
  String dailyReadingRange(String start, String end);

  /// Sessions remaining:
  ///
  /// In en, this message translates to:
  /// **'Sessions remaining: {count}'**
  String dailyReadingRemaining(String count);

  /// You’ve finished this reading plan.
  ///
  /// In en, this message translates to:
  /// **'You’ve finished this reading plan.'**
  String get dailyReadingCompleted;

  /// Start a new plan
  ///
  /// In en, this message translates to:
  /// **'Start a new plan'**
  String get dailyReadingRestart;

  /// Open in Mushaf
  ///
  /// In en, this message translates to:
  /// **'Open in Mushaf'**
  String get dailyReadingOpen;

  /// Mark this session read
  ///
  /// In en, this message translates to:
  /// **'Mark this session read'**
  String get dailyReadingMarkRead;

  /// Adhkar
  ///
  /// In en, this message translates to:
  /// **'Adhkar'**
  String get navAdhkar;

  /// Prayer
  ///
  /// In en, this message translates to:
  /// **'Prayer'**
  String get navPrayer;

  /// Bottom navigation label for the Academy tab.
  ///
  /// In en, this message translates to:
  /// **'Academy'**
  String get navAcademy;

  /// Academy section title.
  ///
  /// In en, this message translates to:
  /// **'Academy'**
  String get sectionAcademyTitle;

  /// Academy section description.
  ///
  /// In en, this message translates to:
  /// **'A free, structured path of Islamic learning in three levels'**
  String get sectionAcademySubtitle;

  /// Shown when the Academy is switched on but nothing is published.
  ///
  /// In en, this message translates to:
  /// **'No lessons are published yet. The curriculum will appear here once it has been reviewed and approved.'**
  String get academyNothingPublished;

  /// Calculation method
  ///
  /// In en, this message translates to:
  /// **'Calculation method'**
  String get prayerCalculationMethod;

  /// Asr calculation
  ///
  /// In en, this message translates to:
  /// **'Asr calculation'**
  String get prayerAsrCalculation;

  /// In minutes min
  ///
  /// In en, this message translates to:
  /// **'In {minutes} min'**
  String prayerMinutesLeft(String minutes);

  /// In hours h minutes min
  ///
  /// In en, this message translates to:
  /// **'In {hours} h {minutes} min'**
  String prayerHoursLeft(String hours, String minutes);

  /// Facing the Qibla
  ///
  /// In en, this message translates to:
  /// **'Facing the Qibla'**
  String get compassAligned;

  /// Turn right · angle°
  ///
  /// In en, this message translates to:
  /// **'Turn right · {angle}°'**
  String compassTurnRight(String angle);

  /// Turn left · angle°
  ///
  /// In en, this message translates to:
  /// **'Turn left · {angle}°'**
  String compassTurnLeft(String angle);

  /// Phone heading angle°
  ///
  /// In en, this message translates to:
  /// **'Phone heading {angle}°'**
  String compassPhoneHeading(String angle);

  /// Last reading position
  ///
  /// In en, this message translates to:
  /// **'Last reading position'**
  String get readerLastPosition;

  /// surah · verse verse · p. page
  ///
  /// In en, this message translates to:
  /// **'{surah} · verse {verse} · p. {page}'**
  String readerPosition(String surah, String verse, String page);

  /// juz · hizb · page of total
  ///
  /// In en, this message translates to:
  /// **'{juz} · {hizb} · {page} of {total}'**
  String readerPageMeta(String juz, String hizb, String page, String total);

  /// Page number (1–604)
  ///
  /// In en, this message translates to:
  /// **'Page number (1–604)'**
  String get readerPageInput;

  /// Enter a page from 1 to 604.
  ///
  /// In en, this message translates to:
  /// **'Enter a page from 1 to 604.'**
  String get readerPageInvalid;

  /// Scroll vertically between pages.
  ///
  /// In en, this message translates to:
  /// **'Scroll vertically between pages.'**
  String get readerIndexScroll;

  /// count verses
  ///
  /// In en, this message translates to:
  /// **'{count} verses'**
  String readerIndexVerseCount(String count);

  /// Copy verse
  ///
  /// In en, this message translates to:
  /// **'Copy verse'**
  String get readerCopy;

  /// Verse copied
  ///
  /// In en, this message translates to:
  /// **'Verse copied'**
  String get readerCopied;

  /// Share verse
  ///
  /// In en, this message translates to:
  /// **'Share verse'**
  String get readerShare;

  /// Could not share the verse.
  ///
  /// In en, this message translates to:
  /// **'Could not share the verse.'**
  String get readerShareFailed;

  /// Listen to the surah
  ///
  /// In en, this message translates to:
  /// **'Listen to the surah'**
  String get readerListenChapter;

  /// Listen from this verse
  ///
  /// In en, this message translates to:
  /// **'Listen from this verse'**
  String get readerListenFromVerse;

  /// This recording has no timing for the selected verse.
  ///
  /// In en, this message translates to:
  /// **'This recording has no timing for the selected verse.'**
  String get readerVerseAudioUnavailable;

  /// Mushaf overflow menu.
  ///
  /// In en, this message translates to:
  /// **'More options'**
  String get readerSources;

  /// Continue reading
  ///
  /// In en, this message translates to:
  /// **'Continue reading'**
  String get homeContinueReading;

  /// Open page number
  ///
  /// In en, this message translates to:
  /// **'Open page {number}'**
  String homeOpenPage(String number);

  /// Open the Mushaf
  ///
  /// In en, this message translates to:
  /// **'Open the Mushaf'**
  String get homeReadQuran;

  /// Title of the supplication recordings library.
  ///
  /// In en, this message translates to:
  /// **'Listen to duas'**
  String get listeningDuasTitle;

  /// Under the listening supplications row.
  ///
  /// In en, this message translates to:
  /// **'Quran supplications, recited'**
  String get listeningDuasSubtitle;

  /// Dua of the day
  ///
  /// In en, this message translates to:
  /// **'Dua of the day'**
  String get homeDuaOfDay;

  /// Morning adhkar
  ///
  /// In en, this message translates to:
  /// **'Morning adhkar'**
  String get homeMorning;

  /// Reading plan
  ///
  /// In en, this message translates to:
  /// **'Reading plan'**
  String get homeWird;

  /// Set your prayer location
  ///
  /// In en, this message translates to:
  /// **'Set your prayer location'**
  String get homeOpenPrayer;

  /// Live
  ///
  /// In en, this message translates to:
  /// **'Live'**
  String get radioLive;

  /// Live from Cairo
  ///
  /// In en, this message translates to:
  /// **'Live from Cairo'**
  String get radioCairo;

  /// Grade
  ///
  /// In en, this message translates to:
  /// **'Grade'**
  String get hadithGradeTitle;

  /// Source
  ///
  /// In en, this message translates to:
  /// **'Source'**
  String get hadithSourceTitle;

  /// Explanation
  ///
  /// In en, this message translates to:
  /// **'Explanation'**
  String get hadithExplanationTitle;

  /// Add to favorites
  ///
  /// In en, this message translates to:
  /// **'Add to favorites'**
  String get hadithAddFavorite;

  /// Remove from favorites
  ///
  /// In en, this message translates to:
  /// **'Remove from favorites'**
  String get hadithRemoveFavorite;

  /// Favorite hadiths
  ///
  /// In en, this message translates to:
  /// **'Favorite hadiths'**
  String get hadithFavoritesTitle;

  /// You have no favorite hadiths yet.
  ///
  /// In en, this message translates to:
  /// **'You have no favorite hadiths yet.'**
  String get hadithNoFavorites;

  /// Academy
  ///
  /// In en, this message translates to:
  /// **'Academy'**
  String get libraryAcademy;

  /// Stories of the prophets
  ///
  /// In en, this message translates to:
  /// **'Stories of the prophets'**
  String get libraryStories;

  /// View all
  ///
  /// In en, this message translates to:
  /// **'View all'**
  String get libraryMore;

  /// Current reading plan
  ///
  /// In en, this message translates to:
  /// **'Current reading plan'**
  String get dailyReadingCurrentPlan;

  /// Open next page · page
  ///
  /// In en, this message translates to:
  /// **'Open next page · {page}'**
  String dailyReadingNextPage(String page);

  /// Today’s reading
  ///
  /// In en, this message translates to:
  /// **'Today’s reading'**
  String get dailyReadingTodaysWird;

  /// Fewer pages per session
  ///
  /// In en, this message translates to:
  /// **'Fewer pages per session'**
  String get decreaseReadingPace;

  /// More pages per session
  ///
  /// In en, this message translates to:
  /// **'More pages per session'**
  String get increaseReadingPace;

  /// Tooltip for the Hijri date.
  ///
  /// In en, this message translates to:
  /// **'Hijri date, Umm al-Qura calendar'**
  String get homeApproximateHijriDate;

  /// Play live radio
  ///
  /// In en, this message translates to:
  /// **'Play live radio'**
  String get radioPlay;

  /// Stop live radio
  ///
  /// In en, this message translates to:
  /// **'Stop live radio'**
  String get radioStop;

  /// Connecting to the live broadcast…
  ///
  /// In en, this message translates to:
  /// **'Connecting to the live broadcast…'**
  String get radioConnecting;

  /// The broadcast is unavailable. Try again or open the official player.
  ///
  /// In en, this message translates to:
  /// **'The broadcast is unavailable. Try again or open the official player.'**
  String get radioStreamFailed;

  /// Approximate phone heading angle°
  ///
  /// In en, this message translates to:
  /// **'Approximate phone heading {angle}°'**
  String compassApproximateHeading(String angle);

  /// Download recitation
  ///
  /// In en, this message translates to:
  /// **'Download recitation'**
  String get recitationDownload;

  /// Opens the full-recitation download controls for a reader covering all 114 surahs.
  ///
  /// In en, this message translates to:
  /// **'Download full Mushaf'**
  String get recitationDownloadMushaf;

  /// Opens the recitation download controls when a reader covers part of the Mushaf.
  ///
  /// In en, this message translates to:
  /// **'Download all available surahs'**
  String get recitationDownloadAvailable;

  /// Download action with the total number of available recordings.
  ///
  /// In en, this message translates to:
  /// **'Download surahs ({count})'**
  String recitationDownloadSurahs(String count);

  /// Downloading recitation
  ///
  /// In en, this message translates to:
  /// **'Downloading recitation'**
  String get recitationDownloading;

  /// Downloaded recitations
  ///
  /// In en, this message translates to:
  /// **'Downloaded recitations'**
  String get recitationDownloads;

  /// Download a surah to listen offline.
  ///
  /// In en, this message translates to:
  /// **'Download a surah to listen offline.'**
  String get recitationNoDownloads;

  /// Play downloaded recitation
  ///
  /// In en, this message translates to:
  /// **'Play downloaded recitation'**
  String get recitationPlayOffline;

  /// Remove download
  ///
  /// In en, this message translates to:
  /// **'Remove download'**
  String get recitationRemoveDownload;

  /// Could not save or access this download.
  ///
  /// In en, this message translates to:
  /// **'Could not save or access this download.'**
  String get recitationDownloadFailed;

  /// Shown when hosted library content has no response and no saved copy.
  ///
  /// In en, this message translates to:
  /// **'Couldn\'t check for new content. Check your connection and try again.'**
  String get contentLoadFailed;

  /// Button that loads hosted library content again.
  ///
  /// In en, this message translates to:
  /// **'Retry'**
  String get contentRetry;

  /// Badge on the home card that suggests the remembrance for the current time.
  ///
  /// In en, this message translates to:
  /// **'Now'**
  String get homeNowLabel;

  /// Home now card, morning.
  ///
  /// In en, this message translates to:
  /// **'After Fajr · time for the morning remembrance'**
  String get homeNowMorning;

  /// Home now card, after a prayer.
  ///
  /// In en, this message translates to:
  /// **'Right after the prayer'**
  String get homeNowAfterPrayer;

  /// Home now card, evening.
  ///
  /// In en, this message translates to:
  /// **'After Maghrib · time for the evening remembrance'**
  String get homeNowEvening;

  /// Home now card, bedtime.
  ///
  /// In en, this message translates to:
  /// **'Before you sleep'**
  String get homeNowBedtime;

  /// Opens the suggested remembrance.
  ///
  /// In en, this message translates to:
  /// **'Start'**
  String get homeNowStart;

  /// Continues the suggested remembrance.
  ///
  /// In en, this message translates to:
  /// **'Continue'**
  String get homeNowContinue;

  /// Reminder settings screen title.
  ///
  /// In en, this message translates to:
  /// **'Reminders'**
  String get remindersTitle;

  /// Settings entry for reminders.
  ///
  /// In en, this message translates to:
  /// **'Prayer, remembrance and supplications'**
  String get remindersSettingsSubtitle;

  /// Reminder settings intro.
  ///
  /// In en, this message translates to:
  /// **'Reminders are calculated on your device from your prayer times and keep working offline.'**
  String get remindersIntro;

  /// Reminder section.
  ///
  /// In en, this message translates to:
  /// **'Prayer'**
  String get remindersPrayerSection;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'At prayer time'**
  String get remindersAdhan;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'The five daily prayers'**
  String get remindersAdhanSubtitle;

  /// Switch: the adhan of Dhuhr, Asr, Maghrib and Isha is heard on a silent phone.
  ///
  /// In en, this message translates to:
  /// **'Adhan on a silent phone'**
  String get remindersAdhanOverSilent;

  /// Switch: the Fajr adhan is heard on a silent phone.
  ///
  /// In en, this message translates to:
  /// **'Fajr adhan on a silent phone'**
  String get remindersFajrOverSilent;

  /// Subtitle of the silent phone switches when on.
  ///
  /// In en, this message translates to:
  /// **'Heard at alarm volume, even when the phone is silent.'**
  String get remindersOverSilentOn;

  /// Subtitle of the silent phone switches when off.
  ///
  /// In en, this message translates to:
  /// **'Follows the ringtone: same volume, and quiet when the phone is silent or on vibrate.'**
  String get remindersOverSilentOff;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Before the prayer'**
  String get remindersBeforePrayer;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'{minutes} minutes before'**
  String remindersBeforePrayerSubtitle(String minutes);

  /// Reminder section.
  ///
  /// In en, this message translates to:
  /// **'Remembrance'**
  String get remindersAdhkarSection;

  /// Reminder toggle and notification title.
  ///
  /// In en, this message translates to:
  /// **'Morning remembrance'**
  String get remindersMorning;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'30 minutes after Fajr'**
  String get remindersMorningSubtitle;

  /// Reminder toggle and notification title.
  ///
  /// In en, this message translates to:
  /// **'Evening remembrance'**
  String get remindersEvening;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'15 minutes after Maghrib'**
  String get remindersEveningSubtitle;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Remembrance after prayer'**
  String get remindersAfterPrayer;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'10 minutes after each prayer'**
  String get remindersAfterPrayerSubtitle;

  /// Reminder toggle and notification title.
  ///
  /// In en, this message translates to:
  /// **'Bedtime remembrance'**
  String get remindersBedtime;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'At {time}'**
  String remindersBedtimeSubtitle(String time);

  /// Button that opens the time picker.
  ///
  /// In en, this message translates to:
  /// **'Change bedtime'**
  String get remindersBedtimeChange;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Surat Al-Kahf'**
  String get remindersKahf;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'Fridays at {time}'**
  String remindersKahfSubtitle(String time);

  /// Reminder section.
  ///
  /// In en, this message translates to:
  /// **'Supplication'**
  String get remindersDuaSection;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Supplication of the day'**
  String get remindersDailyDua;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'Every day at {time}'**
  String remindersDailyDuaSubtitle(String time);

  /// Label before the interval choices.
  ///
  /// In en, this message translates to:
  /// **'A supplication every'**
  String get remindersDuaEvery;

  /// Interval choice that turns it off.
  ///
  /// In en, this message translates to:
  /// **'Off'**
  String get remindersDuaOff;

  /// Interval choice.
  ///
  /// In en, this message translates to:
  /// **'{hours} hours'**
  String remindersDuaHours(String hours);

  /// Quiet hours note.
  ///
  /// In en, this message translates to:
  /// **'No supplication reminders from {start} to {end}.'**
  String remindersQuietHours(String start, String end);

  /// Shown when notification permission is refused.
  ///
  /// In en, this message translates to:
  /// **'Notifications are off for Madar Al-Huda. Allow them in Android settings.'**
  String get remindersPermissionDenied;

  /// Exact alarm permission note.
  ///
  /// In en, this message translates to:
  /// **'For reminders on time, allow “Alarms & reminders”.'**
  String get remindersExactAlarm;

  /// Button that requests exact alarms.
  ///
  /// In en, this message translates to:
  /// **'Allow'**
  String get remindersExactAlarmAllow;

  /// Title of the dialog that explains exact alarm access.
  ///
  /// In en, this message translates to:
  /// **'Get reminders on time'**
  String get exactAlarmPromptTitle;

  /// Why exact alarm access is needed and what happens after Allow.
  ///
  /// In en, this message translates to:
  /// **'Android asks for a separate permission called “Alarms & reminders”. Without it, the adhan, reminders and the Fajr alarm may be late.\n\nIts page opens in your phone’s settings: turn it on, then come back to the app.'**
  String get exactAlarmPromptBody;

  /// Shown when no location is set.
  ///
  /// In en, this message translates to:
  /// **'Choose your location first so prayer times can be calculated.'**
  String get remindersNeedsLocation;

  /// Notification title at prayer time.
  ///
  /// In en, this message translates to:
  /// **'It\'s time for {prayer}'**
  String reminderAdhanTitle(String prayer);

  /// Notification body for prayer reminders.
  ///
  /// In en, this message translates to:
  /// **'Tap to see today\'s prayer times.'**
  String get reminderPrayerBody;

  /// Notification title before a prayer.
  ///
  /// In en, this message translates to:
  /// **'{prayer} in {minutes} minutes'**
  String reminderBeforeTitle(String prayer, String minutes);

  /// Notification title after a prayer.
  ///
  /// In en, this message translates to:
  /// **'Remembrance after {prayer}'**
  String reminderAfterTitle(String prayer);

  /// Notification body after a prayer.
  ///
  /// In en, this message translates to:
  /// **'Take a minute for the remembrance after prayer.'**
  String get reminderAfterBody;

  /// Notification body for remembrance reminders.
  ///
  /// In en, this message translates to:
  /// **'Tap to open the remembrance.'**
  String get reminderAdhkarBody;

  /// Friday notification title.
  ///
  /// In en, this message translates to:
  /// **'Friday: Surat Al-Kahf'**
  String get reminderKahfTitle;

  /// Friday notification body.
  ///
  /// In en, this message translates to:
  /// **'A reminder to read Surat Al-Kahf today.'**
  String get reminderKahfBody;

  /// Supplication notification title.
  ///
  /// In en, this message translates to:
  /// **'A supplication'**
  String get reminderDuaTitle;

  /// Download center screen title.
  ///
  /// In en, this message translates to:
  /// **'Download center'**
  String get downloadsTitle;

  /// Settings and library entry subtitle.
  ///
  /// In en, this message translates to:
  /// **'Use the app without internet'**
  String get downloadsSettingsSubtitle;

  /// Summary card title.
  ///
  /// In en, this message translates to:
  /// **'On your device'**
  String get downloadsOnDevice;

  /// Storage used.
  ///
  /// In en, this message translates to:
  /// **'{size} used by downloads'**
  String downloadsUsed(String size);

  /// Label above built-in content.
  ///
  /// In en, this message translates to:
  /// **'Always available offline'**
  String get downloadsAlwaysOffline;

  /// Section title.
  ///
  /// In en, this message translates to:
  /// **'Recitations'**
  String get downloadsRecitations;

  /// Empty state.
  ///
  /// In en, this message translates to:
  /// **'No recitation is available for download yet.'**
  String get downloadsNoReciters;

  /// Reciter row subtitle.
  ///
  /// In en, this message translates to:
  /// **'{saved} of {total} surahs saved'**
  String downloadsReciterProgress(String saved, String total);

  /// Button tooltip.
  ///
  /// In en, this message translates to:
  /// **'Download all'**
  String get downloadsAll;

  /// Button tooltip.
  ///
  /// In en, this message translates to:
  /// **'Remove downloads'**
  String get downloadsRemoveAll;

  /// Removal confirmation.
  ///
  /// In en, this message translates to:
  /// **'Remove the downloaded files of {name}? You can download them again later.'**
  String downloadsRemoveConfirm(String name);

  /// Dialog button.
  ///
  /// In en, this message translates to:
  /// **'Cancel'**
  String get downloadsCancel;

  /// Dialog button.
  ///
  /// In en, this message translates to:
  /// **'Remove'**
  String get downloadsConfirmRemove;

  /// Section title.
  ///
  /// In en, this message translates to:
  /// **'Stories and lessons'**
  String get downloadsStories;

  /// Series row subtitle.
  ///
  /// In en, this message translates to:
  /// **'{saved} of {total} audio episodes saved'**
  String downloadsEpisodeProgress(String saved, String total);

  /// Section title.
  ///
  /// In en, this message translates to:
  /// **'Library texts'**
  String get downloadsLibrary;

  /// Library row title.
  ///
  /// In en, this message translates to:
  /// **'Remembrance, supplications, articles and lessons'**
  String get downloadsLibraryBody;

  /// Library status.
  ///
  /// In en, this message translates to:
  /// **'Saved on this device'**
  String get downloadsLibrarySaved;

  /// Library status.
  ///
  /// In en, this message translates to:
  /// **'Not saved yet'**
  String get downloadsLibraryMissing;

  /// Button that refreshes the library texts.
  ///
  /// In en, this message translates to:
  /// **'Update'**
  String get downloadsUpdate;

  /// Section title.
  ///
  /// In en, this message translates to:
  /// **'Online only'**
  String get downloadsOnlineOnly;

  /// Online-only explanation.
  ///
  /// In en, this message translates to:
  /// **'Offered for download once its publishing rights allow it.'**
  String get downloadsOnlineOnlyBody;

  /// Empty state of a section added on the dashboard.
  ///
  /// In en, this message translates to:
  /// **'Nothing has been added here yet.'**
  String get librarySectionEmpty;

  /// Shown when a section link cannot be opened.
  ///
  /// In en, this message translates to:
  /// **'Couldn\'t open the link.'**
  String get librarySectionOpenFailed;

  /// Ramadan page title.
  ///
  /// In en, this message translates to:
  /// **'Ramadan'**
  String get ramadanTitle;

  /// Ramadan page greeting.
  ///
  /// In en, this message translates to:
  /// **'Ramadan Kareem'**
  String get ramadanGreeting;

  /// Current day of Ramadan.
  ///
  /// In en, this message translates to:
  /// **'Day {day} of Ramadan'**
  String ramadanDay(String day);

  /// Countdown label.
  ///
  /// In en, this message translates to:
  /// **'Until iftar'**
  String get ramadanUntilIftar;

  /// Countdown label.
  ///
  /// In en, this message translates to:
  /// **'Until imsak'**
  String get ramadanUntilImsak;

  /// Time of iftar.
  ///
  /// In en, this message translates to:
  /// **'Maghrib at {time}'**
  String ramadanMaghrib(String time);

  /// Time of imsak.
  ///
  /// In en, this message translates to:
  /// **'Imsak at {time}'**
  String ramadanImsak(String time);

  /// Ramadan timetable title.
  ///
  /// In en, this message translates to:
  /// **'Imsakiya'**
  String get ramadanImsakiya;

  /// Imsakiya note.
  ///
  /// In en, this message translates to:
  /// **'Imsak is 10 minutes before Fajr. Days follow the Umm al-Qura calendar and may differ by a day from local moon sighting.'**
  String get ramadanImsakNote;

  /// Table column.
  ///
  /// In en, this message translates to:
  /// **'Day'**
  String get ramadanColumnDay;

  /// Table column.
  ///
  /// In en, this message translates to:
  /// **'Imsak'**
  String get ramadanColumnImsak;

  /// A juz a day.
  ///
  /// In en, this message translates to:
  /// **'Ramadan khatma'**
  String get ramadanKhatma;

  /// Daily juz.
  ///
  /// In en, this message translates to:
  /// **'Today\'s portion: juz {juz}'**
  String ramadanKhatmaToday(String juz);

  /// Opens the juz.
  ///
  /// In en, this message translates to:
  /// **'Open'**
  String get ramadanOpenJuz;

  /// Card title.
  ///
  /// In en, this message translates to:
  /// **'The last ten nights'**
  String get ramadanLastTen;

  /// Days until the last ten nights.
  ///
  /// In en, this message translates to:
  /// **'They begin in {days} days'**
  String ramadanLastTenIn(String days);

  /// During the last ten nights.
  ///
  /// In en, this message translates to:
  /// **'Seek Laylat al-Qadr in these nights'**
  String get ramadanLastTenNow;

  /// Outside Ramadan.
  ///
  /// In en, this message translates to:
  /// **'Ramadan is expected to begin around {date}.'**
  String ramadanNotNow(String date);

  /// Reminder section.
  ///
  /// In en, this message translates to:
  /// **'Ramadan'**
  String get remindersRamadanSection;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Suhoor'**
  String get remindersSuhoor;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'30 minutes before imsak, during Ramadan'**
  String get remindersSuhoorSubtitle;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Iftar'**
  String get remindersIftar;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'At Maghrib, during Ramadan'**
  String get remindersIftarSubtitle;

  /// Notification title.
  ///
  /// In en, this message translates to:
  /// **'Time for suhoor'**
  String get reminderSuhoorTitle;

  /// Notification body.
  ///
  /// In en, this message translates to:
  /// **'Imsak is in 30 minutes.'**
  String get reminderSuhoorBody;

  /// Notification title.
  ///
  /// In en, this message translates to:
  /// **'Time to break your fast'**
  String get reminderIftarTitle;

  /// Notification body.
  ///
  /// In en, this message translates to:
  /// **'May Allah accept your fast.'**
  String get reminderIftarBody;

  /// Reader action and sheet title.
  ///
  /// In en, this message translates to:
  /// **'Reading settings'**
  String get readerAppearance;

  /// Reading setting.
  ///
  /// In en, this message translates to:
  /// **'Text size'**
  String get readerFontSize;

  /// Button tooltip.
  ///
  /// In en, this message translates to:
  /// **'Smaller text'**
  String get readerSmaller;

  /// Button tooltip.
  ///
  /// In en, this message translates to:
  /// **'Larger text'**
  String get readerLarger;

  /// Reading setting.
  ///
  /// In en, this message translates to:
  /// **'Page'**
  String get readerPaper;

  /// Follows the app theme.
  ///
  /// In en, this message translates to:
  /// **'Auto'**
  String get readerPaperAuto;

  /// Page background.
  ///
  /// In en, this message translates to:
  /// **'Light'**
  String get readerPaperLight;

  /// Page background.
  ///
  /// In en, this message translates to:
  /// **'Warm'**
  String get readerPaperWarm;

  /// Page background.
  ///
  /// In en, this message translates to:
  /// **'Night'**
  String get readerPaperNight;

  /// Counter screen title and home shortcut.
  ///
  /// In en, this message translates to:
  /// **'Tasbih'**
  String get tasbihTitle;

  /// Hint under the counter.
  ///
  /// In en, this message translates to:
  /// **'Tap anywhere to count'**
  String get tasbihTap;

  /// Screen reader value of the counter.
  ///
  /// In en, this message translates to:
  /// **'{count} counted'**
  String tasbihCount(String count);

  /// Goal choice without a target.
  ///
  /// In en, this message translates to:
  /// **'Open'**
  String get tasbihNoGoal;

  /// Resets the current round.
  ///
  /// In en, this message translates to:
  /// **'Start again'**
  String get tasbihReset;

  /// Today's total.
  ///
  /// In en, this message translates to:
  /// **'Today: {count}'**
  String tasbihToday(String count);

  /// Shown and announced at the goal.
  ///
  /// In en, this message translates to:
  /// **'Goal reached'**
  String get tasbihDone;

  /// Counting without a phrase.
  ///
  /// In en, this message translates to:
  /// **'Free count'**
  String get tasbihFree;

  /// Reminder section.
  ///
  /// In en, this message translates to:
  /// **'Voluntary fasting'**
  String get remindersFastingSection;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Mondays and Thursdays'**
  String get remindersFastMonThu;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'The white days (13–15 of each month)'**
  String get remindersFastWhiteDays;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Arafah, Tasu’a and Ashura'**
  String get remindersFastOccasions;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'The evening before, at {time}'**
  String remindersFastingSubtitle(String time);

  /// Fasting reminder title.
  ///
  /// In en, this message translates to:
  /// **'Tomorrow is Monday'**
  String get reminderFastMonday;

  /// Fasting reminder title.
  ///
  /// In en, this message translates to:
  /// **'Tomorrow is Thursday'**
  String get reminderFastThursday;

  /// Fasting reminder title.
  ///
  /// In en, this message translates to:
  /// **'Tomorrow is one of the white days'**
  String get reminderFastWhiteDay;

  /// Fasting reminder title.
  ///
  /// In en, this message translates to:
  /// **'Tomorrow is the Day of Arafah'**
  String get reminderFastArafah;

  /// Fasting reminder title.
  ///
  /// In en, this message translates to:
  /// **'Tomorrow is Tasu’a'**
  String get reminderFastTasua;

  /// Fasting reminder title.
  ///
  /// In en, this message translates to:
  /// **'Tomorrow is Ashura'**
  String get reminderFastAshura;

  /// Fasting reminder body.
  ///
  /// In en, this message translates to:
  /// **'A reminder for anyone who wishes to fast.'**
  String get reminderFastBody;

  /// Playback speed.
  ///
  /// In en, this message translates to:
  /// **'Speed'**
  String get playerSpeed;

  /// Stops playback after a while.
  ///
  /// In en, this message translates to:
  /// **'Sleep timer'**
  String get playerSleep;

  /// Sleep timer off.
  ///
  /// In en, this message translates to:
  /// **'Off'**
  String get playerSleepOff;

  /// Sleep timer choice.
  ///
  /// In en, this message translates to:
  /// **'{minutes} min'**
  String playerSleepMinutes(String minutes);

  /// When the sleep timer ends.
  ///
  /// In en, this message translates to:
  /// **'Playback stops at {time}'**
  String playerSleepUntil(String time);

  /// Seek back.
  ///
  /// In en, this message translates to:
  /// **'Back 10 seconds'**
  String get playerBack;

  /// Seek forward.
  ///
  /// In en, this message translates to:
  /// **'Forward 10 seconds'**
  String get playerForward;

  /// Share verses
  ///
  /// In en, this message translates to:
  /// **'Share verses'**
  String get verseShareTitle;

  /// Picture
  ///
  /// In en, this message translates to:
  /// **'Picture'**
  String get verseSharePicture;

  /// Page
  ///
  /// In en, this message translates to:
  /// **'Page'**
  String get verseSharePage;

  /// Text
  ///
  /// In en, this message translates to:
  /// **'Text'**
  String get verseShareText;

  /// From verse
  ///
  /// In en, this message translates to:
  /// **'From verse'**
  String get verseShareFrom;

  /// To verse
  ///
  /// In en, this message translates to:
  /// **'To verse'**
  String get verseShareTo;

  /// Card style
  ///
  /// In en, this message translates to:
  /// **'Card style'**
  String get verseShareLook;

  /// Paper
  ///
  /// In en, this message translates to:
  /// **'Paper'**
  String get verseShareLight;

  /// Violet
  ///
  /// In en, this message translates to:
  /// **'Violet'**
  String get verseShareBrand;

  /// Night
  ///
  /// In en, this message translates to:
  /// **'Night'**
  String get verseShareNight;

  /// Story size
  ///
  /// In en, this message translates to:
  /// **'Story size'**
  String get verseShareStory;

  /// With the tafsir
  ///
  /// In en, this message translates to:
  /// **'With the tafsir'**
  String get verseShareTafsir;

  /// Scan to open the verse
  ///
  /// In en, this message translates to:
  /// **'Scan to open the verse'**
  String get verseShareScan;

  /// Shares the verse as a picture.
  ///
  /// In en, this message translates to:
  /// **'Share as image'**
  String get readerShareImage;

  /// Opens the location picker.
  ///
  /// In en, this message translates to:
  /// **'Change'**
  String get locationChange;

  /// Title when no location is set.
  ///
  /// In en, this message translates to:
  /// **'Choose your location'**
  String get locationChooseTitle;

  /// Explains why a location is needed.
  ///
  /// In en, this message translates to:
  /// **'Prayer times and the Qibla follow it, anywhere in the world.'**
  String get locationChooseHint;

  /// The place comes from GPS.
  ///
  /// In en, this message translates to:
  /// **'Your current location'**
  String get locationFromDevice;

  /// The place was picked from the list.
  ///
  /// In en, this message translates to:
  /// **'City you chose'**
  String get locationChosenCity;

  /// City search field.
  ///
  /// In en, this message translates to:
  /// **'Search for a city or country'**
  String get locationSearchHint;

  /// Empty search.
  ///
  /// In en, this message translates to:
  /// **'No city matches that name.'**
  String get locationNoResults;

  /// List header before searching.
  ///
  /// In en, this message translates to:
  /// **'Largest cities'**
  String get locationLargestWorld;

  /// City list loading.
  ///
  /// In en, this message translates to:
  /// **'Loading cities…'**
  String get locationCitiesLoading;

  /// Method follows the country.
  ///
  /// In en, this message translates to:
  /// **'Automatic for your country'**
  String get prayerMethodAuto;

  /// Method sheet title.
  ///
  /// In en, this message translates to:
  /// **'Calculation method'**
  String get prayerMethodPick;

  /// List header for the current country.
  ///
  /// In en, this message translates to:
  /// **'Cities in {country}'**
  String locationCountryCities(String country);

  /// A prayer calculation authority.
  ///
  /// In en, this message translates to:
  /// **'{method, select, egyptian{Egyptian General Authority of Survey}ummAlQura{Umm al-Qura, Makkah}dubai{Dubai}qatar{Qatar}kuwait{Kuwait}gulfRegion{Gulf region}jordan{Jordan\'s Ministry of Awqaf}morocco{Morocco\'s Ministry of Habous}algerian{Algeria\'s Ministry of Religious Affairs}tunisia{Tunisia\'s Ministry of Religious Affairs}turkiye{Diyanet, Türkiye}karachi{University of Islamic Sciences, Karachi}singapore{Singapore and Malaysia}indonesian{Indonesia\'s Ministry of Religious Affairs}northAmerica{Islamic Society of North America}moonsightingCommittee{Moonsighting Committee}france{France (12°)}russia{Spiritual Administration of Muslims of Russia}muslimWorldLeague{Muslim World League}other{Muslim World League}}'**
  String prayerMethodName(String method);

  /// Header above the main hadith topics.
  ///
  /// In en, this message translates to:
  /// **'Topics'**
  String get hadithTopicsTitle;

  /// Header above a topic's subtopics.
  ///
  /// In en, this message translates to:
  /// **'Subtopics'**
  String get hadithSubtopics;

  /// Benefits section.
  ///
  /// In en, this message translates to:
  /// **'Lessons from the hadith'**
  String get hadithBenefits;

  /// Glossary section.
  ///
  /// In en, this message translates to:
  /// **'Word meanings'**
  String get hadithWords;

  /// Translated text heading.
  ///
  /// In en, this message translates to:
  /// **'Translation'**
  String get hadithTranslation;

  /// Copies the hadith.
  ///
  /// In en, this message translates to:
  /// **'Copy'**
  String get hadithCopy;

  /// After copying.
  ///
  /// In en, this message translates to:
  /// **'Hadith copied'**
  String get hadithCopied;

  /// Shares the hadith.
  ///
  /// In en, this message translates to:
  /// **'Share'**
  String get hadithShare;

  /// Opens the publisher page.
  ///
  /// In en, this message translates to:
  /// **'View on HadeethEnc'**
  String get hadithOpenSource;

  /// Small credit under the publisher's explanation and translation; its licence requires it.
  ///
  /// In en, this message translates to:
  /// **'Explanation, benefits and translation: Encyclopedia of Translated Prophetic Hadiths (HadeethEnc.com)'**
  String get hadithSourceNote;

  /// Credit line added when a shared or shown hadith includes the publisher's translation.
  ///
  /// In en, this message translates to:
  /// **'Translation: HadeethEnc.com'**
  String get hadithTranslationCredit;

  /// Paging error.
  ///
  /// In en, this message translates to:
  /// **'Couldn\'t load more hadiths.'**
  String get hadithLoadMoreFailed;

  /// Topic search field.
  ///
  /// In en, this message translates to:
  /// **'Search topics, e.g. prayer, fasting, manners'**
  String get hadithSearchHint;

  /// How many hadiths a topic has.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 hadith} other{{countText} hadiths}}'**
  String hadithCount(String countText, int count);

  /// Opens every hadith of a topic.
  ///
  /// In en, this message translates to:
  /// **'All hadiths in “{topic}”'**
  String hadithAllIn(String topic);

  /// Place of a hadith in its list.
  ///
  /// In en, this message translates to:
  /// **'{index} of {total}'**
  String hadithPosition(String index, String total);

  /// Stories page intro.
  ///
  /// In en, this message translates to:
  /// **'The prophets\' stories, peace be upon them, to listen to or watch, in order from Adam.'**
  String get learningStoriesIntro;

  /// Downloads every story.
  ///
  /// In en, this message translates to:
  /// **'Download all stories'**
  String get learningDownloadAllStories;

  /// Both formats.
  ///
  /// In en, this message translates to:
  /// **'Audio and video'**
  String get learningAudioAndVideo;

  /// Marks the playing episode.
  ///
  /// In en, this message translates to:
  /// **'Now playing'**
  String get learningNowPlaying;

  /// Enters full-screen video.
  ///
  /// In en, this message translates to:
  /// **'Full screen'**
  String get learningFullscreen;

  /// Leaves full-screen video.
  ///
  /// In en, this message translates to:
  /// **'Exit full screen'**
  String get learningExitFullscreen;

  /// Episode menu.
  ///
  /// In en, this message translates to:
  /// **'Episode options'**
  String get learningEpisodeOptions;

  /// Story without episodes.
  ///
  /// In en, this message translates to:
  /// **'Episodes coming soon'**
  String get learningSoon;

  /// Download size.
  ///
  /// In en, this message translates to:
  /// **'{size} MB'**
  String learningFileSize(String size);

  /// Reciter sheet title.
  ///
  /// In en, this message translates to:
  /// **'Reciter'**
  String get recitationReciter;

  /// Reciter search.
  ///
  /// In en, this message translates to:
  /// **'Search reciters'**
  String get recitationSearchReciter;

  /// Short radio shortcut label.
  ///
  /// In en, this message translates to:
  /// **'Radio'**
  String get homeRadio;

  /// Heading over the night times card on the prayer page
  ///
  /// In en, this message translates to:
  /// **'Night and disapproved times'**
  String get nightTimesTitle;

  /// Label: the middle of the night
  ///
  /// In en, this message translates to:
  /// **'Middle of the night'**
  String get nightMiddle;

  /// Label: start of the last third of the night
  ///
  /// In en, this message translates to:
  /// **'Last third'**
  String get nightLastThird;

  /// Heading over the times voluntary prayer is not offered
  ///
  /// In en, this message translates to:
  /// **'When voluntary prayer is not offered'**
  String get disapprovedTitle;

  /// Row: from sunrise until the sun is up
  ///
  /// In en, this message translates to:
  /// **'As the sun rises'**
  String get disapprovedAfterSunrise;

  /// Row: while the sun stands at midday
  ///
  /// In en, this message translates to:
  /// **'Just before Dhuhr'**
  String get disapprovedMidday;

  /// Row: while the sun sets
  ///
  /// In en, this message translates to:
  /// **'As the sun sets'**
  String get disapprovedBeforeSunset;

  /// Badge on the span running now
  ///
  /// In en, this message translates to:
  /// **'Now'**
  String get disapprovedNow;

  /// Source and limits of the disapproved times
  ///
  /// In en, this message translates to:
  /// **'Sahih Muslim 831. The minutes are estimates. It also covers the time after the Fajr prayer until the sun has risen, and after the Asr prayer until sunset (Al-Bukhari 586). A missed obligatory prayer is made up at any time.'**
  String get disapprovedNote;

  /// Row and sheet title for method, Asr and iqama settings
  ///
  /// In en, this message translates to:
  /// **'Times and iqama settings'**
  String get prayerSettingsRow;

  /// Title of the monthly timetable page
  ///
  /// In en, this message translates to:
  /// **'Monthly prayer times'**
  String get prayerMonthTitle;

  /// Subtitle of the row that opens the monthly timetable
  ///
  /// In en, this message translates to:
  /// **'A Gregorian or Hijri table to read and share'**
  String get prayerMonthSubtitle;

  /// Tooltip: share the month as a picture
  ///
  /// In en, this message translates to:
  /// **'Share the table'**
  String get prayerMonthShare;

  /// Tooltip: previous month
  ///
  /// In en, this message translates to:
  /// **'Previous month'**
  String get prayerMonthPrevious;

  /// Tooltip: next month
  ///
  /// In en, this message translates to:
  /// **'Next month'**
  String get prayerMonthNext;

  /// Choice: Gregorian months
  ///
  /// In en, this message translates to:
  /// **'Gregorian'**
  String get calendarGregorian;

  /// Choice: Hijri months
  ///
  /// In en, this message translates to:
  /// **'Hijri'**
  String get calendarHijri;

  /// Timetable navigation.
  ///
  /// In en, this message translates to:
  /// **'Previous day'**
  String get prayerPreviousDay;

  /// Timetable navigation.
  ///
  /// In en, this message translates to:
  /// **'Next day'**
  String get prayerNextDay;

  /// Today's timetable.
  ///
  /// In en, this message translates to:
  /// **'Today'**
  String get prayerToday;

  /// Marks the next prayer.
  ///
  /// In en, this message translates to:
  /// **'Next'**
  String get prayerNextBadge;

  /// Bearing stat.
  ///
  /// In en, this message translates to:
  /// **'Qibla angle'**
  String get qiblaAngle;

  /// Distance stat.
  ///
  /// In en, this message translates to:
  /// **'To Makkah'**
  String get qiblaDistanceLabel;

  /// Heading stat.
  ///
  /// In en, this message translates to:
  /// **'Phone heading'**
  String get qiblaPhoneLabel;

  /// Distance.
  ///
  /// In en, this message translates to:
  /// **'{km} km'**
  String qiblaKilometres(String km);

  /// Library grid header.
  ///
  /// In en, this message translates to:
  /// **'Browse'**
  String get libraryBrowse;

  /// Live radio badge.
  ///
  /// In en, this message translates to:
  /// **'Live'**
  String get libraryLive;

  /// Khatma card title.
  ///
  /// In en, this message translates to:
  /// **'Khatma goal'**
  String get khatmaGoalTitle;

  /// Khatma hint.
  ///
  /// In en, this message translates to:
  /// **'Choose how many days to finish the Quran in; the daily wird follows.'**
  String get khatmaGoalHint;

  /// Removes the goal.
  ///
  /// In en, this message translates to:
  /// **'Remove goal'**
  String get khatmaCancel;

  /// Done for today.
  ///
  /// In en, this message translates to:
  /// **'Today\'s share is done. May Allah bless you.'**
  String get khatmaTodayDone;

  /// No streak.
  ///
  /// In en, this message translates to:
  /// **'Read a page today to start a streak'**
  String get khatmaNoStreak;

  /// A number of days.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 day} other{{n} days}}'**
  String khatmaDays(String n, int count);

  /// Reading streak.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 day in a row} other{{n} days in a row}}'**
  String khatmaStreak(String n, int count);

  /// Goal end date.
  ///
  /// In en, this message translates to:
  /// **'You finish on {date}'**
  String khatmaEndsOn(String date);

  /// Today's share.
  ///
  /// In en, this message translates to:
  /// **'Today: {target} pages · read {read}'**
  String khatmaToday(String target, String read);

  /// Amber on brown page.
  ///
  /// In en, this message translates to:
  /// **'Warm night'**
  String get readerPaperAmber;

  /// Enters full-screen reading.
  ///
  /// In en, this message translates to:
  /// **'Full screen'**
  String get readerFullscreen;

  /// Leaves full-screen reading.
  ///
  /// In en, this message translates to:
  /// **'Exit full screen'**
  String get readerExitFullscreen;

  /// Opens app search.
  ///
  /// In en, this message translates to:
  /// **'Search'**
  String get searchTitle;

  /// Search field.
  ///
  /// In en, this message translates to:
  /// **'Search the Quran, adhkar, hadith…'**
  String get searchHint;

  /// Search intro.
  ///
  /// In en, this message translates to:
  /// **'Search surahs and verses, adhkar, hadith topics and the app\'s sections, even without internet. Type 2:255 to open a verse.'**
  String get searchIntro;

  /// Suggestions header.
  ///
  /// In en, this message translates to:
  /// **'Try'**
  String get searchTry;

  /// No results.
  ///
  /// In en, this message translates to:
  /// **'Nothing matches that. Try another word.'**
  String get searchNoResults;

  /// Sections header.
  ///
  /// In en, this message translates to:
  /// **'In the app'**
  String get searchSections;

  /// Surahs header.
  ///
  /// In en, this message translates to:
  /// **'Surahs'**
  String get searchSurahs;

  /// Verses header.
  ///
  /// In en, this message translates to:
  /// **'Verses'**
  String get searchVerses;

  /// Hadith header.
  ///
  /// In en, this message translates to:
  /// **'Hadith topics'**
  String get searchHadithTopics;

  /// Count.
  ///
  /// In en, this message translates to:
  /// **'{count} verses'**
  String searchVerseCount(String count);

  /// Count.
  ///
  /// In en, this message translates to:
  /// **'Show all {count}'**
  String searchShowAll(String count);

  /// Time until the next prayer when it is less than an hour away.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, one{1 minute} other{{number} minutes}}'**
  String homePrayerMinutes(int count, String number);

  /// Compact next-prayer countdown displayed when one hour or more remains.
  ///
  /// In en, this message translates to:
  /// **'{hours} h {minutes} min'**
  String homePrayerHours(String hours, String minutes);

  /// Memorization.
  ///
  /// In en, this message translates to:
  /// **'Memorize'**
  String get memorizeTitle;

  /// Memorize intro.
  ///
  /// In en, this message translates to:
  /// **'Choose a surah and a range, repeat each verse, then hide the text and recite it from memory.'**
  String get memorizeIntro;

  /// Surah search.
  ///
  /// In en, this message translates to:
  /// **'Find a surah'**
  String get memorizeFindSurah;

  /// Range start.
  ///
  /// In en, this message translates to:
  /// **'From verse'**
  String get memorizeFrom;

  /// Range end.
  ///
  /// In en, this message translates to:
  /// **'to'**
  String get memorizeTo;

  /// Full text.
  ///
  /// In en, this message translates to:
  /// **'Show'**
  String get memorizeShow;

  /// Prompt only.
  ///
  /// In en, this message translates to:
  /// **'First word'**
  String get memorizeFirstWord;

  /// Hidden text.
  ///
  /// In en, this message translates to:
  /// **'Hide'**
  String get memorizeHide;

  /// Repeat target.
  ///
  /// In en, this message translates to:
  /// **'Repeat each verse'**
  String get memorizeRepeatEach;

  /// Reveal hint.
  ///
  /// In en, this message translates to:
  /// **'Recite it, then tap to check'**
  String get memorizeTapToReveal;

  /// Mark memorized.
  ///
  /// In en, this message translates to:
  /// **'Memorized'**
  String get memorizeDone;

  /// Bulk mark.
  ///
  /// In en, this message translates to:
  /// **'Mark the range memorized'**
  String get memorizeMarkRange;

  /// Bulk clear.
  ///
  /// In en, this message translates to:
  /// **'Clear the range'**
  String get memorizeClearRange;

  /// Progress.
  ///
  /// In en, this message translates to:
  /// **'{done} of {total} verses memorized'**
  String memorizeOverall(String done, String total);

  /// Progress.
  ///
  /// In en, this message translates to:
  /// **'Repeated {count} of {target}'**
  String memorizeRepeated(String count, String target);

  /// Statistics screen.
  ///
  /// In en, this message translates to:
  /// **'My statistics'**
  String get statsTitle;

  /// Privacy note.
  ///
  /// In en, this message translates to:
  /// **'Worked out on your phone from your own progress.'**
  String get statsPrivate;

  /// Section.
  ///
  /// In en, this message translates to:
  /// **'Quran reading'**
  String get statsReading;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'pages today'**
  String get statsToday;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'pages this week'**
  String get statsWeek;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'pages in 30 days'**
  String get statsMonth;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'days in a row'**
  String get statsStreak;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'best streak'**
  String get statsBestStreak;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'of the khatma'**
  String get statsKhatma;

  /// Heat strip.
  ///
  /// In en, this message translates to:
  /// **'Last 30 days'**
  String get statsLast30;

  /// Section.
  ///
  /// In en, this message translates to:
  /// **'Memorization'**
  String get statsMemorize;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'verses memorized'**
  String get statsVerses;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'surahs started'**
  String get statsSurahsStarted;

  /// Section.
  ///
  /// In en, this message translates to:
  /// **'Remembrance'**
  String get statsRemembrance;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'days with adhkar (30)'**
  String get statsAdhkarDays;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'tasbih today'**
  String get statsTasbihToday;

  /// Tile.
  ///
  /// In en, this message translates to:
  /// **'tasbih in all'**
  String get statsTasbihTotal;

  /// Zakat screen.
  ///
  /// In en, this message translates to:
  /// **'Zakat calculator'**
  String get zakatTitle;

  /// Library tile.
  ///
  /// In en, this message translates to:
  /// **'An estimate for money, gold and trade'**
  String get zakatSubtitle;

  /// Missing price.
  ///
  /// In en, this message translates to:
  /// **'Enter the price of a gram to work out the nisab'**
  String get zakatNeedPrice;

  /// Result label.
  ///
  /// In en, this message translates to:
  /// **'Zakat due (2.5%)'**
  String get zakatDue;

  /// Result label.
  ///
  /// In en, this message translates to:
  /// **'Below the nisab: no zakat due'**
  String get zakatBelowNisab;

  /// Group.
  ///
  /// In en, this message translates to:
  /// **'Today\'s prices and nisab'**
  String get zakatPrices;

  /// Basis.
  ///
  /// In en, this message translates to:
  /// **'Gold nisab (85 g)'**
  String get zakatBasisGold;

  /// Basis.
  ///
  /// In en, this message translates to:
  /// **'Silver nisab (595 g)'**
  String get zakatBasisSilver;

  /// Field.
  ///
  /// In en, this message translates to:
  /// **'Price of 1 g of 24k gold'**
  String get zakatGoldPrice;

  /// Field.
  ///
  /// In en, this message translates to:
  /// **'Price of 1 g of silver'**
  String get zakatSilverPrice;

  /// Group.
  ///
  /// In en, this message translates to:
  /// **'What you own'**
  String get zakatAssets;

  /// Field.
  ///
  /// In en, this message translates to:
  /// **'Cash and bank balances'**
  String get zakatCash;

  /// Hint.
  ///
  /// In en, this message translates to:
  /// **'Held for a full lunar year'**
  String get zakatCashHint;

  /// Field.
  ///
  /// In en, this message translates to:
  /// **'Silver (grams)'**
  String get zakatSilver;

  /// Field.
  ///
  /// In en, this message translates to:
  /// **'Trade goods'**
  String get zakatTrade;

  /// Hint.
  ///
  /// In en, this message translates to:
  /// **'At today\'s selling value'**
  String get zakatTradeHint;

  /// Field.
  ///
  /// In en, this message translates to:
  /// **'Money owed to you, expected back'**
  String get zakatOwed;

  /// Group.
  ///
  /// In en, this message translates to:
  /// **'What you owe'**
  String get zakatLiabilities;

  /// Field.
  ///
  /// In en, this message translates to:
  /// **'Debts due now'**
  String get zakatDebts;

  /// Hint.
  ///
  /// In en, this message translates to:
  /// **'Deducted from your wealth'**
  String get zakatDebtsHint;

  /// Disclaimer.
  ///
  /// In en, this message translates to:
  /// **'A simplified estimate, not a fatwa. Scholars differ on details such as worn jewellery and the nisab; ask a scholar you trust about your case. Nothing you type is saved.'**
  String get zakatDisclaimer;

  /// Zakat.
  ///
  /// In en, this message translates to:
  /// **'Zakatable wealth: {amount}'**
  String zakatWealth(String amount);

  /// Zakat.
  ///
  /// In en, this message translates to:
  /// **'Nisab: {amount}'**
  String zakatNisab(String amount);

  /// Zakat.
  ///
  /// In en, this message translates to:
  /// **'Gold {karat}k (grams)'**
  String zakatGold(String karat);

  /// Countdown label.
  ///
  /// In en, this message translates to:
  /// **'Time left'**
  String get prayerRemaining;

  /// Relative prayer time.
  ///
  /// In en, this message translates to:
  /// **'in {time}'**
  String prayerIn(String time);

  /// Relative prayer time.
  ///
  /// In en, this message translates to:
  /// **'{time} ago'**
  String prayerSince(String time);

  /// Offline banner.
  ///
  /// In en, this message translates to:
  /// **'You\'re offline. Saved content still works.'**
  String get offlineBanner;

  /// Settings row.
  ///
  /// In en, this message translates to:
  /// **'Error report'**
  String get errorReportTitle;

  /// No errors.
  ///
  /// In en, this message translates to:
  /// **'No errors recorded'**
  String get errorReportNone;

  /// Privacy note.
  ///
  /// In en, this message translates to:
  /// **'Kept on this phone only. Share it with the developer if you want; nothing is sent by itself.'**
  String get errorReportPrivacy;

  /// Share.
  ///
  /// In en, this message translates to:
  /// **'Share the report'**
  String get errorReportShare;

  /// Clear.
  ///
  /// In en, this message translates to:
  /// **'Clear'**
  String get errorReportClear;

  /// Error count.
  ///
  /// In en, this message translates to:
  /// **'{count} recorded on this phone'**
  String errorReportCount(String count);

  /// Downloads tab.
  ///
  /// In en, this message translates to:
  /// **'Stories'**
  String get downloadsStoriesTab;

  /// Downloads tab.
  ///
  /// In en, this message translates to:
  /// **'Library'**
  String get downloadsLibraryTab;

  /// Welcome heading on the first-run account screen.
  ///
  /// In en, this message translates to:
  /// **'Welcome to Madar Al-Huda'**
  String get firstRunAccountTitle;

  /// Short app introduction on the first-run account screen.
  ///
  /// In en, this message translates to:
  /// **'Sign in to keep your prayer, Academy and khatma progress and take it to any device. You can start as a guest and sign in later.'**
  String get firstRunAccountBody;

  /// First run: proceed without signing in.
  ///
  /// In en, this message translates to:
  /// **'Continue as a guest'**
  String get firstRunContinueAsGuest;

  /// First run: shown while opening the Google sign-in browser.
  ///
  /// In en, this message translates to:
  /// **'Opening Google sign-in…'**
  String get firstRunGoogleOpening;

  /// First run: language and theme.
  ///
  /// In en, this message translates to:
  /// **'Choose your language and look'**
  String get firstRunLookTitle;

  /// First run: next.
  ///
  /// In en, this message translates to:
  /// **'Next'**
  String get firstRunNext;

  /// First run: notifications title.
  ///
  /// In en, this message translates to:
  /// **'Notifications'**
  String get firstRunNotificationsTitle;

  /// First run: why notifications.
  ///
  /// In en, this message translates to:
  /// **'Choose reminders for prayer times, adhkar, and more. They’re scheduled on your phone, and you can change them any time in Settings.'**
  String get firstRunNotificationsBody;

  /// First run: save selected reminders, request notification permission if needed, and finish.
  ///
  /// In en, this message translates to:
  /// **'Enable reminders and start'**
  String get firstRunNotificationsAllow;

  /// First run: why location.
  ///
  /// In en, this message translates to:
  /// **'Your location gives exact prayer times and the qibla wherever you are. It stays on your phone. You can also pick a city later.'**
  String get firstRunLocationBody;

  /// First run: select all reminders.
  ///
  /// In en, this message translates to:
  /// **'Select all'**
  String get firstRunSelectAll;

  /// First run: clear all reminders.
  ///
  /// In en, this message translates to:
  /// **'Clear all'**
  String get firstRunClearAll;

  /// First run: finish.
  ///
  /// In en, this message translates to:
  /// **'Start'**
  String get firstRunStart;

  /// Feedback screen title.
  ///
  /// In en, this message translates to:
  /// **'Report a problem or suggest'**
  String get feedbackTitle;

  /// Settings row.
  ///
  /// In en, this message translates to:
  /// **'Tell us what is wrong or what you would like'**
  String get feedbackSettingsSubtitle;

  /// Intro.
  ///
  /// In en, this message translates to:
  /// **'Your message goes straight to the app\'s team. Thank you for helping improve Madar Al-Huda.'**
  String get feedbackIntro;

  /// Kind.
  ///
  /// In en, this message translates to:
  /// **'Problem'**
  String get feedbackProblem;

  /// Kind.
  ///
  /// In en, this message translates to:
  /// **'Suggestion'**
  String get feedbackSuggestion;

  /// Message label.
  ///
  /// In en, this message translates to:
  /// **'What happened, and where in the app?'**
  String get feedbackProblemHint;

  /// Message label.
  ///
  /// In en, this message translates to:
  /// **'What would you like to see?'**
  String get feedbackSuggestionHint;

  /// Contact label.
  ///
  /// In en, this message translates to:
  /// **'Email or phone for a reply (optional)'**
  String get feedbackContact;

  /// Privacy note.
  ///
  /// In en, this message translates to:
  /// **'Only what you write and the app\'s build number are sent.'**
  String get feedbackPrivacy;

  /// Send.
  ///
  /// In en, this message translates to:
  /// **'Send'**
  String get feedbackSend;

  /// Sent.
  ///
  /// In en, this message translates to:
  /// **'Thank you, your message arrived.'**
  String get feedbackThanks;

  /// Close.
  ///
  /// In en, this message translates to:
  /// **'Done'**
  String get feedbackDone;

  /// Too short.
  ///
  /// In en, this message translates to:
  /// **'Write a little more first.'**
  String get feedbackTooShort;

  /// Rate limited.
  ///
  /// In en, this message translates to:
  /// **'You\'ve sent several messages recently. Try again in an hour.'**
  String get feedbackTooMany;

  /// Failed.
  ///
  /// In en, this message translates to:
  /// **'Couldn\'t send. Check the connection and try again.'**
  String get feedbackFailed;

  /// Names screen title.
  ///
  /// In en, this message translates to:
  /// **'The Beautiful Names of Allah'**
  String get namesTitle;

  /// Library tile subtitle.
  ///
  /// In en, this message translates to:
  /// **'The names, their meanings and evidence'**
  String get namesSubtitle;

  /// Search hint.
  ///
  /// In en, this message translates to:
  /// **'Search a name or a meaning'**
  String get namesSearch;

  /// Empty state.
  ///
  /// In en, this message translates to:
  /// **'The names and their explanation will be added soon.'**
  String get namesComingSoon;

  /// Verse reference.
  ///
  /// In en, this message translates to:
  /// **'Al-A\'raf 7:180'**
  String get namesVerseReference;

  /// Detail heading.
  ///
  /// In en, this message translates to:
  /// **'Meaning'**
  String get namesMeaning;

  /// Detail heading.
  ///
  /// In en, this message translates to:
  /// **'Evidence'**
  String get namesEvidence;

  /// Source link.
  ///
  /// In en, this message translates to:
  /// **'Source'**
  String get namesSource;

  /// Detail heading.
  ///
  /// In en, this message translates to:
  /// **'Explanation'**
  String get namesDescription;

  /// Detail heading.
  ///
  /// In en, this message translates to:
  /// **'Living by this name'**
  String get namesImpact;

  /// Detail heading.
  ///
  /// In en, this message translates to:
  /// **'Supplication'**
  String get namesDua;

  /// Which name of how many, on its page.
  ///
  /// In en, this message translates to:
  /// **'Name {number} of {total}'**
  String namesPosition(String number, String total);

  /// After copying the supplication.
  ///
  /// In en, this message translates to:
  /// **'Copied'**
  String get namesCopied;

  /// Resume button.
  ///
  /// In en, this message translates to:
  /// **'Continue {surah} from verse {ayah}'**
  String recitationResumeVerse(String surah, String ayah);

  /// Resume button.
  ///
  /// In en, this message translates to:
  /// **'Continue {surah} from {time}'**
  String recitationResumeTime(String surah, String time);

  /// Label for the iqama of a prayer.
  ///
  /// In en, this message translates to:
  /// **'{prayer} iqama'**
  String iqamaOf(String prayer);

  /// Countdown to the iqama.
  ///
  /// In en, this message translates to:
  /// **'Iqama in {time}'**
  String iqamaIn(String time);

  /// Iqama time in the timetable.
  ///
  /// In en, this message translates to:
  /// **'Iqama {time}'**
  String iqamaAt(String time);

  /// Prayer settings heading.
  ///
  /// In en, this message translates to:
  /// **'Time between adhan and iqama'**
  String get iqamaSettingsTitle;

  /// Prayer settings hint.
  ///
  /// In en, this message translates to:
  /// **'Defaults follow your country; change any prayer. Friday prayer has no iqama countdown.'**
  String get iqamaSettingsHint;

  /// Iqama gap in minutes.
  ///
  /// In en, this message translates to:
  /// **'{minutes} min'**
  String iqamaMinutes(String minutes);

  /// Iqama gap of zero.
  ///
  /// In en, this message translates to:
  /// **'No iqama'**
  String get iqamaNone;

  /// Reset iqama gaps.
  ///
  /// In en, this message translates to:
  /// **'Restore defaults'**
  String get iqamaReset;

  /// Reminder toggle.
  ///
  /// In en, this message translates to:
  /// **'Before the iqama'**
  String get remindersBeforeIqama;

  /// Reminder toggle subtitle.
  ///
  /// In en, this message translates to:
  /// **'2 minutes before'**
  String get remindersBeforeIqamaSubtitle;

  /// Notification title before the iqama.
  ///
  /// In en, this message translates to:
  /// **'{prayer} iqama in 2 minutes'**
  String reminderIqamaTitle(String prayer);

  /// Notification body before the iqama.
  ///
  /// In en, this message translates to:
  /// **'Get ready for the prayer'**
  String get reminderIqamaBody;

  /// Episode format: written text.
  ///
  /// In en, this message translates to:
  /// **'Read'**
  String get learningFormatRead;

  /// Opens the first episode text.
  ///
  /// In en, this message translates to:
  /// **'Start reading'**
  String get learningReadSeries;

  /// Heading for the installed hadith books.
  ///
  /// In en, this message translates to:
  /// **'Books'**
  String get hadithBooksTitle;

  /// Reopens the last hadith read.
  ///
  /// In en, this message translates to:
  /// **'Continue reading'**
  String get hadithContinueReading;

  /// Heading for the Quran verses a chapter's introduction refers to.
  ///
  /// In en, this message translates to:
  /// **'Verses mentioned'**
  String get hadithChapterVerses;

  /// A verse range, e.g. Al-Baqarah 255 or 255-257. The count is the number of verses.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{{surah} {range}} other{{surah} {range}}}'**
  String hadithVerseRef(int count, String surah, String range);

  /// Heading for a book's chapters.
  ///
  /// In en, this message translates to:
  /// **'Chapters'**
  String get hadithChaptersTitle;

  /// Lists every hadith of a book.
  ///
  /// In en, this message translates to:
  /// **'All hadiths'**
  String get hadithAllHadiths;

  /// Number of chapters in a book.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 chapter} other{{countText} chapters}}'**
  String hadithChapterCount(String countText, int count);

  /// How much of a book was read.
  ///
  /// In en, this message translates to:
  /// **'{read} of {total} read'**
  String hadithReadProgress(String read, String total);

  /// Search field inside a book.
  ///
  /// In en, this message translates to:
  /// **'Search in this book'**
  String get hadithBookSearchHint;

  /// Shown when a book was removed.
  ///
  /// In en, this message translates to:
  /// **'This book is not installed on this device.'**
  String get hadithBookNotInstalled;

  /// Screen that installs hadith books.
  ///
  /// In en, this message translates to:
  /// **'Hadith downloads'**
  String get hadithDownloadsTitle;

  /// Explains offline books.
  ///
  /// In en, this message translates to:
  /// **'Installed books open without an internet connection. Your favorites and progress stay when you update or remove a book.'**
  String get hadithDownloadsIntro;

  /// Shown when the server lists no books.
  ///
  /// In en, this message translates to:
  /// **'No books are available to download yet.'**
  String get hadithDownloadsEmpty;

  /// Shown when the list cannot be fetched.
  ///
  /// In en, this message translates to:
  /// **'The list of books could not be loaded. Check your connection.'**
  String get hadithDownloadsOffline;

  /// Installs a book.
  ///
  /// In en, this message translates to:
  /// **'Download'**
  String get hadithDownload;

  /// Updates an installed book.
  ///
  /// In en, this message translates to:
  /// **'Update'**
  String get hadithUpdate;

  /// Removes an installed book.
  ///
  /// In en, this message translates to:
  /// **'Remove'**
  String get hadithRemoveBook;

  /// Confirmation title.
  ///
  /// In en, this message translates to:
  /// **'Remove “{title}”?'**
  String hadithRemoveBookTitle(String title);

  /// Confirmation text.
  ///
  /// In en, this message translates to:
  /// **'The book is removed from this device. Your favorites and progress are kept.'**
  String get hadithRemoveBookBody;

  /// Size shown before downloading.
  ///
  /// In en, this message translates to:
  /// **'Download size: {size}'**
  String hadithPackageSize(String size);

  /// Version of an installed book.
  ///
  /// In en, this message translates to:
  /// **'Installed · version {version}'**
  String hadithInstalledVersion(String version);

  /// An update exists.
  ///
  /// In en, this message translates to:
  /// **'New version {version} available'**
  String hadithNewVersion(String version);

  /// Download error.
  ///
  /// In en, this message translates to:
  /// **'The download failed. Check your connection and try again.'**
  String get hadithDownloadFailed;

  /// Progress of a download.
  ///
  /// In en, this message translates to:
  /// **'Downloading… {percent}'**
  String hadithDownloading(String percent);

  /// Version of a content source.
  ///
  /// In en, this message translates to:
  /// **'version {version}'**
  String hadithSourceVersion(String version);

  /// Title of the text search.
  ///
  /// In en, this message translates to:
  /// **'Search hadiths'**
  String get hadithSearchTitle;

  /// Hint of the text search field.
  ///
  /// In en, this message translates to:
  /// **'Text, narrator, number, explanation…'**
  String get hadithSearchTextsHint;

  /// Opens the text search.
  ///
  /// In en, this message translates to:
  /// **'Search hadith texts for “{query}”'**
  String hadithSearchInTexts(String query);

  /// No search results.
  ///
  /// In en, this message translates to:
  /// **'No matching hadiths in the installed books.'**
  String get hadithSearchNoResults;

  /// No book installed.
  ///
  /// In en, this message translates to:
  /// **'Install a book to search hadith texts.'**
  String get hadithSearchNoBooks;

  /// Loads more results.
  ///
  /// In en, this message translates to:
  /// **'Show more'**
  String get hadithSearchMore;

  /// Filter label.
  ///
  /// In en, this message translates to:
  /// **'Book'**
  String get hadithFilterBook;

  /// Filter value.
  ///
  /// In en, this message translates to:
  /// **'All books'**
  String get hadithFilterAllBooks;

  /// Filter label.
  ///
  /// In en, this message translates to:
  /// **'Grade'**
  String get hadithFilterGrade;

  /// Filter value.
  ///
  /// In en, this message translates to:
  /// **'Authentic'**
  String get hadithFilterAuthentic;

  /// Filter value.
  ///
  /// In en, this message translates to:
  /// **'Good'**
  String get hadithFilterGood;

  /// Filter value.
  ///
  /// In en, this message translates to:
  /// **'Weak'**
  String get hadithFilterWeak;

  /// Filter value.
  ///
  /// In en, this message translates to:
  /// **'Favorites only'**
  String get hadithFilterFavorites;

  /// Number of search results.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 result} other{{countText} results}}'**
  String hadithResultCount(String countText, int count);

  /// Number of a hadith in its book.
  ///
  /// In en, this message translates to:
  /// **'Hadith {number}'**
  String hadithRecordNumber(String number);

  /// Names the narrator.
  ///
  /// In en, this message translates to:
  /// **'Narrator: {name}'**
  String hadithNarrator(String name);

  /// Heading for the grading.
  ///
  /// In en, this message translates to:
  /// **'Grading'**
  String get hadithGradesTitle;

  /// Who graded a hadith.
  ///
  /// In en, this message translates to:
  /// **'Graded by {scholar}'**
  String hadithGradedBy(String scholar);

  /// Shown when gradings differ.
  ///
  /// In en, this message translates to:
  /// **'Scholars differ on the grade of this hadith.'**
  String get hadithGradesDiffer;

  /// Heading for the references.
  ///
  /// In en, this message translates to:
  /// **'References'**
  String get hadithReferencesTitle;

  /// Other books containing the hadith.
  ///
  /// In en, this message translates to:
  /// **'Also in'**
  String get hadithAlsoIn;

  /// Hadiths sharing topics.
  ///
  /// In en, this message translates to:
  /// **'Related hadiths'**
  String get hadithRelatedTitle;

  /// Adds a bookmark.
  ///
  /// In en, this message translates to:
  /// **'Bookmark'**
  String get hadithBookmark;

  /// Removes the bookmark.
  ///
  /// In en, this message translates to:
  /// **'Remove bookmark'**
  String get hadithRemoveBookmark;

  /// Marks a hadith read.
  ///
  /// In en, this message translates to:
  /// **'Mark as read'**
  String get hadithMarkRead;

  /// A hadith marked read.
  ///
  /// In en, this message translates to:
  /// **'Read'**
  String get hadithMarkedRead;

  /// Marks a hadith memorized.
  ///
  /// In en, this message translates to:
  /// **'Mark as memorized'**
  String get hadithMarkMemorized;

  /// A hadith marked memorized.
  ///
  /// In en, this message translates to:
  /// **'Memorized'**
  String get hadithMemorized;

  /// Changes the reading text size.
  ///
  /// In en, this message translates to:
  /// **'Text size'**
  String get hadithTextSize;

  /// Opens the feedback form about a hadith.
  ///
  /// In en, this message translates to:
  /// **'Report an error'**
  String get hadithReportError;

  /// Starts the feedback message.
  ///
  /// In en, this message translates to:
  /// **'About hadith {id}: '**
  String hadithReportPrefill(String id);

  /// A record is missing.
  ///
  /// In en, this message translates to:
  /// **'This hadith is not available on this device.'**
  String get hadithRecordUnavailable;

  /// A note written by the Madar team, apart from the publisher's text.
  ///
  /// In en, this message translates to:
  /// **'Editor\'s note'**
  String get hadithEditorNote;

  /// Title of the daily hadith.
  ///
  /// In en, this message translates to:
  /// **'Hadith of the day'**
  String get hadithOfTheDay;

  /// Topics of the hadith of the day.
  ///
  /// In en, this message translates to:
  /// **'About {subject}'**
  String hadithDayAbout(String subject);

  /// Screen for memorizing and reviewing hadiths.
  ///
  /// In en, this message translates to:
  /// **'Learning and review'**
  String get hadithLearningTitle;

  /// How many reviews are due.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 hadith to review today} other{{countText} hadiths to review today}}'**
  String hadithDueToday(String countText, int count);

  /// Starts the recall test.
  ///
  /// In en, this message translates to:
  /// **'Start review'**
  String get hadithReviewStart;

  /// List of hadiths planned for memorizing.
  ///
  /// In en, this message translates to:
  /// **'I want to memorize'**
  String get hadithSectionToMemorize;

  /// List of hadiths being memorized.
  ///
  /// In en, this message translates to:
  /// **'Memorizing now'**
  String get hadithSectionLearning;

  /// List of memorized hadiths.
  ///
  /// In en, this message translates to:
  /// **'Memorized'**
  String get hadithSectionMemorized;

  /// List of hadiths read.
  ///
  /// In en, this message translates to:
  /// **'Recently read'**
  String get hadithSectionRead;

  /// Empty learning screen.
  ///
  /// In en, this message translates to:
  /// **'Nothing here yet. Choose a hadith to memorize from its page.'**
  String get hadithLearningEmpty;

  /// Menu to set a hadith's memorization state.
  ///
  /// In en, this message translates to:
  /// **'Memorization'**
  String get hadithMemorizeMenu;

  /// Memorization state.
  ///
  /// In en, this message translates to:
  /// **'Not memorizing'**
  String get hadithMemoNone;

  /// Memorization state.
  ///
  /// In en, this message translates to:
  /// **'I want to memorize it'**
  String get hadithMemoPlanned;

  /// Memorization state.
  ///
  /// In en, this message translates to:
  /// **'I\'m memorizing it'**
  String get hadithMemoLearning;

  /// Memorization state.
  ///
  /// In en, this message translates to:
  /// **'I have memorized it'**
  String get hadithMemoMemorized;

  /// When a hadith is next reviewed.
  ///
  /// In en, this message translates to:
  /// **'Next review: {date}'**
  String hadithNextReview(String date);

  /// Title of the recall test.
  ///
  /// In en, this message translates to:
  /// **'Recall'**
  String get hadithRecallTitle;

  /// Recall test instruction.
  ///
  /// In en, this message translates to:
  /// **'Say the hadith from memory, then check yourself.'**
  String get hadithRecallPrompt;

  /// First words as a hint.
  ///
  /// In en, this message translates to:
  /// **'It begins: {words}'**
  String hadithRecallHint(String words);

  /// Reveals the hidden text.
  ///
  /// In en, this message translates to:
  /// **'Show the hadith'**
  String get hadithRecallShow;

  /// Self-assessment.
  ///
  /// In en, this message translates to:
  /// **'I remembered it'**
  String get hadithRecallRemembered;

  /// Self-assessment.
  ///
  /// In en, this message translates to:
  /// **'I need to review it'**
  String get hadithRecallForgot;

  /// All reviews done.
  ///
  /// In en, this message translates to:
  /// **'No more reviews today.'**
  String get hadithRecallDone;

  /// No reviews due.
  ///
  /// In en, this message translates to:
  /// **'Nothing is due for review.'**
  String get hadithRecallNone;

  /// A link points to a hadith that is not installed.
  ///
  /// In en, this message translates to:
  /// **'This hadith is not available on this device.'**
  String get hadithNotAvailable;

  /// Saving a review result failed; the same hadith stays on screen.
  ///
  /// In en, this message translates to:
  /// **'Your answer could not be saved. Please try again.'**
  String get hadithRecallSaveFailed;

  /// Reading an installed hadith failed during recall.
  ///
  /// In en, this message translates to:
  /// **'This hadith could not be opened.'**
  String get hadithRecallLoadFailed;

  /// Retry loading a hadith in recall.
  ///
  /// In en, this message translates to:
  /// **'Try again'**
  String get hadithRecallRetry;

  /// Opens the full hadith from another section.
  ///
  /// In en, this message translates to:
  /// **'Open the hadith'**
  String get hadithOpenFull;

  /// Fiqh issues that cite this hadith.
  ///
  /// In en, this message translates to:
  /// **'Cited in comparative fiqh'**
  String get hadithCitedInFiqh;

  /// Reminder setting title.
  ///
  /// In en, this message translates to:
  /// **'Hadith of the day'**
  String get remindersHadithOfDay;

  /// Reminder setting subtitle.
  ///
  /// In en, this message translates to:
  /// **'A hadith from your installed books at {time}'**
  String remindersHadithOfDaySubtitle(String time);

  /// Tab: the hadith books.
  ///
  /// In en, this message translates to:
  /// **'Hadith Books'**
  String get hadithTabBooks;

  /// Tab: the hadith topics.
  ///
  /// In en, this message translates to:
  /// **'Topics'**
  String get hadithTabTopics;

  /// A book that is installed on this device.
  ///
  /// In en, this message translates to:
  /// **'Available offline'**
  String get hadithBookOffline;

  /// A published book that is not installed.
  ///
  /// In en, this message translates to:
  /// **'Read online'**
  String get hadithBookOnlineOnly;

  /// A newer version of an installed book exists.
  ///
  /// In en, this message translates to:
  /// **'Update available'**
  String get hadithBookUpdateAvailable;

  /// Shown when the server cannot be reached.
  ///
  /// In en, this message translates to:
  /// **'You\'re offline. Only downloaded books are shown.'**
  String get hadithBooksOfflineNote;

  /// The library has no published book.
  ///
  /// In en, this message translates to:
  /// **'No published books yet.'**
  String get hadithBooksEmpty;

  /// Banner on a book that is not installed.
  ///
  /// In en, this message translates to:
  /// **'You are reading this book online. Download it to read without a connection.'**
  String get hadithReadingOnlineNote;

  /// A published book without a built package.
  ///
  /// In en, this message translates to:
  /// **'No download is available for this book yet.'**
  String get hadithBookNoDownload;

  /// Where reading stopped.
  ///
  /// In en, this message translates to:
  /// **'Last read: hadith {number}'**
  String hadithLastRead(String number);

  /// Package error: empty.
  ///
  /// In en, this message translates to:
  /// **'This download contains no hadiths, so it was not installed.'**
  String get hadithErrorEmpty;

  /// Package error: checksum.
  ///
  /// In en, this message translates to:
  /// **'The downloaded file is damaged or incomplete. Try again.'**
  String get hadithErrorChecksum;

  /// Package error: incomplete.
  ///
  /// In en, this message translates to:
  /// **'The download was interrupted. It will resume when you try again.'**
  String get hadithErrorIncomplete;

  /// Package error: invalid.
  ///
  /// In en, this message translates to:
  /// **'This book file is not valid, so it was not installed. Your installed version was kept.'**
  String get hadithErrorInvalid;

  /// Package error: unsupported.
  ///
  /// In en, this message translates to:
  /// **'This book needs a newer version of the app.'**
  String get hadithErrorUnsupported;

  /// Package error: mismatch.
  ///
  /// In en, this message translates to:
  /// **'The file is not the book that was listed. It was not installed.'**
  String get hadithErrorMismatch;

  /// Package error: base version.
  ///
  /// In en, this message translates to:
  /// **'This update needs a different installed version. Download the full book.'**
  String get hadithErrorBase;

  /// Network error.
  ///
  /// In en, this message translates to:
  /// **'No connection. Check your internet and try again.'**
  String get hadithErrorNetwork;

  /// Heading for verified relationships.
  ///
  /// In en, this message translates to:
  /// **'Related content'**
  String get hadithRelatedContent;

  /// Relation type.
  ///
  /// In en, this message translates to:
  /// **'Same narration'**
  String get hadithRelationExactNarration;

  /// Relation type.
  ///
  /// In en, this message translates to:
  /// **'Excerpt'**
  String get hadithRelationExcerpt;

  /// Relation type.
  ///
  /// In en, this message translates to:
  /// **'Related narration'**
  String get hadithRelationRelatedNarration;

  /// Relation type.
  ///
  /// In en, this message translates to:
  /// **'Supporting evidence'**
  String get hadithRelationSupportingEvidence;

  /// Relation type.
  ///
  /// In en, this message translates to:
  /// **'Same theme'**
  String get hadithRelationThematic;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Quran verse'**
  String get hadithTargetQuranVerse;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Tafsir'**
  String get hadithTargetTafsir;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Comparative fiqh'**
  String get hadithTargetFiqhIssue;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Adhkar'**
  String get hadithTargetAdhkar;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Hisn al-Muslim'**
  String get hadithTargetHisn;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Merit of remembrance'**
  String get hadithTargetMerit;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Article'**
  String get hadithTargetArticle;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Lesson'**
  String get hadithTargetLesson;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Quiz'**
  String get hadithTargetQuiz;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Name of Allah'**
  String get hadithTargetNameOfAllah;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Seerah episode'**
  String get hadithTargetSeerahEpisode;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Companion story'**
  String get hadithTargetCompanionStory;

  /// Relation target.
  ///
  /// In en, this message translates to:
  /// **'Hadith'**
  String get hadithTargetHadith;

  /// Target not reachable offline.
  ///
  /// In en, this message translates to:
  /// **'Available when you are online or the book is installed.'**
  String get hadithRelationUnavailableOffline;

  /// Evidence line of a relationship.
  ///
  /// In en, this message translates to:
  /// **'Evidence: {text}'**
  String hadithRelationEvidence(String text);

  /// Shown when a related item cannot be opened.
  ///
  /// In en, this message translates to:
  /// **'This item is not available on this device right now.'**
  String get hadithRelationNotOnDevice;

  /// Notice when an installed book was withdrawn.
  ///
  /// In en, this message translates to:
  /// **'“{titles}” was withdrawn by the publisher and removed from this device. Your favorites and progress are kept.'**
  String hadithWithdrawnNotice(String titles);

  /// Dismiss the withdrawal notice.
  ///
  /// In en, this message translates to:
  /// **'Dismiss'**
  String get hadithWithdrawnDismiss;

  /// Added to the withdrawal notice when a replacement package is listed.
  ///
  /// In en, this message translates to:
  /// **'A corrected version is available to download.'**
  String get hadithWithdrawnReplaced;

  /// Hadith reader and search label for: Narrator only.
  ///
  /// In en, this message translates to:
  /// **'Narrator only'**
  String get hadithNarratorOnly;

  /// Hadith reader and search label for: Editorial narrator attributions.
  ///
  /// In en, this message translates to:
  /// **'Editorial narrator attributions'**
  String get hadithEditorialNarrators;

  /// Hadith reader and search label for: Editorial glossary.
  ///
  /// In en, this message translates to:
  /// **'Editorial glossary'**
  String get hadithEditorialGlossary;

  /// Hadith reader label for editorial annotations.
  ///
  /// In en, this message translates to:
  /// **'Editorial annotations'**
  String get hadithEditorialEnrichment;

  /// Hadith reader label for editorial explanation.
  ///
  /// In en, this message translates to:
  /// **'Editorial explanation'**
  String get hadithEditorialExplanation;

  /// Hadith reader label for editorial benefit.
  ///
  /// In en, this message translates to:
  /// **'Editorial benefit'**
  String get hadithEditorialBenefit;

  /// Hadith reader label for parallel narration.
  ///
  /// In en, this message translates to:
  /// **'Parallel narration'**
  String get hadithEditorialParallel;

  /// Hadith reader label for editorial takhrij.
  ///
  /// In en, this message translates to:
  /// **'Editorial takhrij'**
  String get hadithEditorialTakhrij;

  /// Hadith reader label for scholarly grading of the collection’s chain.
  ///
  /// In en, this message translates to:
  /// **'Scholarly grading of the collection’s chain'**
  String get hadithEditorialCollectionGrading;

  /// Hadith reader label for scholarly grading of the parallel narration.
  ///
  /// In en, this message translates to:
  /// **'Scholarly grading of the parallel narration'**
  String get hadithEditorialParallelGrading;

  /// Hadith reader label for narrators of the parallel report.
  ///
  /// In en, this message translates to:
  /// **'Narrators of the parallel report'**
  String get hadithEditorialParallelNarrators;

  /// Hadith reader label for translation clarification.
  ///
  /// In en, this message translates to:
  /// **'Translation clarification'**
  String get hadithEditorialTranslationClarification;

  /// Hadith reader and search label for: Editorial warnings.
  ///
  /// In en, this message translates to:
  /// **'Editorial warnings'**
  String get hadithEditorialWarnings;

  /// Hadith reader and search label for: Companion.
  ///
  /// In en, this message translates to:
  /// **'Companion'**
  String get hadithNarratorCompanion;

  /// Hadith reader and search label for: Subsequent transmitter.
  ///
  /// In en, this message translates to:
  /// **'Subsequent transmitter'**
  String get hadithNarratorTransmitter;

  /// Hadith reader and search label for: Narration variant.
  ///
  /// In en, this message translates to:
  /// **'Narration variant'**
  String get hadithNarrationVariant;

  /// Hadith reader and search label for: Disputed authenticity.
  ///
  /// In en, this message translates to:
  /// **'Disputed authenticity'**
  String get hadithWarningDisputedAuthenticity;

  /// Hadith reader and search label for: Attribution discrepancy.
  ///
  /// In en, this message translates to:
  /// **'Attribution discrepancy'**
  String get hadithWarningAttribution;

  /// Hadith reader and search label for: Translation discrepancy.
  ///
  /// In en, this message translates to:
  /// **'Translation discrepancy'**
  String get hadithWarningTranslation;

  /// Hadith reader and search label for: Classification as Hadith Qudsi is unverified.
  ///
  /// In en, this message translates to:
  /// **'Classification as Hadith Qudsi is unverified'**
  String get hadithWarningQudsi;

  /// Resume a lesson that was left unfinished.
  ///
  /// In en, this message translates to:
  /// **'Continue learning'**
  String get academyContinue;

  /// Academy level FND.
  ///
  /// In en, this message translates to:
  /// **'Foundation'**
  String get academyLevelFND;

  /// Academy level INT.
  ///
  /// In en, this message translates to:
  /// **'Intermediate'**
  String get academyLevelINT;

  /// Academy level ADV.
  ///
  /// In en, this message translates to:
  /// **'Advanced'**
  String get academyLevelADV;

  /// Progress line: lessons completed of lessons available.
  ///
  /// In en, this message translates to:
  /// **'{done} of {total, plural, =1{1 lesson} other{{total} lessons}}'**
  String academyLessonsProgress(int done, int total);

  /// Number of published lessons.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 lesson} other{{count} lessons}}'**
  String academyLessonCount(int count);

  /// Track AQD title.
  ///
  /// In en, this message translates to:
  /// **'Creed'**
  String get academyTrackAQD;

  /// Track PUR title.
  ///
  /// In en, this message translates to:
  /// **'Purification'**
  String get academyTrackPUR;

  /// Track SAL title.
  ///
  /// In en, this message translates to:
  /// **'Prayer'**
  String get academyTrackSAL;

  /// Track FST title.
  ///
  /// In en, this message translates to:
  /// **'Fasting'**
  String get academyTrackFST;

  /// Track ZAK title.
  ///
  /// In en, this message translates to:
  /// **'Zakat'**
  String get academyTrackZAK;

  /// Track HAJ title.
  ///
  /// In en, this message translates to:
  /// **'Hajj and Umrah'**
  String get academyTrackHAJ;

  /// Track ETH title.
  ///
  /// In en, this message translates to:
  /// **'Ethics and manners'**
  String get academyTrackETH;

  /// Track QUR title.
  ///
  /// In en, this message translates to:
  /// **'Quran sciences'**
  String get academyTrackQUR;

  /// Track HAD title.
  ///
  /// In en, this message translates to:
  /// **'Hadith sciences'**
  String get academyTrackHAD;

  /// Track USL title.
  ///
  /// In en, this message translates to:
  /// **'Principles of jurisprudence'**
  String get academyTrackUSL;

  /// Empty level or track.
  ///
  /// In en, this message translates to:
  /// **'No lessons are published in this part yet.'**
  String get academyNoLessonsYet;

  /// Button on a lesson.
  ///
  /// In en, this message translates to:
  /// **'Mark lesson as complete'**
  String get academyMarkComplete;

  /// Shown on a finished lesson.
  ///
  /// In en, this message translates to:
  /// **'Completed'**
  String get academyLessonCompleted;

  /// Lesson navigation.
  ///
  /// In en, this message translates to:
  /// **'Next lesson'**
  String get academyNextLesson;

  /// Lesson navigation.
  ///
  /// In en, this message translates to:
  /// **'Previous lesson'**
  String get academyPreviousLesson;

  /// Reading text size control.
  ///
  /// In en, this message translates to:
  /// **'Text size'**
  String get academyTextSize;

  /// Lesson not found in the published catalog.
  ///
  /// In en, this message translates to:
  /// **'This lesson is not available. It may have been withdrawn or not downloaded yet.'**
  String get academyLessonUnavailable;

  /// Catalog failed to load and nothing is saved.
  ///
  /// In en, this message translates to:
  /// **'The Academy could not be loaded. Check your connection and try again.'**
  String get academyCouldNotLoad;

  /// Button on a lesson.
  ///
  /// In en, this message translates to:
  /// **'Take the lesson quiz'**
  String get academyTakeQuiz;

  /// Quiz screen title.
  ///
  /// In en, this message translates to:
  /// **'Lesson quiz'**
  String get academyQuizTitle;

  /// Submit a quiz or exam.
  ///
  /// In en, this message translates to:
  /// **'Submit answers'**
  String get academySubmitAnswers;

  /// Result score.
  ///
  /// In en, this message translates to:
  /// **'Score: {score} of {total}'**
  String academyScoreLine(int score, int total);

  /// Pass mark line.
  ///
  /// In en, this message translates to:
  /// **'Pass mark: {mark}'**
  String academyPassMarkLine(int mark);

  /// Result: passed.
  ///
  /// In en, this message translates to:
  /// **'Passed'**
  String get academyPassed;

  /// Result: below the pass mark.
  ///
  /// In en, this message translates to:
  /// **'Not passed yet'**
  String get academyNotPassed;

  /// Answer was right.
  ///
  /// In en, this message translates to:
  /// **'Correct'**
  String get academyAnswerCorrect;

  /// Answer was wrong.
  ///
  /// In en, this message translates to:
  /// **'Not correct'**
  String get academyAnswerWrong;

  /// Question left blank.
  ///
  /// In en, this message translates to:
  /// **'Not answered'**
  String get academyUnanswered;

  /// Shown after grading.
  ///
  /// In en, this message translates to:
  /// **'Correct answer: {answer}'**
  String academyCorrectAnswerIs(String answer);

  /// Retake a quiz.
  ///
  /// In en, this message translates to:
  /// **'Try again'**
  String get academyTryAgain;

  /// Quiz excludes unsupported question types.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 question needs a format this version cannot show yet and was left out.} other{{count} questions need a format this version cannot show yet and were left out.}}'**
  String academyQuestionsSkipped(int count);

  /// Result breakdown heading.
  ///
  /// In en, this message translates to:
  /// **'By skill'**
  String get academyBySkill;

  /// Result breakdown heading.
  ///
  /// In en, this message translates to:
  /// **'By level'**
  String get academyByLevel;

  /// Result breakdown heading.
  ///
  /// In en, this message translates to:
  /// **'By track'**
  String get academyByTrack;

  /// Heading of the exam list.
  ///
  /// In en, this message translates to:
  /// **'Exams'**
  String get academyExamsHeading;

  /// Button to start an online exam.
  ///
  /// In en, this message translates to:
  /// **'Start exam'**
  String get academyStartExam;

  /// Exam start explanation.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 question} other{{count} questions}}. Pass mark {mark}. Taking the exam needs an internet connection; your result is kept with your progress.'**
  String academyExamIntro(int count, int mark);

  /// Exam could not be reached.
  ///
  /// In en, this message translates to:
  /// **'The exam needs an internet connection. Your answers are kept on this device; connect and try again.'**
  String get academyExamOffline;

  /// Exam server refused or answered badly.
  ///
  /// In en, this message translates to:
  /// **'The exam is not available right now.'**
  String get academyExamUnavailable;

  /// Exam attempt no longer valid.
  ///
  /// In en, this message translates to:
  /// **'The answers could not be accepted. Please check them and submit again.'**
  String get academyExamRejected;

  /// Home tile opening progress and certificates.
  ///
  /// In en, this message translates to:
  /// **'My progress'**
  String get academyViewProgress;

  /// Progress screen title.
  ///
  /// In en, this message translates to:
  /// **'My progress'**
  String get academyProgressTitle;

  /// Overall lesson progress.
  ///
  /// In en, this message translates to:
  /// **'{done} of {total} published lessons completed'**
  String academyLessonsCompletedLine(int done, int total);

  /// Count of passed lesson quizzes.
  ///
  /// In en, this message translates to:
  /// **'Quizzes passed: {count}'**
  String academyQuizzesPassedLine(int count);

  /// Count of passed exams.
  ///
  /// In en, this message translates to:
  /// **'Exams passed: {count}'**
  String academyExamsPassedLine(int count);

  /// Heading.
  ///
  /// In en, this message translates to:
  /// **'Achievements'**
  String get academyAchievementsHeading;

  /// Achievement.
  ///
  /// In en, this message translates to:
  /// **'First lesson completed'**
  String get academyAchievementfirstlesson;

  /// Achievement.
  ///
  /// In en, this message translates to:
  /// **'10 lessons completed'**
  String get academyAchievementtenlessons;

  /// Achievement.
  ///
  /// In en, this message translates to:
  /// **'50 lessons completed'**
  String get academyAchievementfiftylessons;

  /// Achievement.
  ///
  /// In en, this message translates to:
  /// **'First quiz passed'**
  String get academyAchievementfirstquizpassed;

  /// Achievement.
  ///
  /// In en, this message translates to:
  /// **'First track completed'**
  String get academyAchievementfirsttrackcomplete;

  /// Achievement.
  ///
  /// In en, this message translates to:
  /// **'First level completed'**
  String get academyAchievementfirstlevelcomplete;

  /// Achievement.
  ///
  /// In en, this message translates to:
  /// **'First exam passed'**
  String get academyAchievementfirstexampassed;

  /// Empty achievements.
  ///
  /// In en, this message translates to:
  /// **'Achievements appear as you study.'**
  String get academyNoAchievementsYet;

  /// Heading.
  ///
  /// In en, this message translates to:
  /// **'Certificates'**
  String get academyCertificatesHeading;

  /// Empty certificates.
  ///
  /// In en, this message translates to:
  /// **'Pass an exam to be able to issue a certificate.'**
  String get academyNoCertificatesYet;

  /// Certificate title.
  ///
  /// In en, this message translates to:
  /// **'Track: {name}'**
  String academyCertificateTrack(String name);

  /// Certificate title.
  ///
  /// In en, this message translates to:
  /// **'Level: {name}'**
  String academyCertificateLevel(String name);

  /// Certificate title.
  ///
  /// In en, this message translates to:
  /// **'The full curriculum'**
  String get academyCertificateAcademy;

  /// Button.
  ///
  /// In en, this message translates to:
  /// **'Issue certificate'**
  String get academyIssueCertificate;

  /// Text field label.
  ///
  /// In en, this message translates to:
  /// **'Name on the certificate (optional)'**
  String get academyCertificateNameLabel;

  /// Issued date.
  ///
  /// In en, this message translates to:
  /// **'Issued {date}'**
  String academyCertificateIssuedOn(String date);

  /// Shown with every certificate.
  ///
  /// In en, this message translates to:
  /// **'Issued on this device. It is a self-study record, not an ijazah, not accredited and not a fatwa, and it cannot be verified centrally.'**
  String get academyCertificateLocalNote;

  /// Dialog button.
  ///
  /// In en, this message translates to:
  /// **'Cancel'**
  String get academyCancel;

  /// Button on an issued certificate.
  ///
  /// In en, this message translates to:
  /// **'Share or save PDF'**
  String get academyShareCertificate;

  /// Opens an earned Academy certificate inside the app.
  ///
  /// In en, this message translates to:
  /// **'View certificate'**
  String get academyPreviewCertificate;

  /// Shown when saving an earned Academy certificate fails.
  ///
  /// In en, this message translates to:
  /// **'Could not issue the certificate. Try again.'**
  String get academyCertificateIssueFailed;

  /// Share sheet unavailable.
  ///
  /// In en, this message translates to:
  /// **'Could not share the certificate on this device.'**
  String get academyShareFailed;

  /// Badge on a lesson that was revised.
  ///
  /// In en, this message translates to:
  /// **'Updated since you read it'**
  String get academyLessonUpdated;

  /// Download center card title.
  ///
  /// In en, this message translates to:
  /// **'Academy offline copy'**
  String get academyOfflineTitle;

  /// Download center card text.
  ///
  /// In en, this message translates to:
  /// **'Opened lessons are saved. Download all lessons, activities and practice quizzes to study offline. Exams and recordings need a connection.'**
  String get academyOfflineBody;

  /// Size of the saved copy.
  ///
  /// In en, this message translates to:
  /// **'Saved copy: {size}'**
  String academyCacheSize(String size);

  /// Save every published lesson for offline reading.
  ///
  /// In en, this message translates to:
  /// **'Download all lessons'**
  String get academyRefreshNow;

  /// Remove the saved Academy copy.
  ///
  /// In en, this message translates to:
  /// **'Delete saved copy'**
  String get academyClearCopy;

  /// Confirm text.
  ///
  /// In en, this message translates to:
  /// **'Delete the saved copy of the Academy? Your progress stays. Without a connection the lessons will not open until you reconnect.'**
  String get academyClearConfirm;

  /// Confirmation after delete.
  ///
  /// In en, this message translates to:
  /// **'Saved copy deleted.'**
  String get academyCopyCleared;

  /// Lesson media section title.
  ///
  /// In en, this message translates to:
  /// **'Listen and watch'**
  String get academyMediaTitle;

  /// Audio file label.
  ///
  /// In en, this message translates to:
  /// **'Audio'**
  String get academyMediaAudio;

  /// Video file label.
  ///
  /// In en, this message translates to:
  /// **'Video'**
  String get academyMediaVideo;

  /// Play tooltip.
  ///
  /// In en, this message translates to:
  /// **'Play'**
  String get academyMediaPlay;

  /// Save for offline tooltip.
  ///
  /// In en, this message translates to:
  /// **'Save for offline'**
  String get academyMediaSave;

  /// Remove saved copy tooltip.
  ///
  /// In en, this message translates to:
  /// **'Remove saved copy'**
  String get academyMediaRemove;

  /// Playback error.
  ///
  /// In en, this message translates to:
  /// **'Could not play this file. Check your connection and try again.'**
  String get academyMediaFailed;

  /// Save error.
  ///
  /// In en, this message translates to:
  /// **'Could not save this file.'**
  String get academyMediaSaveFailed;

  /// Related link label.
  ///
  /// In en, this message translates to:
  /// **'Related'**
  String get academyLinksTitle;

  /// Related link label.
  ///
  /// In en, this message translates to:
  /// **'Qur\'an {ref}'**
  String academyLinkQuran(String ref);

  /// Related link label.
  ///
  /// In en, this message translates to:
  /// **'Hadith {ref}'**
  String academyLinkHadith(String ref);

  /// Related link label.
  ///
  /// In en, this message translates to:
  /// **'Fiqh issue {ref}'**
  String academyLinkFiqh(String ref);

  /// Related link label.
  ///
  /// In en, this message translates to:
  /// **'Remembrance {ref}'**
  String academyLinkAdhkar(String ref);

  /// Related link label.
  ///
  /// In en, this message translates to:
  /// **'Article {ref}'**
  String academyLinkArticle(String ref);

  /// Related link label.
  ///
  /// In en, this message translates to:
  /// **'Story {ref}'**
  String academyLinkStory(String ref);

  /// Heading above a lesson's practice activities.
  ///
  /// In en, this message translates to:
  /// **'Practice'**
  String get academyActivitiesHeading;

  /// Placeholder of an activity answer menu.
  ///
  /// In en, this message translates to:
  /// **'Choose…'**
  String get academyActivityPick;

  /// Button that checks an activity.
  ///
  /// In en, this message translates to:
  /// **'Check my answers'**
  String get academyActivityCheck;

  /// Progress of an academy level or subject: finished lessons and exams out of all of them
  ///
  /// In en, this message translates to:
  /// **'{done} of {total} done'**
  String academyStepsDone(int done, int total);

  /// Result of a checked activity.
  ///
  /// In en, this message translates to:
  /// **'{correct} of {total} correct'**
  String academyActivityResult(int correct, int total);

  /// Note under activities.
  ///
  /// In en, this message translates to:
  /// **'Practice only: it is not graded and never counts toward a certificate.'**
  String get academyActivityNotGraded;

  /// Reveals a study activity's answer.
  ///
  /// In en, this message translates to:
  /// **'Show the model answer'**
  String get academyActivityShowKey;

  /// Marks a study activity done.
  ///
  /// In en, this message translates to:
  /// **'Mark as done'**
  String get academyActivityMarkDone;

  /// Study activity is done.
  ///
  /// In en, this message translates to:
  /// **'Done'**
  String get academyActivityDone;

  /// Shown after a lesson video that has subtitles.
  ///
  /// In en, this message translates to:
  /// **'Subtitles'**
  String get academyMediaSubtitles;

  /// How to answer a matching or classification activity.
  ///
  /// In en, this message translates to:
  /// **'Drag each item onto its group, or choose its group from the menu under it.'**
  String get academyActivityDragHint;

  /// How to answer an ordering activity.
  ///
  /// In en, this message translates to:
  /// **'Drag the items into order, or move them with the arrow.'**
  String get academyActivityOrderHint;

  /// Moves an item one place up in an ordering activity.
  ///
  /// In en, this message translates to:
  /// **'Move up'**
  String get academyActivityMoveUp;

  /// Clears an activity's answers.
  ///
  /// In en, this message translates to:
  /// **'Try again'**
  String get academyActivityRetry;

  /// Label of the text box of a short answer or reflection.
  ///
  /// In en, this message translates to:
  /// **'Your answer'**
  String get academyActivityYourAnswer;

  /// Privacy note under a reflection's text box.
  ///
  /// In en, this message translates to:
  /// **'This stays on this screen only: it is not saved or sent anywhere.'**
  String get academyActivityReflectionPrivate;

  /// Note above an open or research activity without a model answer.
  ///
  /// In en, this message translates to:
  /// **'Open activity: there is no automatic grading. Write your answer, then mark it done.'**
  String get academyActivityOpenNote;

  /// Note above an open activity that has a model answer.
  ///
  /// In en, this message translates to:
  /// **'Open activity: there is no automatic grading. Write your answer, then compare it with the model answer.'**
  String get academyActivityOpenNoteModel;

  /// Note under an open activity's answer boxes.
  ///
  /// In en, this message translates to:
  /// **'What you write is saved on this device, and in your account if you keep your progress there.'**
  String get academyActivitySavedOnDevice;

  /// Hides an activity's model answer.
  ///
  /// In en, this message translates to:
  /// **'Hide the model answer'**
  String get academyActivityHideKey;

  /// Heading of a revealed model answer.
  ///
  /// In en, this message translates to:
  /// **'Model answer'**
  String get academyActivityModelHeading;

  /// How to answer a fill-in-the-blanks activity.
  ///
  /// In en, this message translates to:
  /// **'Write the missing word or phrase in each box.'**
  String get academyActivityFillHint;

  /// Screen reader label of a correct blank.
  ///
  /// In en, this message translates to:
  /// **'Right'**
  String get academyActivityRight;

  /// Screen reader label of an incorrect blank.
  ///
  /// In en, this message translates to:
  /// **'Not right yet'**
  String get academyActivityWrong;

  /// Label of an open activity's answer box.
  ///
  /// In en, this message translates to:
  /// **'Your answer to question {number}'**
  String academyActivityAnswerNumber(int number);

  /// Home tile title for flashcard review.
  ///
  /// In en, this message translates to:
  /// **'Daily review'**
  String get academyReviewTile;

  /// Review tile subtitle.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =0{Nothing due today} =1{1 card due today} other{{count} cards due today}}'**
  String academyReviewDue(int count);

  /// Review screen title.
  ///
  /// In en, this message translates to:
  /// **'Daily review'**
  String get academyReviewTitle;

  /// Flip a card.
  ///
  /// In en, this message translates to:
  /// **'Show the answer'**
  String get academyReviewShowAnswer;

  /// Card recalled.
  ///
  /// In en, this message translates to:
  /// **'I remembered'**
  String get academyReviewRemembered;

  /// Card missed.
  ///
  /// In en, this message translates to:
  /// **'I forgot'**
  String get academyReviewForgot;

  /// Position in the session.
  ///
  /// In en, this message translates to:
  /// **'Card {index} of {total}'**
  String academyReviewProgress(int index, int total);

  /// End of a session.
  ///
  /// In en, this message translates to:
  /// **'Review finished for today. Cards you missed come back soonest.'**
  String get academyReviewFinished;

  /// Nothing to review.
  ///
  /// In en, this message translates to:
  /// **'No cards are due today.'**
  String get academyReviewNothing;

  /// Web message.
  ///
  /// In en, this message translates to:
  /// **'Daily review keeps its schedule on this device, so it needs the app. It is not available in the browser.'**
  String get academyReviewNeedsApp;

  /// Server asked the app to slow down.
  ///
  /// In en, this message translates to:
  /// **'Too many exam requests from this connection. Please wait a few minutes and try again.'**
  String get academyExamTooMany;

  /// Track cleared through its lessons.
  ///
  /// In en, this message translates to:
  /// **'Completed'**
  String get academyTrackStatusDone;

  /// Track cleared by passing its exam.
  ///
  /// In en, this message translates to:
  /// **'Passed by exam'**
  String get academyTrackStatusByExam;

  /// The track the learner works on now.
  ///
  /// In en, this message translates to:
  /// **'You are here'**
  String get academyTrackStatusCurrent;

  /// An open track or lesson that is not the next step.
  ///
  /// In en, this message translates to:
  /// **'Open'**
  String get academyTrackStatusOpen;

  /// A track, lesson or level not open yet.
  ///
  /// In en, this message translates to:
  /// **'Locked'**
  String get academyTrackStatusLocked;

  /// Heading over the tracks of a level, in order.
  ///
  /// In en, this message translates to:
  /// **'{level} path'**
  String academyLevelPathHeading(String level);

  /// Note that tracks open in order.
  ///
  /// In en, this message translates to:
  /// **'In order'**
  String get academyInOrder;

  /// Tracks cleared in a level; numbers already formatted.
  ///
  /// In en, this message translates to:
  /// **'{done} of {total} tracks'**
  String academyTracksCleared(String done, String total);

  /// Position of a lesson in its track.
  ///
  /// In en, this message translates to:
  /// **'Lesson {index} of {total}'**
  String academyLessonOf(String index, String total);

  /// Short lesson label by position.
  ///
  /// In en, this message translates to:
  /// **'Lesson {index}'**
  String academyLessonNumber(String index);

  /// Button that opens the current lesson.
  ///
  /// In en, this message translates to:
  /// **'Continue the lesson'**
  String get academyContinueLesson;

  /// Link to the current track exam.
  ///
  /// In en, this message translates to:
  /// **'Know it already? Take the {track} exam to skip it'**
  String academySkipByExamLink(String track);

  /// Card that leads to the track exam.
  ///
  /// In en, this message translates to:
  /// **'Skip the track with the exam'**
  String get academySkipTrackTitle;

  /// What passing the track exam opens.
  ///
  /// In en, this message translates to:
  /// **'Pass the {track} exam and {next} opens right away.'**
  String academySkipTrackBody(String track, String next);

  /// Same, for the last track of a level.
  ///
  /// In en, this message translates to:
  /// **'Pass the {track} exam to clear this track.'**
  String academySkipTrackBodyLast(String track);

  /// Sheet title for a locked lesson.
  ///
  /// In en, this message translates to:
  /// **'Lesson {index} is locked'**
  String academyLessonLockedTitle(String index);

  /// Why a lesson is locked.
  ///
  /// In en, this message translates to:
  /// **'Lessons open in order. Complete the lesson before it, or pass its short quiz, and this one opens.'**
  String get academyLessonLockedBody;

  /// Label over the lesson to do first.
  ///
  /// In en, this message translates to:
  /// **'Needed now'**
  String get academyNeededNow;

  /// Button to the lesson that unlocks the next.
  ///
  /// In en, this message translates to:
  /// **'Go to lesson {index}'**
  String academyGoToLesson(String index);

  /// Secondary button to the track exam.
  ///
  /// In en, this message translates to:
  /// **'Or take the track exam to skip it'**
  String get academyOrTakeTrackExam;

  /// Sheet title for a locked track.
  ///
  /// In en, this message translates to:
  /// **'{track} is locked'**
  String academyTrackLockedTitle(String track);

  /// Why a track is locked.
  ///
  /// In en, this message translates to:
  /// **'{track} opens after {previous}, in one of two ways:'**
  String academyTrackLockedBody(String track, String previous);

  /// First way to open the next track.
  ///
  /// In en, this message translates to:
  /// **'Complete the {track} lessons'**
  String academyWayFinishLessons(String track);

  /// Second way to open the next track.
  ///
  /// In en, this message translates to:
  /// **'Or pass the {track} exam'**
  String academyWayPassExam(String track);

  /// Button to continue a track.
  ///
  /// In en, this message translates to:
  /// **'Continue {track}'**
  String academyContinueTrack(String track);

  /// Button to a track exam.
  ///
  /// In en, this message translates to:
  /// **'Take the {track} exam'**
  String academyTakeTrackExam(String track);

  /// Why a level is locked.
  ///
  /// In en, this message translates to:
  /// **'{level} opens once every track of {previous} is cleared, by its lessons or by its exam.'**
  String academyLevelLockedBody(String level, String previous);

  /// Shown instead of starting a locked exam.
  ///
  /// In en, this message translates to:
  /// **'This exam opens with its track. Clear the track before it first.'**
  String get academyExamLockedNote;

  /// Heading on the exam intro.
  ///
  /// In en, this message translates to:
  /// **'If you pass'**
  String get academyExamIfPassTitle;

  /// What passing a track exam does.
  ///
  /// In en, this message translates to:
  /// **'This track counts as cleared and the next one opens at once. Its lessons all stay open to read.'**
  String get academyExamIfPass;

  /// Heading on the exam intro.
  ///
  /// In en, this message translates to:
  /// **'If you do not pass'**
  String get academyExamIfFailTitle;

  /// What failing a track exam does.
  ///
  /// In en, this message translates to:
  /// **'You lose nothing: your lesson progress stays as it is, and you can try again right away.'**
  String get academyExamIfFail;

  /// Label over something just unlocked.
  ///
  /// In en, this message translates to:
  /// **'Opened now'**
  String get academyOpenedNow;

  /// After a failed exam.
  ///
  /// In en, this message translates to:
  /// **'Your lesson progress is kept. Try again whenever you are ready.'**
  String get academyExamProgressKept;

  /// Under the next-lesson button while it is locked.
  ///
  /// In en, this message translates to:
  /// **'Complete this lesson or pass its short quiz to open the next one.'**
  String get academyNextLockedHint;

  /// The Academy final while locked.
  ///
  /// In en, this message translates to:
  /// **'Opens after the three levels'**
  String get academyFinalLocked;

  /// Track position in its level.
  ///
  /// In en, this message translates to:
  /// **'{level} · track {index} of {total}'**
  String academyTrackPosition(String level, String index, String total);

  /// Short level name for the level switcher.
  ///
  /// In en, this message translates to:
  /// **'Foundation'**
  String get academyLevelShortFND;

  /// Short level name for the level switcher.
  ///
  /// In en, this message translates to:
  /// **'Intermediate'**
  String get academyLevelShortINT;

  /// Short level name for the level switcher.
  ///
  /// In en, this message translates to:
  /// **'Advanced'**
  String get academyLevelShortADV;

  /// Home section heading above the continue cards (Mushaf, Academy, radio).
  ///
  /// In en, this message translates to:
  /// **'Continue where you left off'**
  String get homeContinueTitle;

  /// Adhkar hub heading above the remembrance groups and sections.
  ///
  /// In en, this message translates to:
  /// **'Sections'**
  String get adhkarSectionsTitle;

  /// Label under today's tasbih count.
  ///
  /// In en, this message translates to:
  /// **'Today'**
  String get tasbihStatToday;

  /// Label under the all-time tasbih count.
  ///
  /// In en, this message translates to:
  /// **'All time'**
  String get tasbihStatTotal;

  /// Search filter chip showing every kind of result.
  ///
  /// In en, this message translates to:
  /// **'All'**
  String get searchFilterAll;

  /// Search filter chip showing surahs and verses only.
  ///
  /// In en, this message translates to:
  /// **'Quran'**
  String get searchFilterQuran;

  /// Heading of the Academy guest account reminder.
  ///
  /// In en, this message translates to:
  /// **'Sign in to your account'**
  String get academyAccountPromptTitle;

  /// Body of the Academy guest account reminder.
  ///
  /// In en, this message translates to:
  /// **'Sign in with Google to keep your lessons, results and certificates and find them on any device. Nothing is uploaded until you agree.'**
  String get academyAccountPromptBody;

  /// Dismisses the one-time Academy account note.
  ///
  /// In en, this message translates to:
  /// **'Not now'**
  String get academyAccountPromptLater;

  /// Name of a track exam shown to learners instead of its internal id.
  ///
  /// In en, this message translates to:
  /// **'{track} track exam'**
  String academyTrackExamName(String track);

  /// Name of a level's final exam.
  ///
  /// In en, this message translates to:
  /// **'{level}: final exam'**
  String academyLevelFinalName(String level);

  /// Name of the Academy's final exam.
  ///
  /// In en, this message translates to:
  /// **'Academy final exam'**
  String get academyFinalName;

  /// Name of an exam with no known kind.
  ///
  /// In en, this message translates to:
  /// **'Exam'**
  String get academyExamGenericName;

  /// Under the lesson quiz button: passing the quiz completes the lesson.
  ///
  /// In en, this message translates to:
  /// **'Pass it and the lesson is completed'**
  String get academyQuizCompletesLesson;

  /// Button on a completed lesson to take its quiz again.
  ///
  /// In en, this message translates to:
  /// **'Retake the lesson quiz'**
  String get academyRetakeQuiz;

  /// Subtitle of the finished-lesson card.
  ///
  /// In en, this message translates to:
  /// **'Well done, you finished this lesson'**
  String get academyLessonDoneNote;

  /// Subtitle of the mark-complete button on a lesson without a quiz.
  ///
  /// In en, this message translates to:
  /// **'Once you have read and listened'**
  String get academyMarkCompleteHint;

  /// Subtitle of the start-exam button.
  ///
  /// In en, this message translates to:
  /// **'Needs an internet connection'**
  String get academyStartExamHint;

  /// Screen-reader label of the app's loading indicator.
  ///
  /// In en, this message translates to:
  /// **'Loading'**
  String get loadingLabel;

  /// Shown on a lesson audio or video that is saved on the device.
  ///
  /// In en, this message translates to:
  /// **'Saved on this device'**
  String get academyMediaSaved;

  /// Exam id unknown to the server.
  ///
  /// In en, this message translates to:
  /// **'This exam is not available in the app.'**
  String get academyExamNotFound;

  /// Exam exists but is not published.
  ///
  /// In en, this message translates to:
  /// **'This exam is not open at the moment.'**
  String get academyExamNotPublished;

  /// The pinned exam version cannot be graded any more.
  ///
  /// In en, this message translates to:
  /// **'This exam was updated and the version you were answering is no longer available. Start a new attempt.'**
  String get academyExamVersionGone;

  /// Exam has held or unkeyed questions.
  ///
  /// In en, this message translates to:
  /// **'This exam is still being prepared and cannot be taken yet.'**
  String get academyExamNotReady;

  /// Attempt id unknown or expired.
  ///
  /// In en, this message translates to:
  /// **'This attempt can no longer be submitted: it expired or was not recognised. Start a new attempt.'**
  String get academyExamAttemptGone;

  /// Attempt graded before with other answers.
  ///
  /// In en, this message translates to:
  /// **'This attempt was already submitted. Start a new attempt to try again.'**
  String get academyExamAlreadySubmitted;

  /// Server failure.
  ///
  /// In en, this message translates to:
  /// **'Something went wrong on the server. Your answers are kept on this device; try again shortly.'**
  String get academyExamServerError;

  /// Shown when an unfinished attempt is resumed.
  ///
  /// In en, this message translates to:
  /// **'You are continuing an attempt you started earlier. Your answers were kept on this device.'**
  String get academyExamResumed;

  /// Hint for a several-answer question.
  ///
  /// In en, this message translates to:
  /// **'Choose every correct answer.'**
  String get academyChooseAllThatApply;

  /// Hint for an ordering question.
  ///
  /// In en, this message translates to:
  /// **'Put the items in the right order.'**
  String get academyPutInOrder;

  /// Hint for a matching question.
  ///
  /// In en, this message translates to:
  /// **'Match each item with its pair.'**
  String get academyMatchItems;

  /// Ordering: move item up.
  ///
  /// In en, this message translates to:
  /// **'Move up'**
  String get academyMoveUp;

  /// Ordering: move item down.
  ///
  /// In en, this message translates to:
  /// **'Move down'**
  String get academyMoveDown;

  /// Ordering: answer with the order shown.
  ///
  /// In en, this message translates to:
  /// **'Keep this order as my answer'**
  String get academyKeepThisOrder;

  /// Matching: empty choice.
  ///
  /// In en, this message translates to:
  /// **'Choose'**
  String get academyChooseMatch;

  /// Notification button that opens the prayer times.
  ///
  /// In en, this message translates to:
  /// **'Prayer times'**
  String get reminderActionPrayerTimes;

  /// Notification button that opens the Mushaf.
  ///
  /// In en, this message translates to:
  /// **'Open the Mushaf'**
  String get reminderActionOpenMushaf;

  /// Notification button that shows the reminder again in two hours.
  ///
  /// In en, this message translates to:
  /// **'Later'**
  String get reminderActionLater;

  /// Notification button that opens the daily Quran reading.
  ///
  /// In en, this message translates to:
  /// **'Continue reading'**
  String get reminderActionContinueReading;

  /// Notification button that opens the due review cards.
  ///
  /// In en, this message translates to:
  /// **'Start reviewing'**
  String get reminderActionStartReview;

  /// Notification title for the daily Quran reading.
  ///
  /// In en, this message translates to:
  /// **'Your daily reading'**
  String get reminderWirdTitle;

  /// Notification body: pages of the Quran left for today.
  ///
  /// In en, this message translates to:
  /// **'{pages} pages left for today'**
  String reminderWirdBody(String pages);

  /// Notification title when review cards are due.
  ///
  /// In en, this message translates to:
  /// **'Time to review'**
  String get reminderReviewTitle;

  /// Notification body: number of hadith cards due today.
  ///
  /// In en, this message translates to:
  /// **'{cards} cards are due today'**
  String reminderReviewBody(String cards);

  /// Notification title with the reading streak in days.
  ///
  /// In en, this message translates to:
  /// **'Your streak: {days} days'**
  String reminderStreakTitle(String days);

  /// Notification body asking to read today to keep the streak.
  ///
  /// In en, this message translates to:
  /// **'Read a page today so it doesn\'t break.'**
  String get reminderStreakBody;

  /// Notification title for the morning verse.
  ///
  /// In en, this message translates to:
  /// **'Verse of the day'**
  String get reminderAyahTitle;

  /// Reminder settings section for Quran reading.
  ///
  /// In en, this message translates to:
  /// **'Quran'**
  String get remindersQuranSection;

  /// Reminder setting for the daily Quran reading.
  ///
  /// In en, this message translates to:
  /// **'Daily reading'**
  String get remindersWird;

  /// Subtitle of the daily reading reminder.
  ///
  /// In en, this message translates to:
  /// **'At {time}, if today\'s pages are not read yet'**
  String remindersWirdSubtitle(String time);

  /// Button that changes the daily reading reminder time.
  ///
  /// In en, this message translates to:
  /// **'Change the reading time'**
  String get remindersWirdChange;

  /// Reminder setting for a verse each morning.
  ///
  /// In en, this message translates to:
  /// **'Verse of the day'**
  String get remindersAyahOfDay;

  /// Subtitle of the verse of the day reminder.
  ///
  /// In en, this message translates to:
  /// **'Every morning at {time}'**
  String remindersAyahOfDaySubtitle(String time);

  /// Reminder settings section for reviews and streaks.
  ///
  /// In en, this message translates to:
  /// **'Learning'**
  String get remindersLearningSection;

  /// Reminder setting for due hadith cards.
  ///
  /// In en, this message translates to:
  /// **'Review cards'**
  String get remindersReview;

  /// Subtitle of the review reminder.
  ///
  /// In en, this message translates to:
  /// **'At {time} when cards are due'**
  String remindersReviewSubtitle(String time);

  /// Reminder setting for the reading streak.
  ///
  /// In en, this message translates to:
  /// **'Keep the streak'**
  String get remindersStreak;

  /// Subtitle of the streak reminder.
  ///
  /// In en, this message translates to:
  /// **'At {time} if nothing is read yet'**
  String remindersStreakSubtitle(String time);

  /// Notification title an hour before the Friday prayer.
  ///
  /// In en, this message translates to:
  /// **'The Friday prayer in an hour'**
  String get reminderJumuahTitle;

  /// Notification body before the Friday prayer.
  ///
  /// In en, this message translates to:
  /// **'Get ready for the Friday prayer.'**
  String get reminderJumuahBody;

  /// Notification title before Maghrib on Friday.
  ///
  /// In en, this message translates to:
  /// **'Before Maghrib on Friday'**
  String get reminderFridayHourTitle;

  /// Notification body for the last hour of Friday.
  ///
  /// In en, this message translates to:
  /// **'A few minutes for supplication.'**
  String get reminderFridayHourBody;

  /// Notification title for the last third of the night.
  ///
  /// In en, this message translates to:
  /// **'The last third of the night'**
  String get reminderQiyamTitle;

  /// Notification body for the last third of the night.
  ///
  /// In en, this message translates to:
  /// **'A time for night prayer and supplication.'**
  String get reminderQiyamBody;

  /// Notification title for the Duha prayer.
  ///
  /// In en, this message translates to:
  /// **'The Duha prayer'**
  String get reminderDuhaTitle;

  /// Notification body for the Duha prayer.
  ///
  /// In en, this message translates to:
  /// **'Its time lasts until shortly before Dhuhr.'**
  String get reminderDuhaBody;

  /// Notification title on 1 Dhul-Hijjah.
  ///
  /// In en, this message translates to:
  /// **'The ten days of Dhul-Hijjah'**
  String get reminderSeasonDhulHijjahTitle;

  /// Notification body on 1 Dhul-Hijjah.
  ///
  /// In en, this message translates to:
  /// **'The first ten days of Dhul-Hijjah begin today.'**
  String get reminderSeasonDhulHijjahBody;

  /// Notification title on the day of Arafah.
  ///
  /// In en, this message translates to:
  /// **'The day of Arafah'**
  String get reminderSeasonArafahTitle;

  /// Notification body on the day of Arafah.
  ///
  /// In en, this message translates to:
  /// **'A reminder to make supplication today.'**
  String get reminderSeasonArafahBody;

  /// Notification title on Eid al-Fitr.
  ///
  /// In en, this message translates to:
  /// **'Eid al-Fitr Mubarak'**
  String get reminderSeasonEidFitrTitle;

  /// Notification title on Eid al-Adha.
  ///
  /// In en, this message translates to:
  /// **'Eid al-Adha Mubarak'**
  String get reminderSeasonEidAdhaTitle;

  /// Notification body on the two Eids.
  ///
  /// In en, this message translates to:
  /// **'Check the Eid prayer time at your mosque.'**
  String get reminderSeasonEidBody;

  /// Notification title on the odd nights of the last ten of Ramadan.
  ///
  /// In en, this message translates to:
  /// **'An odd night of the last ten'**
  String get reminderSeasonLastTenTitle;

  /// Notification body on the odd nights of the last ten of Ramadan.
  ///
  /// In en, this message translates to:
  /// **'A night for prayer and supplication.'**
  String get reminderSeasonLastTenBody;

  /// Notification title two days before Ramadan.
  ///
  /// In en, this message translates to:
  /// **'Ramadan is near'**
  String get reminderSeasonRamadanTitle;

  /// Notification body two days before Ramadan.
  ///
  /// In en, this message translates to:
  /// **'Get ready for the month of fasting and the Quran.'**
  String get reminderSeasonRamadanBody;

  /// Reminder settings section for Friday, night prayer and Duha.
  ///
  /// In en, this message translates to:
  /// **'Friday and night'**
  String get remindersWorshipSection;

  /// Reminder setting for Friday.
  ///
  /// In en, this message translates to:
  /// **'Friday'**
  String get remindersFriday;

  /// Subtitle of the Friday reminder.
  ///
  /// In en, this message translates to:
  /// **'An hour before the prayer, and before Maghrib'**
  String get remindersFridaySubtitle;

  /// Reminder setting for night prayer.
  ///
  /// In en, this message translates to:
  /// **'The last third of the night'**
  String get remindersQiyam;

  /// Subtitle of the night prayer reminder.
  ///
  /// In en, this message translates to:
  /// **'Worked out from Maghrib and Fajr each night'**
  String get remindersQiyamSubtitle;

  /// Reminder setting for the Duha prayer.
  ///
  /// In en, this message translates to:
  /// **'Duha prayer'**
  String get remindersDuha;

  /// Subtitle of the Duha reminder.
  ///
  /// In en, this message translates to:
  /// **'Halfway between sunrise and Dhuhr'**
  String get remindersDuhaSubtitle;

  /// Reminder setting for Dhul-Hijjah, Eid and the last ten of Ramadan.
  ///
  /// In en, this message translates to:
  /// **'Islamic seasons'**
  String get remindersSeasons;

  /// Subtitle of the seasons reminder.
  ///
  /// In en, this message translates to:
  /// **'Dhul-Hijjah, Arafah, the two Eids and the last ten of Ramadan, by the Umm al-Qura calendar'**
  String get remindersSeasonsSubtitle;

  /// Settings label for the home-screen widget colours.
  ///
  /// In en, this message translates to:
  /// **'Home-screen widget style'**
  String get widgetStyleTitle;

  /// Widget style: the brand violet card.
  ///
  /// In en, this message translates to:
  /// **'Violet'**
  String get widgetStyleViolet;

  /// Widget style: light or dark with the phone.
  ///
  /// In en, this message translates to:
  /// **'Follow the system'**
  String get widgetStyleAdaptive;

  /// Under the percentage of the time between two prayers that has passed.
  ///
  /// In en, this message translates to:
  /// **'of the time'**
  String get widgetOfTime;

  /// Heading of the verse on the home-screen widget.
  ///
  /// In en, this message translates to:
  /// **'Verse of the day'**
  String get widgetVerseOfDay;

  /// Hint under the verse on the verse widget.
  ///
  /// In en, this message translates to:
  /// **'Tap to open the verse in the Mushaf'**
  String get widgetTapVerse;

  /// Default heading for dashboard-selected content on Android and on Home.
  ///
  /// In en, this message translates to:
  /// **'Featured today'**
  String get widgetFeaturedContent;

  /// Opens the full text of the featured content.
  ///
  /// In en, this message translates to:
  /// **'View content'**
  String get widgetOpenContent;

  /// Opens an optional link provided with the featured content.
  ///
  /// In en, this message translates to:
  /// **'Open link'**
  String get widgetOpenLink;

  /// Displayed when the widget’s previously featured item is no longer published.
  ///
  /// In en, this message translates to:
  /// **'There’s no featured content right now.'**
  String get widgetContentEmpty;

  /// Short label of the Mushaf shortcut on the large widget.
  ///
  /// In en, this message translates to:
  /// **'Mushaf'**
  String get widgetShortcutMushaf;

  /// Short label of the Qibla shortcut on the large widget.
  ///
  /// In en, this message translates to:
  /// **'Qibla'**
  String get widgetShortcutQibla;

  /// Short label of the adhkar shortcut on the large widget.
  ///
  /// In en, this message translates to:
  /// **'Adhkar'**
  String get widgetShortcutAdhkar;

  /// Short label of the academy shortcut on the large widget.
  ///
  /// In en, this message translates to:
  /// **'Academy'**
  String get widgetShortcutAcademy;

  /// Choose which tafsir to show for the verse.
  ///
  /// In en, this message translates to:
  /// **'Tafsir'**
  String get tafsirChoose;

  /// Show two tafsir books side by side.
  ///
  /// In en, this message translates to:
  /// **'Compare'**
  String get tafsirCompare;

  /// Pick the second book to compare.
  ///
  /// In en, this message translates to:
  /// **'Compare with'**
  String get tafsirCompareWith;

  /// Stop comparing two books.
  ///
  /// In en, this message translates to:
  /// **'Close comparison'**
  String get tafsirCloseCompare;

  /// The book is read from the server because it is not on the device.
  ///
  /// In en, this message translates to:
  /// **'Not downloaded; reading online'**
  String get tafsirNotDownloaded;

  /// Download this tafsir for offline reading.
  ///
  /// In en, this message translates to:
  /// **'Download'**
  String get tafsirDownload;

  /// A newer published version is available.
  ///
  /// In en, this message translates to:
  /// **'Update'**
  String get tafsirUpdate;

  /// Remove the offline copy from this device.
  ///
  /// In en, this message translates to:
  /// **'Delete download'**
  String get tafsirRemoveDownload;

  /// Download progress.
  ///
  /// In en, this message translates to:
  /// **'Downloading {percent}'**
  String tafsirDownloading(String percent);

  /// Pause a download; the partial file is kept.
  ///
  /// In en, this message translates to:
  /// **'Pause'**
  String get tafsirPause;

  /// Continue a paused download.
  ///
  /// In en, this message translates to:
  /// **'Resume'**
  String get tafsirResume;

  /// Try the failed download again.
  ///
  /// In en, this message translates to:
  /// **'Retry'**
  String get tafsirRetry;

  /// Cancel the download and delete the partial file.
  ///
  /// In en, this message translates to:
  /// **'Cancel'**
  String get tafsirCancel;

  /// The tafsir covers several verses.
  ///
  /// In en, this message translates to:
  /// **'This passage covers verses {from}–{to}'**
  String tafsirPassage(String from, String to);

  /// The publisher replaced part of this text.
  ///
  /// In en, this message translates to:
  /// **'Edited by the publisher'**
  String get tafsirEdited;

  /// Attribution line.
  ///
  /// In en, this message translates to:
  /// **'Source: {source}'**
  String tafsirSource(String source);

  /// Move to the previous verse in the tafsir sheet.
  ///
  /// In en, this message translates to:
  /// **'Previous verse'**
  String get tafsirPreviousVerse;

  /// Share the tafsir
  ///
  /// In en, this message translates to:
  /// **'Share the tafsir'**
  String get tafsirShare;

  /// Move to the next verse in the tafsir sheet.
  ///
  /// In en, this message translates to:
  /// **'Next verse'**
  String get tafsirNextVerse;

  /// Open tafsir text search.
  ///
  /// In en, this message translates to:
  /// **'Search in this tafsir'**
  String get tafsirSearch;

  /// Search field hint.
  ///
  /// In en, this message translates to:
  /// **'At least two letters'**
  String get tafsirSearchHint;

  /// No search results.
  ///
  /// In en, this message translates to:
  /// **'No match in this tafsir.'**
  String get tafsirSearchEmpty;

  /// Search result count.
  ///
  /// In en, this message translates to:
  /// **'{count} results'**
  String tafsirSearchTotal(String count);

  /// Download manager screen title.
  ///
  /// In en, this message translates to:
  /// **'Tafsir downloads'**
  String get tafsirManagerTitle;

  /// Download manager introduction.
  ///
  /// In en, this message translates to:
  /// **'Download a tafsir once and read it without a connection. Nothing is bundled inside the app.'**
  String get tafsirManagerIntro;

  /// Sizes line.
  ///
  /// In en, this message translates to:
  /// **'Download {size} · {unpacked} after unpacking'**
  String tafsirSize(String size, String unpacked);

  /// Installed status.
  ///
  /// In en, this message translates to:
  /// **'Installed version {version}'**
  String tafsirInstalledVersion(String version);

  /// Preference.
  ///
  /// In en, this message translates to:
  /// **'Download over Wi-Fi only'**
  String get tafsirWifiOnly;

  /// Storage check failed.
  ///
  /// In en, this message translates to:
  /// **'Not enough free space for this tafsir.'**
  String get tafsirNotEnoughSpace;

  /// SHA-256 mismatch.
  ///
  /// In en, this message translates to:
  /// **'The downloaded file did not match its checksum; nothing was installed.'**
  String get tafsirChecksumFailed;

  /// Corrupt SQLite.
  ///
  /// In en, this message translates to:
  /// **'The downloaded database is damaged; the previous copy is still in use.'**
  String get tafsirCorruptFile;

  /// Open the download manager.
  ///
  /// In en, this message translates to:
  /// **'Manage tafsir downloads'**
  String get tafsirOpenManager;

  /// Resume the last tafsir verse.
  ///
  /// In en, this message translates to:
  /// **'Continue tafsir reading'**
  String get tafsirContinue;

  /// Empty catalog.
  ///
  /// In en, this message translates to:
  /// **'No tafsir is published yet.'**
  String get tafsirNoBooks;

  /// Decrease the tafsir reading size.
  ///
  /// In en, this message translates to:
  /// **'Smaller text'**
  String get tafsirTextSmaller;

  /// Increase the tafsir reading size.
  ///
  /// In en, this message translates to:
  /// **'Larger text'**
  String get tafsirTextLarger;

  /// Estimated reading time under a finished lesson's title.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{About 1 min read} other{About {countText} min read}}'**
  String lessonReadingTime(int count, String countText);

  /// The journey name and session number shown under a lesson's title.
  ///
  /// In en, this message translates to:
  /// **'{journey} · Session {number}'**
  String lessonSessionContext(String journey, String number);

  /// Heading over a lesson's footnotes and sources.
  ///
  /// In en, this message translates to:
  /// **'Notes and sources'**
  String get lessonNotesAndSources;

  /// Folded heading over a children's story's sources.
  ///
  /// In en, this message translates to:
  /// **'For parents: where the story comes from'**
  String get storySources;

  /// Said after a wrong answer in a story.
  ///
  /// In en, this message translates to:
  /// **'Close! Try again.'**
  String get storyTryAgain;

  /// Button that marks a story as read.
  ///
  /// In en, this message translates to:
  /// **'We read the story'**
  String get storyMarkRead;

  /// Shown once a story is marked as read.
  ///
  /// In en, this message translates to:
  /// **'Story read'**
  String get storyRead;

  /// Button on a footnote that returns to where it is cited.
  ///
  /// In en, this message translates to:
  /// **'Back to the text'**
  String get lessonBackToText;

  /// Screen-reader label of a footnote marker.
  ///
  /// In en, this message translates to:
  /// **'Note {number}'**
  String lessonNoteLabel(String number);

  /// Shown in place of a surah name before it loads.
  ///
  /// In en, this message translates to:
  /// **'Qur\'an'**
  String get lessonQuranFallback;

  /// Heading over optional material shown after a lesson.
  ///
  /// In en, this message translates to:
  /// **'Related material (optional, after the lesson)'**
  String get lessonRelatedHeading;

  /// Academy home: heading over levels the owner added.
  ///
  /// In en, this message translates to:
  /// **'More to study'**
  String get academyMadeHeading;

  /// Heading over subjects added under a built-in level.
  ///
  /// In en, this message translates to:
  /// **'More subjects in {level}'**
  String academyMadeSubjects(String level);

  /// Label of an optional subject or unit.
  ///
  /// In en, this message translates to:
  /// **'Optional'**
  String get academyMadeOptional;

  /// Title of the sheet about something not open yet.
  ///
  /// In en, this message translates to:
  /// **'{name} is locked'**
  String academyMadeLockedTitle(String name);

  /// Body of the sheet about something not open yet.
  ///
  /// In en, this message translates to:
  /// **'Finish these first, and it opens:'**
  String get academyMadeLockedBody;

  /// How many more things are needed than the sheet lists.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{And 1 more} other{And {count} more}}'**
  String academyMadeAlso(int count);

  /// Length of a lesson or an exam.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 minute} other{{count} minutes}}'**
  String academyMadeMinutes(int count);

  /// A unit that is complete after some of its lessons.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{Complete any 1 lesson} other{Complete any {count} lessons}}'**
  String academyMadeMinLessons(int count);

  /// Heading over the sources of a lesson.
  ///
  /// In en, this message translates to:
  /// **'Sources'**
  String get academyMadeSources;

  /// Shown before an exam with a time limit.
  ///
  /// In en, this message translates to:
  /// **'Time limit: {time}. It starts when you start the exam.'**
  String academyExamTimeLimit(String time);

  /// Countdown during an exam.
  ///
  /// In en, this message translates to:
  /// **'Time left: {time}'**
  String academyExamTimeLeft(String time);

  /// Shown when the countdown reaches zero.
  ///
  /// In en, this message translates to:
  /// **'The time is over. Send your answers now.'**
  String get academyExamTimeOver;

  /// An exam attempt sent too late.
  ///
  /// In en, this message translates to:
  /// **'The time of this attempt was over before the answers arrived. Start a new attempt.'**
  String get academyExamExpired;

  /// Attempts left at an exam with a limit.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 attempt left} other{{count} attempts left}}'**
  String academyExamAttemptsLeft(int count);

  /// Shown when the attempt limit is reached.
  ///
  /// In en, this message translates to:
  /// **'You have used your attempts. You can try again on {time}.'**
  String academyExamRetryAt(String time);

  /// Title of the list of Islamic occasions.
  ///
  /// In en, this message translates to:
  /// **'Coming occasions'**
  String get occasionsTitle;

  /// Note under the list of occasions.
  ///
  /// In en, this message translates to:
  /// **'Dates are calculated and may differ by a day or two with the moon sighting where you live.'**
  String get occasionsNote;

  /// An occasion whose date was announced.
  ///
  /// In en, this message translates to:
  /// **'After sighting'**
  String get occasionSighted;

  /// How far an occasion is.
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =0{Today} =1{Tomorrow} other{In {count} days}}'**
  String occasionInDays(int count);

  /// A price published by the app owner.
  ///
  /// In en, this message translates to:
  /// **'Reference price per gram: {price}'**
  String zakatReference(String price);

  /// Where a reference price came from.
  ///
  /// In en, this message translates to:
  /// **'Source: {source}, as of {date}'**
  String zakatReferenceSource(String source, String date);

  /// A reference price past its age.
  ///
  /// In en, this message translates to:
  /// **'This price is {count, plural, =1{1 day} other{{count} days}} old. Type the current one.'**
  String zakatReferenceOld(int count);

  /// Button that fills the price field.
  ///
  /// In en, this message translates to:
  /// **'Use this price'**
  String get zakatReferenceUse;

  /// Button that opens the source of a price.
  ///
  /// In en, this message translates to:
  /// **'Open the source'**
  String get zakatReferenceOpen;

  /// Title of the page with the user's prayer and fasting log
  ///
  /// In en, this message translates to:
  /// **'My progress'**
  String get logProgressTitle;

  /// Heading of the five prayers to tick on Today
  ///
  /// In en, this message translates to:
  /// **'Today\'s prayers'**
  String get logTodayTitle;

  /// Privacy line on the progress page
  ///
  /// In en, this message translates to:
  /// **'What you note here is yours alone and is kept on your phone.'**
  String get logPrivate;

  /// Shown when the log cannot be opened
  ///
  /// In en, this message translates to:
  /// **'The tracker is not available on this device.'**
  String get logUnavailable;

  /// Name of the current day on the progress page
  ///
  /// In en, this message translates to:
  /// **'Today'**
  String get logToday;

  /// Tooltip
  ///
  /// In en, this message translates to:
  /// **'Previous day'**
  String get logDayBefore;

  /// Tooltip
  ///
  /// In en, this message translates to:
  /// **'Next day'**
  String get logDayAfter;

  /// Tooltip
  ///
  /// In en, this message translates to:
  /// **'Previous month'**
  String get logMonthBefore;

  /// Tooltip
  ///
  /// In en, this message translates to:
  /// **'Next month'**
  String get logMonthAfter;

  /// Heading of the month grid
  ///
  /// In en, this message translates to:
  /// **'Month'**
  String get logMonthTitle;

  /// How a prayer was prayed
  ///
  /// In en, this message translates to:
  /// **'On time'**
  String get logOnTime;

  /// How a prayer was prayed
  ///
  /// In en, this message translates to:
  /// **'In congregation'**
  String get logCongregation;

  /// How a prayer was prayed
  ///
  /// In en, this message translates to:
  /// **'Late'**
  String get logLate;

  /// How a prayer was prayed
  ///
  /// In en, this message translates to:
  /// **'Missed'**
  String get logMissed;

  /// A prayer without a note
  ///
  /// In en, this message translates to:
  /// **'Not noted'**
  String get logNotNoted;

  /// A prayer whose time has not come
  ///
  /// In en, this message translates to:
  /// **'Not yet due'**
  String get logNotYet;

  /// Clears a prayer's note
  ///
  /// In en, this message translates to:
  /// **'Remove the note'**
  String get logClear;

  /// Offer after noting a missed prayer or fast
  ///
  /// In en, this message translates to:
  /// **'Noted. Add it to the ones to make up?'**
  String get logMissedSaved;

  /// Adds to the make-up counter
  ///
  /// In en, this message translates to:
  /// **'Add to make up'**
  String get logAddToQada;

  /// Offer after noting a make-up fast
  ///
  /// In en, this message translates to:
  /// **'Noted. Take a day off the ones to make up?'**
  String get logMakeUpSaved;

  /// Takes one from the make-up counter
  ///
  /// In en, this message translates to:
  /// **'Take a day off'**
  String get logTakeFromQada;

  /// Heading of the voluntary prayers of a day
  ///
  /// In en, this message translates to:
  /// **'Voluntary prayers (optional)'**
  String get logSunnahHeading;

  /// Heading of a day's fast
  ///
  /// In en, this message translates to:
  /// **'Fasting'**
  String get logFastHeading;

  /// Line under a recommended fasting day
  ///
  /// In en, this message translates to:
  /// **'Fasting is recommended on this day.'**
  String get logFastRecommended;

  /// Fasts in the month
  ///
  /// In en, this message translates to:
  /// **'Days fasted: {count}'**
  String logFastDays(String count);

  /// Spoken label of a day in the month grid
  ///
  /// In en, this message translates to:
  /// **'Prayers noted: {count}'**
  String logDayPrayers(String count);

  /// A day without prayer or fasting for a valid excuse
  ///
  /// In en, this message translates to:
  /// **'Excused day'**
  String get logExcused;

  /// Hint under the excused day switch
  ///
  /// In en, this message translates to:
  /// **'Its prayers are not counted as missed. Stays on this device.'**
  String get logExcusedHint;

  /// Shown in place of the five prayers
  ///
  /// In en, this message translates to:
  /// **'Today is an excused day.'**
  String get logExcusedToday;

  /// Completed Academy lessons
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =0{No lessons completed yet} =1{1 lesson completed} other{{number} lessons completed}}'**
  String logAcademyLessons(int count, String number);

  /// Heading of the make-up counters
  ///
  /// In en, this message translates to:
  /// **'To make up'**
  String get qadaTitle;

  /// Fasting days to make up
  ///
  /// In en, this message translates to:
  /// **'Fasting'**
  String get qadaFast;

  /// Choice in the calculator
  ///
  /// In en, this message translates to:
  /// **'Prayers'**
  String get qadaPrayers;

  /// Takes one from a counter
  ///
  /// In en, this message translates to:
  /// **'Made one up'**
  String get qadaMadeUp;

  /// Adds one to a counter
  ///
  /// In en, this message translates to:
  /// **'Add one'**
  String get qadaAddOne;

  /// Opens the make-up calculator
  ///
  /// In en, this message translates to:
  /// **'Estimate calculator'**
  String get qadaCalculator;

  /// Calculator field
  ///
  /// In en, this message translates to:
  /// **'Years'**
  String get qadaYears;

  /// Calculator field
  ///
  /// In en, this message translates to:
  /// **'Months'**
  String get qadaMonths;

  /// Calculator field
  ///
  /// In en, this message translates to:
  /// **'Excused days a month'**
  String get qadaExcusedDays;

  /// Tooltip
  ///
  /// In en, this message translates to:
  /// **'Less: {label}'**
  String qadaLess(String label);

  /// Tooltip
  ///
  /// In en, this message translates to:
  /// **'More: {label}'**
  String qadaMore(String label);

  /// Editable estimate
  ///
  /// In en, this message translates to:
  /// **'Number for each of the five prayers'**
  String get qadaPrayerAmount;

  /// Editable estimate
  ///
  /// In en, this message translates to:
  /// **'Number of days'**
  String get qadaFastAmount;

  /// Note under the estimate
  ///
  /// In en, this message translates to:
  /// **'This only estimates the number, and you can change it before adding. For the ruling in your case, ask a scholar.'**
  String get qadaEstimateNote;

  /// Kind of fast
  ///
  /// In en, this message translates to:
  /// **'Ramadan'**
  String get fastRamadan;

  /// Kind of fast
  ///
  /// In en, this message translates to:
  /// **'Voluntary'**
  String get fastVoluntary;

  /// Kind of fast
  ///
  /// In en, this message translates to:
  /// **'Make-up'**
  String get fastMakeUp;

  /// Kind of fast
  ///
  /// In en, this message translates to:
  /// **'Did not fast'**
  String get fastMissed;

  /// Heading of the voluntary acts on Today
  ///
  /// In en, this message translates to:
  /// **'Sunnahs of this time'**
  String get sunnahNowTitle;

  /// Notes a voluntary act
  ///
  /// In en, this message translates to:
  /// **'Done'**
  String get sunnahDone;

  /// A recommended fast; day is a weekday name
  ///
  /// In en, this message translates to:
  /// **'Fasting on {day}'**
  String sunnahFastDay(String day);

  /// Voluntary prayer
  ///
  /// In en, this message translates to:
  /// **'Sunnah of Fajr'**
  String get sunnahFajrRawatib;

  /// Voluntary prayer
  ///
  /// In en, this message translates to:
  /// **'Duha prayer'**
  String get sunnahDuha;

  /// Voluntary prayer
  ///
  /// In en, this message translates to:
  /// **'Sunnah of Dhuhr'**
  String get sunnahDhuhrRawatib;

  /// Voluntary prayer
  ///
  /// In en, this message translates to:
  /// **'Sunnah of Maghrib'**
  String get sunnahMaghribRawatib;

  /// Voluntary prayer
  ///
  /// In en, this message translates to:
  /// **'Sunnah of Isha'**
  String get sunnahIshaRawatib;

  /// Voluntary prayer
  ///
  /// In en, this message translates to:
  /// **'Witr'**
  String get sunnahWitr;

  /// Voluntary prayer
  ///
  /// In en, this message translates to:
  /// **'Night prayer'**
  String get sunnahNightPrayer;

  /// Friday reading
  ///
  /// In en, this message translates to:
  /// **'Surah Al-Kahf'**
  String get sunnahKahf;

  /// Notification button that opens the tracker
  ///
  /// In en, this message translates to:
  /// **'Note the prayer'**
  String get reminderActionLogPrayer;

  /// Title of the page with every tool
  ///
  /// In en, this message translates to:
  /// **'All tools'**
  String get toolsTitle;

  /// Button beside the Home shortcuts
  ///
  /// In en, this message translates to:
  /// **'All tools'**
  String get toolsAll;

  /// Search field hint
  ///
  /// In en, this message translates to:
  /// **'Search for a tool or page'**
  String get toolsSearch;

  /// Empty search
  ///
  /// In en, this message translates to:
  /// **'Nothing found. Try another word.'**
  String get toolsNothing;

  /// Group of tools
  ///
  /// In en, this message translates to:
  /// **'Prayer and fasting'**
  String get toolsPrayer;

  /// Group of tools
  ///
  /// In en, this message translates to:
  /// **'Learning'**
  String get toolsLearning;

  /// Group of tools
  ///
  /// In en, this message translates to:
  /// **'More'**
  String get toolsMore;

  /// Title of the travel page
  ///
  /// In en, this message translates to:
  /// **'Travel mode'**
  String get travelTitle;

  /// Switch
  ///
  /// In en, this message translates to:
  /// **'I am travelling'**
  String get travelOn;

  /// Hint under the switch
  ///
  /// In en, this message translates to:
  /// **'You switch it on and off. The app does not follow your location or decide that you are a traveller.'**
  String get travelHint;

  /// Heading
  ///
  /// In en, this message translates to:
  /// **'Where you are'**
  String get travelHere;

  /// Heading
  ///
  /// In en, this message translates to:
  /// **'Home'**
  String get travelHome;

  /// Button
  ///
  /// In en, this message translates to:
  /// **'Set this place as home'**
  String get travelSetHome;

  /// Opens the travel topic of the Fortress of the Muslim
  ///
  /// In en, this message translates to:
  /// **'Travel supplications'**
  String get travelDuas;

  /// Hint while travelling
  ///
  /// In en, this message translates to:
  /// **'When you note a prayer in My progress you can say that you shortened or joined it.'**
  String get travelLogHint;

  /// How a prayer was prayed on a journey
  ///
  /// In en, this message translates to:
  /// **'Shortened'**
  String get travelShortened;

  /// How a prayer was prayed on a journey
  ///
  /// In en, this message translates to:
  /// **'Joined'**
  String get travelJoined;

  /// Title of the alarm's page
  ///
  /// In en, this message translates to:
  /// **'Fajr alarm'**
  String get fajrAlarmTitle;

  /// Switch
  ///
  /// In en, this message translates to:
  /// **'Turn the alarm on'**
  String get fajrAlarmOn;

  /// Under the switch
  ///
  /// In en, this message translates to:
  /// **'It rings at alarm volume until you stop it, and is separate from the adhan reminder.'**
  String get fajrAlarmHint;

  /// When it rings next
  ///
  /// In en, this message translates to:
  /// **'Next alarm: {when}'**
  String fajrAlarmNext(String when);

  /// No weekday is selected
  ///
  /// In en, this message translates to:
  /// **'Choose at least one day.'**
  String get fajrAlarmNoDays;

  /// Heading
  ///
  /// In en, this message translates to:
  /// **'Alarm time'**
  String get fajrAlarmWhen;

  /// Alarm time choice
  ///
  /// In en, this message translates to:
  /// **'At Fajr'**
  String get fajrAlarmAtFajr;

  /// Alarm time choice
  ///
  /// In en, this message translates to:
  /// **'Before Fajr'**
  String get fajrAlarmBeforeFajr;

  /// Alarm time choice
  ///
  /// In en, this message translates to:
  /// **'Before sunrise'**
  String get fajrAlarmBeforeSunrise;

  /// Minutes before Fajr or sunrise
  ///
  /// In en, this message translates to:
  /// **'{count} minutes earlier'**
  String fajrAlarmMinutes(String count);

  /// Heading of the weekday choices
  ///
  /// In en, this message translates to:
  /// **'Days'**
  String get fajrAlarmDays;

  /// Heading
  ///
  /// In en, this message translates to:
  /// **'Sound'**
  String get fajrAlarmSound;

  /// Alarm sound choice: a strong, insistent tone.
  ///
  /// In en, this message translates to:
  /// **'Loud alarm'**
  String get fajrAlarmLoud;

  /// Switch that raises the alarm volume while it rings.
  ///
  /// In en, this message translates to:
  /// **'Ring at full volume'**
  String get fajrAlarmFullVolume;

  /// What full volume does.
  ///
  /// In en, this message translates to:
  /// **'Rings at the loudest level even when the phone is on silent, then puts your volume back. Do Not Disturb may block it if it doesn’t allow alarms.'**
  String get fajrAlarmFullVolumeHint;

  /// Alarm sound
  ///
  /// In en, this message translates to:
  /// **'A short repeating tone'**
  String get fajrAlarmTone;

  /// Alarm sound
  ///
  /// In en, this message translates to:
  /// **'Fajr adhan, Malmö Mosque'**
  String get fajrAlarmAdhanFajr;

  /// Plays a sound
  ///
  /// In en, this message translates to:
  /// **'Listen'**
  String get fajrAlarmPreview;

  /// Stops the sample sound
  ///
  /// In en, this message translates to:
  /// **'Stop listening'**
  String get fajrAlarmStopPreview;

  /// Switch
  ///
  /// In en, this message translates to:
  /// **'Grow louder gradually'**
  String get fajrAlarmGradual;

  /// Under the gradual switch
  ///
  /// In en, this message translates to:
  /// **'Over half a minute'**
  String get fajrAlarmGradualHint;

  /// Heading
  ///
  /// In en, this message translates to:
  /// **'How to stop it'**
  String get fajrAlarmTask;

  /// Way to stop the alarm
  ///
  /// In en, this message translates to:
  /// **'A stop button'**
  String get fajrAlarmTaskNone;

  /// Way to stop the alarm
  ///
  /// In en, this message translates to:
  /// **'A sum'**
  String get fajrAlarmTaskMaths;

  /// Way to stop the alarm
  ///
  /// In en, this message translates to:
  /// **'Shake the phone'**
  String get fajrAlarmTaskShake;

  /// Way to stop the alarm
  ///
  /// In en, this message translates to:
  /// **'Type a short dhikr'**
  String get fajrAlarmTaskPhrase;

  /// Under the ways to stop
  ///
  /// In en, this message translates to:
  /// **'After a minute of ringing a plain stop button always appears.'**
  String get fajrAlarmTaskNote;

  /// Heading
  ///
  /// In en, this message translates to:
  /// **'Snoozes allowed'**
  String get fajrAlarmSnoozes;

  /// No snoozing
  ///
  /// In en, this message translates to:
  /// **'None'**
  String get fajrAlarmSnoozeNone;

  /// Under the snooze choices
  ///
  /// In en, this message translates to:
  /// **'Each snooze lasts {count} minutes'**
  String fajrAlarmSnoozeHint(String count);

  /// Switch
  ///
  /// In en, this message translates to:
  /// **'Ask me after I stop it'**
  String get fajrAlarmAwakeCheck;

  /// Under the switch
  ///
  /// In en, this message translates to:
  /// **'Asks after 5 minutes whether you are up, and rings once more if you do not answer within 3 minutes.'**
  String get fajrAlarmAwakeCheckHint;

  /// Button
  ///
  /// In en, this message translates to:
  /// **'Try the alarm now'**
  String get fajrAlarmTry;

  /// Under the trial button
  ///
  /// In en, this message translates to:
  /// **'It rings on this phone for one minute at most.'**
  String get fajrAlarmTryHint;

  /// No city yet
  ///
  /// In en, this message translates to:
  /// **'Choose your city so the time of Fajr is known.'**
  String get fajrAlarmNeedsCity;

  /// Permission notice
  ///
  /// In en, this message translates to:
  /// **'Notifications are off for the app, so the alarm\'s screen will not appear.'**
  String get fajrAlarmNeedsNotices;

  /// Permission notice
  ///
  /// In en, this message translates to:
  /// **'The alarm needs “Alarms & reminders” access: without it, it may be very late or not ring while the phone is locked.'**
  String get fajrAlarmNeedsExact;

  /// Permission notice
  ///
  /// In en, this message translates to:
  /// **'Without full-screen access the alarm shows as a notice with sound and does not open over the lock.'**
  String get fajrAlarmNeedsScreen;

  /// Volume notice
  ///
  /// In en, this message translates to:
  /// **'The phone\'s alarm volume is zero, so you will not hear it. Raise it in the sound settings.'**
  String get fajrAlarmNoVolume;

  /// Button that asks for a permission
  ///
  /// In en, this message translates to:
  /// **'Allow'**
  String get fajrAlarmAllow;

  /// Line on the ringing alarm
  ///
  /// In en, this message translates to:
  /// **'Prayer is better than sleep'**
  String get fajrAlarmRingingBody;

  /// Button on the ringing alarm
  ///
  /// In en, this message translates to:
  /// **'Stop the alarm'**
  String get fajrAlarmStop;

  /// Notification button when a task is set
  ///
  /// In en, this message translates to:
  /// **'Open the alarm'**
  String get fajrAlarmOpenTask;

  /// Button on the ringing alarm
  ///
  /// In en, this message translates to:
  /// **'Snooze for {count} minutes'**
  String fajrAlarmSnoozeFor(String count);

  /// Button shown after a minute
  ///
  /// In en, this message translates to:
  /// **'Stop without the task'**
  String get fajrAlarmStopAnyway;

  /// Wrong answer
  ///
  /// In en, this message translates to:
  /// **'Try again'**
  String get fajrAlarmTryAgain;

  /// Spoken name of a key
  ///
  /// In en, this message translates to:
  /// **'Delete a digit'**
  String get fajrAlarmDelete;

  /// Spoken name of a key
  ///
  /// In en, this message translates to:
  /// **'Confirm'**
  String get fajrAlarmConfirm;

  /// Task on the ringing alarm
  ///
  /// In en, this message translates to:
  /// **'Shake the phone until the number reaches zero'**
  String get fajrAlarmShakeHint;

  /// Task on the ringing alarm
  ///
  /// In en, this message translates to:
  /// **'Type'**
  String get fajrAlarmWriteHint;

  /// Short dhikr to type
  ///
  /// In en, this message translates to:
  /// **'La ilaha illa Allah'**
  String get fajrAlarmPhrase;

  /// Notification after the alarm
  ///
  /// In en, this message translates to:
  /// **'Are you up?'**
  String get fajrAlarmQuestion;

  /// Notification after the alarm
  ///
  /// In en, this message translates to:
  /// **'If you do not answer within 3 minutes the alarm rings again.'**
  String get fajrAlarmQuestionBody;

  /// Notification button
  ///
  /// In en, this message translates to:
  /// **'Yes, I am up'**
  String get fajrAlarmAwake;

  /// Title of the page that asks before anything is uploaded
  ///
  /// In en, this message translates to:
  /// **'Keep your progress in your account'**
  String get accountBackupTitle;

  /// Why the account copy is useful
  ///
  /// In en, this message translates to:
  /// **'Find your progress again on a new phone or a second device. Nothing is uploaded until you agree, and you can stop or delete it at any time.'**
  String get accountBackupBody;

  /// Heading of the list of what is uploaded
  ///
  /// In en, this message translates to:
  /// **'Kept in your account'**
  String get accountBackupKept;

  /// Item in the list of what is uploaded
  ///
  /// In en, this message translates to:
  /// **'The prayers, fasts, sunnahs and make-ups you note'**
  String get accountBackupWorship;

  /// Item in the list of what is uploaded
  ///
  /// In en, this message translates to:
  /// **'Academy: lessons, your answers and what you wrote in them, exam results and certificates'**
  String get accountBackupAcademy;

  /// Item in the list of what is uploaded
  ///
  /// In en, this message translates to:
  /// **'Quran: bookmarks and their notes, last position, khatma and memorization'**
  String get accountBackupQuran;

  /// Item in the list of what is uploaded
  ///
  /// In en, this message translates to:
  /// **'Your progress in adhkar, tasbih and journeys'**
  String get accountBackupAdhkar;

  /// Item in the list of what is uploaded
  ///
  /// In en, this message translates to:
  /// **'Hadith, fiqh and articles: favorites, what you read and what you memorize'**
  String get accountBackupReading;

  /// Item in the list of what is uploaded
  ///
  /// In en, this message translates to:
  /// **'Your name as shown in the app'**
  String get accountBackupName;

  /// Heading of the list of what stays on the phone
  ///
  /// In en, this message translates to:
  /// **'Never uploaded'**
  String get accountBackupNever;

  /// What stays on the phone
  ///
  /// In en, this message translates to:
  /// **'Your location and city, reminders and alarm, downloads, and display settings.'**
  String get accountBackupNeverBody;

  /// Separate switch for days noted with a valid excuse
  ///
  /// In en, this message translates to:
  /// **'Keep excused days too'**
  String get accountBackupExcuse;

  /// Hint under the excused days switch
  ///
  /// In en, this message translates to:
  /// **'They stay on this phone unless you turn this on.'**
  String get accountBackupExcuseHint;

  /// Plain statement of how the copy is protected
  ///
  /// In en, this message translates to:
  /// **'Each account sees only its own data, and it is encrypted on the way. It is not end-to-end encrypted: the app\'s operator could technically reach it.'**
  String get accountBackupProtection;

  /// Warning before joining a second account's progress
  ///
  /// In en, this message translates to:
  /// **'This phone\'s progress was kept in another account. If you agree, it is added to this one.'**
  String get accountBackupOther;

  /// Agrees to upload
  ///
  /// In en, this message translates to:
  /// **'Keep my progress'**
  String get accountBackupAgree;

  /// Declines to upload
  ///
  /// In en, this message translates to:
  /// **'Not now'**
  String get accountBackupLater;

  /// Opens the privacy page
  ///
  /// In en, this message translates to:
  /// **'Privacy policy'**
  String get accountPrivacyPolicy;

  /// Settings row while the account copy is on
  ///
  /// In en, this message translates to:
  /// **'Your progress is kept in your account'**
  String get accountSyncOn;

  /// Settings row while the account copy is off
  ///
  /// In en, this message translates to:
  /// **'Your progress is on this phone only'**
  String get accountSyncOff;

  /// Hint under the off row
  ///
  /// In en, this message translates to:
  /// **'Tap to keep it in your account.'**
  String get accountSyncOffHint;

  /// While the account copy is being brought up to date
  ///
  /// In en, this message translates to:
  /// **'Saving…'**
  String get accountSyncRunning;

  /// Before the first successful sync
  ///
  /// In en, this message translates to:
  /// **'Not saved yet.'**
  String get accountSyncNever;

  /// When the account copy was last brought up to date
  ///
  /// In en, this message translates to:
  /// **'Last saved: {when}'**
  String accountSyncLast(String when);

  /// After a sync that did not finish
  ///
  /// In en, this message translates to:
  /// **'Couldn’t save now. Your progress is on your phone and we will try again.'**
  String get accountSyncFailed;

  /// Runs a sync at once
  ///
  /// In en, this message translates to:
  /// **'Save now'**
  String get accountSyncNow;

  /// Turns the account copy off
  ///
  /// In en, this message translates to:
  /// **'Stop keeping it in the account'**
  String get accountSyncStop;

  /// Hint under the stop row
  ///
  /// In en, this message translates to:
  /// **'What was saved before stays in your account.'**
  String get accountSyncStopHint;

  /// The excused days switch needs a connection
  ///
  /// In en, this message translates to:
  /// **'Couldn’t reach your account, so nothing changed. Try again.'**
  String get accountExcuseFailed;

  /// Settings row and dialog for the user's name
  ///
  /// In en, this message translates to:
  /// **'Your name'**
  String get accountNameTitle;

  /// Where the name is used
  ///
  /// In en, this message translates to:
  /// **'Shown in the greeting and suggested on your certificates.'**
  String get accountNameHint;

  /// Saves the name
  ///
  /// In en, this message translates to:
  /// **'Save'**
  String get accountNameSave;

  /// Settings row that deletes the account
  ///
  /// In en, this message translates to:
  /// **'Delete account and data'**
  String get accountDelete;

  /// Title of the confirmation
  ///
  /// In en, this message translates to:
  /// **'Delete your account for good?'**
  String get accountDeleteTitle;

  /// Body of the confirmation
  ///
  /// In en, this message translates to:
  /// **'Your account and everything kept in it are deleted. This cannot be undone. Your progress stays on this phone.'**
  String get accountDeleteBody;

  /// Confirms the deletion
  ///
  /// In en, this message translates to:
  /// **'Delete for good'**
  String get accountDeleteConfirm;

  /// After the deletion
  ///
  /// In en, this message translates to:
  /// **'Your account and what it held are deleted.'**
  String get accountDeleteDone;

  /// The deletion did not happen
  ///
  /// In en, this message translates to:
  /// **'Couldn’t delete the account. Check your connection and try again.'**
  String get accountDeleteFailed;

  /// Closes a dialog
  ///
  /// In en, this message translates to:
  /// **'Cancel'**
  String get accountCancel;

  /// One-time invitation on the progress page
  ///
  /// In en, this message translates to:
  /// **'Don’t lose your progress with your phone'**
  String get accountInviteTitle;

  /// Body of the invitation
  ///
  /// In en, this message translates to:
  /// **'Keep it in your Google account. It is optional, and everything works without it.'**
  String get accountInviteBody;

  /// Greeting on Today when the user's name is known
  ///
  /// In en, this message translates to:
  /// **'Peace be upon you, {name}'**
  String homeGreetingName(String name);

  /// Privacy line on the progress page while the account copy is on
  ///
  /// In en, this message translates to:
  /// **'What you note here is yours alone. It is kept on your phone and in your account.'**
  String get logPrivateAccount;

  /// Hint under the excused day switch while those days are kept in the account
  ///
  /// In en, this message translates to:
  /// **'Its prayers are not counted as missed. Kept in your account, as you chose.'**
  String get logExcusedHintAccount;

  /// Title of the books section.
  ///
  /// In en, this message translates to:
  /// **'Books'**
  String get booksTitle;

  /// Under the books tile in the library.
  ///
  /// In en, this message translates to:
  /// **'PDF books to read offline'**
  String get booksSubtitle;

  /// Hint of the books search field.
  ///
  /// In en, this message translates to:
  /// **'Search by title or author'**
  String get booksSearch;

  /// Filter that shows every category of books.
  ///
  /// In en, this message translates to:
  /// **'All'**
  String get booksAll;

  /// Shown when the published list is empty.
  ///
  /// In en, this message translates to:
  /// **'There are no books now.'**
  String get booksNone;

  /// Shown when a search finds no book.
  ///
  /// In en, this message translates to:
  /// **'No matching book.'**
  String get booksNoMatch;

  /// No list was ever received.
  ///
  /// In en, this message translates to:
  /// **'The list of books could not be loaded. Connect to the internet, then try again.'**
  String get booksUnavailable;

  /// Button that repeats a failed action.
  ///
  /// In en, this message translates to:
  /// **'Try again'**
  String get booksRetry;

  /// Shown on the website.
  ///
  /// In en, this message translates to:
  /// **'Books are available in the phone app.'**
  String get booksPhoneOnly;

  /// The owner withdrew the book.
  ///
  /// In en, this message translates to:
  /// **'This book is no longer available.'**
  String get booksGone;

  /// The file of the book is on the device.
  ///
  /// In en, this message translates to:
  /// **'Saved on this phone'**
  String get booksSaved;

  /// Opens a saved book.
  ///
  /// In en, this message translates to:
  /// **'Read'**
  String get booksRead;

  /// Opens a book where it was left.
  ///
  /// In en, this message translates to:
  /// **'Continue from page {page}'**
  String booksContinue(String page);

  /// Downloads the book, then opens it.
  ///
  /// In en, this message translates to:
  /// **'Download and read ({size})'**
  String booksDownload(String size);

  /// Progress of a book's download.
  ///
  /// In en, this message translates to:
  /// **'Downloading: {percent}%'**
  String booksDownloading(String percent);

  /// Stops the download.
  ///
  /// In en, this message translates to:
  /// **'Stop'**
  String get booksStop;

  /// Deletes the saved file.
  ///
  /// In en, this message translates to:
  /// **'Remove from this phone'**
  String get booksRemove;

  /// Asks before the saved file is removed.
  ///
  /// In en, this message translates to:
  /// **'The file is removed. Your place in it stays saved.'**
  String get booksRemoveBody;

  /// Closes the question.
  ///
  /// In en, this message translates to:
  /// **'Cancel'**
  String get booksCancel;

  /// How long a book is.
  ///
  /// In en, this message translates to:
  /// **'{pages} pages'**
  String booksPages(String pages);

  /// The book is written in Arabic.
  ///
  /// In en, this message translates to:
  /// **'In Arabic'**
  String get booksLanguageAr;

  /// The book is written in English.
  ///
  /// In en, this message translates to:
  /// **'In English'**
  String get booksLanguageEn;

  /// Who holds the right to the book.
  ///
  /// In en, this message translates to:
  /// **'Rights: {holder}'**
  String booksRights(String holder);

  /// The page that is open.
  ///
  /// In en, this message translates to:
  /// **'Page {page} of {pages}'**
  String booksPage(String page, String pages);

  /// Opens the choice of a page.
  ///
  /// In en, this message translates to:
  /// **'Go to page'**
  String get booksGoTo;

  /// One page of the book failed.
  ///
  /// In en, this message translates to:
  /// **'This page could not be shown.'**
  String get booksPageFailed;

  /// The saved file cannot be opened.
  ///
  /// In en, this message translates to:
  /// **'The saved file is damaged. Remove it and download it again.'**
  String get booksDamaged;

  /// Replaces a damaged file.
  ///
  /// In en, this message translates to:
  /// **'Remove and download again'**
  String get booksReload;

  /// The download needs more space.
  ///
  /// In en, this message translates to:
  /// **'There is not enough space on this phone.'**
  String get booksNoSpace;

  /// The digest did not match.
  ///
  /// In en, this message translates to:
  /// **'The file arrived damaged and was not kept. Try again.'**
  String get booksBadDownload;

  /// The connection failed.
  ///
  /// In en, this message translates to:
  /// **'The download was interrupted. Try again and it goes on from there.'**
  String get booksNoConnection;

  /// Another download is running.
  ///
  /// In en, this message translates to:
  /// **'Wait for the present download to finish.'**
  String get booksBusy;

  /// Settings row and page title for signing in, or making an account, with an email and a password
  ///
  /// In en, this message translates to:
  /// **'Sign in with email'**
  String get accountEmailSignIn;

  /// Row that shows the address of an account made with an email and a password
  ///
  /// In en, this message translates to:
  /// **'Email account'**
  String get accountEmailAccount;

  /// Label of the email field
  ///
  /// In en, this message translates to:
  /// **'Email'**
  String get accountEmail;

  /// Label of the password field
  ///
  /// In en, this message translates to:
  /// **'Password'**
  String get accountPassword;

  /// Under the password field while making an account
  ///
  /// In en, this message translates to:
  /// **'At least 8 characters.'**
  String get accountPasswordHint;

  /// Shown when signing in without a password
  ///
  /// In en, this message translates to:
  /// **'Enter your password.'**
  String get accountPasswordMissing;

  /// Button that shows the typed password
  ///
  /// In en, this message translates to:
  /// **'Show password'**
  String get accountPasswordShow;

  /// Button that hides the typed password
  ///
  /// In en, this message translates to:
  /// **'Hide password'**
  String get accountPasswordHide;

  /// Button that signs in with the email and password
  ///
  /// In en, this message translates to:
  /// **'Sign in'**
  String get accountEnter;

  /// Button that makes an account with the email and password
  ///
  /// In en, this message translates to:
  /// **'Create account'**
  String get accountCreate;

  /// Switches the form to signing in
  ///
  /// In en, this message translates to:
  /// **'I have an account'**
  String get accountHaveOne;

  /// Switches the form to making an account
  ///
  /// In en, this message translates to:
  /// **'I don’t have an account'**
  String get accountNeedOne;

  /// Sends a message that sets a new password
  ///
  /// In en, this message translates to:
  /// **'Forgot your password?'**
  String get accountForgot;

  /// After asking for a new password; it does not say whether the account exists
  ///
  /// In en, this message translates to:
  /// **'If this email has an account, you will get a message to choose a new password. Check your spam folder too.'**
  String get accountResetSent;

  /// Sign-in was refused
  ///
  /// In en, this message translates to:
  /// **'The email or password is not right. If you sign in with Google, use the Google button.'**
  String get accountWrongDetails;

  /// Making an account with an address that has one
  ///
  /// In en, this message translates to:
  /// **'This email already has an account. Sign in with it.'**
  String get accountEmailTaken;

  /// The address is not written like an email address
  ///
  /// In en, this message translates to:
  /// **'Enter a valid email.'**
  String get accountBadEmail;

  /// The new password is too short or too easy
  ///
  /// In en, this message translates to:
  /// **'Choose a password of at least 8 characters that is hard to guess.'**
  String get accountWeakPassword;

  /// An account request could not reach the server
  ///
  /// In en, this message translates to:
  /// **'You are offline. Try again.'**
  String get accountOffline;

  /// The server asks to wait
  ///
  /// In en, this message translates to:
  /// **'Too many tries. Wait a little and try again.'**
  String get accountTooManyTries;

  /// Any other failed account request
  ///
  /// In en, this message translates to:
  /// **'That did not work. Try again.'**
  String get accountProblem;

  /// Row shown until the address of a new account is confirmed
  ///
  /// In en, this message translates to:
  /// **'Confirm your email'**
  String get accountConfirmTitle;

  /// Explains the confirmation message
  ///
  /// In en, this message translates to:
  /// **'We sent you a message with a link. Open it, then come back to the app. Nothing is kept in your account before that.'**
  String get accountConfirmBody;

  /// Button that checks whether the address was confirmed
  ///
  /// In en, this message translates to:
  /// **'I confirmed it'**
  String get accountConfirmDone;

  /// Button that sends the confirmation message again
  ///
  /// In en, this message translates to:
  /// **'Send the message again'**
  String get accountConfirmAgain;

  /// After sending the confirmation message again
  ///
  /// In en, this message translates to:
  /// **'The message was sent. Check your spam folder too.'**
  String get accountConfirmSent;

  /// The user says it is confirmed, but it is not
  ///
  /// In en, this message translates to:
  /// **'Your email is not confirmed yet. Open the link in the message first.'**
  String get accountNotConfirmed;

  /// Above the password field in the delete account dialog
  ///
  /// In en, this message translates to:
  /// **'Enter your password to confirm.'**
  String get accountDeletePassword;

  /// In the delete account dialog for a Google account
  ///
  /// In en, this message translates to:
  /// **'Google will ask you to choose your account again first.'**
  String get accountDeleteGoogle;

  /// Welcome page: opens the email and password form
  ///
  /// In en, this message translates to:
  /// **'Continue with email'**
  String get firstRunWithEmail;

  /// Welcome page: closes the email and password form
  ///
  /// In en, this message translates to:
  /// **'Other ways'**
  String get firstRunOtherWays;

  /// Wird page before any set is chosen
  ///
  /// In en, this message translates to:
  /// **'No sets chosen yet. Turn one on below to start your wird.'**
  String get adhkarWirdEmpty;

  /// Wird tile before any set is chosen
  ///
  /// In en, this message translates to:
  /// **'Choose your sets'**
  String get adhkarWirdChoose;

  /// Daily reading: shows the rest of the wird's page buttons
  ///
  /// In en, this message translates to:
  /// **'More pages (+{count})'**
  String dailyReadingMorePages(String count);

  /// A lesson's link to a Quran verse
  ///
  /// In en, this message translates to:
  /// **'Surah {surah}, verse {ayah}'**
  String academyLinkVerse(String surah, String ayah);

  /// A wait of this many minutes
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 minute} other{{count} minutes}}'**
  String durationMinutes(int count);

  /// A wait of this many hours
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 hour} other{{count} hours}}'**
  String durationHours(int count);

  /// Hours then minutes
  ///
  /// In en, this message translates to:
  /// **'{hours} {minutes}'**
  String durationBoth(String hours, String minutes);

  /// The next prayer falls on the following day
  ///
  /// In en, this message translates to:
  /// **'{prayer} tomorrow'**
  String prayerTomorrow(String prayer);

  /// Under the Fajr sunnah
  ///
  /// In en, this message translates to:
  /// **'Two rak\'ahs before Fajr'**
  String get sunnahHintFajr;

  /// Under Duha
  ///
  /// In en, this message translates to:
  /// **'Two rak\'ahs or more, after sunrise'**
  String get sunnahHintDuha;

  /// Under the Dhuhr sunnah
  ///
  /// In en, this message translates to:
  /// **'Four before Dhuhr, two after'**
  String get sunnahHintDhuhr;

  /// Under the Maghrib sunnah
  ///
  /// In en, this message translates to:
  /// **'Two rak\'ahs after Maghrib'**
  String get sunnahHintMaghrib;

  /// Under the Isha sunnah
  ///
  /// In en, this message translates to:
  /// **'Two rak\'ahs after Isha'**
  String get sunnahHintIsha;

  /// Under Witr
  ///
  /// In en, this message translates to:
  /// **'Your last prayer of the night'**
  String get sunnahHintWitr;

  /// Under the night prayer
  ///
  /// In en, this message translates to:
  /// **'The last third of the night'**
  String get sunnahHintNight;

  /// Under Surah Al-Kahf
  ///
  /// In en, this message translates to:
  /// **'On Friday'**
  String get sunnahHintKahf;

  /// Title of the source popup
  ///
  /// In en, this message translates to:
  /// **'Source'**
  String get sunnahSourceTitle;

  /// Settings entry and page title
  ///
  /// In en, this message translates to:
  /// **'Sources and licences'**
  String get sourcesTitle;

  /// Under the sources entry
  ///
  /// In en, this message translates to:
  /// **'Where the text, recitations and recordings come from'**
  String get sourcesSubtitle;

  /// Heading on the sources page
  ///
  /// In en, this message translates to:
  /// **'Adhan recordings'**
  String get sourcesAdhan;

  /// Button on a lesson not yet begun
  ///
  /// In en, this message translates to:
  /// **'Start the lesson'**
  String get academyStartLesson;

  /// Button to a track not yet begun
  ///
  /// In en, this message translates to:
  /// **'Start {track}'**
  String academyStartTrack(String track);

  /// Turns the certificate preview
  ///
  /// In en, this message translates to:
  /// **'Rotate'**
  String get academyRotateCertificate;

  /// Under the Qur’anic supplications card
  ///
  /// In en, this message translates to:
  /// **'Supplications from the Qur’an'**
  String get duaSubtitle;

  /// Countdown outside Ramadan
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 day to Ramadan} other{{count} days to Ramadan}}'**
  String ramadanDaysLeft(int count);

  /// Card on the Ramadan page
  ///
  /// In en, this message translates to:
  /// **'Make-up fasts'**
  String get ramadanQadaTitle;

  /// Fasts still owed
  ///
  /// In en, this message translates to:
  /// **'{count, plural, =1{1 day to make up} other{{count} days to make up}}'**
  String ramadanQadaOwed(int count);

  /// When nothing is recorded
  ///
  /// In en, this message translates to:
  /// **'Record the days you owe and follow them'**
  String get ramadanQadaNone;

  /// Title of the coming timetable
  ///
  /// In en, this message translates to:
  /// **'Next Ramadan’s imsakiya'**
  String get ramadanNextImsakiya;

  /// Under the percentage in the ring over the wait for the next prayer
  ///
  /// In en, this message translates to:
  /// **'passed'**
  String get prayerWaitPassed;

  /// First tab of the progress page
  ///
  /// In en, this message translates to:
  /// **'My record'**
  String get progressLogTab;

  /// Key under the month
  ///
  /// In en, this message translates to:
  /// **'Ring: prayers noted'**
  String get logLegendPrayers;

  /// Key under the month
  ///
  /// In en, this message translates to:
  /// **'Dot: fasting'**
  String get logLegendFast;

  /// Key under the month
  ///
  /// In en, this message translates to:
  /// **'Fill: chosen day'**
  String get logLegendSelected;

  /// Key under the last thirty days
  ///
  /// In en, this message translates to:
  /// **'Each square is a day. The darker it is, the more pages you read.'**
  String get statsLast30Key;
}

class _AppLocalizationsDelegate
    extends LocalizationsDelegate<AppLocalizations> {
  const _AppLocalizationsDelegate();

  @override
  Future<AppLocalizations> load(Locale locale) {
    return SynchronousFuture<AppLocalizations>(lookupAppLocalizations(locale));
  }

  @override
  bool isSupported(Locale locale) =>
      <String>['ar', 'en'].contains(locale.languageCode);

  @override
  bool shouldReload(_AppLocalizationsDelegate old) => false;
}

AppLocalizations lookupAppLocalizations(Locale locale) {
  // Lookup logic when only language code is specified.
  switch (locale.languageCode) {
    case 'ar':
      return AppLocalizationsAr();
    case 'en':
      return AppLocalizationsEn();
  }

  throw FlutterError(
    'AppLocalizations.delegate failed to load unsupported locale "$locale". This is likely '
    'an issue with the localizations generation tool. Please file an issue '
    'on GitHub with a reproducible sample app and the gen-l10n configuration '
    'that was used.',
  );
}
