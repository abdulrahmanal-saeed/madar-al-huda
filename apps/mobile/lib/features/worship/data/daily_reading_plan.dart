import 'dart:math' as math;

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/storage/storage_providers.dart';
import '../../quran/data/mushaf_edition.dart';
import 'khatma.dart';

final dailyReadingPlanProvider =
    NotifierProvider<DailyReadingPlanController, DailyReadingPlan>(
      DailyReadingPlanController.new,
    );

typedef DailyReadingPlan = ({int pagesPerSession, int pagesRead});

extension DailyReadingRange on DailyReadingPlan {
  int endPage(int totalPages) =>
      math.min(pagesRead + pagesPerSession, totalPages);

  int remainingSessions(int totalPages) =>
      (totalPages - pagesRead + pagesPerSession - 1) ~/ pagesPerSession;
}

class DailyReadingPlanController extends Notifier<DailyReadingPlan> {
  static const key = 'worship.dailyReadingPlan.v1';
  static const totalPages = 604;
  static const _initial = (pagesPerSession: 20, pagesRead: 0);
  Future<void> _writes = Future.value();

  @override
  DailyReadingPlan build() {
    final parts = ref.watch(keyValueStoreProvider).getString(key)?.split('|');
    if (parts == null) {
      // No plan on this device yet: its pace starts where the owner chose.
      final pages = ref.watch(startingDefaultsProvider).khatmaPages;
      return (
        pagesPerSession: pages ?? _initial.pagesPerSession,
        pagesRead: _initial.pagesRead,
      );
    }
    if (parts.length != 3 || parts.first != MushafEdition.id) {
      return _initial;
    }
    final pagesPerSession = int.tryParse(parts[1]);
    final pagesRead = int.tryParse(parts[2]);
    if (pagesPerSession == null ||
        pagesPerSession < 1 ||
        pagesPerSession > totalPages ||
        pagesRead == null ||
        pagesRead < 0 ||
        pagesRead > totalPages) {
      return _initial;
    }
    return (pagesPerSession: pagesPerSession, pagesRead: pagesRead);
  }

  Future<void> setPace(int pagesPerSession) {
    RangeError.checkValueInInterval(pagesPerSession, 1, totalPages);
    return _save(
      (plan) => (pagesPerSession: pagesPerSession, pagesRead: plan.pagesRead),
    );
  }

  Future<void> completeSession() => _save(
    (plan) => (
      pagesPerSession: plan.pagesPerSession,
      pagesRead: plan.endPage(totalPages),
    ),
  );

  Future<void> completePage(int oneBasedPage) => _save(
    (plan) => oneBasedPage == plan.pagesRead + 1
        ? (pagesPerSession: plan.pagesPerSession, pagesRead: oneBasedPage)
        : plan,
  );

  Future<void> startAgain() =>
      _save((plan) => (pagesPerSession: plan.pagesPerSession, pagesRead: 0));

  Future<void> _save(DailyReadingPlan Function(DailyReadingPlan) update) {
    final operation = _writes.then((_) async {
      final before = state;
      final plan = update(before);
      if (plan == before) return;
      await ref
          .read(keyValueStoreProvider)
          .setString(
            key,
            '${MushafEdition.id}|${plan.pagesPerSession}|${plan.pagesRead}',
          );
      state = plan;
      // Pages moved forward count toward today's reading and the streak.
      final read = plan.pagesRead - before.pagesRead;
      if (read > 0) {
        await ref
            .read(readingLogProvider.notifier)
            .record(read)
            .catchError((Object _) {});
      }
    });
    _writes = operation.then<void>(
      (_) {},
      onError: (Object _, StackTrace _) {},
    );
    return operation;
  }
}
