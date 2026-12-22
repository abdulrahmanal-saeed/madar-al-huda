/// Local Academy records and certificate eligibility and issuance.
library;

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../domain/academy_made.dart';
import '../domain/academy_models.dart';
import '../domain/academy_progress.dart';
import '../domain/certificate_content.dart';
import '../domain/certificate_template.dart';
import '../presentation/academy_labels.dart';
import '../presentation/academy_names.dart';
import 'academy_data.dart';
import 'academy_made_data.dart';
import 'academy_path_data.dart';
import 'academy_user_store.dart';

final class AcademyOverview {
  const AcademyOverview({
    required this.stats,
    required this.achievements,
    required this.offers,
    required this.issued,
  });

  final AcademyStats stats;
  final Map<String, DateTime> achievements;

  /// Certificates earned and not issued yet.
  final List<AcademyCertificateOffer> offers;
  final List<AcademyCertificateRecord> issued;
}

AcademyResult _result(AcademyAttempt a) =>
    AcademyResult(score: a.score, total: a.total, passed: a.passed);

/// Computes everything from [store]; also records newly earned achievements.
Future<AcademyOverview> loadAcademyOverview(
  AcademyUserStore? store,
  AcademyCatalog catalog,
) async {
  if (store == null) {
    return AcademyOverview(
      stats: computeAcademyStats(
        catalog: catalog,
        completed: const {},
        bestQuizzes: const {},
        bestExams: const {},
      ),
      achievements: const {},
      offers: const [],
      issued: const [],
    );
  }
  final progress = await store.allLessonProgress();
  final quizzes = await store.bestAttempts('lesson_quiz');
  final exams = await store.bestAttempts('exam');
  final skills = <String, ({int correct, int total})>{};
  for (final attempt in quizzes.values) {
    final raw = attempt.breakdown?['skill'];
    if (raw is! Map) continue;
    raw.forEach((skill, v) {
      if (skill is String &&
          v is Map &&
          v['correct'] is int &&
          v['total'] is int) {
        final now = skills[skill] ?? (correct: 0, total: 0);
        skills[skill] = (
          correct: now.correct + (v['correct'] as int),
          total: now.total + (v['total'] as int),
        );
      }
    });
  }
  final stats = computeAcademyStats(
    catalog: catalog,
    completed: {
      for (final p in progress.values)
        if (p.status == AcademyLessonStatus.completed) p.lessonId,
    },
    bestQuizzes: {for (final e in quizzes.entries) e.key: _result(e.value)},
    bestExams: {for (final e in exams.entries) e.key: _result(e.value)},
    skillTotals: skills,
  );
  for (final id in earnedAchievements(stats)) {
    await store.earn(id);
  }
  final certificates = await _certificateShelf(store, exams);
  return AcademyOverview(
    stats: stats,
    achievements: {
      for (final e in (await store.achievements()).entries)
        if (!e.key.startsWith(academyClearedTrackPrefix) &&
            !e.key.startsWith(academyMadeKeptPrefix))
          e.key: e.value,
    },
    offers: certificates.offers,
    issued: certificates.issued,
  );
}

typedef AcademyCertificateShelf = ({
  List<AcademyCertificateOffer> offers,
  List<AcademyCertificateRecord> issued,
});

Future<AcademyCertificateShelf> _certificateShelf(
  AcademyUserStore store,
  Map<String, AcademyAttempt> exams, {
  AcademyMadeOutline? outline,
  AcademyMadeStanding? standing,
}) async {
  final issued = await store.certificates();
  final have = {for (final c in issued) '${c.kind}:${c.scope}'};
  final offers = [
    for (final o in certificateOffers({
      for (final e in exams.entries) e.key: _result(e.value),
    }))
      if (!have.contains('${o.kind.name}:${o.scope}')) o,
    // A made level or subject the owner gave a certificate: finishing it.
    for (final node in outline?.nodes.values ?? const <AcademyMadeNode>[])
      if (node.certificate &&
          (standing?.isDone(node.id) ?? false) &&
          !have.contains('${AcademyCertificateKind.made.name}:${node.id}'))
        AcademyCertificateOffer(
          kind: AcademyCertificateKind.made,
          scope: node.id,
          examIds: [
            for (final exam in _examsOf(node))
              if (exams[exam.id]?.passed == true) exam.id,
          ],
        ),
  ];
  return (offers: offers, issued: issued);
}

/// Certificates issued on this device, and those that may be issued now.
Future<AcademyCertificateShelf> academyCertificates(
  AcademyUserStore store,
  AcademyMadeOutline outline,
  AcademyMadeStanding standing,
) async => _certificateShelf(
  store,
  await store.bestAttempts('exam'),
  outline: outline,
  standing: standing,
);

final academyCertificateShelfProvider =
    FutureProvider.autoDispose<AcademyCertificateShelf>((ref) async {
      ref.watch(academyProgressVersionProvider);
      final store = await ref.watch(academyUserStoreProvider.future);
      if (store == null) {
        return (
          offers: const <AcademyCertificateOffer>[],
          issued: const <AcademyCertificateRecord>[],
        );
      }
      final outline = await ref.watch(academyMadeProvider.future);
      return academyCertificates(
        store,
        outline,
        await ref.watch(academyMadeStandingProvider.future),
      );
    });

