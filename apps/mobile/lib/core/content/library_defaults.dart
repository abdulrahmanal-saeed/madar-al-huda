/// What the owner set as a starting point in the dashboard: reading,
/// memorizing, playback, prayer by country, Qibla guidance, the calendar,
/// zakat reference prices, and where a new counter or reading plan starts.
///
/// A default is only a default: every reader below applies it where nothing
/// was saved on the device. A saved choice wins, even one equal to the old
/// default. Values outside the app's own lists are dropped, never repaired.
library;

import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'managed_library.dart';

/// The shape of `library.defaults` and `library.worship` this build reads
/// (DEFAULTS_READER_LEVEL and WORSHIP_READER_LEVEL on the server).
const libraryDefaultsReader = 2;

typedef RegionalPrayer = ({
  String? method,
  Map<String, int> iqama,
  bool? hanafiAsr,
});

typedef CalendarRules = ({
  /// Days added before a date is read as Hijri.
  int adjust,
  Set<String> hidden,

  /// Dates given after moon sighting, by `occasion/hijriYear`.
  Map<String, DateTime> dates,
});

const CalendarRules plainCalendar = (adjust: 0, hidden: {}, dates: {});

/// A gram's price with where it came from and when.
typedef MetalPrice = ({
  double perGram,
  String currency,
  String source,
  Uri? link,
  DateTime asOf,
  int maxAgeDays,
});

int metalPriceAge(MetalPrice price, DateTime now) => DateTime.utc(
  now.year,
  now.month,
  now.day,
).difference(price.asOf).inDays.clamp(0, 1 << 20);

bool metalPriceIsOld(MetalPrice price, DateTime now) =>
    metalPriceAge(price, now) > price.maxAgeDays;

/// Where the reminders on the phone begin. There is no field that turns one
/// on: only the user does.
typedef ReminderDefaults = ({
  /// By the names `ReminderSettings` saves them under, in minutes.
  Map<String, int> times,

  /// The notification's second line in the app's own words, by its key.
  Map<String, ({String ar, String en})> texts,
});

const ReminderDefaults plainReminders = (times: {}, texts: {});

class LibraryDefaults {
  const LibraryDefaults({
    this.fontSize,
    this.paper,
    this.readingMode,
    this.memorizeTarget,
    this.memorizeView,
    this.speed,
    this.prayer = const {},
    this.qiblaAr = '',
    this.qiblaEn = '',
    this.calendar = plainCalendar,
    this.reminders = plainReminders,
    this.silverNisab = false,
    this.gold,
    this.silver,
    this.tasbihPhrase,
    this.tasbihGoal,
    this.khatmaPages,
  });

  final double? fontSize;
  final String? paper;
  final String? readingMode;
  final int? memorizeTarget;
  final String? memorizeView;
  final double? speed;
  final Map<String, RegionalPrayer> prayer;
  final String qiblaAr;
  final String qiblaEn;
  final CalendarRules calendar;
  final ReminderDefaults reminders;
  final bool silverNisab;
  final MetalPrice? gold;
  final MetalPrice? silver;
  final int? tasbihPhrase;
  final int? tasbihGoal;
  final int? khatmaPages;

  static const none = LibraryDefaults();

  static LibraryDefaults parse(Map<String, Object?>? feed) {
    final library = _map(feed?['library']);
    Map<Object?, Object?> level(Object? raw) {
      final map = _map(raw);
      final needs = map['readerLevel'];
      return needs is int && needs <= libraryDefaultsReader ? map : const {};
    }

    final defaults = level(library['defaults']);
    final worship = level(library['worship']);
    final reading = _map(defaults['reading']);
    final memorize = _map(defaults['memorize']);
    final qibla = _map(defaults['qibla']);
    final zakat = _map(worship['zakat']);
    final fresh = _map(worship['defaults']);
    return LibraryDefaults(
      fontSize: _number(reading['fontSize'], 20, 40),
      paper: _string(reading['paper']),
      readingMode: _string(reading['mode']),
      memorizeTarget: _whole(memorize['target'], 1, 50),
      memorizeView: _string(memorize['view']),
      speed: _number(_map(defaults['playback'])['speed'], 1, 2),
      prayer: {
        if (defaults['prayer'] case final List<Object?> rows)
          for (final row in rows.whereType<Map<Object?, Object?>>())
            ?_string(row['country']): (
              method: _string(row['method']),
              iqama: {
                for (final MapEntry(:key, :value) in _map(row['iqama']).entries)
                  '$key': ?_whole(value, 0, 60),
              },
              hanafiAsr: switch (row['hanafiAsr']) {
                final bool on => on,
                _ => null,
              },
            ),
      },
      qiblaAr: _string(qibla['guidanceAr']) ?? '',
      qiblaEn: _string(qibla['guidanceEn']) ?? '',
      calendar: _calendar(_map(defaults['calendar'])),
      reminders: _reminders(_map(defaults['reminders'])),
      silverNisab: zakat['basis'] == 'silver',
      gold: _price(zakat['gold']),
      silver: _price(zakat['silver']),
      tasbihPhrase: _whole(_map(fresh['tasbih'])['phrase'], 0, 99),
      tasbihGoal: _whole(_map(fresh['tasbih'])['goal'], 0, 1000),
      khatmaPages: _whole(_map(fresh['khatma'])['pagesPerSession'], 1, 604),
    );
  }

