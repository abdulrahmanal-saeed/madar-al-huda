import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/academy/data/academy_reading.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_blocks.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_lesson_screen.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_screen.dart';
import 'package:madar_al_huda/main.dart' show storageAllowList;
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';
import 'academy_tab_test.dart' show navTab;

// Synthetic content only.
Map<String, Object?> lesson(String id, String title) => {
  'revision': 1,
  'lesson': {
    'id': id,
    'title': {'ar': 'عنوان $id', 'en': title},
    'blocks': [
      {
        'type': 'heading',
        'level': 1,
        'language': 'ar',
        'text': {'ar': 'رأس عربي'},
      },
      {
        'type': 'paragraph',
        'language': 'ar',
        'text': {'ar': 'فقرة عربية'},
      },
      {
        'type': 'heading',
        'level': 1,
        'language': 'en',
        'text': {'en': 'English heading'},
      },
      {
        'type': 'paragraph',
        'language': 'en',
        'text': {'en': 'English paragraph for $id'},
      },
      {
        'type': 'unknown-future-block',
        'text': {'en': 'must not appear'},
      },
    ],
  },
};

final catalog = AcademyCatalog.fromFeed({
  'catalog': {
    'levels': {
      'FND': {
        'AQD': ['FND-AQD-01', 'FND-AQD-02'],
      },
    },
    'planned': {'FND': 80},
  },
  'lessons': {
    'FND': {
      'AQD': {
        'FND-AQD-01': lesson('FND-AQD-01', 'First lesson'),
        'FND-AQD-02': lesson('FND-AQD-02', 'Second lesson'),
      },
    },
  },
});

