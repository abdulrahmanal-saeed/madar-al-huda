import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/managed_library.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../academy/presentation/academy_exam_screen.dart';
import '../../academy/presentation/academy_quiz_screen.dart';
import '../../adhkar/data/adhkar_catalog.dart';
import '../../adhkar/presentation/hisn_screen.dart';
import '../../adhkar/presentation/merits_screen.dart';
import '../../articles/data/article_catalog.dart';
import '../../articles/presentation/articles_screen.dart';
import '../../fiqh/data/fiqh_catalog.dart';
import '../../fiqh/presentation/fiqh_screen.dart';
import '../../hadith/presentation/hadith_books.dart';
import '../../home/presentation/listening_duas.dart';
import '../../journeys/application/journeys_catalog.dart';
import '../../journeys/presentation/journey_plan_screen.dart';
import '../../learning/data/prophet_stories.dart';
import '../../learning/presentation/episode_screen.dart';
import '../../learning/presentation/episode_series_screen.dart';
import '../../library/domain/library_sections.dart';
import '../../library/presentation/managed_content_screen.dart';
import '../../names/names_screen.dart';
import '../../tafsir/application/tafsir_providers.dart';
import '../../tafsir/presentation/tafsir_reader.dart';
import '../../tafsir_journey/data/journey_repository.dart';
import '../../tafsir_journey/domain/journey_progress.dart';
import '../../tafsir_journey/presentation/tafsir_journey_screen.dart';
import '../data/related_content.dart';
import '../data/related_refs.dart';

const _ramadanJourney = 'ramadan-v2';

/// "2:255", "2:183-185", a surah number, or a tafsir id ending in one.
({int surah, int ayah})? _verse(String id) {
  final parts = id.split(':');
  final surah = int.tryParse(
    parts.length > 1 ? parts[parts.length - 2] : parts.first,
  );
  final ayah = parts.length > 1 ? int.tryParse(parts.last.split('-').first) : 1;
  return surah == null || ayah == null ? null : (surah: surah, ayah: ayah);
}

bool _isVerse(String id) => RegExp(r'^\d+:\d+(-\d+)?$').hasMatch(id);

/// Where an item opens when it has an address of its own.
String? relatedRoute(String type, String id) {
  String? verse() {
    final found = _verse(id);
    return found == null ? null : AppRoutes.verse(found.surah, found.ayah);
  }

  return switch (type) {
    'quran_surah' || 'quran_verse' || 'quran_verse_range' => verse(),
    'dua' when _isVerse(id) => verse(),
    'hadith' => Uri(
      path: AppRoutes.hadith,
      queryParameters: {'open': id},
    ).toString(),
    'academy_lesson' => AppRoutes.academyLesson(id),
    'academy_level' => AppRoutes.academyLevel(id),
    _ => null,
  };
}

/// Types that open as one item found by its id on this device.
const _exactTypes = {
  'tafsir',
  'hadith_book',
  'fiqh_category',
  'fiqh_issue',
  'adhkar',
  'hisn',
  'dua',
  'merit',
  'name_of_allah',
  'article',
  'lesson',
  'quiz',
  'prophet_story',
  'prophet_episode',
  'seerah_season',
  'seerah_episode',
  'companion_story',
  'companion_episode',
  'library_series',
  'library_episode',
  'ramadan_session',
};

/// Whether tapping the item opens that item. An item that cannot be opened is
/// not offered at all, rather than opening some other page.
bool canOpenRelated(RelatedItem item) => switch (item.type) {
  'hadith_chapter' || 'academy_track' => item.parentId != null,
  'academy_activity' ||
  'academy_flashcard' ||
  'academy_question' => item.parentId != null,
  'academy_assessment' => item.variant == 'exam' || item.parentId != null,
  'tafsir_journey_unit' =>
    (journeyPreviewEnabled || journeyReleaseEnabled) &&
        _unitOrder(item.id) != null,
  _ =>
    _exactTypes.contains(item.type) || relatedRoute(item.type, item.id) != null,
};

int? _unitOrder(String id) =>
    int.tryParse(RegExp(r'^QTJ-(\d{3})$').firstMatch(id)?[1] ?? '');

