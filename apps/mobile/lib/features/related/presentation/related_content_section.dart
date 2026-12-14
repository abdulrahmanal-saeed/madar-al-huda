import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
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
  'seerah_season' || 'seerah_episode' => l10n.hadithTargetSeerahEpisode,
  'companion_story' || 'companion_episode' => l10n.hadithTargetCompanionStory,
  'ramadan_session' => l10n.relatedTypeRamadan,
  _ when type.startsWith('academy_') => l10n.relatedTypeAcademy,
  _ => l10n.relatedTypeLibrary,
};

/// The published links of the content being read, or nothing at all.
class RelatedContentSection extends ConsumerWidget {
  const RelatedContentSection({
    required this.type,
    required this.id,
    this.skipPrefix,
    super.key,
  });

  final String type;
  final String id;

  /// Links the page already shows its own way, by the start of their id.
  final String? skipPrefix;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final items = [
      for (final item
          in ref.watch(relatedContentProvider((type: type, id: id))).value ??
              const <RelatedItem>[])
        if (skipPrefix == null || !item.relationshipId.startsWith(skipPrefix!))
          item,
    ];
    if (items.isEmpty) return const SizedBox.shrink();
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    return Padding(
      key: const Key('related-content'),
      padding: const EdgeInsets.only(top: AppSpacing.lg),
      child: Column(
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
              contentPadding: EdgeInsets.zero,
              title: Text(item.title(language) ?? item.id),
              subtitle: Text(
                [
                  relatedTypeLabel(l10n, item.type),
                  ?item.description(language),
                ].join(' · '),
              ),
              trailing: canOpenRelated(item.type, item.id)
                  ? const Icon(Icons.chevron_right_rounded)
                  : null,
              onTap: canOpenRelated(item.type, item.id)
                  ? () async {
                      final messenger = ScaffoldMessenger.of(context);
                      final opened = await openRelated(
                        context,
                        ref,
                        item.type,
                        item.id,
                      );
                      if (!opened) {
                        messenger.showSnackBar(
                          SnackBar(content: Text(l10n.relatedUnavailable)),
                        );
                      }
                    }
                  : null,
            ),
        ],
      ),
    );
  }
}
