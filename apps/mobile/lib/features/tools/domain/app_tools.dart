/// Every place in the app a person may look for by name: the tools page lists
/// them in groups, and the app-wide search offers the same ones.
library;

import 'package:material_ui/material_ui.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/localization/app_locales.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../journeys/application/journeys_catalog.dart';

enum ToolGroup { prayer, quran, remembrance, learning, more }

class AppTool {
  const AppTool({
    required this.id,
    required this.group,
    required this.route,
    required this.icon,
    required this.label,
    this.push = true,
    this.feature,
    this.phoneOnly = false,
    this.webOnly = false,
    this.words = const [],
  });

  /// Stable: the dashboard hides search results by it.
  final String id;
  final ToolGroup group;
  final String route;
  final IconData icon;
  final String Function(AppLocalizations) label;

  /// Pushed over the current page, or opened as its own tab page.
  final bool push;

  /// The dashboard switch that hides it, if any.
  final AppFeature? feature;

  /// Needs the phone app; the website leaves it out.
  final bool phoneOnly;

  /// Has its own entry on the website only; the phone app reaches it from
  /// another tool's page.
  final bool webOnly;

  /// Other words people type for it, in either language.
  final List<String> words;
}

final List<AppTool> appTools = [
  for (final tool in _all)
    if (phoneOnlyFeatures ? !tool.webOnly : !tool.phoneOnly) tool,
];

