import '../../../core/routing/app_routes.dart';
import 'academy_models.dart';

/// Where the app opens a lesson's reference, or null when it has no screen.
/// Verses, hadith and remembrance groups open the item itself; fiqh issues,
/// articles and story episodes open their section (those screens have no
/// per-item link yet).
String? academyLinkLocation(AcademyLink link) {
  switch (link.type) {
    case 'quran_verse':
      final parts = link.ref.split(':');
      final surah = int.tryParse(parts.first);
      final ayah = parts.length == 2 ? int.tryParse(parts[1]) : null;
      if (surah == null || ayah == null) return null;
      return AppRoutes.verse(surah, ayah);
    case 'hadith':
      return Uri(
        path: AppRoutes.hadith,
        queryParameters: {'open': link.ref},
      ).toString();
    case 'adhkar':
      return AppRoutes.adhkarGroup(link.ref);
    case 'fiqh_issue':
      return AppRoutes.fiqh;
    case 'article':
      return AppRoutes.articles;
    case 'seerah_episode':
      return AppRoutes.stories;
  }
  return null;
}
