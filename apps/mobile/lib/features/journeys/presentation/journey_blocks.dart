import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/devotional_audio_button.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../academy/data/academy_data.dart';
import '../../academy/presentation/academy_activity_panel.dart';
import '../../adhkar/data/adhkar_catalog.dart';
import '../../adhkar/presentation/hisn_screen.dart';
import '../../adhkar/presentation/merits_screen.dart';
import '../../articles/data/article_catalog.dart';
import '../../articles/presentation/articles_screen.dart';
import '../../fiqh/data/fiqh_catalog.dart';
import '../../fiqh/presentation/fiqh_screen.dart';
import '../../hadith/data/hadith_app_data.dart';
import '../../hadith/presentation/hadith_record_reader.dart';
import '../../home/data/daily_duas.dart';
import '../../library/domain/library_sections.dart' as sections;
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
  'academy-activity',
  'academy-assessment',
  'adhkar',
  'hisn',
  'dua',
  'media',
  'quran-range',
  'tafsir',
  'recitation',
  'story',
  'seerah',
  'companion-story',
  'journey-session',
  'tafsir-journey-unit',
};

/// Shows one block of a session by reusing the app's own widgets for the
/// record it points to.
class JourneyBlockView extends StatelessWidget {
  const JourneyBlockView({
    required this.block,
    this.definition,
    this.text,
    this.vocabulary = const [],
    super.key,
  });

  final JourneyContentBlock block;

  /// The journey the block belongs to, for a link to another of its
  /// sessions.
  final JourneyDefinition? definition;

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
      'tafsir' => _TafsirBlock(id: reference.id),
      'recitation' => _RecitationBlock(id: reference.id),
      'adhkar' => _DhikrBlock(id: reference.id),
      'hisn' => _HisnBlock(id: reference.id),
      'dua' => _DuaBlock(id: reference.id),
      'academy-activity' => _AcademyActivityBlock(id: reference.id),
      'academy-assessment' => _AcademyAssessmentBlock(id: reference.id),
      'story' ||
      'seerah' ||
      'companion-story' => _LibraryEpisodeBlock(id: reference.id),
      'journey-session' => _SessionLinkBlock(
        definition: definition,
        id: reference.id,
      ),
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
        borderRadius: context.corners(18),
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
            if (catalog == null ||
                article == null ||
                !articleReadableIn(article, ar) ||
                title.isEmpty) {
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

/// `work:surah:ayah`, such as `muyassar:2:183`: the verse opens with its
/// tafsir in the Mushaf.
final _tafsirId = RegExp(
  r'^[a-z0-9][a-z0-9_-]{0,63}:([0-9]{1,3}):([0-9]{1,3})$',
);

({int surah, int ayah})? parseTafsirId(String id) {
  final match = _tafsirId.firstMatch(id);
  if (match == null) return null;
  final surah = int.parse(match[1]!);
  final ayah = int.parse(match[2]!);
  if (surah < 1 || surah > 114 || ayah < 1 || ayah > 286) return null;
  return (surah: surah, ayah: ayah);
}

class _TafsirBlock extends ConsumerWidget {
  const _TafsirBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final verse = parseTafsirId(id);
    if (verse == null) return const JourneyPartUnavailable();
    final language = Localizations.localeOf(context).languageCode;
    final edition = ref.watch(mushafEditionProvider).value;
    return _LinkCard(
      icon: Icons.menu_book_outlined,
      title: journeyCopy(context, 'تفسير الآية', 'Tafsir of the verse'),
      subtitle: quranRangeLabel(language, (
        surah: verse.surah,
        from: verse.ayah,
        to: verse.ayah,
      ), surahName: edition?.surahs[verse.surah - 1].name(language)),
      onTap: () => context.push(AppRoutes.verse(verse.surah, verse.ayah)),
    );
  }
}

/// A recitation is shown only when it names verses (`surah:from-to`): they
/// open in the Mushaf, where the reader's own reciter plays them.
class _RecitationBlock extends ConsumerWidget {
  const _RecitationBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final range = parseQuranRange(id);
    if (range == null) return const JourneyPartUnavailable();
    final language = Localizations.localeOf(context).languageCode;
    final edition = ref.watch(mushafEditionProvider).value;
    return _LinkCard(
      icon: Icons.headphones_rounded,
      title: journeyCopy(context, 'استمع إلى الآيات', 'Listen to the verses'),
      subtitle: quranRangeLabel(
        language,
        range,
        surahName: edition?.surahs[range.surah - 1].name(language),
      ),
      onTap: () => context.push(AppRoutes.verse(range.surah, range.from)),
    );
  }
}

