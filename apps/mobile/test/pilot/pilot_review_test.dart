import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/pilot/pilot_reader.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

import '../features/journeys/journey_lesson_test.dart' show lessonMarkup;

/// A server answer; the lessons carry Arabic, so the body is UTF-8.
http.Response reply(
  String body,
  int status, {
  Map<String, String> headers = const {},
}) => http.Response.bytes(
  utf8.encode(body),
  status,
  headers: {'content-type': 'application/json; charset=utf-8', ...headers},
);

final testKey = 'mpk_${'a' * 40}';

/// Invented placeholder text only; no lesson and no key of the owner is here.
Map<String, Object?> lessonJson({
  String? mine,
  bool needsMe = true,
  String scholarly = 'not_started',
  List<Object?> reviews = const [],
}) => {
  'id': 'lesson:test:T-1',
  'version': 3,
  'hash': 'h-3',
  'ar': lessonMarkup(title: 'درس تجريبي', language: 'ar', paragraphs: 40),
  'en': lessonMarkup(paragraphs: 40),
  'state': {
    'human_scholarly_review': scholarly,
    'human_language_review': 'not_started',
    'translation_review': 'not_started',
  },
  'mine': mine,
  'needsMe': needsMe,
  'reviews': reviews,
};

String feed({String role = 'tester', Map<String, Object?>? lesson}) =>
    jsonEncode({
      'person': {'name': 'Reviewer One', 'role': role, 'label': 'مختبر'},
      'stage': 'translation_review',
      'lessons': [lesson ?? lessonJson()],
    });

