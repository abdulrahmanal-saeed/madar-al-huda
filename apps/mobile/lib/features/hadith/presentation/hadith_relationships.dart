import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../data/hadith_app_data.dart';
import '../domain/hadith_records.dart';
import 'hadith_record_reader.dart';

/// The words for a relationship's target type.
String hadithTargetLabel(AppLocalizations l10n, HadithTargetType type) =>
    switch (type) {
      HadithTargetType.quranVerse => l10n.hadithTargetQuranVerse,
      HadithTargetType.tafsir => l10n.hadithTargetTafsir,
      HadithTargetType.fiqhIssue => l10n.hadithTargetFiqhIssue,
      HadithTargetType.adhkar => l10n.hadithTargetAdhkar,
      HadithTargetType.hisn => l10n.hadithTargetHisn,
      HadithTargetType.merit => l10n.hadithTargetMerit,
      HadithTargetType.article => l10n.hadithTargetArticle,
      HadithTargetType.lesson => l10n.hadithTargetLesson,
      HadithTargetType.quiz => l10n.hadithTargetQuiz,
      HadithTargetType.nameOfAllah => l10n.hadithTargetNameOfAllah,
      HadithTargetType.seerahEpisode => l10n.hadithTargetSeerahEpisode,
      HadithTargetType.companionStory => l10n.hadithTargetCompanionStory,
      HadithTargetType.hadith => l10n.hadithTargetHadith,
    };

/// The words for how a relationship links its target.
String hadithRelationLabel(AppLocalizations l10n, HadithRelationType type) =>
    switch (type) {
      HadithRelationType.exactNarration => l10n.hadithRelationExactNarration,
      HadithRelationType.excerpt => l10n.hadithRelationExcerpt,
      HadithRelationType.relatedNarration =>
        l10n.hadithRelationRelatedNarration,
      HadithRelationType.supportingEvidence =>
        l10n.hadithRelationSupportingEvidence,
      HadithRelationType.thematic => l10n.hadithRelationThematic,
    };

/// Where a target opens in the app, or null when this app has no page for it.
/// A verse, a remembrance group and a library section open inside the app and
/// work offline; a hadith opens in the reader (installed, or online).
String? hadithTargetRoute(HadithRelationship relation) {
  final id = relation.targetId;
  switch (relation.targetType) {
    case HadithTargetType.quranVerse:
    case HadithTargetType.tafsir:
      final parts = id.split(':');
      final tail = parts.length >= 2 ? parts.sublist(parts.length - 2) : parts;
      final surah = int.tryParse(tail.first);
      final ayah = int.tryParse(tail.last.split('-').first);
      return surah == null || ayah == null
          ? null
          : AppRoutes.verse(surah, ayah);
    case HadithTargetType.adhkar:
    case HadithTargetType.hisn:
    case HadithTargetType.merit:
      return AppRoutes.adhkar;
    case HadithTargetType.article:
      return AppRoutes.articles;
    case HadithTargetType.lesson:
    case HadithTargetType.quiz:
      return AppRoutes.lessons;
    case HadithTargetType.nameOfAllah:
      return AppRoutes.names;
    case HadithTargetType.seerahEpisode:
    case HadithTargetType.companionStory:
      final section = id.split('/').first;
      return AppRoutes.librarySection(section);
    case HadithTargetType.fiqhIssue:
      return AppRoutes.fiqh;
    case HadithTargetType.hadith:
      return null;
  }
}

/// The approved relationships of a hadith, as a list of tappable rows. Only
/// links a person approved and published are ever here; nothing is inferred.
class HadithRelationshipsList extends ConsumerWidget {
  const HadithRelationshipsList({required this.relationships, super.key});
  final List<HadithRelationship> relationships;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    return Column(
      key: const Key('hadith-relationships'),
      children: [
        for (final relation in relationships)
          _RelationTile(relation: relation, language: language, theme: theme),
      ],
    );
  }
}

class _RelationTile extends ConsumerWidget {
  const _RelationTile({
    required this.relation,
    required this.language,
    required this.theme,
  });
  final HadithRelationship relation;
  final String language;
  final ThemeData theme;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final kind = hadithTargetLabel(l10n, relation.targetType);
    final label = relation.targetLabel.pick(language);
    final isHadith = relation.targetType == HadithTargetType.hadith;
    // A hadith target opens only when it can be read: installed, or online.
    final readable = isHadith
        ? ref.watch(hadithRecordProvider(relation.targetId)).asData?.value !=
              null
        : true;
    final route = hadithTargetRoute(relation);
    final evidence = [
      for (final e in relation.evidence)
        if ([
          e.reference,
          e.note.pick(language),
        ].where((p) => p.isNotEmpty).join(' — ').isNotEmpty)
          [
            e.reference,
            e.note.pick(language),
          ].where((p) => p.isNotEmpty).join(' — '),
    ];
    return ListTile(
      key: Key('hadith-relation-${relation.id}'),
      contentPadding: EdgeInsets.zero,
      enabled: readable,
      title: Text(label.isNotEmpty ? label : '$kind · ${relation.targetId}'),
      subtitle: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            '$kind · ${hadithRelationLabel(l10n, relation.relationType)}',
            style: theme.textTheme.labelMedium,
          ),
          if (relation.description.pick(language).isNotEmpty)
            Text(relation.description.pick(language)),
          for (final line in evidence.take(2))
            Text(
              l10n.hadithRelationEvidence(line),
              style: theme.textTheme.bodySmall,
            ),
          if (!readable)
            Text(
              l10n.hadithRelationUnavailableOffline,
              style: theme.textTheme.bodySmall,
            ),
        ],
      ),
      trailing: readable && (isHadith || route != null)
          ? const Icon(Icons.chevron_right)
          : null,
      onTap: !readable
          ? null
          : isHadith
          ? () => Navigator.of(context).push(
              MaterialPageRoute<void>(
                builder: (_) => HadithRecordReaderScreen(
                  items: [(stableId: relation.targetId, number: null)],
                ),
              ),
            )
          : route == null
          ? null
          : () => context.push(route),
    );
  }
}