String academyCertificateScope(
  AppLocalizations l10n,
  AcademyCertificateKind kind,
  String scope, [
  AcademyMadeOutline? outline,
]) => switch (kind) {
  AcademyCertificateKind.track => l10n.academyCertificateTrack(
    '${academyLevelTitle(l10n, scope.split('-').first)} — '
    '${academyTrackTitle(l10n, scope.split('-').last)}',
  ),
  AcademyCertificateKind.level => l10n.academyCertificateLevel(
    academyLevelShortTitle(l10n, scope),
  ),
  AcademyCertificateKind.academy => l10n.academyCertificateAcademy,
  AcademyCertificateKind.made =>
    outline?.nodes[scope]?.name(l10n.localeName) ??
        l10n.academyCertificateAcademy,
};

Iterable<AcademyMadeNode> _examsOf(AcademyMadeNode node) sync* {
  if (node.kind == AcademyMadeKind.exam) yield node;
  yield* node.children.expand(_examsOf);
  yield* node.exams;
}

/// The printed content for a record, in both languages. Its names and wording
/// were written into it when it was issued, so a later change by the owner
/// never alters a certificate someone already has.
CertificateContent certificateContentFor(AcademyCertificateRecord record) {
  final kind = AcademyCertificateKind.values.firstWhere(
    (k) => k.name == record.kind,
    orElse: () => AcademyCertificateKind.academy,
  );
  final lines = record.details['scores'];
  final name = record.details['name'];
  final ar = academyLocalizations('ar'), en = academyLocalizations('en');
  String scope(String key, AppLocalizations l10n) =>
      switch (record.details[key]) {
        final String text when text.isNotEmpty => text,
        _ => academyCertificateScope(l10n, kind, record.scope),
      };
  final content = CertificateContent(
    id: record.id,
    issuedOn: record.issuedAt.toLocal(),
    scopeAr: scope('scopeAr', ar),
    scopeEn: scope('scopeEn', en),
    learnerName: name is String ? name : null,
    scoreLines: [
      if (lines is List)
        for (final line in lines) ?_certificateScore(line),
    ],
  );
  final template = CertificateTemplate.fromFeed(record.details['template']);
  return template?.apply(content) ?? content;
}

final _storedScore = RegExp(r'^([A-Z0-9-]+):\s*(\d+)\s*/\s*(\d+)$');
final _levelFinal = RegExp(r'^(FND|FIN|INT|ADV)-FINAL$');
final _trackExam = RegExp(r'^(FND|INT|ADV)-([A-Z]{3})-EXAM$');

CertificateScore? _certificateScore(Object? line) {
  if (line case {
    'ar': final String ar,
    'en': final String en,
    'result': final String result,
  }) {
    return (labelAr: ar, labelEn: en, result: result);
  }
  if (line is! String) return null;
  final match = _storedScore.firstMatch(line.trim());
  if (match == null) return null;
  final id = match[1]!;
  final storedLevel = _levelFinal.firstMatch(id)?[1];
  final level = storedLevel == 'FIN' ? 'FND' : storedLevel;
  final track = _trackExam.firstMatch(id)?[2];
  String label(AppLocalizations l10n) {
    if (level != null) {
      return academyCertificateScope(l10n, AcademyCertificateKind.level, level);
    }
    if (id == 'ACADEMY-FINAL' || academyTrackOrder.contains(track)) {
      return academyExamTitle(l10n, id);
    }
    return l10n.academyExamGenericName;
  }

  return (
    labelAr: label(academyLocalizations('ar')),
    labelEn: label(academyLocalizations('en')),
    result: '${match[2]} / ${match[3]}',
  );
}

/// Issues the certificate for [offer] on this device and returns its record.
/// The learner's name, if given, is kept only in this record.
Future<AcademyCertificateRecord> issueCertificate(
  AcademyUserStore store,
  AcademyCertificateOffer offer, {
  String? name,
  DateTime? now,
  String? id,
  AcademyMadeOutline? outline,
}) async {
  final exams = await store.bestAttempts('exam');
  final core = outline?.core ?? AcademyCore.standard;
  String scope(String language) => academyCertificateScope(
    academyLocalizations(language, core),
    offer.kind,
    offer.scope,
    outline,
  );
  final record = AcademyCertificateRecord(
    id: id ?? newCertificateId(),
    kind: offer.kind.name,
    scope: offer.scope,
    issuedAt: (now ?? DateTime.now()).toUtc(),
    details: {
      'examIds': offer.examIds,
      'scores': [
        for (final examId in offer.examIds)
          if (exams[examId] case final exam?)
            if (outline?.nodes[examId] case final node?)
              {
                'ar': node.name('ar'),
                'en': node.name('en'),
                'result': '${exam.score} / ${exam.total}',
              }
            else
              '$examId: ${exam.score} / ${exam.total}',
      ],
      'scopeAr': scope('ar'),
      'scopeEn': scope('en'),
      'template': ?outline?.certificateJson,
      if (name != null && name.trim().isNotEmpty) 'name': name.trim(),
    },
  );
  await store.saveCertificate(record);
  return record;
}
