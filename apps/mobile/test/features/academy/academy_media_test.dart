import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_media_panel.dart';
import 'package:madar_al_huda/features/learning/data/learning_catalog.dart';
import 'package:madar_al_huda/features/learning/data/learning_files.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';

// Synthetic lesson with two media slots.
Map<String, Object?> _lesson(List<Object?> media) => {
  'revision': 1,
  'lesson': {
    'id': 'FND-AQD-01',
    'title': {'ar': 'عنوان', 'en': 'First lesson'},
    'blocks': <Object?>[],
  },
  'media': media,
};

AcademyCatalog _catalog(List<Object?> media) => AcademyCatalog.fromFeed({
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
      'AQD': {'FND-AQD-01': _lesson(media)},
    },
  },
});

const _audioEn = {
  'id': 'FND-AQD-01-EN.mp3',
  'language': 'en',
  'type': 'audio',
  'bytes': 4,
  'sha256': 'abc',
  'durationSeconds': 90,
};
const _audioAr = {
  'id': 'FND-AQD-01-AR.mp3',
  'language': 'ar',
  'type': 'audio',
  'bytes': 4,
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
  group('feed media', () {
    test('valid slots are read, anything else is ignored', () {
      final lesson = _catalog([
        _audioEn,
        {..._audioAr, 'type': 'video'}, // type disagrees with the slot
        {'id': '../FND-AQD-01-AR.mp3', 'type': 'audio', 'bytes': 4},
        {'id': 'FND-AQD-01-EN.mp4', 'type': 'video', 'bytes': 0},
        'junk',
        null,
      ]).lessons['FND-AQD-01']!;
      expect(lesson.media.map((m) => m.id), ['FND-AQD-01-EN.mp3']);
      final media = lesson.media.single;
      expect(media.language, 'en');
      expect(media.isVideo, isFalse);
      expect(media.durationSeconds, 90);
      expect(_catalog(const []).lessons['FND-AQD-01']!.media, isEmpty);
    });

    test('subtitles are read as their own kind and fetched as text', () async {
      final lesson = _catalog([
        {'id': 'FND-AQD-01-EN.vtt', 'type': 'subtitle', 'bytes': 30},
        {'id': 'FND-AQD-01-AR.vtt', 'type': 'video', 'bytes': 30},
      ]).lessons['FND-AQD-01']!;
      final sub = lesson.media.single;
      expect((sub.isSubtitle, sub.isVideo, sub.language), (true, false, 'en'));
      const text = 'WEBVTT\n\n00:00.000 --> 00:01.000\nhi\n';
      final files = LearningFiles(
        () async => Directory.systemTemp.createTemp('vtt'),
        MockClient((request) async {
          expect(request.url.queryParameters['id'], 'FND-AQD-01-EN.vtt');
          return http.Response(
            text,
            200,
            headers: {'content-type': 'text/vtt; charset=utf-8'},
          );
        }),
      );
      const media = LessonMedia(
        'FND-AQD-01-EN.vtt',
        text.length,
        LessonFormat.video,
      );
      expect(media.mimeType, 'text/vtt');
      expect(await files.readText(media), text);
    });

    test('academy slots resolve to the published-media endpoint only', () {
      final files = LearningFiles(
        () async => Directory.systemTemp,
        MockClient((_) async => http.Response('', 404)),
      );
      final uri = files.source(
        const LessonMedia('FND-AQD-01-AR.mp3', 4, LessonFormat.audio),
      );
      expect(uri?.queryParameters, {
        'feed': 'academy-media',
        'id': 'FND-AQD-01-AR.mp3',
      });
      expect(uri?.host, 'quran.abdulrahmanalsaeed.com');
      // Not a slot name and no base: nothing to fetch.
      expect(
        files.source(const LessonMedia('x.mp3', 4, LessonFormat.audio)),
        isNull,
      );
    });
  });

  group('lesson media panel', () {
    late Directory folder;
    late AcademyUserStore store;
    final requested = <Uri>[];

    setUp(() async {
      requested.clear();
      folder = await Directory.systemTemp.createTemp('academy-media');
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

    Future<void> open(WidgetTester tester, List<Object?> media) async {
      final client = MockClient.streaming((request, body) async {
        requested.add(request.url);
        return http.StreamedResponse(
          Stream.value([1, 2, 3, 4]),
          200,
          contentLength: 4,
          headers: {'content-type': 'audio/mpeg'},
        );
      });
      await pumpMadarApp(
        tester,
        initialLocation: '/academy/lesson/FND-AQD-01',
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: _catalog(media),
        academyStore: store,
        additionalOverrides: [
          learningFilesProvider.overrideWithValue(
            LearningFiles(() async => folder, client),
          ),
        ],
      );
      await _settle(tester);
    }

    testWidgets('a lesson without files shows no media section', (
      tester,
    ) async {
      await open(tester, const []);
      expect(find.text('Listen and watch'), findsNothing);
    });

    testWidgets('a recording only in Arabic is still offered in English', (
      tester,
    ) async {
      await open(tester, [_audioAr]);
      expect(
        find.byKey(AcademyMediaPanel.playKey('FND-AQD-01-AR.mp3')),
        findsOneWidget,
      );
      expect(find.text('العربية'), findsOneWidget);
    });

    testWidgets('a video is offered without its subtitle file', (tester) async {
      await open(tester, [
        {
          'id': 'FND-AQD-01-EN.mp4',
          'language': 'en',
          'type': 'video',
          'bytes': 4,
        },
        {
          'id': 'FND-AQD-01-EN.vtt',
          'language': 'en',
          'type': 'subtitle',
          'bytes': 4,
        },
      ]);
      expect(
        find.byKey(AcademyMediaPanel.playKey('FND-AQD-01-EN.mp4')),
        findsOneWidget,
      );
      expect(
        find.byKey(AcademyMediaPanel.playKey('FND-AQD-01-EN.vtt')),
        findsNothing,
      );
      expect(find.text('Subtitles'), findsNothing);
    });

    testWidgets('saving and removing a copy goes through size checks', (
      tester,
    ) async {
      await open(tester, [_audioAr, _audioEn]);
      expect(find.text('Listen and watch'), findsOneWidget);
      // English learner: only the English recording is offered, with no
      // file size.
      expect(
        find.byKey(AcademyMediaPanel.playKey('FND-AQD-01-EN.mp3')),
        findsOneWidget,
      );
      expect(
        find.byKey(AcademyMediaPanel.playKey('FND-AQD-01-AR.mp3')),
        findsNothing,
      );
      expect(find.textContaining('MB'), findsNothing);

      final save = find.byKey(AcademyMediaPanel.saveKey('FND-AQD-01-EN.mp3'));
      await tester.tap(save);
      await _settle(tester);
      expect(requested.single.queryParameters['id'], 'FND-AQD-01-EN.mp3');
      expect(
        File('${folder.path}/learning-media-v1/FND-AQD-01-EN.mp3').existsSync(),
        isTrue,
      );
      final remove = find.byKey(
        AcademyMediaPanel.removeKey('FND-AQD-01-EN.mp3'),
      );
      expect(remove, findsOneWidget);
      expect(find.text('Saved on this device'), findsOneWidget);
      await tester.tap(remove);
      await _settle(tester);
      expect(
        File('${folder.path}/learning-media-v1/FND-AQD-01-EN.mp3').existsSync(),
        isFalse,
      );
      expect(save, findsOneWidget);
    });
  });
}