void main() {
  group('lesson blocks', () {
    test('only the learner language, unknown types skipped', () {
      final body = catalog.lessons['FND-AQD-01']!.body;
      expect(lessonBlocks(body, 'en').map((b) => b.text), [
        'English heading',
        'English paragraph for FND-AQD-01',
      ]);
      expect(lessonBlocks(body, 'ar').map((b) => b.text), [
        'رأس عربي',
        'فقرة عربية',
      ]);
    });

    test('falls back to the other language rather than nothing', () {
      final onlyEnglish = {
        'blocks': [
          {
            'type': 'paragraph',
            'language': 'en',
            'text': {'en': 'only english'},
          },
        ],
      };
      expect(lessonBlocks(onlyEnglish, 'ar').single.text, 'only english');
      expect(lessonBlocks(const {}, 'en'), isEmpty);
    });
  });

  group('screens', () {
    late Directory folder;
    late AcademyUserStore store;

    setUp(() async {
      folder = await Directory.systemTemp.createTemp('academy-ui');
      sqfliteFfiInit();
      store = await AcademyUserStore.open(
        databaseFactoryFfiNoIsolate,
        '${folder.path}/a.db',
      );
    });
    tearDown(() async {
      await store.close();
      await folder.delete(recursive: true);
    });

    Future<void> open(WidgetTester tester, {String? location}) async {
      await pumpMadarApp(
        tester,
        initialLocation: location ?? '/academy',
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: catalog,
        academyStore: store,
      );
      await tester.pumpAndSettle();
    }

    testWidgets('home lists the level, then track, then lesson', (
      tester,
    ) async {
      await open(tester);
      expect(find.text('Foundation'), findsOneWidget);
      expect(find.text('0 of 2 lessons'), findsOneWidget);
      final creed = find.byKey(const ValueKey('academy-track-FND-AQD'));
      await tester.ensureVisible(creed);
      await tester.tap(creed);
      await tester.pumpAndSettle();
      expect(find.text('Creed'), findsOneWidget);
      expect(find.text('First lesson'), findsOneWidget);
      await tester.tap(find.text('First lesson'));
      await tester.pumpAndSettle();
      expect(find.text('English paragraph for FND-AQD-01'), findsOneWidget);
      expect(find.text('must not appear'), findsNothing);
    });

    testWidgets('completing a lesson is kept and shows on the lists', (
      tester,
    ) async {
      await open(tester, location: '/academy/lesson/FND-AQD-01');
      await tester.runAsync(() async {});
      await tester.ensureVisible(find.byKey(AcademyLessonScreen.completeKey));
      await tester.tap(find.byKey(AcademyLessonScreen.completeKey));
      await tester.pumpAndSettle();
      expect(find.text('Completed'), findsOneWidget);
      final saved = await tester.runAsync(
        () => store.lessonProgress('FND-AQD-01'),
      );
      expect(saved!.status, AcademyLessonStatus.completed);
    });

    testWidgets('next lesson moves within the track once it is open', (
      tester,
    ) async {
      await tester.runAsync(
        () => store.completeLesson('FND-AQD-01', revision: 1),
      );
      await open(tester, location: '/academy/lesson/FND-AQD-01');
      await tester.ensureVisible(find.text('Next lesson'));
      await tester.tap(find.text('Next lesson'));
      await tester.pumpAndSettle();
      expect(find.text('English paragraph for FND-AQD-02'), findsOneWidget);
      expect(find.text('Next lesson'), findsNothing);
      expect(find.text('Previous lesson'), findsOneWidget);
    });

    testWidgets('continue card resumes an unfinished lesson', (tester) async {
      await tester.runAsync(
        () => store.savePosition('FND-AQD-02', revision: 1, position: 0.2),
      );
      await open(tester);
      expect(find.byKey(AcademyScreen.continueKey), findsOneWidget);
      expect(find.text('Second lesson'), findsOneWidget);
    });

    testWidgets('a lesson revised since it was read says so, once', (
      tester,
    ) async {
      // Read at revision 0; the catalog now publishes revision 1.
      await tester.runAsync(() async {
        await store.savePosition('FND-AQD-01', revision: 0, position: 0.1);
        await store.savePosition('FND-AQD-02', revision: 1, position: 0.1);
      });
      await open(tester, location: '/academy/track/FND/AQD');
      expect(
        find.text('FND-AQD-01 • Updated since you read it'),
        findsOneWidget,
      );
      expect(find.text('FND-AQD-02'), findsOneWidget);
      await tester.tap(find.text('First lesson'));
      await tester.pumpAndSettle();
      expect(find.text('Updated since you read it'), findsOneWidget);
    });

    testWidgets('a lesson that is not published says so', (tester) async {
      await open(tester, location: '/academy/lesson/FND-AQD-09');
      expect(find.textContaining('not available'), findsOneWidget);
    });

    testWidgets('Arabic shows Arabic labels and text', (tester) async {
      await pumpMadarApp(
        tester,
        deviceLocales: const [Locale('ar', 'AE')],
        initialLocation: '/academy/lesson/FND-AQD-01',
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: catalog,
        academyStore: store,
      );
      await tester.pumpAndSettle();
      expect(find.text('فقرة عربية'), findsOneWidget);
      expect(find.text('تحديد الدرس كمكتمل'), findsOneWidget);
    });

    testWidgets('empty catalog keeps the nothing-published note', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
      );
      await tester.tap(navTab('Academy'));
      await tester.pumpAndSettle();
      expect(find.textContaining('No lessons are published yet'), findsOne);
    });
  });

  test('text size is clamped and persisted', () async {
    final kv = InMemoryKeyValueStore();
    final container = ProviderContainer(
      overrides: [keyValueStoreProvider.overrideWithValue(kv)],
    );
    addTearDown(container.dispose);
    expect(container.read(academyTextScaleProvider), 1);
    await container.read(academyTextScaleProvider.notifier).set(5);
    expect(container.read(academyTextScaleProvider), AcademyTextScale.max);
    await container.read(academyTextScaleProvider.notifier).set(0.1);
    expect(container.read(academyTextScaleProvider), AcademyTextScale.min);
    expect(kv.getString(AcademyTextScale.key), '0.80');
    expect(storageAllowList.contains(AcademyTextScale.key), isTrue);
  });
}
