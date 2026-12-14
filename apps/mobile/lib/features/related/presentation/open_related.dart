import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/managed_library.dart';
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

/// Where a related item opens when it is a place in the app, or null when it
/// is one item opened by [openRelated] or has no screen at all.
String? relatedRoute(String type, String id) {
  String? verse() {
    // "2:255", "2:183-185", a surah number, or a tafsir id ending in one.
    final parts = id.split(':');
    final surah = int.tryParse(
      parts.length > 1 ? parts[parts.length - 2] : parts.first,
    );
    final ayah = parts.length > 1
        ? int.tryParse(parts.last.split('-').first)
        : 1;
    return surah == null || ayah == null ? null : AppRoutes.verse(surah, ayah);
  }

  final section = id.split('/').first;
  return switch (type) {
    'quran_surah' ||
    'quran_verse' ||
    'quran_verse_range' ||
    'tafsir' => verse(),
    'hadith' => Uri(
      path: AppRoutes.hadith,
      queryParameters: {'open': id},
    ).toString(),
    'hadith_book' || 'hadith_chapter' => AppRoutes.hadith,
    'fiqh_category' => AppRoutes.fiqh,
    'dua' => AppRoutes.quranDuas,
    'prophet_story' || 'prophet_episode' => AppRoutes.stories,
    'seerah_season' ||
    'seerah_episode' ||
    'companion_story' ||
    'companion_episode' ||
    'library_series' ||
    'library_episode' => AppRoutes.librarySection(section),
    'academy_lesson' => AppRoutes.academyLesson(id),
    'academy_level' => AppRoutes.academyLevel(id),
    'academy_track' ||
    'academy_activity' ||
    'academy_flashcard' ||
    'academy_assessment' ||
    'academy_question' => AppRoutes.academy,
    'ramadan_session' => AppRoutes.ramadan,
    'tafsir_journey_unit' => AppRoutes.tafsirJourney,
    _ => null,
  };
}

/// Types that open as one item found by its id on this device.
const _exactTypes = {
  'article',
  'lesson',
  'quiz',
  'name_of_allah',
  'adhkar',
  'merit',
  'hisn',
  'fiqh_issue',
};

bool canOpenRelated(String type, String id) =>
    _exactTypes.contains(type) || relatedRoute(type, id) != null;

/// Opens the item itself. False when this device does not have it, so the
/// caller says so instead of landing somewhere else.
Future<bool> openRelated(
  BuildContext context,
  WidgetRef ref,
  String type,
  String id,
) async {
  final navigator = Navigator.of(context);
  Future<bool> push(Widget screen) async {
    await navigator.push<void>(MaterialPageRoute(builder: (_) => screen));
    return true;
  }

  switch (type) {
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
    case 'fiqh_issue':
      final catalog = await ref.read(fiqhCatalogProvider.future);
      final issue = catalog?.issues.where((i) => i['id'] == id).firstOrNull;
      if (issue == null) return false;
      return push(FiqhIssueScreen(issue: issue));
  }
  final route = relatedRoute(type, id);
  if (route == null || !context.mounted) return false;
  await context.push(route);
  return true;
}
