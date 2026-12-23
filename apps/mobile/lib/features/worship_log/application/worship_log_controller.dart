import 'dart:async';
import 'dart:math';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:path_provider/path_provider.dart';
import 'package:sqflite/sqflite.dart' as sqflite;

import '../../prayer/domain/prayer_schedule.dart';
import '../data/worship_log_store.dart';
import '../domain/worship_log.dart';

/// Null on the web, or when the device database cannot be opened: the
/// tracker is then not offered at all.
final worshipLogStoreProvider = FutureProvider<WorshipLogStore?>((ref) async {
  if (kIsWeb) return null;
  try {
    final support = await getApplicationSupportDirectory();
    final store = await WorshipLogStore.open(
      sqflite.databaseFactory,
      '${support.path}/worship_log.db',
    );
    ref.onDispose(() => unawaited(store.close()));
    return store;
  } on Object {
    return null;
  }
}, retry: (_, _) => null);

/// The log, or null where there is no tracker.
final worshipLogProvider =
    AsyncNotifierProvider<WorshipLogController, WorshipLog?>(
      WorshipLogController.new,
    );

class WorshipLogController extends AsyncNotifier<WorshipLog?> {
  static final _random = Random();

  @override
  Future<WorshipLog?> build() async =>
      (await ref.watch(worshipLogStoreProvider.future))?.load();

  /// Reads the database again after records came from another device.
  Future<void> reload() async {
    final store = await ref.read(worshipLogStoreProvider.future);
    if (store != null) state = AsyncData(await store.load());
  }

  Future<void> _put(LogKey key, String? value) async {
    final store = await ref.read(worshipLogStoreProvider.future);
    if (store == null) return;
    await store.put(key, value);
    state = AsyncData(
      (state.value ?? await store.load()).withRecord(key, value),
    );
  }

  Future<void> markPrayer(DateTime day, PrayerSlot slot, PrayerMark? mark) =>
      _put((LogKind.prayer, WorshipLog.prayerKey(day, slot)), mark?.name);

  Future<void> markTravel(DateTime day, PrayerSlot slot, TravelMark mark) {
    final value = [
      if (mark.shortened) 'shortened',
      if (mark.joined) 'joined',
    ].join('+');
    return _put((
      LogKind.travel,
      WorshipLog.prayerKey(day, slot),
    ), value.isEmpty ? null : value);
  }

  Future<void> markSunnah(DateTime day, Sunnah sunnah, {required bool done}) =>
      _put((
        LogKind.sunnah,
        WorshipLog.sunnahKey(day, sunnah),
      ), done ? 'done' : null);

  Future<void> markFast(DateTime day, FastMark? mark) =>
      _put((LogKind.fast, logDay(day)), mark?.name);

  Future<void> markExcused(DateTime day, {required bool excused}) =>
      _put((LogKind.excuse, logDay(day)), excused ? 'yes' : null);

  /// Adds to what is owed, or takes from it. It never goes below nothing.
  Future<void> changeOwed(Qada what, int by) async {
    final owed = (await future)?.owed(what) ?? 0;
    final change = by < -owed ? -owed : by;
    if (change == 0) return;
    final id =
        '${DateTime.now().toUtc().microsecondsSinceEpoch}-${_random.nextInt(1 << 32)}';
    await _put((LogKind.qada, '${what.name}/$id'), '$change');
  }
}
