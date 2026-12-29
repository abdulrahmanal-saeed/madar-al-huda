import 'dart:async';
import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:home_widget/home_widget.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';
import 'package:timezone/timezone.dart' as tz;

import '../../../core/content/app_settings.dart';
import '../../../core/content/library_defaults.dart';
import '../../../core/content/widget_content.dart';
import '../../../core/localization/app_locales.dart';
import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/app_screen.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/storage/storage_providers.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../reminders/application/reminder_settings_controller.dart';
import '../../reminders/application/reminder_sync.dart';
import '../../reminders/data/reminder_scheduler.dart';
import '../../reminders/domain/reminder_plan.dart' show ReminderVerse;
import '../../worship/application/worship_location.dart';
import '../domain/iqama.dart';
import '../domain/prayer_schedule.dart';
import '../presentation/next_prayer_card.dart' show prayerName;
import 'prayer_preferences.dart';

/// One upcoming prayer as the widget shows it.
typedef WidgetPrayer = ({String name, String time, DateTime at});

/// The colours of the home-screen widgets: the brand violet card, or light
/// and dark with the phone.
enum WidgetStyle {
  violet('violet'),
  adaptive('adaptive');

  const WidgetStyle(this.storageValue);

  /// Stable value written to storage and read by the widgets.
  final String storageValue;

  static WidgetStyle fromStorage(String? value) => WidgetStyle.values
      .firstWhere((s) => s.storageValue == value, orElse: () => violet);
}

final widgetStyleProvider = NotifierProvider<WidgetStyleSetting, WidgetStyle>(
  WidgetStyleSetting.new,
);

class WidgetStyleSetting extends Notifier<WidgetStyle> {
  static const key = 'widgets.style';

  @override
  WidgetStyle build() =>
      WidgetStyle.fromStorage(ref.watch(keyValueStoreProvider).getString(key));

  /// Whether the reader picked a style, even the one the app starts with.
  bool get chosen => ref.read(keyValueStoreProvider).getString(key) != null;

  Future<void> select(WidgetStyle style) async {
    await ref.read(keyValueStoreProvider).setString(key, style.storageValue);
    state = style;
  }

  /// Picking the style already shown is a choice too.
  @override
  bool updateShouldNotify(WidgetStyle previous, WidgetStyle next) => true;
}

/// What the home-screen widgets show: the coming prayers for the countdown,
/// and [data], everything the Android widgets read (see `MadarWidgets.kt`).
final class WidgetSnapshot {
  const WidgetSnapshot({
    required this.place,
    required this.prayers,
    this.data = const {},
  });

  final String place;
  final List<WidgetPrayer> prayers;
  final Map<String, Object?> data;
}

/// Writes the coming prayers for the home-screen widgets. The default does
/// nothing, so tests and other platforms never touch the plugin; `main`
/// installs [HomePrayerWidget] on Android.
final prayerWidgetProvider = Provider<PrayerWidget>(
  (_) => const NoPrayerWidget(),
);

abstract interface class PrayerWidget {
  Future<void> publish(WidgetSnapshot snapshot);
}

final class NoPrayerWidget implements PrayerWidget {
  const NoPrayerWidget();

  @override
  Future<void> publish(WidgetSnapshot snapshot) async {}
}

final class HomePrayerWidget implements PrayerWidget {
  static const _package = 'com.abdulrahmanalsaeed.madaralhuda';

  /// Every widget the app offers; each reads the same data.
  static const providers = [
    '$_package.NextPrayerWidget',
    '$_package.PrayerTimesWidget',
    '$_package.MadarLargeWidget',
    '$_package.AyahWidget',
  ];

  @override
  Future<void> publish(WidgetSnapshot snapshot) async {
    await HomeWidget.saveWidgetData<String>(
      'madar_widgets',
      jsonEncode(snapshot.data),
    );
    for (final provider in providers) {
      await HomeWidget.updateWidget(qualifiedAndroidName: provider);
    }
  }
}

