import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../journeys/application/journeys_catalog.dart';
import '../data/related_content.dart';
import 'open_related.dart';

String relatedTypeLabel(AppLocalizations l10n, String type) => switch (type) {
  'quran_surah' => l10n.relatedTypeSurah,
  'quran_verse' || 'quran_verse_range' => l10n.hadithTargetQuranVerse,
  'tafsir' || 'tafsir_media_episode' => l10n.hadithTargetTafsir,
  'tafsir_journey_unit' => l10n.relatedTypeTafsirJourney,
  'hadith' || 'hadith_book' || 'hadith_chapter' => l10n.hadithTargetHadith,
  'fiqh_category' || 'fiqh_issue' => l10n.hadithTargetFiqhIssue,
  'adhkar' => l10n.hadithTargetAdhkar,
  'hisn' => l10n.hadithTargetHisn,
  'dua' => l10n.relatedTypeDua,
  'merit' => l10n.hadithTargetMerit,
  'name_of_allah' => l10n.hadithTargetNameOfAllah,
  'article' => l10n.hadithTargetArticle,
  'lesson' => l10n.hadithTargetLesson,
  'quiz' => l10n.hadithTargetQuiz,
  'prophet_story' || 'prophet_episode' => l10n.relatedTypeProphetStory,
  'seerah_season' => l10n.relatedTypeSeerahSeason,
  'seerah_episode' => l10n.hadithTargetSeerahEpisode,
  'companion_story' || 'companion_episode' => l10n.hadithTargetCompanionStory,
  'ramadan_session' => l10n.relatedTypeRamadan,
  _ when type.startsWith('academy_') => l10n.relatedTypeAcademy,
  _ => l10n.relatedTypeLibrary,
};

/// The items of one record the user can actually open here, without the ones
/// the page already lists from its own relationship store.
List<RelatedItem> _visible(
  WidgetRef ref,
  String type,
  String id,
  String? skipPrefix,
) {
  final items = ref.watch(relatedContentProvider((type: type, id: id))).value;
  if (items == null) return const [];
  return [
    for (final item in items)
      if (canOpenRelated(item) &&
          // A journey out of its season has no sessions to open.
          (item.type != 'ramadan_session' ||
              ref
                  .watch(journeyCatalogProvider)
                  .any((entry) => entry.id == 'ramadan-v2')) &&
          (skipPrefix == null ||
              !item.relationshipIds.any((r) => r.startsWith(skipPrefix))))
        item,
  ];
}

/// The published links of one record, under the content of its page. Nothing
/// is drawn until there is at least one.
class RelatedContentSection extends ConsumerWidget {
  const RelatedContentSection({
    required this.type,
    required this.id,
    this.skipPrefix,
    super.key,
  });

  final String type;
  final String id;

  /// Relationship ids the page already lists from its own store.
  final String? skipPrefix;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final items = _visible(ref, type, id, skipPrefix);
    if (items.isEmpty) return const SizedBox.shrink();
    final l10n = context.l10n;
    final language = l10n.localeName;
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.lg),
      child: Column(
        key: const Key('related-content'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Semantics(
            header: true,
            child: Text(
              l10n.hadithRelatedContent,
              style: theme.textTheme.titleMedium,
            ),
          ),
          for (final item in items)
            ListTile(
              key: ValueKey('related-${item.type}-${item.id}'),
              contentPadding: EdgeInsets.zero,
              title: Text(
                item.title(language) ?? relatedFallbackTitle(context, item),
              ),
              subtitle: Text(
                [
                  relatedTypeLabel(l10n, item.type),
                  ?item.description(language),
                ].join('\n'),
                maxLines: 3,
                overflow: TextOverflow.ellipsis,
              ),
              trailing: const Icon(Icons.chevron_right),
              onTap: () async {
                final messenger = ScaffoldMessenger.of(context);
                var opened = false;
                try {
                  opened = await openRelated(context, ref, item);
                } on Object {
                  opened = false;
                }
                if (!opened) {
                  messenger.showSnackBar(
                    SnackBar(content: Text(l10n.relatedUnavailable)),
                  );
                }
              },
            ),
        ],
      ),
    );
  }
}

/// For pages with no room for a list: a button that appears only when there
/// is something to show, and opens the list in a sheet.
class RelatedButton extends ConsumerWidget {
  const RelatedButton({required this.type, required this.id, super.key});

  final String type;
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (_visible(ref, type, id, null).isEmpty) return const SizedBox.shrink();
    return IconButton(
      key: ValueKey('related-button-$type-$id'),
      tooltip: context.l10n.hadithRelatedContent,
      icon: const Icon(Icons.hub_outlined),
      onPressed: () => showRelatedSheet(context, [(type: type, id: id)]),
    );
  }
}

Future<void> showRelatedSheet(BuildContext context, List<RelatedKey> keys) =>
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      builder: (_) => SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(16, 0, 16, 24),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            for (final key in keys)
              RelatedContentSection(type: key.type, id: key.id),
          ],
        ),
      ),
    );
