/// Local Academy records and certificate eligibility and issuance.
library;

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/generated/app_localizations_ar.dart';
import '../../../core/localization/generated/app_localizations_en.dart';
import '../domain/academy_models.dart';
import '../domain/academy_progress.dart';
import '../domain/certificate_content.dart';
import '../presentation/academy_labels.dart';
import 'academy_data.dart';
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
        if (!e.key.startsWith(academyClearedTrackPrefix)) e.key: e.value,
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
  Map<String, AcademyAttempt> exams,
) async {
  final issued = await store.certificates();
  final have = {for (final c in issued) '${c.kind}:${c.scope}'};
  final offers = [
    for (final o in certificateOffers({
      for (final e in exams.entries) e.key: _result(e.value),
    }))
      if (!have.contains('${o.kind.name}:${o.scope}')) o,
  ];
  return (offers: offers, issued: issued);
}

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
      return _certificateShelf(store, await store.bestAttempts('exam'));
    });

String academyCertificateScope(
  AppLocalizations l10n,
  AcademyCertificateKind kind,
  String scope,
) => switch (kind) {
  AcademyCertificateKind.track => l10n.academyCertificateTrack(
    '${academyLevelTitle(l10n, scope.split('-').first)} — '
    '${academyTrackTitle(l10n, scope.split('-').last)}',
  ),
  AcademyCertificateKind.level => l10n.academyCertificateLevel(
    academyLevelShortTitle(l10n, scope),
  ),
  AcademyCertificateKind.academy => l10n.academyCertificateAcademy,
};

/// The printed content for a record, in both languages.
CertificateContent certificateContentFor(AcademyCertificateRecord record) {
  final kind = AcademyCertificateKind.values.firstWhere(
    (k) => k.name == record.kind,
    orElse: () => AcademyCertificateKind.academy,
  );
  final lines = record.details['scores'];
  final name = record.details['name'];
  return CertificateContent(
    id: record.id,
    issuedOn: record.issuedAt.toLocal(),
    scopeAr: academyCertificateScope(AppLocalizationsAr(), kind, record.scope),
    scopeEn: academyCertificateScope(AppLocalizationsEn(), kind, record.scope),
    learnerName: name is String ? name : null,
    scoreLines: [
      if (lines is List)
        for (final line in lines.whereType<String>()) ?_certificateScore(line),
    ],
  );
}

final _storedScore = RegExp(r'^([A-Z0-9-]+):\s*(\d+)\s*/\s*(\d+)$');
final _levelFinal = RegExp(r'^(FND|FIN|INT|ADV)-FINAL$');
final _trackExam = RegExp(r'^(FND|INT|ADV)-([A-Z]{3})-EXAM$');

CertificateScore? _certificateScore(String line) {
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
    labelAr: label(AppLocalizationsAr()),
    labelEn: label(AppLocalizationsEn()),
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
}) async {
  final exams = await store.bestAttempts('exam');
  final record = AcademyCertificateRecord(
    id: id ?? newCertificateId(),
    kind: offer.kind.name,
    scope: offer.scope,
    issuedAt: (now ?? DateTime.now()).toUtc(),
    details: {
      'examIds': offer.examIds,
      'scores': [
        for (final examId in offer.examIds)
          if (exams[examId] != null)
            '$examId: ${exams[examId]!.score} / ${exams[examId]!.total}',
      ],
      if (name != null && name.trim().isNotEmpty) 'name': name.trim(),
    },
  );
  await store.saveCertificate(record);
  return record;
}