/// The prayers and dates of each day in [days] (local midnights, the first
/// one yesterday), and the verse of each day, as the Android widgets read
/// them. The timeline holds each prayer and, with [offsets], its iqama.
Map<String, Object?> homeWidgetData({
  required List<DateTime> days,
  required PrayerSchedule Function(DateTime day) scheduleOn,
  required AppLocalizations l10n,
  required String language,
  required String place,
  required WidgetStyle style,
  bool styleChosen = false,
  IqamaOffsets? offsets,
  int hijriAdjust = 0,
  List<ReminderVerse> verses = const [],
  WidgetContentPanel androidContent = const WidgetContentPanel.empty(),
}) {
  final time = DateFormat.jm(language);
  final weekday = DateFormat('EEEE d MMMM', language);
  final timeline = <Map<String, Object?>>[];
  final dayData = <Map<String, Object?>>[];
  for (final (index, day) in days.indexed) {
    final schedule = scheduleOn(day.add(const Duration(hours: 12)));
    final prayers = [
      for (final event in schedule.today)
        if (event.slot != PrayerSlot.sunrise) event,
    ];
    for (final (slot, event) in prayers.indexed) {
      final name = prayerName(event.slot, l10n);
      timeline.add({
        'label': name,
        'time': time.format(event.time),
        'at': event.time.millisecondsSinceEpoch,
        'day': index,
        'slot': slot,
      });
      if (offsets != null) {
        if (iqamaTime(event, offsets) case final iqama?) {
          timeline.add({
            'label': l10n.iqamaOf(name),
            'time': time.format(iqama),
            'at': iqama.millisecondsSinceEpoch,
            'day': index,
            'slot': slot,
          });
        }
      }
    }
    final dayNumber = DateTime.utc(
      day.year,
      day.month,
      day.day,
    ).difference(DateTime.utc(2026)).inDays;
    final verse = verses.isEmpty ? null : verses[dayNumber % verses.length];
    dayData.add({
      'at': day.millisecondsSinceEpoch,
      'date': [
        weekday.format(day),
        ?civilHijriDate(day, language, adjust: hijriAdjust),
      ].join(labelSeparator(language)),
      'prayers': [
        for (final event in prayers)
          {
            'name': prayerName(event.slot, l10n),
            'time': time.format(event.time),
            'at': event.time.millisecondsSinceEpoch,
          },
      ],
      if (verse != null)
        'verse': {
          'text': verse.text,
          'source': verse.source,
          'route': AppRoutes.verse(verse.surah, verse.ayah),
        },
    });
  }
  timeline.sort((a, b) => (a['at']! as int).compareTo(b['at']! as int));
  return {
    'style': style.storageValue,
    // A season paints the widgets only for a reader who picked no style.
    'styleChosen': styleChosen,
    'lang': language,
    'place': place,
    'days': dayData,
    'timeline': timeline,
    if (!androidContent.isEmpty) 'featured': androidContent.snapshot(language),
    'routes': {
      'times': AppRoutes.prayerTimes,
      'mushaf': AppRoutes.mushaf,
      'qibla': AppRoutes.qibla,
      'adhkar': AppRoutes.adhkar,
      'academy': AppRoutes.academy,
      'featured': AppRoutes.widgetContent,
    },
    'labels': {
      'next': l10n.nextPrayer,
      'ofTime': l10n.widgetOfTime,
      'verse': l10n.widgetVerseOfDay,
      'tapVerse': l10n.widgetTapVerse,
      'featured': l10n.widgetFeaturedContent,
      'tapFeatured': l10n.widgetOpenContent,
      'share': l10n.readerShare,
      'mushaf': l10n.widgetShortcutMushaf,
      'qibla': l10n.widgetShortcutQibla,
      'adhkar': l10n.widgetShortcutAdhkar,
      'academy': l10n.widgetShortcutAcademy,
    },
  };
}

/// The next prayers from [now]: the rest of today and all of tomorrow.
/// With [offsets], each prayer's iqama follows it as its own entry, so the
/// widget counts down to the iqama once the adhan has been called.
List<WidgetPrayer> upcomingPrayers({
  required PrayerSchedule Function(DateTime day) scheduleOn,
  required DateTime now,
  required AppLocalizations l10n,
  required String language,
  IqamaOffsets? offsets,
}) {
  final time = DateFormat.jm(language);
  final today = scheduleOn(now);
  final tomorrow = scheduleOn(now.add(const Duration(days: 1)));
  final entries = <WidgetPrayer>[
    for (final event in [...today.today, ...tomorrow.today])
      if (event.slot != PrayerSlot.sunrise) ...[
        (
          name: prayerName(event.slot, l10n),
          time: time.format(event.time),
          at: event.time,
        ),
        if (offsets != null)
          if (iqamaTime(event, offsets) case final iqama?)
            (
              name: l10n.iqamaOf(prayerName(event.slot, l10n)),
              time: time.format(iqama),
              at: iqama,
            ),
      ],
  ];
  return [
    for (final entry in entries)
      if (entry.at.isAfter(now)) entry,
  ]..sort((a, b) => a.at.compareTo(b.at));
}