void main() {
  test('lessons to add: an object, a list or the lessons wrapper', () {
    expect(pilotLessonsToAdd('{"lessons":[{"id":"a"}]}'), hasLength(1));
    expect(pilotLessonsToAdd('[{"id":"a"},{"id":"b"}]'), hasLength(2));
    expect(pilotLessonsToAdd('{"id":"a","ar":"x","en":"y"}'), hasLength(1));
    expect(pilotLessonsToAdd('{"lessons":[]}'), isNull);
    expect(pilotLessonsToAdd('nope'), isNull);
  });

  Future<(SharedPreferencesWithCache, File)> setup(
    WidgetTester tester, {
    bool withKey = true,
  }) async {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.withData({
          'pilot.language': 'en',
          if (withKey) 'pilot.key': testKey,
        });
    final preferences = await SharedPreferencesWithCache.create(
      cacheOptions: const SharedPreferencesWithCacheOptions(),
    );
    final directory = Directory.systemTemp.createTempSync('pilot-review');
    addTearDown(() => directory.deleteSync(recursive: true));
    return (preferences, File('${directory.path}/$pilotFileName'));
  }

  Future<void> start(
    WidgetTester tester,
    SharedPreferencesWithCache preferences,
    File file,
    http.Client client,
  ) async {
    await tester.pumpWidget(
      ProviderScope(
        key: UniqueKey(),
        child: PilotApp(
          file: file,
          preferences: preferences,
          client: client,
          refreshEvery: const Duration(hours: 1),
        ),
      ),
    );
    // The server answer and the cache file are real asynchronous work.
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 100)),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('shows the server lessons, sends a note under the key', (
    tester,
  ) async {
    final (preferences, file) = await setup(tester);
    final posts = <Map<String, Object?>>[];
    var current = feed();
    final client = MockClient((request) async {
      expect(request.headers['X-Pilot-Key'], testKey);
      if (request.method == 'POST') {
        final body = jsonDecode(request.body) as Map<String, Object?>;
        posts.add(body);
        current = feed(
          lesson: lessonJson(
            needsMe: false,
            reviews: [
              {
                'stage': 'translation_review',
                'decision': 'note',
                'reviewer': 'Reviewer One',
                'notes': body['notes'],
                'at': 1,
              },
            ],
          ),
        );
        return reply(
          jsonEncode({
            'lesson':
                ((jsonDecode(current) as Map<String, Object?>)['lessons']
                    as List)[0],
          }),
          200,
        );
      }
      return reply(current, 200, headers: {'etag': '"x"'});
    });
    await start(tester, preferences, file, client);

    expect(find.textContaining('Reviewer One'), findsOneWidget);
    expect(find.textContaining('مختبر'), findsOneWidget);
    expect(find.text('Placeholder lesson'), findsOneWidget);
    expect(find.textContaining('Scholarly'), findsNothing);
    expect(find.textContaining('Language:'), findsNothing);
    expect(find.textContaining('Translation:'), findsNothing);
    expect(find.text('Needs me'), findsNothing);

    await tester.tap(find.text('Placeholder lesson'));
    await tester.pumpAndSettle();
    await tester.drag(
      find.byType(SingleChildScrollView),
      const Offset(0, -4000),
    );
    await tester.pumpAndSettle();
    expect(find.text('Sound'), findsNothing);
    expect(find.text('Needs changes'), findsNothing);
    await tester.tap(find.text('Add a note'));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.descendant(
        of: find.byType(AlertDialog),
        matching: find.byType(TextField),
      ),
      'Looks clear',
    );
    await tester.tap(find.text('Send'));
    await tester.pumpAndSettle();

    expect(posts, hasLength(1));
    expect(posts.single['lessonId'], 'lesson:test:T-1');
    expect(posts.single['version'], 3);
    expect(posts.single['hash'], 'h-3');
    expect(posts.single['decision'], 'note');
    expect(posts.single['notes'], 'Looks clear');
    expect(find.text('Saved under your name.'), findsOneWidget);
  });

  testWidgets('a lesson that changed refuses a note on the old text', (
    tester,
  ) async {
    final (preferences, file) = await setup(tester);
    final client = MockClient((request) async {
      if (request.method == 'POST') {
        return reply(jsonEncode({'error': 'lesson_changed'}), 409);
      }
      return reply(feed(), 200);
    });
    await start(tester, preferences, file, client);
    await tester.tap(find.text('Placeholder lesson'));
    await tester.pumpAndSettle();
    await tester.drag(
      find.byType(SingleChildScrollView),
      const Offset(0, -4000),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.text('Add a note'));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.descendant(
        of: find.byType(AlertDialog),
        matching: find.byType(TextField),
      ),
      'Old text note',
    );
    await tester.tap(find.text('Send'));
    await tester.pumpAndSettle();
    expect(find.textContaining('The lesson changed'), findsOneWidget);
  });

  testWidgets('offline: the last answer of the server still shows', (
    tester,
  ) async {
    final (preferences, file) = await setup(tester);
    await start(
      tester,
      preferences,
      file,
      MockClient((_) async => reply(feed(), 200)),
    );
    expect(find.text('Placeholder lesson'), findsOneWidget);
    await start(
      tester,
      preferences,
      file,
      MockClient((_) async => throw const SocketException('offline')),
    );
    expect(find.text('Placeholder lesson'), findsOneWidget);
    expect(find.textContaining('Offline'), findsOneWidget);
  });

  testWidgets('a revoked key says so and keeps no lessons from the server', (
    tester,
  ) async {
    final (preferences, file) = await setup(tester);
    await start(
      tester,
      preferences,
      file,
      MockClient((_) async => reply('{"error":"unauthorized"}', 401)),
    );
    expect(find.textContaining('not valid'), findsOneWidget);
  });

  testWidgets('add lesson: the password goes to the server, not into the app', (
    tester,
  ) async {
    final (preferences, file) = await setup(tester);
    final adds = <Map<String, Object?>>[];
    final client = MockClient((request) async {
      if (request.url.queryParameters['feed'] == 'pilot-add') {
        final body = jsonDecode(request.body) as Map<String, Object?>;
        adds.add(body);
        if (body['password'] != 'right') {
          return reply('{"error":"wrong_password"}', 403);
        }
        return reply(
          jsonEncode({
            'results': [
              {'id': 'lesson:test:T-2', 'status': 'created', 'version': 1},
            ],
          }),
          200,
        );
      }
      return reply(feed(), 200);
    });
    await start(tester, preferences, file, client);

    Future<void> add(String password) async {
      await tester.tap(find.byIcon(Icons.library_add));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField).first, password);
      await tester.enterText(
        find.byType(TextField).last,
        '{"lessons":[{"id":"lesson:test:T-2","ar":"a","en":"b"}]}',
      );
      await tester.tap(find.text('Add'));
      await tester.pumpAndSettle();
    }

    await add('wrong');
    expect(find.text('Wrong password.'), findsOneWidget);
    await tester.tap(find.text('OK'));
    await tester.pumpAndSettle();
    await add('right');
    expect(find.textContaining('added (version 1)'), findsOneWidget);
    expect(adds.map((a) => a['password']), ['wrong', 'right']);
  });

  testWidgets('no key: no add button, the file still works', (tester) async {
    final (preferences, file) = await setup(tester, withKey: false);
    file.writeAsStringSync(
      jsonEncode({
        'lessons': [
          {
            'id': 'lesson:test:T-1',
            'version': 1,
            'ar': lessonMarkup(title: 'درس تجريبي', language: 'ar'),
            'en': lessonMarkup(),
          },
        ],
      }),
    );
    await start(
      tester,
      preferences,
      file,
      MockClient((_) async => throw StateError('no network without a key')),
    );
    expect(find.byIcon(Icons.library_add), findsNothing);
    expect(find.text('Placeholder lesson'), findsOneWidget);
  });
}