class _DhikrBlock extends ConsumerWidget {
  const _DhikrBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final language = Localizations.localeOf(context).languageCode;
    return ref
        .watch(adhkarCatalogProvider)
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (catalog) {
            final entry = catalog.groups
                .expand((group) => group.entries)
                .where((entry) => entry.id == id)
                .firstOrNull;
            final title = entry?.title.pick(language) ?? '';
            if (entry == null || title.isEmpty) {
              return const JourneyPartUnavailable();
            }
            return _LinkCard(
              icon: Icons.spa_outlined,
              title: title,
              subtitle: journeyCopy(context, 'من الأذكار', 'Remembrance'),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) => DhikrEntryScreen(entry: entry),
                ),
              ),
            );
          },
        );
  }
}

class _HisnBlock extends ConsumerWidget {
  const _HisnBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final language = Localizations.localeOf(context).languageCode;
    return ref
        .watch(adhkarCatalogProvider)
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (catalog) {
            // By the topic's stable id, never its place in the list.
            final topic = catalog.hisnTopics
                .where((topic) => topic.id == id)
                .firstOrNull;
            final title = topic?.title.pick(language) ?? '';
            if (topic == null || title.isEmpty) {
              return const JourneyPartUnavailable();
            }
            return _LinkCard(
              icon: Icons.shield_moon_outlined,
              title: title,
              subtitle: journeyCopy(context, 'من حصن المسلم', 'Hisn al-Muslim'),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) =>
                      HisnScreen(catalog: catalog, initialTopicId: id),
                ),
              ),
            );
          },
        );
  }
}

/// A published daily dua by its id, shown with its source; a dua that is
/// a Quran verse range opens in the Mushaf.
class _DuaBlock extends ConsumerWidget {
  const _DuaBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (_verseDua(id) case final range?) {
      return _QuranRangeBlock(id: '${range.surah}:${range.from}-${range.to}');
    }
    final ar = _ar(context);
    return ref
        .watch(dailyDuasProvider)
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (duas) {
            final dua = duas.where((dua) => dua.id == id).firstOrNull;
            if (dua == null || dua.ar.trim().isEmpty) {
              return const JourneyPartUnavailable();
            }
            final source = ar ? dua.sourceAr : dua.sourceEn;
            return JourneySection(
              title: journeyCopy(context, 'دعاء', 'Dua'),
              icon: Icons.volunteer_activism_outlined,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    dua.ar,
                    textDirection: TextDirection.rtl,
                    style: Theme.of(context).textTheme.titleMedium
                        ?.copyWith(height: 1.9),
                  ),
                  if (!ar && dua.en.isNotEmpty) ...[
                    const SizedBox(height: AppSpacing.xs),
                    Text(dua.en),
                  ],
                  if (source.isNotEmpty) ...[
                    const SizedBox(height: AppSpacing.xs),
                    Text(
                      source,
                      style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: Theme.of(context).colorScheme.onSurfaceVariant,
                      ),
                    ),
                  ],
                ],
              ),
            );
          },
        );
  }

  static ({int surah, int from, int to})? _verseDua(String id) {
    final single = RegExp(r'^([0-9]{1,3}):([0-9]{1,3})$').firstMatch(id);
    if (single != null) return parseQuranRange('$id-${single[2]}');
    return parseQuranRange(id);
  }
}

class _AcademyActivityBlock extends ConsumerWidget {
  const _AcademyActivityBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    // Published activity ids begin with their parent lesson id.
    final owner = RegExp(r'^([A-Z]{3}-[A-Z]{3}-[0-9]{2,3})-')
        .firstMatch(id)?[1];
    return (owner == null
            ? ref.watch(academyCatalogProvider)
            : ref.watch(academyLessonCatalogProvider(owner)))
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (catalog) {
            for (final lesson in catalog.lessons.values) {
              final activity = lesson.activities
                  .where((activity) => activity.id == id)
                  .firstOrNull;
              if (activity != null) {
                return Padding(
                  padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
                  child: AcademyActivityPanel(
                    lessonId: lesson.id,
                    activities: [activity],
                  ),
                );
              }
            }
            return const JourneyPartUnavailable();
          },
        );
  }
}

/// An academy exam by its id, or a lesson's quiz by the lesson's id
/// (optionally written `quiz:<lesson>`).
class _AcademyAssessmentBlock extends ConsumerWidget {
  const _AcademyAssessmentBlock({required this.id});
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
            if (catalog.exams.containsKey(id)) {
              return _LinkCard(
                icon: Icons.fact_check_outlined,
                title: journeyCopy(
                  context,
                  'اختبار الأكاديمية',
                  'Academy exam',
                ),
                onTap: () => context.push(AppRoutes.academyExam(id)),
              );
            }
            final lessonId = id.startsWith('quiz:') ? id.substring(5) : id;
            final lesson = catalog.lessons[lessonId];
            final title = lesson?.title?.forLanguage(language);
            if (lesson?.quiz == null || title == null) {
              return const JourneyPartUnavailable();
            }
            return _LinkCard(
              icon: Icons.quiz_outlined,
              title: journeyCopy(context, 'اختبار قصير', 'Short quiz'),
              subtitle: title,
              onTap: () => context.push(AppRoutes.academyQuiz(lessonId)),
            );
          },
        );
  }
}