/// Keeps the widget's prayers current with the location, Asr method and
/// language, and refreshes them when the app returns to the foreground.
class PrayerWidgetSync extends ConsumerStatefulWidget {
  const PrayerWidgetSync({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<PrayerWidgetSync> createState() => _PrayerWidgetSyncState();
}

class _PrayerWidgetSyncState extends ConsumerState<PrayerWidgetSync> {
  String? _published;
  Timer? _debounce;
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(onResume: _publishAgain);
  }

  void _publishAgain() {
    _published = null;
    if (mounted) setState(() {});
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _lifecycle.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final widgetTarget = ref.watch(prayerWidgetProvider);
    if (widgetTarget is NoPrayerWidget) return widget.child;
    final enabled = ref.watch(reminderSettingsProvider).prayerStatus;
    final location = ref.watch(worshipLocationProvider);
    final prayerPlace = ref.watch(prayerPlaceProvider);
    final hanafi = ref.watch(hanafiAsrProvider);
    final offsets = ref.watch(iqamaOffsetsProvider);
    final hijriAdjust = ref.watch(hijriAdjustProvider);
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final accent = Theme.of(context).colorScheme.primary.toARGB32();
    final style = ref.watch(widgetStyleProvider);
    final styleChosen = ref.read(widgetStyleProvider.notifier).chosen;
    final androidContent = ref.watch(
      appSettingsProvider.select((settings) => settings.androidWidgetContent),
    );
    final edition = widgetTarget is HomePrayerWidget
        ? ref.watch(mushafEditionProvider).asData?.value
        : null;
    final place =
        location.place?.label(language) ??
        (location.fromDevice ? l10n.deviceLocation : '');
    final signature = [
      prayerPlace?.point.latitude,
      prayerPlace?.point.longitude,
      prayerPlace?.timeZone,
      prayerPlace?.method.name,
      hanafi,
      offsets,
      enabled,
      language,
      place,
      style,
      styleChosen,
      edition != null,
      DateTime.now().day,
      jsonEncode(androidContent.snapshot(language)),
    ].join('|');
    if (signature != _published) {
      _published = signature;
      _debounce?.cancel();
      _debounce = Timer(const Duration(seconds: 1), () async {
        final now = DateTime.now();
        final zone = prayerPlace == null
            ? tz.UTC
            : PrayerSchedule.zone(prayerPlace.timeZone) ?? tz.UTC;
        final local = tz.TZDateTime.from(now, zone);
        final days = [
          for (var offset = -1; offset < 32; offset++)
            tz.TZDateTime(zone, local.year, local.month, local.day + offset),
        ];
        PrayerSchedule scheduleOn(DateTime day) => PrayerSchedule.calculate(
          place: prayerPlace!,
          now: day,
          hanafi: hanafi,
        );
        final prayers = prayerPlace == null
            ? const <WidgetPrayer>[]
            : upcomingPrayers(
                scheduleOn: scheduleOn,
                now: now,
                l10n: l10n,
                language: language,
                offsets: offsets,
              );
        try {
          await widgetTarget.publish(
            WidgetSnapshot(
              place: place,
              prayers: prayers,
              data: prayerPlace == null && androidContent.isEmpty
                  ? const {}
                  : homeWidgetData(
                      // Yesterday to a week ahead, so the widgets move on
                      // by themselves while the app stays closed.
                      days: prayerPlace == null
                          ? const []
                          : days.take(9).toList(),
                      scheduleOn: scheduleOn,
                      l10n: l10n,
                      language: language,
                      place: place,
                      style: style,
                      styleChosen: styleChosen,
                      offsets: offsets,
                      androidContent: androidContent,
                      verses: edition == null
                          ? const <ReminderVerse>[]
                          : mushafVerses(edition, language, dailyVerseRefs),
                    ),
            ),
          );
          final clock = DateFormat.jm(language);
          final statusPrayers = !enabled || prayerPlace == null
              ? const <PrayerEvent>[]
              : [
                  for (final day in days)
                    ...PrayerSchedule.calculate(
                      place: prayerPlace,
                      now: day.add(const Duration(hours: 12)),
                      hanafi: hanafi,
                    ).today.where((event) => event.slot != PrayerSlot.sunrise),
                ];
          final status = {
            'enabled': enabled,
            'place': place,
            'title': l10n.appTitle,
            'accent': accent,
            'lang': language,
            'route': AppRoutes.prayerTimes,
            'locationRoute': '${AppRoutes.prayerTimes}?location=1',
            'open': l10n.sectionPrayerTimesTitle,
            'refresh': language == 'ar' ? 'تحديث الموقع' : 'Update location',
            'choose': l10n.locationChooseTitle,
            'unknown': language == 'ar'
                ? 'اختار مدينتك لعرض مواقيت الصلاة'
                : 'Choose your city to show prayer times',
            'next': l10n.nextPrayer,
            'last': language == 'ar' ? 'آخر صلاة' : 'Last prayer',
            'dates': [
              if (enabled && prayerPlace != null)
                for (final day in days)
                  {
                    'at': day.millisecondsSinceEpoch,
                    'label':
                        civilHijriDate(day, language, adjust: hijriAdjust) ??
                        '',
                  },
            ],
            // Each iqama is its own entry after its prayer, so the notice
            // counts down to it between the adhan and the iqama.
            'prayers': [
              for (final prayer in statusPrayers) ...[
                {
                  'label': prayerName(prayer.slot, l10n),
                  'time': clock.format(prayer.time),
                  'at': prayer.time.millisecondsSinceEpoch,
                },
                if (iqamaTime(prayer, offsets) case final iqama?)
                  {
                    'label': l10n.iqamaOf(prayerName(prayer.slot, l10n)),
                    'time': clock.format(iqama),
                    'at': iqama.millisecondsSinceEpoch,
                  },
              ],
            ],
          };
          await tellPhone(
            () => worshipAlarms.invokeMethod<void>('status', status),
            again: _publishAgain,
          );
        } on Object catch (error, stack) {
          _published = null;
          FlutterError.reportError(
            FlutterErrorDetails(exception: error, stack: stack),
          );
        }
      });
    }
    return widget.child;
  }
}
