import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/devotional_audio_button.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../academy/data/academy_data.dart';
import '../../articles/data/article_catalog.dart';
import '../../articles/presentation/articles_screen.dart';
import '../../fiqh/data/fiqh_catalog.dart';
import '../../fiqh/presentation/fiqh_screen.dart';
import '../../hadith/data/hadith_app_data.dart';
import '../../hadith/presentation/hadith_record_reader.dart';
import '../../names/names_screen.dart';
import '../../quran/data/mushaf_edition.dart';
import '../domain/journey_definition.dart';
import 'journey_sections.dart';

/// Block types whose words come with the session's reviewed content rather
/// than from another record.
const journeyTextBlockTypes = {'overview', 'detailed', 'reflection', 'note'};

/// Reference kinds this version can show. Any other kind, and any record
/// that is not published, shows as unavailable: never guessed at.
const journeyRenderedKinds = {
  'article',
  'fiqh',
  'hadith',
  'names-of-allah',
  'academy-lesson',
  'media',
  'quran-range',
  'tafsir-journey-unit',
};

/// Shows one block of a session by reusing the app's own widgets for the
/// record it points to.
class JourneyBlockView extends StatelessWidget {
  const JourneyBlockView({
    required this.block,
    this.text,
    this.vocabulary = const [],
    super.key,
  });

  final JourneyContentBlock block;

  /// The reviewed words for a text block, from the session's content.
  final String? text;

  /// The reviewed word list for a `vocabulary` block.
  final List<({String term, String meaning})> vocabulary;

  @override
  Widget build(BuildContext context) {
    final reference = block.reference;
    if (reference == null) {
      return switch (block.type) {
        'vocabulary' when vocabulary.isNotEmpty => JourneySection(
          title: journeyCopy(context, 'المفردات', 'Vocabulary'),
          icon: Icons.translate_rounded,
          child: JourneyVocabularyList(items: vocabulary),
        ),
        final type
            when journeyTextBlockTypes.contains(type) &&
                text != null &&
                text!.trim().isNotEmpty =>
          JourneySection(
            title: _textTitle(context, type),
            icon: _textIcon(type),
            child: JourneyProse(text!),
          ),
        _ => const JourneyPartUnavailable(),
      };
    }
    return switch (reference.kind) {
      'article' => _ArticleBlock(id: reference.id),
      'fiqh' => _FiqhBlock(id: reference.id),
      'hadith' => _HadithBlock(id: reference.id),
      'names-of-allah' => _NameBlock(id: reference.id),
      'academy-lesson' => _AcademyLessonBlock(id: reference.id),
      'media' => _MediaBlock(id: reference.id),
      'quran-range' => _QuranRangeBlock(id: reference.id),
      'tafsir-journey-unit' => _LinkCard(
        icon: Icons.menu_book_rounded,
        title: journeyCopy(context, 'رحلة مع القرآن', 'Quran Tafsir Journey'),
        onTap: () => context.push(AppRoutes.tafsirJourney),
      ),
      _ => const JourneyPartUnavailable(),
    };
  }

  static String _textTitle(BuildContext context, String type) => switch (type) {
    'overview' => journeyCopy(context, 'المعنى الإجمالي', 'Overview'),
    'detailed' => journeyCopy(
      context,
      'الشرح التفصيلي',
      'Detailed explanation',
    ),
    'reflection' => journeyCopy(context, 'وقفة تأمل', 'Reflection'),
    _ => journeyCopy(context, 'ملاحظة', 'Note'),
  };

  static IconData _textIcon(String type) => switch (type) {
    'overview' => Icons.lightbulb_outline_rounded,
    'detailed' => Icons.article_outlined,
    'reflection' => Icons.self_improvement_rounded,
    _ => Icons.sticky_note_2_outlined,
  };
}

/// A tappable row that opens a record on its own screen.
class _LinkCard extends StatelessWidget {
  const _LinkCard({
    required this.icon,
    required this.title,
    this.subtitle,
    this.onTap,
    this.trailing,
  });

  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback? onTap;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Card(
      margin: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
      color: colors.surfaceContainerLow,
      elevation: 0,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(18),
        side: BorderSide(color: colors.outlineVariant.withValues(alpha: .55)),
      ),
      child: ListTile(
        leading: Icon(icon, color: colors.primary),
        title: Text(title, maxLines: 2, overflow: TextOverflow.ellipsis),
        subtitle: subtitle == null
            ? null
            : Text(subtitle!, maxLines: 3, overflow: TextOverflow.ellipsis),
        trailing:
            trailing ??
            (onTap == null
                ? null
                : const Icon(Icons.chevron_right_rounded, semanticLabel: '')),
        onTap: onTap,
      ),
    );
  }
}

Widget _loading() => const Padding(
  padding: EdgeInsets.all(AppSpacing.md),
  child: Center(child: CircularProgressIndicator()),
);

bool _ar(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'ar';

class _ArticleBlock extends ConsumerWidget {
  const _ArticleBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ar = _ar(context);
    return ref
        .watch(articleCatalogProvider)
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (catalog) {
            final article = catalog?.articles
                .where((row) => row['id'] == id && row['status'] == 'published')
                .firstOrNull;
            final title = articleText(article?['title'], ar);
            if (catalog == null || article == null || title.isEmpty) {
              return const JourneyPartUnavailable();
            }
            return _LinkCard(
              icon: Icons.article_outlined,
              title: title,
              subtitle: articleExcerpt(article, ar),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) =>
                      ArticleDetailScreen(catalog: catalog, article: article),
                ),
              ),
            );
          },
        );
  }
}

