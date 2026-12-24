import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/managed_library.dart';
import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../adhkar/data/adhkar_catalog.dart';
import '../../adhkar/presentation/hisn_screen.dart';
import '../../adhkar/presentation/merits_screen.dart';
import '../../articles/data/article_catalog.dart';
import '../../articles/presentation/articles_screen.dart';
import '../../fiqh/data/fiqh_catalog.dart';
import '../../fiqh/presentation/fiqh_screen.dart';
import '../../library/presentation/managed_content_screen.dart';
import '../../names/names_screen.dart';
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

/// Where a target opens when it is a place rather than one item: a verse, or a
/// library series (with the season and episode the link names). Everything
/// else opens its exact item with [openHadithRelationTarget].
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
    case HadithTargetType.seerahEpisode:
    case HadithTargetType.companionStory:
      final section = id.split('/').first;
      final season = relation.locator['season'];
      final episode = relation.locator['episode'];
      return Uri(
        path: AppRoutes.librarySection(section),
        queryParameters: {
          if (season != null && season.isNotEmpty) 'season': season,
          if (episode != null && episode.isNotEmpty) 'episode': episode,
        },
      ).toString();
    default:
      return null;
  }
}

/// Opens the EXACT item a relationship points at, by its id: the article, the
/// lesson or its quiz, the name of Allah, the dhikr, the Hisn al-Muslim topic,
/// the merit of remembrance, the fiqh issue, the verse, the library episode.
/// Returns false when this device does not have that item (nothing opens), so
/// the caller can say so instead of landing on a list the reader must search.
/// A hadith target opens in the reader, from the tile.
Future<bool> openHadithRelationTarget(
  BuildContext context,
  WidgetRef ref,
  HadithRelationship relation,
) async {
  final id = relation.targetId;
  final navigator = Navigator.of(context);
  final arabic = Localizations.localeOf(context).languageCode == 'ar';
  Future<void> push(Widget screen) =>
      navigator.push<void>(MaterialPageRoute(builder: (_) => screen));
  Map<String, Object?>? row(Map<String, Object?>? feed, String key) {
    final library = feed?['library'];
    final rows = library is Map ? library[key] : null;
    if (rows is! List) return null;
    return rows
        .whereType<Map<String, Object?>>()
        .where((r) => r['id'] == id)
        .firstOrNull;
  }

  switch (relation.targetType) {
    case HadithTargetType.article:
      final catalog = await ref.read(articleCatalogProvider.future);
      final article = catalog?.articles.where((a) => a['id'] == id).firstOrNull;
      if (catalog == null ||
          article == null ||
          !articleReadableIn(article, arabic)) {
        return false;
      }
      await push(ArticleDetailScreen(catalog: catalog, article: article));
    case HadithTargetType.lesson:
    case HadithTargetType.quiz:
      final feed = await ref.read(managedLibraryProvider.future);
      final lesson = row(feed, 'lessons');
      if (lesson == null) return false;
      if (relation.targetType == HadithTargetType.quiz) {
        final questions = lesson['questions'];
        if (questions is! List || questions.isEmpty) return false;
        await push(
          ManagedQuizScreen(
            questions.whereType<Map<String, Object?>>().toList(),
          ),
        );
      } else {
        await push(
          ManagedContentDetail(row: lesson, section: AppSection.lessons),
        );
      }
    case HadithTargetType.nameOfAllah:
      final names = ref.read(divineNamesProvider).asData?.value ?? const [];
      final name = names.where((n) => n.id == id).firstOrNull;
      if (name == null) return false;
      await push(NameDetailScreen(name: name));
    case HadithTargetType.adhkar:
      final catalog = await ref.read(adhkarCatalogProvider.future);
      final entry = catalog.groups
          .expand((g) => g.entries)
          .where((e) => e.id == id)
          .firstOrNull;
      if (entry == null) return false;
      await push(DhikrEntryScreen(entry: entry));
    case HadithTargetType.merit:
      final catalog = await ref.read(adhkarCatalogProvider.future);
      final entry = catalog.merits.where((e) => e.id == id).firstOrNull;
      if (entry == null) return false;
      await push(MeritDetailScreen(entry: entry));
    case HadithTargetType.hisn:
      // By the topic's stable id, never by its place in the list: reordering,
      // inserting or deleting topics cannot make a link open another topic.
      final catalog = await ref.read(adhkarCatalogProvider.future);
      if (!catalog.hisnTopics.any((t) => t.id == id)) return false;
      await push(HisnScreen(catalog: catalog, initialTopicId: id));
    case HadithTargetType.fiqhIssue:
      final catalog = await ref.read(fiqhCatalogProvider.future);
      final issue = catalog?.issues.where((i) => i['id'] == id).firstOrNull;
      if (issue == null) return false;
      await push(FiqhIssueScreen(issue: issue));
    case HadithTargetType.quranVerse:
    case HadithTargetType.tafsir:
    case HadithTargetType.seerahEpisode:
    case HadithTargetType.companionStory:
      final route = hadithTargetRoute(relation);
      if (route == null || !context.mounted) return false;
      await context.push(route);
    case HadithTargetType.hadith:
      return false;
  }
  return true;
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
    final evidence = [
      for (final e in relation.evidence)
        if ([
          e.reference,
          e.note.pick(language),
        ].where((p) => p.isNotEmpty).join(' — ').isNotEmpty)
          localizedDigits(
            [
              e.reference,
              e.note.pick(language),
            ].where((p) => p.isNotEmpty).join(' — '),
            language,
          ),
    ];
    return ListTile(
      key: Key('hadith-relation-${relation.id}'),
      contentPadding: EdgeInsets.zero,
      enabled: readable,
      title: Text(
        label.isNotEmpty
            ? label
            : '$kind${context.labelSeparator}${relation.targetId}',
      ),
      subtitle: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            '$kind${context.labelSeparator}${hadithRelationLabel(l10n, relation.relationType)}',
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
      trailing: readable ? const Icon(Icons.chevron_right) : null,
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
          : () async {
              final messenger = ScaffoldMessenger.of(context);
              final missing = l10n.hadithRelationNotOnDevice;
              final opened = await openHadithRelationTarget(
                context,
                ref,
                relation,
              );
              if (!opened) {
                messenger.showSnackBar(SnackBar(content: Text(missing)));
              }
            },
    );
  }
}
