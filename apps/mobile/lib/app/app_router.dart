import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_config.dart';
import '../core/config/m3_config_controller.dart';
import '../core/platform/web_app.dart';
import '../core/routing/app_routes.dart';
import '../features/academy/domain/academy_made.dart' show isAcademyMadeId;
import '../features/academy/presentation/academy_exam_screen.dart';
import '../features/academy/presentation/academy_lesson_screen.dart';
import '../features/academy/presentation/academy_level_screen.dart';
import '../features/academy/presentation/academy_made_lesson_screen.dart';
import '../features/academy/presentation/academy_made_screen.dart';
import '../features/academy/presentation/academy_quiz_screen.dart';
import '../features/academy/presentation/academy_screen.dart';
import '../features/academy/presentation/academy_track_screen.dart';
import '../features/account/presentation/account_backup_screen.dart';
import '../features/account/presentation/account_email_form.dart';
import '../features/adhkar/presentation/adhkar_screen.dart';
import '../features/articles/presentation/articles_screen.dart';
import '../features/books/presentation/book_screen.dart';
import '../features/books/presentation/books_screen.dart';
import '../features/downloads/presentation/download_center_screen.dart';
import '../features/fajr_alarm/presentation/fajr_alarm_screen.dart';
import '../features/feedback/feedback_screen.dart';
import '../features/fiqh/presentation/fiqh_screen.dart';
import '../features/hadith/presentation/hadith_screen.dart';
import '../features/home/presentation/home_screen.dart';
import '../features/home/presentation/listening_duas.dart';
import '../features/home/presentation/widget_content_screen.dart';
import '../features/journeys/application/journeys_catalog.dart';
import '../features/journeys/presentation/journey_plan_screen.dart';
import '../features/journeys/presentation/journeys_screens.dart';
import '../features/learning/presentation/lessons_screen.dart';
import '../features/learning/presentation/prophet_stories_screen.dart';
import '../features/library/presentation/library_hub_screen.dart';
import '../features/library/presentation/links_section_screen.dart';
import '../features/minbar/minbar_screen.dart';
import '../features/names/names_screen.dart';
import '../features/prayer/presentation/prayer_month_screen.dart';
import '../features/prayer/presentation/prayer_times_screen.dart';
import '../features/qibla/presentation/qibla_screen.dart';
import '../features/quran/data/mushaf_edition.dart';
import '../features/quran/domain/quran_storage_contracts.dart';
import '../features/quran/presentation/memorize_screen.dart';
import '../features/quran/presentation/mushaf_screen.dart';
import '../features/ramadan/presentation/ramadan_screen.dart';
import '../features/reminders/presentation/reminder_settings_screen.dart';
import '../features/search/presentation/global_search_screen.dart';
import '../features/settings/presentation/settings_screen.dart';
import '../features/tafsir_journey/data/journey_repository.dart';
import '../features/tafsir_journey/domain/journey_progress.dart';
import '../features/tafsir_journey/presentation/tafsir_journey_screen.dart';
import '../features/tasbih/presentation/tasbih_screen.dart';
import '../features/tools/presentation/tools_screen.dart';
import '../features/travel/presentation/travel_screen.dart';
import '../features/worship/presentation/daily_reading_card.dart';
import '../features/worship/presentation/worship_hub_screen.dart';
import '../features/worship_log/presentation/progress_screen.dart';
import '../features/zakat/presentation/zakat_screen.dart';
import 'app_shell.dart';
import 'home_back_scope.dart';
import 'look_gallery.dart';
import 'not_found_screen.dart';
import 'route_unavailable_screen.dart';

/// Route path → screen for one sub-route, relative to its tab root.
GoRoute _minbar(String path) => GoRoute(
  path: 'minbar',
  builder: (_, _) => MinbarScreen(path: path),
  routes: [
    GoRoute(
      path: ':id',
      builder: (_, state) => SermonReader(id: state.pathParameters['id']!),
    ),
  ],
);

GoRoute _child(String fullPath, String parent, Widget screen) => GoRoute(
  path: fullPath.substring(parent.length + 1),
  builder: (_, _) => screen,
);

