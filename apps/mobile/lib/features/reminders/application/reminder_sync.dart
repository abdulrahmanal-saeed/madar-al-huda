import 'dart:async';
import 'dart:io';
import 'dart:math' as math;

import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';
import 'package:path_provider/path_provider.dart';

import '../../../app/app_router.dart';
import '../../../core/audio/devotional_recording.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/library_defaults.dart';
import '../../../core/localization/app_locales.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/app_screen.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/storage/key_value_store.dart';
import '../../../core/storage/storage_providers.dart';
import '../../adhkar/data/quran_dua_index.dart';
import '../../hadith/data/hadith_app_data.dart';
import '../../hadith/data/hadith_repository.dart';
import '../../hadith/domain/hadith_day.dart';
import '../../home/data/daily_duas.dart';
import '../../journeys/application/journeys_catalog.dart';
import '../../journeys/data/journeys_store.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../prayer/presentation/next_prayer_card.dart' as prayer_card;
import '../../quran/data/mushaf_edition.dart';
import '../../worship/application/worship_location.dart';
import '../../worship/data/daily_reading_plan.dart';
import '../../worship/data/khatma.dart';
import '../data/reminder_scheduler.dart';
import '../domain/reminder_plan.dart';
import 'reminder_settings_controller.dart';

/// Keeps the scheduled reminders in step with the settings, the location
/// and the language, and routes taps on a reminder into the app.
///
/// Reminders are planned a week ahead; the plan is renewed whenever an
/// input changes and when the app returns after a few hours.
class ReminderSync extends ConsumerStatefulWidget {
  const ReminderSync({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<ReminderSync> createState() => _ReminderSyncState();
}

class _ReminderSyncState extends ConsumerState<ReminderSync> {
  static const _renewAfter = Duration(hours: 6);

  Future<void>? _started;
  Future<void> _audioCache = Future.value();
  Timer? _debounce;
  String? _planned;
  DateTime? _plannedAt;
  Duration? _plannedOffset;
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(
      onResume: () {
        final at = _plannedAt;
        final now = DateTime.now();
        if (at != null &&
            reminderPlanIsStale(
              plannedAt: at,
              plannedOffset: _plannedOffset,
              now: now,
              renewAfter: _renewAfter,
            )) {
          _planned = null;
          if (mounted) setState(() {});
        } else if (mounted && ref.read(reminderSettingsProvider).journeys) {
          // Journey progress is not watched; read it again so a session
          // finished today drops today's reminder.
          setState(() {});
        }
      },
    );
    _started = _start();
  }

  Future<void> _start() async {
    final scheduler = ref.read(reminderSchedulerProvider);
    try {
      final route = await scheduler.start(_open);
      if (route != null) {
        WidgetsBinding.instance.addPostFrameCallback((_) => _open(route));
      }
    } on Object catch (error, stack) {
      FlutterError.reportError(
        FlutterErrorDetails(exception: error, stack: stack),
      );
    }
  }

  void _planAgain() {
    if (mounted) setState(() => _planned = null);
  }

  void _open(String route) {
    if (!mounted) return;
    ref.read(appRouterProvider).go(route);
  }

  /// Titles of the hadiths the next days will show. A day whose hadith cannot
  /// be read is left out.
  Future<Map<String, String>> _hadithTitles(
    List<String> ids,
    String language,
  ) async {
    if (ids.isEmpty) return const {};
    try {
      final repository = await ref.read(hadithRepositoryProvider.future);
      final today = DateTime.now();
      final titles = <String, String>{};
      for (var day = 0; day < 33; day++) {
        final id = hadithOfTheDay(
          DateTime(today.year, today.month, today.day + day),
          ids,
        );
        if (id == null || titles.containsKey(id)) continue;
        final record = await repository.hadith(id);
        if (record == null) continue;
        final title = record.title.pick(language).isNotEmpty
            ? record.title.pick(language)
            : record.text.pick(language);
        titles[id] = title.length > 140 ? '${title.substring(0, 140)}…' : title;
      }
      return titles;
    } on Object {
      return const {};
    }
  }

  /// Hadith cards due on each of the next [days] days.
  Future<List<int>> _reviewsDue(int days) async {
    final today = DateTime.now();
    final counts = List.filled(days, 0);
    try {
      final hadith = await ref.read(hadithProgressStoreProvider.future);
      for (var day = 0; day < days; day++) {
        final at = DateTime(today.year, today.month, today.day + day, 12);
        counts[day] = (await hadith?.dueForReview(at))?.length ?? 0;
      }
    } on Object {
      // Without the stores there is nothing to remind of.
    }
    return counts;
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _lifecycle.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final settings = ref.watch(reminderSettingsProvider);
    final place = ref.watch(prayerPlaceProvider);
    final hanafi = ref.watch(hanafiAsrProvider);
    final iqama = ref.watch(iqamaOffsetsProvider);
    final hijriAdjust = ref.watch(hijriAdjustProvider);
    // Prayer notifications show a verse too, so they need the Mushaf text.
    final edition =
        settings.dailyDua ||
            settings.duaEveryHours > 0 ||
            settings.adhan ||
            settings.beforePrayer ||
            settings.ayahOfDay
        ? ref.watch(mushafEditionProvider).asData?.value
        : null;
    final verseRefs = ref.watch(appSettingsProvider).prayerVerses;
    final needsDua = settings.dailyDua || settings.duaEveryHours > 0;
    final dailyDuas = needsDua
        ? ref.watch(dailyDuasProvider).asData?.value ?? bundledDailyDuas
        : const <DailyDua>[];
    final recordings = needsDua
        ? ref.watch(dailyDuaRecordingsProvider)
        : const <String, DevotionalRecording>{};
    final sounds = {
      for (final entry in recordings.entries)
        entry.key: entry.value.url.queryParameters['library_media']!,
    };
    final hadithIds = settings.hadithOfDay
        ? ref.watch(hadithDayCandidatesProvider).asData?.value ??
              const <String>[]
        : const <String>[];
    final readingPlan = settings.wird
        ? ref.watch(dailyReadingPlanProvider)
        : null;
    final khatma = settings.wird ? ref.watch(khatmaGoalProvider) : null;
    final readingLog = settings.wird || settings.streak
        ? ref.watch(readingLogProvider)
        : const <String, int>{};
    final reviewVersion = settings.review
        ? ref.watch(hadithProgressVersionProvider)
        : null;
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final lines = ref.watch(
      libraryDefaultsProvider.select((d) => d.reminders.texts),
    );
    final journeyVersion = settings.journeys
        ? ref.watch(journeyProgressVersionProvider)
        : null;
    final journey = settings.journeys && journeysHomeEnabled
        ? journeyReminder(
            ref.watch(journeyCatalogProvider),
            ref.read(keyValueStoreProvider),
            ref.read(journeysStoreProvider),
            DateTime.now(),
            language,
          )
        : null;
    final signature = [
      settings.encode(),
      '$lines',
      '$verseRefs',
      place?.point.latitude,
      place?.point.longitude,
      place?.timeZone,
      place?.method.name,
      hanafi,
      iqama,
      language,
      edition != null,
      '$dailyDuas',
      '$sounds',
      hadithIds.length,
      hadithIds.join(',').hashCode,
      readingPlan,
      khatma?.days,
      khatma?.start,
      readingLog.pagesOn(DateTime.now()),
      readingLog.streak(DateTime.now()),
      reviewVersion,
      journeyVersion,
      journey?.dueByDay.join(','),
      journey?.route,
    ].join('|');
    if (signature != _planned) {
      _planned = signature;
      _debounce?.cancel();
      _debounce = Timer(const Duration(seconds: 1), () async {
        await _started;
        if (!mounted) return;
        String? deviceZone;
        if (!kIsWeb &&
            defaultTargetPlatform == TargetPlatform.android &&
            place == null) {
          try {
            deviceZone = await worshipAlarms.invokeMethod<String>('zone');
          } catch (_) {}
        }
        if (!mounted || signature != _planned) return;
        final hadithTitles = await _hadithTitles(hadithIds, language);
        if (!mounted || signature != _planned) return;
        final reviews = settings.review ? await _reviewsDue(7) : const <int>[];
        if (!mounted || signature != _planned) return;
        final today = DateTime.now();
        final reminders = planReminders(
          settings: settings,
          scheduleOn: place == null
              ? null
              : (day) => PrayerSchedule.calculate(
                  place: place,
                  now: day,
                  hanafi: hanafi,
                ),
          deviceZone: deviceZone == null
              ? null
              : PrayerSchedule.zone(deviceZone),
          now: DateTime.now(),
          texts: L10nReminderTexts(l10n, language, lines),
          duas: [
            for (final dua in dailyDuas)
              (
                text: language == 'ar' ? dua.ar : dua.en,
                source: language == 'ar' ? dua.sourceAr : dua.sourceEn,
              ),
          ],
          days: 32,
          iqama: iqama,
          journey: journey,
          arabicMinbar: language == 'ar',
          hijriAdjust: hijriAdjust,
          duaIds: dailyDuas.map((dua) => dua.id).toList(),
          hadithIds: hadithIds,
          hadithTitles: hadithTitles,
          duaSounds: sounds,
          progress: reminderProgress(
            plan: readingPlan,
            khatma: khatma,
            log: readingLog,
            now: today,
            reviewsDue: reviews,
            reviewRoute: AppRoutes.hadith,
          ),
          dailyVerses: edition == null || !settings.ayahOfDay
              ? const []
              : mushafVerses(edition, language, dailyVerseRefs),
          prayerVerses: edition == null
              ? const []
              : prayerVerses(
                  edition,
                  language,
                  refs: verseRefs.isEmpty ? prayerVerseRefs : verseRefs,
                ),
        );
        if (!kIsWeb &&
            defaultTargetPlatform == TargetPlatform.android &&
            recordings.isNotEmpty) {
          _audioCache = _audioCache.then(
            (_) => _cacheReminderAudio(
              recordings.values,
              reminders,
              isCurrent: () => mounted && signature == _planned,
            ),
          );
          unawaited(_audioCache);
        }
        try {
          final scheduler = ref.read(reminderSchedulerProvider);
          final told = await tellPhone(
            () => scheduler.replaceAll(reminders),
            again: _planAgain,
          );
          if (!told) return;
          _plannedAt = DateTime.now();
          _plannedOffset = _plannedAt?.timeZoneOffset;
        } on Object catch (error, stack) {
          _planned = null;
          FlutterError.reportError(
            FlutterErrorDetails(exception: error, stack: stack),
          );
        }
      });
    }
    return widget.child;
  }
}

/// Whether reminders planned at [plannedAt] should be planned again at [now]:
/// a long time has passed, the time zone changed, or the calendar date is a
/// new one (so the hadith of the day and the days ahead follow the same date
/// as the home card).
bool reminderPlanIsStale({
  required DateTime plannedAt,
  required Duration? plannedOffset,
  required DateTime now,
  required Duration renewAfter,
}) =>
    now.difference(plannedAt) > renewAfter ||
    plannedOffset != now.timeZoneOffset ||
    now.year != plannedAt.year ||
    now.month != plannedAt.month ||
    now.day != plannedAt.day;

/// The reading and review state the planner needs, from the app's stores.
ReminderProgress reminderProgress({
  required DailyReadingPlan? plan,
  required KhatmaGoal? khatma,
  required Map<String, int> log,
  required DateTime now,
  required List<int> reviewsDue,
  required String reviewRoute,
}) {
  const total = DailyReadingPlanController.totalPages;
  final readToday = log.pagesOn(now);
  var wirdToday = 0;
  var wirdDaily = 0;
  if (plan != null && plan.pagesRead < total) {
    if (khatma != null) {
      final target = khatma.todayTarget(
        pagesRead: plan.pagesRead,
        readToday: readToday,
        now: now,
      );
      wirdToday = math.max(0, target - readToday);
      final left = total - plan.pagesRead - wirdToday;
      final days = khatma.daysLeft(now) - 1;
      wirdDaily = left <= 0 ? 0 : (days <= 0 ? left : (left / days).ceil());
    } else {
      wirdToday = math.max(0, plan.pagesPerSession - readToday);
      wirdDaily = plan.pagesPerSession;
    }
  }
  return (
    wirdToday: wirdToday,
    wirdDaily: wirdDaily,
    readToday: readToday,
    streak: log.streak(now),
    reviewsDue: reviewsDue,
    reviewRoute: reviewRoute,
  );
}

/// Verses for the morning «verse of the day»: short, well-known verses read
/// from the bundled Mushaf. (surah, ayah).
const dailyVerseRefs = [
  (15, 9),
  (2, 152),
  (2, 186),
  (13, 28),
  (94, 5),
  (94, 6),
  (65, 3),
  (39, 53),
  (40, 60),
  (3, 139),
  (2, 286),
  (9, 51),
  (29, 69),
  (20, 114),
  (14, 7),
  (3, 8),
  (25, 74),
  (3, 173),
  (16, 97),
  (50, 16),
  (33, 41),
  (21, 87),
  (12, 87),
  (93, 5),
  (42, 19),
  (11, 88),
  (28, 24),
];

/// The text of each verse in [refs] from [edition], with its source and
/// place; refs the text cannot show are skipped.
List<ReminderVerse> mushafVerses(
  MushafEdition edition,
  String language,
  List<(int, int)> refs,
) {
  final number = decimalFormat(language).format;
  final basmala = edition.surahs.first.verses.first;
  return [
    for (final (surah, ayah) in refs)
      if (surah >= 1 &&
          surah <= edition.surahs.length &&
          ayah >= 1 &&
          ayah <= edition.surahs[surah - 1].verses.length)
        (
          text: switch (edition.surahs[surah - 1].verses[ayah - 1]) {
            final verse when verse.startsWith('$basmala ') => verse.substring(
              basmala.length + 1,
            ),
            final verse => verse,
          },
          source: '${edition.surahs[surah - 1].name(language)} ${number(ayah)}',
          surah: surah,
          ayah: ayah,
        ),
  ];
}

/// Verses on prayer shown in prayer notifications: (surah, first, last).
const prayerVerseRefs = [
  (2, 238, 238),
  (4, 103, 103),
  (29, 45, 45),
  (20, 14, 14),
  (2, 45, 45),
  (11, 114, 114),
  (17, 78, 78),
  (14, 40, 40),
  (20, 132, 132),
  (23, 1, 2),
  (2, 153, 153),
];

/// The text of [prayerVerseRefs] from the bundled Mushaf, without the
/// basmala that opens a surah's first verse in this text.
Future<void> _cacheReminderAudio(
  Iterable<DevotionalRecording> recordings,
  List<PlannedReminder> reminders, {
  required bool Function() isCurrent,
}) async {
  if (!isCurrent()) return;
  final needed = reminders
      .map((reminder) => reminder.sound)
      .whereType<String>()
      .toSet();
  try {
    final root = await getApplicationSupportDirectory();
    final folder = Directory('${root.path}/devotional')
      ..createSync(recursive: true);
    final byName = {
      for (final recording in recordings)
        recording.url.queryParameters['library_media']!: recording,
    };
    // planReminders returns time order. Download the first alarms' audio first.
    for (final name in needed) {
      if (!isCurrent()) break;
      final recording = byName[name];
      if (recording == null) continue;
      final file = File('${folder.path}/$name');
      if (await file.exists() && await file.length() == recording.bytes) {
        continue;
      }
      final pending = File(
        '${folder.path}/$name.${DateTime.now().microsecondsSinceEpoch}.partial',
      );
      final client = http.Client();
      try {
        final response = await client
            .send(http.Request('GET', recording.url)..followRedirects = false)
            .timeout(const Duration(seconds: 12));
        final length = response.contentLength;
        if (response.statusCode != 200 ||
            (length != null && length != recording.bytes)) {
          continue;
        }
        var count = 0;
        final handle = await pending.open(mode: FileMode.write);
        try {
          await for (final chunk in response.stream.timeout(
            const Duration(seconds: 15),
          )) {
            count += chunk.length;
            if (count > recording.bytes) break;
            await handle.writeFrom(chunk);
          }
        } finally {
          await handle.close();
        }
        if (count == recording.bytes) await pending.rename(file.path);
      } catch (_) {
        // The alarm shows the published text and sound fallback.
      } finally {
        client.close();
        if (await pending.exists()) await pending.delete();
      }
    }
  } catch (_) {
    // A device unable to store recordings can still display reminders.
  }
}

List<ReminderDua> prayerVerses(
  MushafEdition edition,
  String language, {
  List<(int, int, int)> refs = prayerVerseRefs,
}) {
  final number = decimalFormat(language).format;
  final basmala = edition.surahs.first.verses.first;
  return [
    for (final (surah, first, last) in refs)
      // The dashboard checks ranges too; skip any this text cannot show.
      if (surah >= 1 &&
          surah <= edition.surahs.length &&
          first >= 1 &&
          last >= first &&
          last <= edition.surahs[surah - 1].verses.length)
        (
          text: edition.surahs[surah - 1].verses
              .sublist(first - 1, last)
              .map(
                (verse) => verse.startsWith('$basmala ')
                    ? verse.substring(basmala.length + 1)
                    : verse,
              )
              .join(' '),
          source:
              '${edition.surahs[surah - 1].name(language)} ${number(first)}'
              '${last == first ? '' : '–${number(last)}'}',
        ),
  ];
}

/// Every Quranic supplication in the catalog, with its verse text and a
/// short source such as «البقرة ٢٠١».
List<ReminderDua> remindersDuas(
  MushafEdition edition,
  Map<DuaTopic, List<DuaRange>> index,
  String language,
) {
  final number = decimalFormat(language).format;
  final ranges = {for (final group in index.values) ...group};
  return [
    for (final range in ranges)
      if (range.surah <= edition.surahs.length)
        (
          text: edition.surahs[range.surah - 1].verses
              .sublist(range.first - 1, range.last)
              .join(' '),
          source:
              '${edition.surahs[range.surah - 1].name(language)} '
              '${number(range.first)}'
              '${range.last == range.first ? '' : '–${number(range.last)}'}',
        ),
  ];
}

class L10nReminderTexts implements ReminderTexts {
  L10nReminderTexts(this.l10n, this._language, [this._lines = const {}])
    : _number = decimalFormat(_language).format,
      separator = labelSeparator(_language);