  static ReminderDefaults _reminders(Map<Object?, Object?> raw) => (
    times: {
      for (final MapEntry(:key, :value) in _map(raw['times']).entries)
        '$key': ?_whole(value, 0, 24 * 60 - 1),
    },
    texts: {
      for (final MapEntry(:key, :value) in _map(raw['texts']).entries)
        if ((_string(_map(value)['ar']), _string(_map(value)['en']))
            case (final String ar, final String en)
            when ar.length <= 200 && en.length <= 200)
          '$key': (ar: ar, en: en),
    },
  );

  static CalendarRules _calendar(Map<Object?, Object?> raw) => (
    adjust: _whole(raw['hijriAdjust'], -2, 2) ?? 0,
    hidden: {
      if (raw['hidden'] case final List<Object?> ids)
        ...ids.whereType<String>(),
    },
    dates: {
      if (raw['overrides'] case final List<Object?> rows)
        for (final row in rows.whereType<Map<Object?, Object?>>())
          if ((row['id'], row['hijriYear'], _day(row['gregorian'])) case (
            final String id,
            final int year,
            final DateTime day,
          ))
            '$id/$year': day,
    },
  );

  static MetalPrice? _price(Object? raw) {
    final row = _map(raw);
    final perGram = _number(row['perGram'], 0, 1000000);
    final currency = _string(row['currency']);
    final source = _string(row['source']);
    final asOf = _day(row['asOf']);
    final link = Uri.tryParse(_string(row['sourceUrl']) ?? '');
    if (perGram == null ||
        perGram <= 0 ||
        currency == null ||
        source == null ||
        asOf == null) {
      return null;
    }
    return (
      perGram: perGram,
      currency: currency,
      source: source,
      link: link != null && link.scheme == 'https' && link.host.isNotEmpty
          ? link
          : null,
      asOf: asOf,
      maxAgeDays: _whole(row['maxAgeDays'], 1, 90) ?? 7,
    );
  }
}

Map<Object?, Object?> _map(Object? raw) =>
    raw is Map<Object?, Object?> ? raw : const {};

String? _string(Object? raw) =>
    raw is String && raw.trim().isNotEmpty ? raw.trim() : null;

double? _number(Object? raw, double least, double most) =>
    raw is num && raw >= least && raw <= most ? raw.toDouble() : null;

int? _whole(Object? raw, int least, int most) =>
    raw is int && raw >= least && raw <= most ? raw : null;

DateTime? _day(Object? raw) {
  if (raw is! String || !RegExp(r'^\d{4}-\d\d-\d\d$').hasMatch(raw)) {
    return null;
  }
  final day = DateTime.tryParse('${raw}T00:00:00Z');
  return day != null && day.toIso8601String().startsWith(raw) ? day : null;
}

/// What the owner publishes now: prayer by country, the calendar, Qibla
/// guidance and zakat prices follow it as it changes.
final libraryDefaultsProvider = Provider<LibraryDefaults>(
  (ref) =>
      LibraryDefaults.parse(ref.watch(managedLibraryProvider).asData?.value),
);

/// The days the owner moved the Hijri calendar by after sighting.
final hijriAdjustProvider = Provider<int>(
  (ref) => ref.watch(libraryDefaultsProvider.select((d) => d.calendar.adjust)),
);

/// The defaults of this run of the app: the first ones read, then kept, so a
/// publication never changes a page, a counter or a sound someone is using.
/// A later one takes effect the next time the app starts.
final startingDefaultsProvider =
    NotifierProvider<StartingDefaults, LibraryDefaults>(StartingDefaults.new);

class StartingDefaults extends Notifier<LibraryDefaults> {
  @override
  LibraryDefaults build() {
    var settled = false;
    LibraryDefaults? read(AsyncValue<Map<String, Object?>?> library) {
      final feed = library.asData?.value;
      if (settled || feed == null) return null;
      settled = true;
      return LibraryDefaults.parse(feed);
    }

    ref.listen(managedLibraryProvider, (_, next) {
      if (read(next) case final first?) state = first;
    });
    return read(ref.read(managedLibraryProvider)) ?? LibraryDefaults.none;
  }
}