/// Builds the app's router. Exposed for tests (custom [initialLocation]).
GoRouter buildAppRouter({
  String initialLocation = AppRoutes.home,
  Listenable? refreshListenable,
}) {
  final rootNavigatorKey = GlobalKey<NavigatorState>(debugLabel: 'root');
  AppShell.currentTab = 0;
  return GoRouter(
    navigatorKey: rootNavigatorKey,
    initialLocation: initialLocation,
    refreshListenable: refreshListenable,
    errorBuilder: (_, _) => const NotFoundScreen(),
    redirect: (context, state) => switch (state.uri.path) {
      '/' || '/app' || '/app/' => AppRoutes.home,
      // Shared links are https://…/app/<route>; on the website the app
      // itself answers them. Strip the prefix and canonicalize legacy
      // aliases in the same step so no redirect loop or missing route occurs.
      final path when path.startsWith('/app/') =>
        state.uri
            .replace(
              path:
                  m3CanonicalLegacyRoute(path.substring(4)) ??
                  path.substring(4),
            )
            .toString(),
      // The website has no background reminders or downloads.
      AppRoutes.reminders ||
      AppRoutes.downloads when !phoneOnlyFeatures => AppRoutes.settings,
      // The radio plays in place now; its old page address opens the
      // library, where its banner is.
      AppRoutes.cairoRadio => AppRoutes.library,
      AppRoutes.mushaf ||
      AppRoutes.recitations ||
      AppRoutes.tafsir => state.uri.replace(path: AppRoutes.quran).toString(),
      // Legacy remembrance links keep working but canonical paths live under
      // the Adhkar destination (/worship/adhkar/...).
      final path when m3CanonicalLegacyRoute(path) != null =>
        state.uri.replace(path: m3CanonicalLegacyRoute(path)!).toString(),
      AppRoutes.learning => AppRoutes.library,
      final path when path.startsWith('${AppRoutes.learning}/') =>
        state.uri
            .replace(
              path:
                  AppRoutes.library + path.substring(AppRoutes.learning.length),
            )
            .toString(),
      final path => m3RouteRedirect(context, path),
    },
    routes: [
      // The owner's gallery of parts; for anyone else the address is Home.
      GoRoute(
        path: AppRoutes.lookGallery,
        redirect: (context, _) =>
            ProviderScope.containerOf(
              context,
              listen: false,
            ).read(m3ConfigControllerProvider).isPreview
            ? null
            : AppRoutes.home,
        builder: (_, _) => const LookGallery(),
      ),
      StatefulShellRoute.indexedStack(
        builder: (_, _, shell) => AppShell(navigationShell: shell),
        branches: [
          StatefulShellBranch(
            routes: [
              GoRoute(
                path: AppRoutes.home,
                builder: (_, _) => const HomeScreen(),
                routes: [_minbar(AppRoutes.minbar)],
              ),
              // Faith journeys open from Home and keep the dock, like the
              // prayer pages below.
              if (journeysHomeEnabled)
                GoRoute(
                  path: AppRoutes.journeys,
                  builder: (_, _) => const JourneysScreen(),
                  routes: [
                    // A journey's address opens the journey itself; only
                    // an unknown one stays here, to say it isn't available.
                    GoRoute(
                      path: ':id',
                      redirect: (context, state) {
                        final id = state.pathParameters['id']!;
                        // Only the journey's own address; its plan and
                        // session pages below stay where they are.
                        if (state.uri.path != AppRoutes.journey(id)) {
                          return null;
                        }
                        final container = ProviderScope.containerOf(
                          context,
                          listen: false,
                        );
                        final route = journeyEntryRoute(
                          container.read(journeyCatalogProvider),
                          id,
                        );
                        return route == state.uri.path ? null : route;
                      },
                      builder: (_, state) =>
                          JourneyScreen(journeyId: state.pathParameters['id']!),
                      routes: [
                        GoRoute(
                          path: 'plan',
                          builder: (_, state) => JourneyPlanScreen(
                            journeyId: state.pathParameters['id']!,
                          ),
                        ),
                        GoRoute(
                          path: 'session/:session',
                          builder: (_, state) => JourneySessionScreen(
                            journeyId: state.pathParameters['id']!,
                            sessionId: state.pathParameters['session']!,
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              // The prayer pages are no longer a tab. Home's next-prayer card,
              // the Qibla shortcut and All tools open them, under the same
              // paths as before (widgets, reminders and shared links use
              // these), and the dock stays visible. They are siblings, so the
              // old prayer hub is never put under the times or the Qibla and
              // Back returns to where the reader came from.
              GoRoute(
                path: AppRoutes.worship,
                builder: (_, _) =>
                    const HomeBackScope(child: WorshipHubScreen()),
              ),
              GoRoute(
                path: AppRoutes.prayerTimes,
                builder: (_, state) => HomeBackScope(
                  child: PrayerTimesScreen(
                    showLocationOnOpen:
                        state.uri.queryParameters['location'] == '1',
                  ),
                ),
                routes: [
                  _child(
                    AppRoutes.prayerMonth,
                    AppRoutes.prayerTimes,
                    const PrayerMonthScreen(),
                  ),
                ],
              ),
              GoRoute(
                path: AppRoutes.qibla,
                builder: (_, _) => const HomeBackScope(child: QiblaScreen()),
              ),
              // Inside the shell, so the pages it opens stack on it and Back
              // returns to the list.
              GoRoute(
                path: AppRoutes.tools,
                builder: (_, _) => const HomeBackScope(child: ToolsScreen()),
              ),
            ],
          ),
          StatefulShellBranch(
            routes: [
              GoRoute(
                path: AppRoutes.quran,
                builder: (_, state) {
                  final surah = int.tryParse(
                    state.uri.queryParameters['surah'] ?? '',
                  );
                  final ayah = int.tryParse(
                    state.uri.queryParameters['ayah'] ?? '',
                  );
                  return MushafScreen(
                    request: state.extra,
                    initialVerse:
                        surah != null &&
                            surah >= 1 &&
                            surah <= surahCount &&
                            ayah != null &&
                            ayah >= 1
                        ? AyahRef(
                            editionId: MushafEdition.id,
                            surah: surah,
                            ayah: ayah,
                          )
                        : null,
                  );
                },
              ),
              if (journeyPreviewEnabled || journeyReleaseEnabled)
                GoRoute(
                  path: AppRoutes.tafsirJourney,
                  // The released lessons take the place of the built-in
                  // units, for links and the reader's menu as well.
                  builder: (_, _) => Consumer(
                    builder: (_, ref, _) =>
                        ref.watch(
                          journeyCatalogProvider.select(
                            (all) => all.any((e) => e.id == quranJourneyId),
                          ),
                        )
                        ? const JourneyPlanScreen(journeyId: quranJourneyId)
                        : const TafsirJourneyScreen(),
                  ),
                ),
            ],
          ),
          StatefulShellBranch(
            routes: [
              GoRoute(
                path: AppRoutes.adhkar,
                builder: (_, _) => const AdhkarScreen(),
                routes: [
                  GoRoute(
                    path: 'listen',
                    builder: (_, state) => ListeningDuasScreen(
                      initialId: state.uri.queryParameters['dua'],
                    ),
                  ),
                  GoRoute(
                    path: 'morning',
                    builder: (_, _) => const AdhkarScreen(
                      destination: AdhkarDestination.morning,
                    ),
                  ),
                  GoRoute(
                    path: 'quran-duas',
                    builder: (_, _) => const AdhkarScreen(
                      destination: AdhkarDestination.quranDuas,
                    ),
                  ),
                  GoRoute(
                    path: 'group/:id',
                    builder: (_, state) => AdhkarScreen(
                      destination: AdhkarDestination.group,
                      groupId: state.pathParameters['id'],
                    ),
                  ),
                ],
              ),
            ],
          ),
          StatefulShellBranch(
            routes: [
              GoRoute(
                path: AppRoutes.academy,
                builder: (_, _) => const AcademyScreen(),
                routes: [
                  GoRoute(
                    path: 'progress',
                    redirect: (_, _) => AppRoutes.academy,
                  ),
                  GoRoute(
                    path: 'review',
                    redirect: (_, _) => AppRoutes.academy,
                  ),
                  GoRoute(
                    path: 'level/:level',
                    builder: (_, state) {
                      final level = state.pathParameters['level']!;
                      return isAcademyMadeId(level)
                          ? AcademyMadeScreen(id: level)
                          : AcademyLevelScreen(level: level);
                    },
                  ),
                  GoRoute(
                    path: 'track/:level/:track',
                    builder: (_, state) => AcademyTrackScreen(
                      level: state.pathParameters['level']!,
                      track: state.pathParameters['track']!,
                    ),
                  ),
                  GoRoute(
                    path: 'lesson/:id',
                    builder: (_, state) {
                      final id = state.pathParameters['id']!;
                      return isAcademyMadeId(id)
                          ? AcademyMadeLessonScreen(lessonId: id)
                          : AcademyLessonScreen(lessonId: id);
                    },
                  ),
                  GoRoute(
                    path: 'quiz/:id',
                    builder: (_, state) {
                      final id = state.pathParameters['id']!;
                      return isAcademyMadeId(id)
                          ? AcademyMadeQuizScreen(lessonId: id)
                          : AcademyQuizScreen(lessonId: id);
                    },
                  ),
                  GoRoute(
                    path: 'exam/:id',
                    builder: (_, state) =>
                        AcademyExamScreen(examId: state.pathParameters['id']!),
                  ),
                ],
              ),
            ],
          ),
          StatefulShellBranch(
            routes: [
              GoRoute(
                path: AppRoutes.library,
                builder: (_, _) => const LibraryHubScreen(),
                routes: [
                  _minbar(AppRoutes.libraryMinbar),
                  _child(
                    AppRoutes.hadith,
                    AppRoutes.library,
                    const HadithScreen(),
                  ),
                  _child(AppRoutes.fiqh, AppRoutes.library, const FiqhScreen()),
                  // `?id=` opens one article over the list; the list is what
                  // stays when that article is gone.
                  GoRoute(
                    path: AppRoutes.articles.substring(
                      AppRoutes.library.length + 1,
                    ),
                    builder: (_, state) => ArticlesScreen(
                      articleId: state.uri.queryParameters['id'],
                      opened: state.extra,
                    ),
                  ),
                  _child(
                    AppRoutes.names,
                    AppRoutes.library,
                    const NamesScreen(),
                  ),
                  GoRoute(
                    path: 'books',
                    builder: (_, _) => const BooksScreen(),
                    routes: [
                      GoRoute(
                        path: ':id',
                        builder: (_, state) =>
                            BookScreen(id: state.pathParameters['id']!),
                      ),
                    ],
                  ),
                  _child(
                    AppRoutes.lessons,
                    AppRoutes.library,
                    const LessonsScreen(),
                  ),
                  _child(
                    AppRoutes.stories,
                    AppRoutes.library,
                    const ProphetStoriesScreen(),
                  ),
                  GoRoute(
                    path: 's/:id',
                    builder: (_, state) => LinksSectionScreen(
                      id: state.pathParameters['id']!,
                      seasonId: state.uri.queryParameters['season'],
                      episodeNumber: int.tryParse(
                        state.uri.queryParameters['episode'] ?? '',
                      ),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ],
      ),
      GoRoute(
        path: AppRoutes.dailyReading,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => const DailyReadingScreen(),
      ),
      GoRoute(
        path: AppRoutes.tasbih,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) =>
            const AppNavigationFrame(index: 2, child: TasbihScreen()),
      ),
      GoRoute(
        path: AppRoutes.ramadan,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => const RamadanScreen(),
      ),
      GoRoute(
        path: AppRoutes.zakat,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => const ZakatScreen(),
      ),
      GoRoute(
        path: AppRoutes.stats,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => AppNavigationFrame(
          index: AppShell.currentTab,
          child: const ProgressScreen(statistics: true),
        ),
      ),
      GoRoute(
        path: AppRoutes.progress,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) =>
            const AppNavigationFrame(index: 0, child: ProgressScreen()),
      ),
      GoRoute(
        path: AppRoutes.travel,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) =>
            const AppNavigationFrame(index: 0, child: TravelScreen()),
      ),
      GoRoute(
        path: AppRoutes.accountBackup,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => const AccountBackupScreen(),
      ),
      GoRoute(
        path: AppRoutes.accountEmail,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => const AccountEmailScreen(),
      ),
      GoRoute(
        path: AppRoutes.fajrAlarm,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) =>
            const AppNavigationFrame(index: 0, child: FajrAlarmScreen()),
      ),
      GoRoute(
        path: AppRoutes.memorize,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => const MemorizeScreen(),
      ),
      GoRoute(
        path: AppRoutes.search,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => const GlobalSearchScreen(),
      ),
      GoRoute(
        path: AppRoutes.unavailable,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => const RouteUnavailableScreen(),
      ),
      GoRoute(
        path: AppRoutes.widgetContent,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, state) => WidgetContentScreen(
          fromHome: state.uri.queryParameters['surface'] == 'home',
        ),
      ),
      GoRoute(
        path: AppRoutes.settings,
        parentNavigatorKey: rootNavigatorKey,
        builder: (_, _) => AppNavigationFrame(
          index: AppShell.currentTab,
          child: const SettingsScreen(),
        ),
        routes: [
          GoRoute(
            path: 'reminders',
            parentNavigatorKey: rootNavigatorKey,
            builder: (_, _) => const ReminderSettingsScreen(),
          ),
          GoRoute(
            path: 'downloads',
            parentNavigatorKey: rootNavigatorKey,
            builder: (_, _) => AppNavigationFrame(
              index: AppShell.currentTab,
              child: const DownloadCenterScreen(),
            ),
          ),
          GoRoute(
            path: 'feedback',
            parentNavigatorKey: rootNavigatorKey,
            builder: (_, _) => const FeedbackScreen(),
          ),
        ],
      ),
    ],
  );
}

/// The app router; created once per ProviderScope. Signed configuration
/// changes refresh the router so a screen already on the stack is re-evaluated
/// against the newly activated gates.
final appRouterProvider = Provider<GoRouter>((ref) {
  final refresh = _RouterRefreshNotifier();
  final router = buildAppRouter(refreshListenable: refresh);
  ref.listen(m3ConfigControllerProvider, (_, _) => refresh.notify());
  ref.onDispose(() {
    refresh.dispose();
    router.dispose();
  });
  return router;
});

class _RouterRefreshNotifier extends ChangeNotifier {
  void notify() => notifyListeners();
}