  final AppLocalizations l10n;
  final String _language;

  /// The owner's wording of the second line (`library.defaults.reminders`).
  final Map<String, ({String ar, String en})> _lines;
  String _line(String key, String shipped) => switch (_lines[key]) {
    final line? => _language == 'ar' ? line.ar : line.en,
    null => shipped,
  };
  final String Function(num) _number;
  @override
  final String separator;

  @override
  String prayerName(PrayerSlot slot) => prayer_card.prayerName(slot, l10n);
  @override
  String adhanTitle(String prayer) => l10n.reminderAdhanTitle(prayer);
  @override
  String adhanBody(String prayer) => _line('adhan', l10n.reminderPrayerBody);
  @override
  String beforePrayerTitle(String prayer, int minutes) =>
      l10n.reminderBeforeTitle(prayer, _number(minutes));
  @override
  String beforeIqamaTitle(String prayer) => l10n.reminderIqamaTitle(prayer);
  @override
  String get beforeIqamaBody => _line('beforeIqama', l10n.reminderIqamaBody);
  @override
  String afterPrayerTitle(String prayer) => l10n.reminderAfterTitle(prayer);
  @override
  String get afterPrayerBody => _line('afterPrayer', l10n.reminderAfterBody);
  @override
  String get morningTitle => l10n.remindersMorning;
  @override
  String get eveningTitle => l10n.remindersEvening;
  @override
  String get bedtimeTitle => l10n.remindersBedtime;
  @override
  String get adhkarBody => _line('adhkar', l10n.reminderAdhkarBody);
  @override
  String get kahfTitle => l10n.reminderKahfTitle;
  @override
  String get kahfBody => _line('kahf', l10n.reminderKahfBody);
  @override
  String get duaTitle => l10n.reminderDuaTitle;
  @override
  String get hadithTitle => l10n.hadithOfTheDay;
  @override
  String get suhoorTitle => l10n.reminderSuhoorTitle;
  @override
  String get suhoorBody => l10n.reminderSuhoorBody;
  @override
  String get iftarTitle => l10n.reminderIftarTitle;
  @override
  String get iftarBody => l10n.reminderIftarBody;
  @override
  String fastingTitle(FastingDay day) => switch (day) {
    FastingDay.arafah => l10n.reminderFastArafah,
    FastingDay.tasua => l10n.reminderFastTasua,
    FastingDay.ashura => l10n.reminderFastAshura,
    FastingDay.whiteDay => l10n.reminderFastWhiteDay,
    FastingDay.monday => l10n.reminderFastMonday,
    FastingDay.thursday => l10n.reminderFastThursday,
  };
  @override
  String get fastingBody => l10n.reminderFastBody;
  @override
  String get prayerTimesAction => l10n.reminderActionPrayerTimes;
  @override
  String get logPrayerAction => l10n.reminderActionLogPrayer;
  @override
  String get openMushafAction => l10n.reminderActionOpenMushaf;
  @override
  String get laterAction => l10n.reminderActionLater;
  @override
  String get continueReadingAction => l10n.reminderActionContinueReading;
  @override
  String get startReviewAction => l10n.reminderActionStartReview;
  @override
  String get wirdTitle => l10n.reminderWirdTitle;
  @override
  String wirdBody(int pages) => l10n.reminderWirdBody(_number(pages));
  @override
  String get reviewTitle => l10n.reminderReviewTitle;
  @override
  String reviewBody(int cards) => l10n.reminderReviewBody(_number(cards));
  @override
  String streakTitle(int days) => l10n.reminderStreakTitle(_number(days));
  @override
  String get streakBody => l10n.reminderStreakBody;
  @override
  String get ayahTitle => l10n.reminderAyahTitle;
  @override
  String get jumuahTitle => l10n.reminderJumuahTitle;
  @override
  String get jumuahBody => l10n.reminderJumuahBody;
  @override
  String get fridayHourTitle => l10n.reminderFridayHourTitle;
  @override
  String get fridayHourBody => l10n.reminderFridayHourBody;
  @override
  String get qiyamTitle => l10n.reminderQiyamTitle;
  @override
  String get qiyamBody => l10n.reminderQiyamBody;
  @override
  String get duhaTitle => l10n.reminderDuhaTitle;
  @override
  String get duhaBody => l10n.reminderDuhaBody;
  @override
  String seasonTitle(SeasonDay day) => switch (day) {
    SeasonDay.dhulHijjah => l10n.reminderSeasonDhulHijjahTitle,
    SeasonDay.arafah => l10n.reminderSeasonArafahTitle,
    SeasonDay.eidFitr => l10n.reminderSeasonEidFitrTitle,
    SeasonDay.eidAdha => l10n.reminderSeasonEidAdhaTitle,
    SeasonDay.lastTenNight => l10n.reminderSeasonLastTenTitle,
    SeasonDay.ramadanSoon => l10n.reminderSeasonRamadanTitle,
  };
  @override
  String seasonBody(SeasonDay day) => switch (day) {
    SeasonDay.dhulHijjah => l10n.reminderSeasonDhulHijjahBody,
    SeasonDay.arafah => l10n.reminderSeasonArafahBody,
    SeasonDay.eidFitr || SeasonDay.eidAdha => l10n.reminderSeasonEidBody,
    SeasonDay.lastTenNight => l10n.reminderSeasonLastTenBody,
    SeasonDay.ramadanSoon => l10n.reminderSeasonRamadanBody,
  };
}

/// The journey reminder for the learner's active journeys, or null when
/// none has a session due in the next month. The text is the same every
/// day and names no session.
@visibleForTesting
JourneyReminder? journeyReminder(
  List<JourneyEntry> catalog,
  KeyValueStore store,
  JourneysStore journeys,
  DateTime today,
  String language,
) {
  final due = journeySessionsDue(catalog, store, journeys, today, days: 32);
  if (!due.any((count) => count > 0)) return null;
  final arabic = language == 'ar';
  return (
    dueByDay: due,
    title: arabic ? 'رحلتك الإيمانية' : 'Your faith journey',
    body: arabic
        ? 'جلسة اليوم في انتظارك متى تيسّر لك.'
        : 'Today’s session is ready whenever you are.',
    route: catalog.length == 1 ? catalog.single.route : AppRoutes.journeys,
  );
}