class _FiqhBlock extends ConsumerWidget {
  const _FiqhBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ar = _ar(context);
    return ref
        .watch(fiqhCatalogProvider)
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (catalog) {
            final issue = catalog?.issues
                .where((row) => row['id'] == id && row['status'] == 'published')
                .firstOrNull;
            final title = fiqhText(issue?['title'], ar);
            if (issue == null || title.isEmpty) {
              return const JourneyPartUnavailable();
            }
            return _LinkCard(
              icon: Icons.balance_rounded,
              title: title,
              subtitle: fiqhText(issue['summary'], ar),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) => FiqhIssueScreen(issue: issue),
                ),
              ),
            );
          },
        );
  }
}

class _HadithBlock extends ConsumerWidget {
  const _HadithBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final language = _ar(context) ? 'ar' : 'en';
    return ref
        .watch(hadithRecordProvider(id))
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (record) {
            final text = record?.text.pick(language) ?? '';
            if (record == null || text.isEmpty) {
              return const JourneyPartUnavailable();
            }
            final title = record.title.pick(language);
            return _LinkCard(
              icon: Icons.format_quote_rounded,
              title: title.isNotEmpty
                  ? title
                  : journeyCopy(context, 'حديث شريف', 'Hadith'),
              subtitle: text,
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) => HadithRecordReaderScreen(
                    items: [(stableId: record.stableId, number: null)],
                  ),
                ),
              ),
            );
          },
        );
  }
}

class _NameBlock extends ConsumerWidget {
  const _NameBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ar = _ar(context);
    return ref
        .watch(divineNamesProvider)
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (names) {
            final name = names.where((name) => name.id == id).firstOrNull;
            if (name == null) return const JourneyPartUnavailable();
            return _LinkCard(
              icon: Icons.auto_awesome_outlined,
              title: ar ? name.display : name.transliteration,
              subtitle: ar ? name.description.ar : name.description.en,
              onTap: () => context.push(AppRoutes.names),
            );
          },
        );
  }
}

class _AcademyLessonBlock extends ConsumerWidget {
  const _AcademyLessonBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final language = _ar(context) ? 'ar' : 'en';
    return ref
        .watch(academyCatalogProvider)
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (catalog) {
            final lesson = catalog.lessons[id];
            final title = lesson?.title?.forLanguage(language);
            if (lesson == null || title == null) {
              return const JourneyPartUnavailable();
            }
            return _LinkCard(
              icon: Icons.school_outlined,
              title: title,
              subtitle: journeyCopy(
                context,
                'درس من الأكاديمية',
                'Academy lesson',
              ),
              onTap: () => context.push(AppRoutes.academyLesson(id)),
            );
          },
        );
  }
}

/// Library recordings are named by their content hash, so an id outside
/// that pattern is never turned into a request.
final _libraryMedia = RegExp(r'^Library-[a-f0-9]{32}[.]mp3$');

class _MediaBlock extends StatelessWidget {
  const _MediaBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context) {
    if (!_libraryMedia.hasMatch(id)) return const JourneyPartUnavailable();
    final title = journeyCopy(context, 'تسجيل صوتي', 'Audio recording');
    return _LinkCard(
      icon: Icons.headphones_rounded,
      title: title,
      trailing: DevotionalAudioButton(
        recording: (
          url: libraryFeedUrl.replace(queryParameters: {'library_media': id}),
          bytes: 0,
        ),
        title: title,
      ),
    );
  }
}

/// `surah:from-to`, such as `2:1-5`, within the Mushaf's bounds.
final _quranRange = RegExp(r'^([0-9]{1,3}):([0-9]{1,3})-([0-9]{1,3})$');

({int surah, int from, int to})? parseQuranRange(String id) {
  final match = _quranRange.firstMatch(id);
  if (match == null) return null;
  final surah = int.parse(match[1]!);
  final from = int.parse(match[2]!);
  final to = int.parse(match[3]!);
  if (surah < 1 || surah > 114 || from < 1 || to < from || to > 286) {
    return null;
  }
  return (surah: surah, from: from, to: to);
}

/// The subtitle of a Quran range: the surah's name and the verse range in
/// the reader's own digits, as "البقرة ١٨٣–١٨٥" or "Al-Baqarah 183–185".
/// Without the surah's name (the Mushaf data is still loading) it reads
/// "سورة ٢، الآيات ١٨٣–١٨٥". No colon: "2:183" next to a dash is reordered
/// in right-to-left text and reads as "185-2:183".
String quranRangeLabel(
  String language,
  ({int surah, int from, int to}) range, {
  String? surahName,
}) {
  final ar = language == 'ar';
  final number = decimalFormat(language).format;
  final single = range.from == range.to;
  final verses = single
      ? number(range.from)
      : '${number(range.from)}–${number(range.to)}';
  if (surahName != null && surahName.isNotEmpty) return '$surahName $verses';
  final surah = number(range.surah);
  if (ar) {
    return 'سورة $surah، ${single ? 'الآية' : 'الآيات'} $verses';
  }
  return 'Surah $surah, ${single ? 'verse' : 'verses'} $verses';
}

class _QuranRangeBlock extends ConsumerWidget {
  const _QuranRangeBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final range = parseQuranRange(id);
    if (range == null) return const JourneyPartUnavailable();
    final language = Localizations.localeOf(context).languageCode;
    final edition = ref.watch(mushafEditionProvider).value;
    return _LinkCard(
      icon: Icons.chrome_reader_mode_outlined,
      title: journeyCopy(
        context,
        'اقرأ الآيات في المصحف',
        'Read in the Mushaf',
      ),
      subtitle: quranRangeLabel(
        language,
        range,
        surahName: edition?.surahs[range.surah - 1].name(language),
      ),
      onTap: () => context.push(AppRoutes.verse(range.surah, range.from)),
    );
  }
}