/// Opens the item itself. False when this device does not have it, so the
/// caller says so instead of landing somewhere else.
Future<bool> openRelated(
  BuildContext context,
  WidgetRef ref,
  RelatedItem item,
) async {
  final type = item.type;
  final id = item.id;
  final parent = item.parentId;
  final navigator = Navigator.of(context);
  final language = Localizations.localeOf(context).languageCode;
  Future<bool> push(Widget screen) async {
    await navigator.push<void>(MaterialPageRoute(builder: (_) => screen));
    return true;
  }

  Future<bool> go(String route) async {
    if (!context.mounted) return false;
    await context.push(route);
    return true;
  }

  Future<bool> libraryItem() async {
    final feed = await ref.read(managedLibraryProvider.future);
    final found = findLibraryItem(feed, id);
    if (found == null) return false;
    final section = librarySectionsFrom(feed)
        .whereType<LinksEntry>()
        .where((entry) => entry.id == found.section)
        .firstOrNull;
    final series = section?.seasons
        .where((season) => season.id == found.seriesId)
        .firstOrNull;
    if (section == null || series == null) return false;
    final number = found.number;
    if (number == null) {
      return push(
        EpisodeSeriesScreen(
          series: series,
          seasons: section.seasons,
          title: language == 'ar' ? section.title.ar : section.title.en,
        ),
      );
    }
    if (!series.episodes.any((episode) => episode.number == number)) {
      return false;
    }
    return push(EpisodeScreen(series: series, number: number));
  }

  switch (type) {
    case 'tafsir':
      final verse = _verse(id);
      final work = id.split(':').first;
      final manifest = await ref.read(tafsirManifestProvider.future);
      if (verse == null || !manifest.ordered.any((book) => book.id == work)) {
        return false;
      }
      return push(
        Scaffold(
          appBar: AppBar(),
          body: TafsirReader(
            surah: verse.surah,
            ayah: verse.ayah,
            language: language,
            initialBook: work,
          ),
        ),
      );
    case 'hadith_book':
      return push(HadithBookScreen(bookId: id));
    case 'hadith_chapter':
      if (parent == null || !context.mounted) return false;
      return openHadithChapter(context, ref, parent, id);
    case 'article':
      final catalog = await ref.read(articleCatalogProvider.future);
      final article = catalog?.articles.where((a) => a['id'] == id).firstOrNull;
      if (catalog == null || article == null) return false;
      return push(ArticleDetailScreen(catalog: catalog, article: article));
    case 'lesson':
    case 'quiz':
      final feed = await ref.read(managedLibraryProvider.future);
      final library = feed?['library'];
      final rows = library is Map ? library['lessons'] : null;
      final lesson = rows is List
          ? rows
                .whereType<Map<String, Object?>>()
                .where((r) => r['id'] == id)
                .firstOrNull
          : null;
      if (lesson == null) return false;
      if (type == 'lesson') {
        return push(
          ManagedContentDetail(row: lesson, section: AppSection.lessons),
        );
      }
      final questions = lesson['questions'];
      if (questions is! List || questions.isEmpty) return false;
      return push(
        ManagedQuizScreen(questions.whereType<Map<String, Object?>>().toList()),
      );
    case 'name_of_allah':
      final names = divineNamesFrom(
        await ref.read(managedLibraryProvider.future),
      );
      final name = names.where((n) => n.id == id).firstOrNull;
      if (name == null) return false;
      return push(NameDetailScreen(name: name));
    case 'adhkar':
      final catalog = await ref.read(adhkarCatalogProvider.future);
      final entry = catalog.groups
          .expand((g) => g.entries)
          .where((e) => e.id == id)
          .firstOrNull;
      if (entry == null) return false;
      return push(DhikrEntryScreen(entry: entry));
    case 'merit':
      final catalog = await ref.read(adhkarCatalogProvider.future);
      final entry = catalog.merits.where((e) => e.id == id).firstOrNull;
      if (entry == null) return false;
      return push(MeritDetailScreen(entry: entry));
    case 'hisn':
      final catalog = await ref.read(adhkarCatalogProvider.future);
      if (!catalog.hisnTopics.any((t) => t.id == id)) return false;
      return push(HisnScreen(catalog: catalog, initialTopicId: id));
    case 'dua' when !_isVerse(id):
      return push(ListeningDuasScreen(initialId: id));
    case 'fiqh_issue':
      final catalog = await ref.read(fiqhCatalogProvider.future);
      final issue = catalog?.issues.where((i) => i['id'] == id).firstOrNull;
      if (issue == null) return false;
      return push(FiqhIssueScreen(issue: issue));
    case 'fiqh_category':
      final catalog = await ref.read(fiqhCatalogProvider.future);
      if (catalog == null || !catalog.categories.any((c) => c['id'] == id)) {
        return false;
      }
      return push(
        FiqhCatalogScreen(
          catalog: catalog,
          initialCategory: id,
          onRefresh: () async {},
        ),
      );
    case 'prophet_story':
    case 'prophet_episode':
      // A prophets section of the library writes its ids with the section.
      if (await libraryItem()) return true;
      final stories = await ref.read(prophetStoriesProvider.future);
      final parts = id.split('/');
      final story = stories.where((s) => s.id == parts.first).firstOrNull;
      if (story == null) return false;
      if (type == 'prophet_story') {
        return push(EpisodeSeriesScreen(series: story));
      }
      final number = parts.length == 2 ? int.tryParse(parts[1]) : null;
      if (number == null || !story.episodes.any((e) => e.number == number)) {
        return false;
      }
      return push(EpisodeScreen(series: story, number: number));
    case 'seerah_season':
    case 'seerah_episode':
    case 'companion_story':
    case 'companion_episode':
    case 'library_series':
    case 'library_episode':
      return libraryItem();
    case 'academy_track' when parent != null:
      return go(AppRoutes.academyTrack(parent, id));
    case 'academy_assessment' when item.variant == 'exam':
      return push(AcademyExamScreen(examId: id));
    case 'academy_assessment' when parent != null:
      return push(AcademyQuizScreen(lessonId: parent));
    case 'academy_activity' || 'academy_flashcard' || 'academy_question'
        when parent != null:
      // These live inside their lesson; it is the page that shows them.
      return go(AppRoutes.academyLesson(parent));
    case 'ramadan_session':
      final journey = ref
          .read(journeyCatalogProvider)
          .where((entry) => entry.id == _ramadanJourney)
          .firstOrNull;
      if (journey == null) return false;
      return push(
        JourneySessionScreen(journeyId: _ramadanJourney, sessionId: id),
      );
    case 'tafsir_journey_unit':
      final order = _unitOrder(id);
      if (order == null) return false;
      return push(TafsirJourneyScreen(initialUnit: order));
  }
  final route = relatedRoute(type, id);
  return route == null ? false : go(route);
}

/// What an item without a title of its own is called.
String relatedFallbackTitle(BuildContext context, RelatedItem item) {
  final verse = _isVerse(item.id);
  if (verse) return item.id;
  return context.l10n.localeName == 'ar' ? 'عنصر مرتبط' : 'Related item';
}
