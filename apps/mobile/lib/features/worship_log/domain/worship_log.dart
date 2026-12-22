/// What the user notes about their own prayer and fasting. Everything is
/// optional, nothing is judged or compared, and nothing is added to the days
/// to make up without the user saying so.
library;

import '../../prayer/domain/prayer_schedule.dart';

/// The five daily prayers, in order.
const dailyPrayers = [
  PrayerSlot.fajr,
  PrayerSlot.dhuhr,
  PrayerSlot.asr,
  PrayerSlot.maghrib,
  PrayerSlot.isha,
];

enum PrayerMark {
  /// Prayed on time, alone.
  onTime,

  /// Prayed in congregation.
  congregation,
  late,
  missed;

  bool get prayed => this != missed;
}

/// Voluntary prayers and readings that can be ticked on a day. The names are
/// stored, so they never change.
enum Sunnah {
  fajrRawatib,
  duha,
  dhuhrRawatib,
  maghribRawatib,
  ishaRawatib,
  witr,
  nightPrayer,
  kahf,
}

enum FastMark { ramadan, voluntary, makeUp, missed }

/// The kinds of record. The names are stored and synced.
enum LogKind { prayer, sunnah, fast, excuse, qada, travel }

/// How a prayer was prayed on a journey: shortened, joined with its pair, or
/// both.
typedef TravelMark = ({bool shortened, bool joined});

/// What can be owed: one of the daily prayers, or a fasting day.
enum Qada {
  fajr,
  dhuhr,
  asr,
  maghrib,
  isha,
  fast;

  static Qada of(PrayerSlot slot) => values.byName(slot.name);
}

/// `2026-12-22`, the key of a civil day.
String logDay(DateTime day) =>
    '${day.year.toString().padLeft(4, '0')}-${day.month.toString().padLeft(2, '0')}-${day.day.toString().padLeft(2, '0')}';

typedef LogKey = (LogKind kind, String key);

/// Every record, held in memory; a few years of use is a few thousand rows.
class WorshipLog {
  const WorshipLog(this.records);

  static const empty = WorshipLog({});

  final Map<LogKey, String> records;

  static String prayerKey(DateTime day, PrayerSlot slot) =>
      '${logDay(day)}/${slot.name}';

  static String sunnahKey(DateTime day, Sunnah sunnah) =>
      '${logDay(day)}/${sunnah.name}';

  PrayerMark? prayer(DateTime day, PrayerSlot slot) => PrayerMark.values
      .asNameMap()[records[(LogKind.prayer, prayerKey(day, slot))]];

  bool sunnah(DateTime day, Sunnah sunnah) =>
      records.containsKey((LogKind.sunnah, sunnahKey(day, sunnah)));

  FastMark? fast(DateTime day) =>
      FastMark.values.asNameMap()[records[(LogKind.fast, logDay(day))]];

  /// A day without prayer or fasting for a valid excuse.
  bool excused(DateTime day) =>
      records.containsKey((LogKind.excuse, logDay(day)));

  int prayedOn(DateTime day) =>
      dailyPrayers.where((slot) => prayer(day, slot)?.prayed ?? false).length;

  TravelMark travel(DateTime day, PrayerSlot slot) {
    final value = records[(LogKind.travel, prayerKey(day, slot))] ?? '';
    return (
      shortened: value.contains('shortened'),
      joined: value.contains('joined'),
    );
  }

  /// How much is left to make up. Each change is its own record, so two
  /// phones that both counted add up instead of overwriting each other.
  int owed(Qada what) {
    var sum = 0;
    for (final MapEntry(key: (kind, key), :value) in records.entries) {
      if (kind == LogKind.qada && key.startsWith('${what.name}/')) {
        sum += int.tryParse(value) ?? 0;
      }
    }
    return sum < 0 ? 0 : sum;
  }

  /// Prayers noted in [days], by mark. Excused days are left out.
  Map<PrayerMark, int> summary(Iterable<DateTime> days) {
    final counts = {for (final mark in PrayerMark.values) mark: 0};
    for (final day in days) {
      if (excused(day)) continue;
      for (final slot in dailyPrayers) {
        if (prayer(day, slot) case final mark?) {
          counts[mark] = counts[mark]! + 1;
        }
      }
    }
    return counts;
  }

  int fasts(Iterable<DateTime> days, {FastMark? mark}) => days
      .where(
        (day) => switch (fast(day)) {
          null || FastMark.missed => false,
          final kept => mark == null || kept == mark,
        },
      )
      .length;

  WorshipLog withRecord(LogKey key, String? value) {
    final next = {...records};
    if (value == null) {
      next.remove(key);
    } else {
      next[key] = value;
    }
    return WorshipLog(next);
  }
}

/// An estimate of the prayers or fasts owed over a stretch of time. The user
/// sees it and changes it before anything is saved.
int estimateDays({
  required int years,
  required int months,
  int excusedPerMonth = 0,
}) {
  final total = years * 354 + (months * 29.5).round();
  final without = (years * 12 + months) * excusedPerMonth;
  return total <= without ? 0 : total - without;
}
