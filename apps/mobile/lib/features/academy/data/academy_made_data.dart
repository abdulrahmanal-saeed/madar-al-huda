/// Loads what the owner made in the dashboard (`academy_made.dart`) and where
/// this learner stands in it.
library;

import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/content/hosted_feed.dart';
import '../../../core/content/managed_library.dart' show libraryFeedUrl;
import '../domain/academy_made.dart';
import 'academy_data.dart';
import 'academy_path_data.dart';
import 'academy_user_store.dart';

/// Finished made levels, subjects and units are remembered as achievement
/// rows with this prefix, like cleared tracks, and are not shown as
/// achievements either.
const academyMadeKeptPrefix = 'made:';

/// Saved with the rest of the Academy's offline copy, so its size and its
/// removal are the ones the learner already sees.
const _cacheName = 'madar-academy-made';

Uri academyMadeFeedUrl(String feed, [Map<String, String> more = const {}]) =>
    libraryFeedUrl.replace(
      queryParameters: {'feed': feed, 'reader': '$academyMadeReader', ...more},
    );

/// The outline in use. A saved copy is used at once and checked in the
/// background; one this build cannot read leaves the last good copy in place,
/// and with neither the built-in Academy stays exactly as it is.
final academyMadeProvider =
    AsyncNotifierProvider<AcademyMade, AcademyMadeOutline>(
      AcademyMade.new,
      retry: (_, _) => null,
    );

class AcademyMade extends AsyncNotifier<AcademyMadeOutline> {
  @override
  Future<AcademyMadeOutline> build() async {
    if (!ref.watch(appSettingsProvider.select((s) => s.academyEnabled))) {
      return AcademyMadeOutline.empty;
    }
    final feed = ref.watch(hostedFeedProvider);
    final saved = await feed.hasCache(_cacheName);
    final outline = await _load(feed, preferCache: true);
    if (ref.mounted) ref.read(academyCoreProvider.notifier).use(outline.core);
    if (saved && ref.mounted) unawaited(refresh());
    return outline;
  }

  Future<void> refresh() async {
    final fresh = await _load(ref.read(hostedFeedProvider));
    if (!ref.mounted) return;
    final now = state.asData?.value;
    // Offline and nothing saved answers "empty": it never replaces content.
    if (now == null || fresh.version == 0 || fresh.version == now.version) {
      return;
    }
    ref.read(academyCoreProvider.notifier).use(fresh.core);
    state = AsyncData(fresh);
  }

  Future<AcademyMadeOutline> _load(
    HostedFeed feed, {
    bool preferCache = false,
  }) => feed.load(
    url: academyMadeFeedUrl('academy-catalog'),
    cacheName: _cacheName,
    decode: AcademyMadeOutline.parse,
    fallback: () async => AcademyMadeOutline.empty,
    preferCache: preferCache,
  );
}

/// One lesson's text, kept on the device once it was opened.
final academyMadeLessonProvider = FutureProvider.autoDispose
    .family<AcademyMadeLesson, String>(
      (ref, id) => loadAcademyMadeLesson(ref.watch(hostedFeedProvider), id),
      retry: (_, _) => null,
    );

Future<AcademyMadeLesson> loadAcademyMadeLesson(HostedFeed feed, String id) =>
    feed.load(
      url: academyMadeFeedUrl('academy-catalog-lesson', {'id': id}),
      cacheName: '$_cacheName-$id',
      decode: (raw) => AcademyMadeLesson.parse(raw, id),
      fallback: () => throw const FormatException('Academy lesson unavailable'),
    );

bool _passed(AcademyAttempt a) =>
    a.passed ?? (a.passMark == null && a.total > 0);

/// Where the learner stands, remembering what was finished. Without a store
/// nothing can be recorded, so nothing is locked.
Future<AcademyMadeStanding> loadAcademyMadeStanding(
  AcademyUserStore? store,
  AcademyMadeOutline outline, {
  Set<String> core = const {},
}) async {
  if (store == null) {
    return computeAcademyMadeStanding(
      outline,
      const AcademyMadeProgress(),
      openAll: true,
    );
  }
  final lessons = await store.allLessonProgress();
  final quizzes = await store.bestAttempts('lesson_quiz');
  final exams = await store.bestAttempts('exam');
  final earned = (await store.achievements()).keys;
  Set<String> remembered(String prefix) => {
    for (final id in earned)
      if (id.startsWith(prefix)) id.substring(prefix.length),
  };
  final kept = remembered(academyMadeKeptPrefix);
  final standing = computeAcademyMadeStanding(
    outline,
    AcademyMadeProgress(
      read: {
        for (final p in lessons.values)
          if (p.status == AcademyLessonStatus.completed) p.lessonId,
      },
      passed: {
        for (final e in [...quizzes.entries, ...exams.entries])
          if (_passed(e.value)) e.key,
      },
      touched: {...lessons.keys, ...exams.keys},
      kept: kept,
      core: {...core, ...remembered(academyClearedTrackPrefix)},
    ),
  );
  for (final id in standing.finished(outline).difference(kept)) {
    await store.earn('$academyMadeKeptPrefix$id');
  }
  return standing;
}

final academyMadeStandingProvider =
    FutureProvider.autoDispose<AcademyMadeStanding>((ref) async {
      ref.watch(academyProgressVersionProvider);
      final outline = await ref.watch(academyMadeProvider.future);
      final store = await ref.watch(academyUserStoreProvider.future);
      if (outline.isEmpty) return loadAcademyMadeStanding(null, outline);
      Set<String> core;
      try {
        core = (await ref.watch(academyPathProvider.future)).cleared;
      } on Object {
        // The built-in path is not readable now; what it remembered counts.
        core = const {};
      }
      return loadAcademyMadeStanding(store, outline, core: core);
    }, retry: (_, _) => null);

/// Whether [examId] may be started now, by its own attempt limit.
final academyMadeAttemptsProvider = FutureProvider.autoDispose
    .family<({bool allowed, int? left, int? retryAt}), String>((
      ref,
      examId,
    ) async {
      ref.watch(academyProgressVersionProvider);
      final outline = await ref.watch(academyMadeProvider.future);
      final store = await ref.watch(academyUserStoreProvider.future);
      final exam = outline.nodes[examId];
      return academyMadeAttempts(
        maxAttempts: exam?.maxAttempts ?? 0,
        cooldownHours: exam?.cooldownHours ?? 0,
        starts: await store?.examStarts(examId) ?? const [],
        now: DateTime.now().millisecondsSinceEpoch ~/ 1000,
      );
    }, retry: (_, _) => null);

/// The owner's names for the built-in levels and subjects, for every screen
/// that shows one (see `academy_names.dart`).
/// Filled when the Academy loads, so opening the app asks for nothing more.
final academyCoreProvider = NotifierProvider<AcademyCoreInUse, AcademyCore>(
  AcademyCoreInUse.new,
);

class AcademyCoreInUse extends Notifier<AcademyCore> {
  @override
  AcademyCore build() => AcademyCore.standard;
  void use(AcademyCore core) => state = core;
}
