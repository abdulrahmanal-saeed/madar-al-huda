import 'dart:async';
import 'dart:convert';
import 'dart:ui' as ui;

import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/screen_preview/memory_learner.dart';
import 'package:madar_al_huda/screen_preview/screen_probe.dart';
import 'package:material_ui/material_ui.dart';

/// Draws like a picture from the network, without a network.
class _Drawn extends ImageProvider<NetworkImage> implements NetworkImage {
  const _Drawn(this.url, this.pixels);
  @override
  final String url;

  /// None while it is still on its way.
  final ui.Image? pixels;
  @override
  double get scale => 1;
  @override
  Map<String, String>? get headers => null;
  @override
  WebHtmlElementStrategy get webHtmlElementStrategy =>
      WebHtmlElementStrategy.never;

  @override
  Future<NetworkImage> obtainKey(ImageConfiguration configuration) =>
      SynchronousFuture<NetworkImage>(this);

  @override
  ImageStreamCompleter loadImage(
    NetworkImage key,
    ImageDecoderCallback decode,
  ) => OneFrameImageStreamCompleter(
    pixels == null
        ? Completer<ImageInfo>().future
        : SynchronousFuture(ImageInfo(image: pixels!.clone())),
  );
}

/// M4-13: the probe of the private screen preview reads what the app really
/// drew. It must notice each thing a proof depends on.
void main() {
  Future<Map<String, Object?>> look(
    WidgetTester tester,
    Widget body, {
    Locale locale = const Locale('ar'),
    ThemeMode theme = ThemeMode.light,
    double scale = 1,
    Size size = const Size(360, 720),
  }) async {
    tester.view.devicePixelRatio = 2;
    tester.view.physicalSize = size * 2;
    tester.platformDispatcher.textScaleFactorTestValue = scale;
    addTearDown(tester.view.reset);
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
    await tester.pumpWidget(
      MaterialApp(
        locale: locale,
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        themeMode: theme,
        theme: ThemeData.light(),
        darkTheme: ThemeData.dark(),
        home: Scaffold(body: body),
      ),
    );
    await tester.pump(const Duration(milliseconds: 300));
    String? sent;
    ScreenProbe((json) => sent = json).schedule(Duration.zero);
    await tester.pump(const Duration(seconds: 1));
    return jsonDecode(sent!) as Map<String, Object?>;
  }

  Future<ui.Image> pixels(WidgetTester tester) async {
    final image = await tester.runAsync(() => createTestImage(width: 8));
    return image!;
  }

  testWidgets('reads the size, text size, language, direction and theme', (
    tester,
  ) async {
    final light = await look(tester, const Text('نص'));
    expect(light['width'], 360);
    expect(light['height'], 720);
    expect(light['scale'], 1);
    expect(light['language'], 'ar');
    expect(light['direction'], 'rtl');
    expect(light['theme'], 'light');
    expect(light['overflow'], isEmpty);
    final dark = await look(
      tester,
      const Text('text'),
      locale: const Locale('en'),
      theme: ThemeMode.dark,
      scale: 1.3,
      size: const Size(320, 640),
    );
    expect(dark['width'], 320);
    expect(dark['scale'], 1.3);
    expect(dark['language'], 'en');
    expect(dark['direction'], 'ltr');
    expect(dark['theme'], 'dark');
  });

  testWidgets('counts a picture only when it is drawn on the screen', (
    tester,
  ) async {
    final art = await pixels(tester);
    Widget image(String url) =>
        Image(image: _Drawn(url, art), width: 40, height: 40);
    final seen = await look(
      tester,
      Column(
        children: [
          image('https://example.org/shown.webp'),
          const Image(
            image: _Drawn('https://example.org/loading.webp', null),
            width: 40,
            height: 40,
          ),
          Offstage(child: image('https://example.org/offstage.webp')),
          TickerMode(
            enabled: false,
            child: image('https://example.org/covered.webp'),
          ),
          SizedBox(
            height: 60,
            child: ListView(
              scrollCacheExtent: const ScrollCacheExtent.pixels(2000),
              children: [
                const SizedBox(height: 900),
                image('https://example.org/below.webp'),
              ],
            ),
          ),
          // Asked for, never answered: nothing is on the screen.
          Image.network(
            'https://example.org/failed.webp',
            errorBuilder: (_, _, _) => const SizedBox(),
          ),
        ],
      ),
    );
    expect(seen['images'], ['https://example.org/shown.webp']);
  });

  testWidgets('names a row that spills over and text that is cut', (
    tester,
  ) async {
    final seen = await look(
      tester,
      const Column(
        children: [
          SizedBox(
            width: 100,
            child: Row(children: [SizedBox(width: 90), Text('طويل جدًا هنا')]),
          ),
          SizedBox(
            width: 60,
            child: Text('كلمات كثيرة لا تكفيها هذه', maxLines: 1),
          ),
          SizedBox(width: 20, child: Text('Incomprehensibilities')),
          SizedBox(
            width: 60,
            child: Text(
              'مختصر عن قصد في التصميم نفسه',
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
            ),
          ),
        ],
      ),
    );
    expect(tester.takeException(), isNotNull, reason: 'the row does overflow');
    final cut = (seen['overflow']! as List).join('\n');
    expect(cut, contains('Row: طويل'));
    expect(cut, contains('Text: كلمات'));
    expect(cut, contains('Word: Incompre'));
    expect(cut, isNot(contains('مختصر')));
  });

  test('a made-up learner has done exactly what the server says', () async {
    final now = DateTime(2027, 2, 1, 12);
    final learner = MemoryLearner.from(
      '{"lessons":["l-1","l-2"],"quizzes":[{"id":"l-1","score":1,"total":1,'
      '"passMark":1}],"exams":[{"id":"x-1","version":3,"score":5,'
      '"total":5,"passMark":4}]}',
      now,
    );
    expect((await learner.allLessonProgress()).keys, ['l-1', 'l-2']);
    final best = (await learner.bestAttempts('exam'))['x-1']!;
    expect((best.assessmentRevision, best.passed), (3, true));
    expect((await learner.bestAttempts('lesson_quiz')).keys, ['l-1']);
    expect(await learner.earn('a', now: now), isTrue);
    expect(await learner.earn('a', now: now), isFalse);
    await learner.startExam('x-1', now: now.subtract(const Duration(days: 2)));
    await learner.startExam('x-1', now: now);
    expect(await learner.examStarts('x-1'), hasLength(1));
    await learner.syncLessonCards('l-1', ['c-1', 'c-2'], now: now);
    await learner.syncLessonCards('l-1', ['c-2'], now: now);
    expect(await learner.card('c-1'), isNull);
    expect(await learner.card('c-2'), isNotNull);
    final fresh = MemoryLearner.from('{"lessons":[],"exams":[]}', now);
    expect(await fresh.allLessonProgress(), isEmpty);
    await learner.eraseAll();
    expect(await learner.allLessonProgress(), isEmpty);
  });
}
