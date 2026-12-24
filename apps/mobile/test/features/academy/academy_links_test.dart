import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_links.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_links_panel.dart';
import 'package:madar_al_huda/features/hadith/presentation/hadith_screen.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';

AcademyCatalog _catalog(List<Object?> links) => AcademyCatalog.fromFeed({
  'catalog': {
    'levels': {
      'FND': {
        'AQD': ['FND-AQD-01'],
      },
    },
    'planned': {'FND': 80},
  },
  'lessons': {
    'FND': {
      'AQD': {
        'FND-AQD-01': {
          'revision': 1,
          'lesson': {
            'id': 'FND-AQD-01',
            'title': {'ar': 'عنوان', 'en': 'First lesson'},
            'blocks': <Object?>[],
          },
          'links': links,
        },
      },
    },
  },
});

Map<String, Object?> _link(String type, String ref) => {
  'targetType': type,
  'targetRef': ref,
};

Future<void> _settle(WidgetTester tester) async {
  for (var i = 0; i < 12; i++) {
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 30)),
    );
    await tester.pump();
  }
}

void main() {
  group('links in the feed', () {
    test('only well-formed references of known types are read', () {
      final lesson = _catalog([
        _link('quran_verse', '2:255'),
        _link('quran_verse', '115:1'),
        _link('quran_verse', '2-255'),
        _link('hadith', 'nawawi-40:12'),
        _link('article', '../etc'),
        _link('podcast', 'x'),
        {'targetType': 'adhkar'},
        'junk',
        null,
      ]).lessons['FND-AQD-01']!;
      expect(lesson.links.map((l) => '${l.type} ${l.ref}'), [
        'quran_verse 2:255',
        'hadith nawawi-40:12',
      ]);
      expect(_catalog(const []).lessons['FND-AQD-01']!.links, isEmpty);
    });

    test('each type opens its own screen, one level deep', () {
      String? where(String type, String ref) =>
          academyLinkLocation(AcademyLink(type, ref));
      expect(where('quran_verse', '2:255'), '/quran?surah=2&ayah=255');
      expect(where('hadith', 'h-1'), '/library/hadith?open=h-1');
      expect(where('adhkar', 'evening'), '/worship/adhkar/group/evening');
      expect(where('fiqh_issue', 'f-1'), '/library/fiqh');
      expect(where('article', 'a-1'), '/library/articles');
      expect(where('seerah_episode', 's-1'), '/library/prophet-stories');
      expect(where('unknown', 'x'), isNull);
    });
  });

  group('lesson links panel', () {
    late Directory folder;
    late AcademyUserStore store;

    setUp(() async {
      folder = await Directory.systemTemp.createTemp('academy-links');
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

    Future<void> open(WidgetTester tester, List<Object?> links) async {
      await pumpMadarApp(
        tester,
        initialLocation: '/academy/lesson/FND-AQD-01',
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: _catalog(links),
        academyStore: store,
      );
      await _settle(tester);
    }

    testWidgets('no links, no section', (tester) async {
      await open(tester, const []);
      expect(find.text('Related'), findsNothing);
    });

    testWidgets('a hadith link opens the hadith screen', (tester) async {
      await open(tester, [_link('quran_verse', '1:1'), _link('hadith', 'h-1')]);
      expect(find.text('Related'), findsOneWidget);
      // The surah's name and the verse, not a bare «1:1».
      expect(find.text('Surah Al-Faatiha, verse 1'), findsOneWidget);
      await tester.tap(
        find.byKey(
          AcademyLinksPanel.linkKey(const AcademyLink('hadith', 'h-1')),
        ),
      );
      await _settle(tester);
      expect(find.byType(HadithScreen), findsOneWidget);
    });
  });
}