final _all = [
  AppTool(
    id: 'prayer',
    group: ToolGroup.prayer,
    route: AppRoutes.prayerTimes,
    icon: Icons.schedule,
    label: (l) => l.sectionPrayerTimesTitle,
    words: ['أذان', 'صلاة', 'adhan', 'salah'],
  ),
  AppTool(
    id: 'prayer-month',
    group: ToolGroup.prayer,
    route: AppRoutes.prayerMonth,
    icon: Icons.calendar_month_outlined,
    label: (l) => l.prayerMonthTitle,
    words: ['جدول', 'إمساكية', 'timetable'],
  ),
  AppTool(
    id: 'qibla',
    group: ToolGroup.prayer,
    route: AppRoutes.qibla,
    icon: Icons.explore_outlined,
    label: (l) => l.sectionQiblaTitle,
    feature: AppFeature.qibla,
    words: ['الكعبة', 'بوصلة', 'compass', 'Kaaba'],
  ),
  AppTool(
    id: 'progress',
    group: ToolGroup.prayer,
    route: AppRoutes.progress,
    icon: Icons.checklist_rtl_outlined,
    label: (l) => l.logProgressTitle,
    feature: AppFeature.stats,
    phoneOnly: true,
    words: [
      'متتبع',
      'قضاء',
      'صيام',
      'سنن',
      'إحصائيات',
      'tracker',
      'fasting',
      'qada',
      'statistics',
    ],
  ),
  AppTool(
    id: 'fajr-alarm',
    group: ToolGroup.prayer,
    route: AppRoutes.fajrAlarm,
    icon: Icons.alarm_outlined,
    label: (l) => l.fajrAlarmTitle,
    phoneOnly: true,
    words: ['منبه', 'صحيان', 'استيقاظ', 'alarm', 'wake'],
  ),
  AppTool(
    id: 'travel',
    group: ToolGroup.prayer,
    route: AppRoutes.travel,
    icon: Icons.luggage_outlined,
    label: (l) => l.travelTitle,
    words: ['مسافر', 'قصر', 'جمع', 'journey', 'shorten'],
  ),
  AppTool(
    id: 'ramadan',
    group: ToolGroup.prayer,
    route: AppRoutes.ramadan,
    icon: Icons.nightlight_outlined,
    label: (l) => l.ramadanTitle,
    feature: AppFeature.ramadan,
    words: ['صيام', 'سحور', 'إفطار', 'suhoor', 'iftar'],
  ),
  AppTool(
    id: 'mushaf',
    group: ToolGroup.quran,
    route: AppRoutes.quran,
    push: false,
    icon: Icons.menu_book_outlined,
    label: (l) => l.navQuran,
    words: ['مصحف', 'قرآن', 'سورة', 'mushaf', 'surah'],
  ),
  AppTool(
    id: 'wird',
    group: ToolGroup.quran,
    route: AppRoutes.dailyReading,
    icon: Icons.bookmark_outline,
    label: (l) => l.dailyReadingTitle,
    feature: AppFeature.khatma,
    words: ['ختمة', 'khatma'],
  ),
  AppTool(
    id: 'memorize',
    group: ToolGroup.quran,
    route: AppRoutes.memorize,
    icon: Icons.psychology_outlined,
    label: (l) => l.memorizeTitle,
    feature: AppFeature.memorize,
    words: ['حفظ', 'مراجعة', 'hifz'],
  ),
  AppTool(
    id: 'radio',
    group: ToolGroup.quran,
    route: AppRoutes.cairoRadio,
    icon: Icons.radio_outlined,
    label: (l) => l.radioTitle,
    feature: AppFeature.radio,
  ),
  AppTool(
    id: 'morning',
    group: ToolGroup.remembrance,
    route: AppRoutes.morningAdhkar,
    push: false,
    icon: Icons.wb_twilight,
    label: (l) => l.homeMorning,
  ),
  AppTool(
    id: 'adhkar',
    group: ToolGroup.remembrance,
    route: AppRoutes.adhkar,
    push: false,
    icon: Icons.spa_outlined,
    label: (l) => l.navAdhkar,
    words: ['حصن المسلم', 'المساء', 'النوم', 'evening', 'sleep'],
  ),
  AppTool(
    id: 'tasbih',
    group: ToolGroup.remembrance,
    route: AppRoutes.tasbih,
    icon: Icons.touch_app_outlined,
    label: (l) => l.tasbihTitle,
    feature: AppFeature.tasbih,
    words: ['سبحة', 'تسبيح', 'counter'],
  ),
  AppTool(
    id: 'duas',
    group: ToolGroup.remembrance,
    route: AppRoutes.quranDuas,
    push: false,
    icon: Icons.volunteer_activism_outlined,
    label: (l) => l.duaTitle,
    words: ['دعاء', 'dua'],
  ),
  AppTool(
    id: 'names',
    group: ToolGroup.remembrance,
    route: AppRoutes.names,
    push: false,
    icon: Icons.auto_awesome_outlined,
    label: (l) => l.namesTitle,
  ),
  AppTool(
    id: 'academy',
    group: ToolGroup.learning,
    route: AppRoutes.academy,
    push: false,
    icon: Icons.school_outlined,
    label: (l) => l.navAcademy,
    words: ['دروس', 'lessons'],
  ),
  AppTool(
    id: 'hadith',
    group: ToolGroup.learning,
    route: AppRoutes.hadith,
    push: false,
    icon: Icons.format_quote_outlined,
    label: (l) => l.sectionHadithTitle,
    feature: AppFeature.hadith,
  ),
  AppTool(
    id: 'fiqh',
    group: ToolGroup.learning,
    route: AppRoutes.fiqh,
    push: false,
    icon: Icons.balance_outlined,
    label: (l) => l.sectionFiqhTitle,
    words: ['أحكام', 'rulings'],
  ),
  AppTool(
    id: 'stories',
    group: ToolGroup.learning,
    route: AppRoutes.stories,
    push: false,
    icon: Icons.auto_stories_outlined,
    label: (l) => l.sectionStoriesTitle,
    feature: AppFeature.stories,
  ),
  if (journeysHomeEnabled)
    AppTool(
      id: 'journeys',
      group: ToolGroup.learning,
      route: AppRoutes.journeys,
      // It lives in Home's branch, so the dock stays.
      push: false,
      icon: Icons.route_outlined,
      label: (l) => l.toolsJourneys,
      words: ['رحلة', 'ختمة', 'journey'],
    ),
  AppTool(
    id: 'zakat',
    group: ToolGroup.more,
    route: AppRoutes.zakat,
    icon: Icons.calculate_outlined,
    label: (l) => l.zakatTitle,
    feature: AppFeature.zakat,
    words: ['ذهب', 'مال', 'gold'],
  ),
  AppTool(
    id: 'stats',
    group: ToolGroup.more,
    route: AppRoutes.stats,
    icon: Icons.insights_outlined,
    label: (l) => l.statsTitle,
    feature: AppFeature.stats,
    // On the phone it is the second half of «تقدمي».
    webOnly: true,
  ),
  AppTool(
    id: 'reminders',
    group: ToolGroup.more,
    route: AppRoutes.reminders,
    icon: Icons.notifications_none,
    label: (l) => l.remindersTitle,
    phoneOnly: true,
    words: ['أذان', 'تنبيه', 'إشعار', 'notification', 'adhan'],
  ),
  AppTool(
    id: 'downloads',
    group: ToolGroup.more,
    route: AppRoutes.downloads,
    icon: Icons.download_for_offline_outlined,
    label: (l) => l.downloadsTitle,
    phoneOnly: true,
    words: ['بدون إنترنت', 'offline'],
  ),
  AppTool(
    id: 'settings',
    group: ToolGroup.more,
    route: AppRoutes.settings,
    icon: Icons.settings_outlined,
    label: (l) => l.settingsTitle,
    words: ['لغة', 'مظهر', 'language', 'theme'],
  ),
];
