import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/pilot/pilot_reader.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

import '../features/journeys/journey_lesson_test.dart' show lessonMarkup;

/// Invented placeholder text only; the private lessons are never in the
/// repository.
String pilotFile() => jsonEncode({
  'lessons': [
    {
      'id': 'lesson:test:T-1',
      'version': 2,
      'ar': lessonMarkup(title: 'درس تجريبي', language: 'ar', paragraphs: 40),
      'en': lessonMarkup(paragraphs: 40),
    },
    {'id': 'lesson:test:broken', 'version': 1, 'ar': 'x', 'en': 'x'},
  ],
});

void main() {
  test('reads lessons and drops what does not parse', () {
    expect(parsePilotLessons(pilotFile()).map((l) => l.id), [
      'lesson:test:T-1',
    ]);
    expect(parsePilotLessons('not json'), isEmpty);
    expect(parsePilotLessons('[]'), isEmpty);
  });

  testWidgets('switches language, keeps the position and done mark', (
    tester,
  ) async {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final preferences = await SharedPreferencesWithCache.create(
      cacheOptions: const SharedPreferencesWithCacheOptions(),
    );
    final directory = Directory.systemTemp.createTempSync('pilot');
    addTearDown(() => directory.deleteSync(recursive: true));
    final file = File('${directory.path}/$pilotFileName')
      ..writeAsStringSync(pilotFile());
    Future<void> start() async {
      await tester.pumpWidget(
        ProviderScope(
          key: UniqueKey(),
          child: PilotApp(file: file, preferences: preferences),
        ),
      );
      await tester.pumpAndSettle();
    }

    await start();
    expect(find.text('درس تجريبي'), findsOneWidget);
    await tester.tap(find.text('English'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Placeholder lesson'));
    await tester.pumpAndSettle();
    await tester.drag(
      find.byType(SingleChildScrollView),
      const Offset(0, -500),
    );
    await tester.pumpAndSettle();
    final position = preferences.getDouble('pilot.position.lesson:test:T-1');
    expect(position, greaterThan(0));

    // A restart: the language and the reading position come back.
    await start();
    await tester.tap(find.text('Placeholder lesson'));
    await tester.pumpAndSettle();
    final scroll = tester.widget<SingleChildScrollView>(
      find.byType(SingleChildScrollView),
    );
    expect(scroll.controller!.offset, position);
    await tester.scrollUntilVisible(
      find.text('Mark as done'),
      500,
      scrollable: find
          .descendant(
            of: find.byType(SingleChildScrollView),
            matching: find.byType(Scrollable),
          )
          .first,
      maxScrolls: 100,
    );
    await tester.tap(find.text('Mark as done'));
    await tester.pumpAndSettle();
    expect(find.byIcon(Icons.check_circle), findsOneWidget);
  });
}
