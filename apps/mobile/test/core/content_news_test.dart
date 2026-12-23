import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/deep_links.dart';
import 'package:madar_al_huda/core/content/content_news.dart';
import 'package:madar_al_huda/core/content/library_defaults.dart';
import 'package:madar_al_huda/core/content/managed_library.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations_ar.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations_en.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/articles/presentation/articles_screen.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/reminders/application/reminder_settings_controller.dart';
import 'package:madar_al_huda/features/reminders/application/reminder_sync.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_settings.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/pump_app.dart';

Uri _link(String route) =>
    Uri.parse('https://quran.abdulrahmanalsaeed.com/app$route');

Map<String, Object?> _owner(Object? reminders) => {
  'library': {
    'defaults': {'readerLevel': libraryDefaultsReader, 'reminders': reminders},
  },
};

Map<String, Object?> _article(String id) => {
  'id': id,
  'categoryId': 'heart',
  'title': {'ar': 'مقال $id', 'en': 'Article $id'},
  'body': {'ar': 'نص للاختبار', 'en': 'Text for the test'},
  'references': {'ar': '', 'en': ''},
  'status': 'published',
  'sharePage': true,
  'order': 0,
};

ArticleCatalog _articles(List<String> ids) => ArticleCatalog.decode({
  'schemaVersion': 1,
  'kind': 'published_articles',
  'contentVersion': 'synthetic',
  'categories': [
    {
      'id': 'heart',
      'title': {'ar': 'قلب', 'en': 'Heart'},
      'visible': true,
      'order': 0,
    },
  ],
  'articles': [for (final id in ids) _article(id)],
});

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('every place a notification may open is let in by the app', () {
    for (final route in [
      '/academy/lesson/FND-AQD-001',
      '/journeys/ramadan-v2',
      '/library/articles?id=patience',
      '/settings/feedback',
      '/journeys',
    ]) {
      expect(routeForLink(_link(route)), route);
    }
    expect(routeForLink(_link('/settings/account')), isNull);
  });

  testWidgets('the phone is told the kinds turned off and the quiet hours', (
    tester,
  ) async {
    debugDefaultTargetPlatformOverride = TargetPlatform.android;
    final sent = <Map<Object?, Object?>>[];
    const channel = MethodChannel('madar/content_news');
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(channel, (
      call,
    ) async {
      if (call.method == 'configure') sent.add(call.arguments as Map);
      return null;
    });
    addTearDown(
      () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        channel,
        null,
      ),
    );
    final store = InMemoryKeyValueStore();
    await tester.pumpWidget(
      ProviderScope(
        overrides: [keyValueStoreProvider.overrideWithValue(store)],
        child: const MaterialApp(
          home: ContentNewsSync(
            quiet: (start: 1380, end: 360),
            child: Material(child: ContentNewsTile()),
          ),
        ),
      ),
    );
    expect(sent.last, {
      'enabled': true,
      'language': 'en',
      'muted': <Object?>[],
      'quietStart': 1380,
      'quietEnd': 360,
    });
    await tester.tap(find.byKey(const ValueKey('content-news-library')));
    await tester.pumpAndSettle();
    expect(sent.last['muted'], ['library']);
    expect(store.getString(ContentNewsMuted.key), 'library');
    // Turning everything off hides the kinds and keeps the choice.
    await tester.tap(find.byType(SwitchListTile).first);
    await tester.pumpAndSettle();
    expect(sent.last['enabled'], isFalse);
    expect(find.byKey(const ValueKey('content-news-library')), findsNothing);
    expect(store.getString(ContentNewsMuted.key), 'library');
    debugDefaultTargetPlatformOverride = null;
  });

  group('the owner decides where reminders begin', () {
    ProviderContainer open(
      Object? reminders, [
      Map<String, Object> saved = const {},
    ]) {
      final app = ProviderContainer(
        overrides: [
          keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore(saved)),
          managedLibraryProvider.overrideWith((_) => _owner(reminders)),
        ],
      );
      addTearDown(app.dispose);
      return app;
    }

    const mine = {
      'times': {
        'wirdMinutes': 1215,
        'quietEndMinutes': 300,
        // Not times: no reader may take a switch from here.
        'adhan': true,
        'wird': 1,
        // Outside the app's own limits.
        'beforePrayerMinutes': 300,
      },
      'texts': {
        'adhkar': {'ar': 'أذكارك بانتظارك', 'en': 'Your adhkar are waiting'},
        'kahf': {'ar': 'بلا ترجمة'},
      },
    };

    test('for one who saved nothing, and turns nothing on', () async {
      final app = open(mine);
      app.listen(reminderSettingsProvider, (_, _) {});
      await app.read(managedLibraryProvider.future);
      await pumpEventQueue();
      final settings = app.read(reminderSettingsProvider);
      expect(settings.wirdMinutes, 1215);
      expect(settings.quietEndMinutes, 300);
      expect(settings.beforePrayerMinutes, 15);
      expect(settings.anyEnabled, isFalse);
      expect(settings.wird, isFalse);
      expect(app.read(keyValueStoreProvider).getString('reminders.v1'), isNull);
    });

    test('never for one who saved any reminder setting', () async {
      final app = open(mine, {
        ReminderSettingsController.key: const ReminderSettings(adhan: true)
            .encode(),
      });
      app.listen(reminderSettingsProvider, (_, _) {});
      await app.read(managedLibraryProvider.future);
      await pumpEventQueue();
      final settings = app.read(reminderSettingsProvider);
      expect(settings.wirdMinutes, ReminderSettings.defaultWirdMinutes);
      expect(settings.quietEndMinutes, 6 * 60);
      expect(settings.adhan, isTrue);
    });

    test('a choice made before the feed arrived stays', () async {
      final app = open(mine);
      app.listen(reminderSettingsProvider, (_, _) {});
      await app
          .read(reminderSettingsProvider.notifier)
          .update(const ReminderSettings(wird: true, wirdMinutes: 600));
      await app.read(managedLibraryProvider.future);
      await pumpEventQueue();
      expect(app.read(reminderSettingsProvider).wirdMinutes, 600);
    });

    test('the second line is theirs, in both languages or not at all', () {
      final lines = LibraryDefaults.parse(_owner(mine)).reminders.texts;
      expect(lines.keys, ['adhkar']);
      final ar = L10nReminderTexts(AppLocalizationsAr(), 'ar', lines);
      final en = L10nReminderTexts(AppLocalizationsEn(), 'en', lines);
      expect(ar.adhkarBody, 'أذكارك بانتظارك');
      expect(en.adhkarBody, 'Your adhkar are waiting');
      expect(en.kahfBody, AppLocalizationsEn().reminderKahfBody);
      expect(LibraryDefaults.parse(_owner('x')).reminders.times, isEmpty);
    });
  });

  group('what a notification opens', () {
    testWidgets('an article, over its list', (tester) async {
      await pumpMadarApp(
        tester,
        articleCatalog: _articles(['first', 'second']),
        initialAppLink: Future.value(_link('/library/articles?id=second')),
      );
      expect(find.byType(ArticleDetailScreen), findsOneWidget);
      expect(find.text('Article second'), findsWidgets);
    });

    testWidgets('the list, when the article was withdrawn', (tester) async {
      await pumpMadarApp(
        tester,
        articleCatalog: _articles(['first']),
        initialAppLink: Future.value(_link('/library/articles?id=second')),
      );
      expect(find.byType(ArticleDetailScreen), findsNothing);
      expect(find.byType(ArticlesScreen), findsOneWidget);
      expect(find.textContaining('not available now'), findsOneWidget);
    });

    testWidgets('what was asked for, not the article that was open', (
      tester,
    ) async {
      final links = StreamController<Uri>();
      addTearDown(links.close);
      await pumpMadarApp(
        tester,
        articleCatalog: _articles(['first', 'second']),
        appLinks: links.stream,
        initialAppLink: Future.value(_link('/library/articles?id=first')),
      );
      expect(find.text('Article first'), findsWidgets);
      links.add(_link('/library/articles?id=second'));
      await tester.pumpAndSettle();
      expect(find.byType(ArticleDetailScreen), findsOneWidget);
      expect(find.text('Article second'), findsWidgets);
      links.add(_link('/library/articles?id=gone'));
      await tester.pumpAndSettle();
      expect(find.byType(ArticleDetailScreen), findsNothing);
      expect(find.textContaining('not available now'), findsOneWidget);
    });

    testWidgets('the Academy is one tap from a lesson that is gone, and it '
        'was looked for once more', (tester) async {
      var reads = 0;
      await pumpMadarApp(
        tester,
        initialAppLink: Future.value(_link('/academy/lesson/GONE-1')),
        additionalOverrides: [
          academyLessonCatalogProvider.overrideWith((ref, id) async {
            reads++;
            return ref.watch(academyCatalogProvider.future);
          }),
        ],
      );
      expect(reads, 2);
      expect(find.byKey(const ValueKey('academy-lesson-gone')), findsOneWidget);
      await tester.tap(find.byType(FilledButton));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('academy-lesson-gone')), findsNothing);
      expect(reads, 2);
    });

    testWidgets('the journeys, when that journey is not there', (tester) async {
      final listed = Completer<List<RemoteJourney>>();
      final key = find.byKey(const ValueKey('journey-missing'));
      final links = StreamController<Uri>();
      addTearDown(links.close);
      await pumpMadarApp(
        tester,
        appLinks: links.stream,
        additionalOverrides: [
          remoteJourneysProvider.overrideWith((_) => listed.future),
        ],
      );
      links.add(_link('/journeys/not-here'));
      await tester.pump();
      await tester.pump(const Duration(seconds: 1));
      expect(key, findsNothing, reason: 'the journeys are still being read');
      listed.complete(const []);
      await tester.pumpAndSettle();
      expect(key, findsOneWidget);
      await tester.tap(find.byType(FilledButton));
      await tester.pumpAndSettle();
      expect(key, findsNothing);
    });
  });
}
