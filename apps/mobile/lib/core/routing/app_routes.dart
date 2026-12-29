/// Route paths. Keep them stable: they double as deep-link paths.
abstract final class AppRoutes {
  // Tab roots (one StatefulShellBranch each, in navigation order).
  static const String home = '/home';
  static const String minbar = '$home/minbar';
  static const String libraryMinbar = '$library/minbar';

  /// The owner's gallery of parts, open during a private preview only.
  static const String lookGallery = '/preview/look';
  static const String quran = '/quran';
  static const String academy = '/academy';
  static String academyLevel(String level) => '/academy/level/$level';
  static String academyTrack(String level, String track) =>
      '/academy/track/$level/$track';
  static String academyLesson(String id) => '/academy/lesson/$id';
  static const String academyProgress = '/academy/progress';
  static const String academyReview = '/academy/review';
  static String academyQuiz(String lessonId) => '/academy/quiz/$lessonId';
  static String academyExam(String examId) => '/academy/exam/$examId';

  /// A level or a subject the owner made in the dashboard.
  static String academyMade(String id) => '/academy/level/$id';
  static const String library = '/library';

  /// Parent path of the prayer pages, Adhkar, the daily reading and the
  /// tools. It is no longer a tab: the prayer hub, prayer times and Qibla
  /// open from Home, and keep these paths for widgets, reminders and links.
  static const String worship = '/worship';

  /// Old parent of lessons and prophet stories; now redirects to [library].
  static const String learning = '/learning';

  // Quran
  static const String mushaf = '$quran/read';
  static const String recitations = '$quran/recitations';
  static const String tafsir = '$quran/tafsir';
  static const String tafsirJourney = '$quran/tafsir-journey';

  // Worship
  static const String prayerTimes = '$worship/prayer-times';
  static const String prayerMonth = '$prayerTimes/month';

  /// The user's own prayer and fasting log.
  static const String progress = '$worship/progress';

  /// The user's own journey: both timetables, qibla and travel supplications.
  static const String travel = '$worship/travel';

  /// The optional alarm for Fajr.
  static const String fajrAlarm = '$worship/fajr-alarm';
  static const String qibla = '$worship/qibla';
  static const String adhkar = '$worship/adhkar';
  static const String morningAdhkar = '$adhkar/morning';
  static const String listeningDuas = '$adhkar/listen';
  static const String quranDuas = '$adhkar/quran-duas';

  /// One remembrance group by its catalog id, e.g. `evening`.
  static String adhkarGroup(String id) => '$adhkar/group/$id';
  static const String dailyReading = '$worship/daily-reading';
  static const String ramadan = '$worship/ramadan';
  static const String tasbih = '$worship/tasbih';
  static const String cairoRadio = '$worship/cairo-radio';

  // Faith journeys (in the Home branch, so the dock stays)
  static const String journeys = '/journeys';
  static String journey(String id) => '$journeys/$id';

  /// The sessions of a journey the app shows with its shared screens.
  static String journeyPlan(String id) => '$journeys/$id/plan';
  static String journeySession(String id, String session) =>
      '$journeys/$id/session/$session';

  // Library
  static const String hadith = '$library/hadith';
  static const String fiqh = '$library/fiqh';
  static const String articles = '$library/articles';
  static const String names = '$library/names';

  /// PDF books the owner published, in the phone app.
  static const String books = '$library/books';
  static String book(String id) => '$books/$id';

  /// A section added on the dashboard, by its id.
  static String librarySection(String id) => '$library/s/$id';

  // Learning (under the library, so Back from them returns there)
  static const String lessons = '$library/lessons';
  static const String stories = '$library/prophet-stories';

  // Full-screen (outside the tab shell)
  static const String settings = '/settings';

  /// Asks before any progress is kept in the user's account.
  static const String accountBackup = '$settings/account';

  /// Signs in, or makes an account, with an email and a password.
  static const String accountEmail = '$settings/account/email';
  static const String search = '/search';
  static const String memorize = '/memorize';
  static const String stats = '/stats';

  /// Every tool on one page.
  static const String tools = '/tools';
  static const String zakat = '/zakat';
  static const String reminders = '$settings/reminders';
  static const String downloads = '$settings/downloads';
  static const String feedback = '$settings/feedback';
  static const String widgetContent = '/widget-content';

  /// Safe destination for a route disabled by signed remote configuration.
  static const String unavailable = '/unavailable';

  /// Tab roots in navigation order.
  static const List<String> tabs = [home, quran, adhkar, academy, library];

  static String verse(int surah, int ayah) => Uri(
    path: quran,
    queryParameters: {'surah': '$surah', 'ayah': '$ayah'},
  ).toString();
}