/// Where a story, Seerah or companion reference points in the library: a
/// published section and season, and an episode when the id names one.
/// Ids are `section/season`, `section/episode` or `section/season/episode`.
({String section, sections.LinksEntry entry, String seasonId, int? episode})?
journeyLibraryTarget(
  String id,
  Map<String, Object?>? feed,
  List<sections.LibraryEntry> library,
) {
  final parts = id.split('/');
  if (parts.length < 2 || parts.length > 3) return null;
  final entry = sections.linksSectionNamed(library, parts.first);
  final appearance = feed?['appearance'];
  final raw = appearance is Map ? appearance['sections'] : null;
  if (entry == null || raw is! List) return null;
  final section = entry.id;
  final rawSection = raw
      .whereType<Map<Object?, Object?>>()
      .where((item) => item['id'] == section)
      .firstOrNull;
  final seasons = rawSection?['seasons'];
  if (seasons is! List) return null;
  for (final season in seasons.whereType<Map<Object?, Object?>>()) {
    final seasonId = season['id'];
    if (seasonId is! String) continue;
    final published = entry.seasons
        .where((series) => series.id == '$section-$seasonId')
        .firstOrNull;
    if (published == null) continue;
    if (parts.length == 3 && parts[1] != seasonId) continue;
    if (parts.length == 2 && parts[1] == seasonId) {
      return (
        section: section,
        entry: entry,
        seasonId: seasonId,
        episode: null,
      );
    }
    final episodes = season['episodes'];
    if (episodes is! List) continue;
    for (final episode in episodes.whereType<Map<Object?, Object?>>()) {
      final number = episode['number'];
      if (episode['id'] != parts.last || number is! int) continue;
      // Only an episode the library itself shows (with its media) opens.
      if (!published.episodes.any((row) => row.number == number)) return null;
      return (
        section: section,
        entry: entry,
        seasonId: seasonId,
        episode: number,
      );
    }
  }
  return null;
}

class _LibraryEpisodeBlock extends ConsumerWidget {
  const _LibraryEpisodeBlock({required this.id});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final parts = id.split('/').length;
    if (parts < 2 || parts > 3) return const JourneyPartUnavailable();
    final language = Localizations.localeOf(context).languageCode;
    return ref
        .watch(managedLibraryProvider)
        .when(
          loading: _loading,
          error: (_, _) => const JourneyPartUnavailable(),
          data: (feed) {
            final target = journeyLibraryTarget(
              id,
              feed,
              ref.watch(sections.librarySectionsProvider),
            );
            if (target == null) return const JourneyPartUnavailable();
            final season = target.entry.seasons.firstWhere(
              (series) => series.id == '${target.section}-${target.seasonId}',
            );
            final episode = target.episode == null
                ? null
                : season.episodes.firstWhere(
                    (row) => row.number == target.episode,
                  );
            final episodeTitle = switch (episode?.title) {
              final title? => language == 'ar' ? title.ar : title.en,
              null => null,
            };
            final seasonTitle = season.title(language);
            return _LinkCard(
              icon: Icons.play_circle_outline_rounded,
              title: episodeTitle?.isNotEmpty ?? false
                  ? episodeTitle!
                  : seasonTitle,
              subtitle: episodeTitle?.isNotEmpty ?? false ? seasonTitle : null,
              onTap: () => context.push(
                Uri(
                  path: AppRoutes.librarySection(target.section),
                  queryParameters: {
                    'season': '${target.section}-${target.seasonId}',
                    if (target.episode != null) 'episode': '${target.episode}',
                  },
                ).toString(),
              ),
            );
          },
        );
  }
}

/// A link to another session of the same journey, by its title.
class _SessionLinkBlock extends StatelessWidget {
  const _SessionLinkBlock({required this.definition, required this.id});
  final JourneyDefinition? definition;
  final String id;

  @override
  Widget build(BuildContext context) {
    final language = Localizations.localeOf(context).languageCode;
    final session = definition?.sessions
        .where((session) => session.id == id)
        .firstOrNull;
    final title = session?.title?.of(language);
    if (definition == null || session == null || title == null) {
      return const JourneyPartUnavailable();
    }
    return _LinkCard(
      icon: Icons.bookmark_outline_rounded,
      title: title,
      subtitle: journeyCopy(context, 'جلسة من هذه الرحلة', 'From this journey'),
      onTap: () => context.push(AppRoutes.journeySession(definition!.id, id)),
    );
  }
}

extension on ({String ar, String en}) {
  String pick(String language) => language == 'ar' ? ar : en;
}
