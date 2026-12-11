import 'dart:convert';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/presentation/journeys_screens.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'journey_plan_screen_test.dart' show sequential, words;
import 'journeys_app_gaps_test.dart' show calendarEntry;

/// Writes PNG pictures of the journey screens in Arabic and English, for
/// review. Off by default; run with
/// `MADAR_SCREENSHOTS=/some/folder flutter test test/features/journeys/journeys_screenshots_test.dart`.
/// The words shown are test placeholders, not content.
final _folder = Platform.environment['MADAR_SCREENSHOTS'];

Future<void> _loadFonts() async {
  final manifest =
      jsonDecode(await rootBundle.loadString('FontManifest.json')) as List;
  for (final family in manifest.cast<Map<String, dynamic>>()) {
    final loader = FontLoader(family['family'] as String);
    for (final font in (family['fonts'] as List).cast<Map<String, dynamic>>()) {
      loader.addFont(rootBundle.load(font['asset'] as String));
    }
    await loader.load();
  }
  final sdk = Platform.environment['FLUTTER_ROOT'] ?? '/home/user/sdk/flutter';
  final material = '$sdk/bin/cache/artifacts/material_fonts';
  for (final (family, file) in [
    ('MaterialIcons', 'MaterialIcons-Regular.otf'),
    ('Roboto', 'Roboto-Regular.ttf'),
  ]) {
    final path = File('$material/$file');
    if (!path.existsSync()) continue;
    final bytes = path.readAsBytesSync();
    await (FontLoader(
      family,
    )..addFont(Future.value(ByteData.sublistView(bytes)))).load();
  }
}

Future<void> _save(WidgetTester tester, String name) async {
  final view = tester.binding.renderViews.first;
  final layer = view.debugLayer! as OffsetLayer;
  final size = view.size;
  final image = await tester.runAsync(
    () => layer.toImage(Offset.zero & size, pixelRatio: 2),
  );
  final png = await tester.runAsync(
    () => image!.toByteData(format: ui.ImageByteFormat.png),
  );
  image!.dispose();
  File('$_folder/$name.png')
    ..createSync(recursive: true)
    ..writeAsBytesSync(png!.buffer.asUint8List());
}

void main() {
  setUpAll(() async {
    if (_folder != null) await _loadFonts();
  });

  for (final locale in const [Locale('ar'), Locale('en')]) {
    final tag = locale.languageCode;

    testWidgets('[$tag] Home cards: countdown and Ramadan day', (tester) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(412, 420);
      addTearDown(tester.view.reset);
      final before = summarizeJourney(
        calendarEntry,
        null,
        today: DateTime(2027, 1, 26, 12),
      );
      final during = summarizeJourney(
        calendarEntry,
        const JourneyEnrollment(journeyId: 'test-calendar')
            .start(DateTime(2027, 1, 1), planId: 'TEST-CAL'),
        today: DateTime(2027, 2, 12, 12),
      );
      await tester.pumpWidget(
        MaterialApp(
          debugShowCheckedModeBanner: false,
          theme: AppTheme.light(),
          locale: locale,
          supportedLocales: const [Locale('en'), Locale('ar')],
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
          home: Scaffold(
            body: Padding(
              padding: const EdgeInsets.all(16),
              child: IntrinsicHeight(
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Expanded(
                      child: JourneyHomeCard(summary: before, fill: true),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: JourneyHomeCard(summary: during, fill: true),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.byType(JourneyHomeCard), findsNWidgets(2));
      if (_folder != null) await _save(tester, '$tag-1-home-cards');
    });

    testWidgets('[$tag] calendar plan', (tester) async {
      await pumpMadarApp(
        tester,
        deviceLocales: [locale],
        initialLocation: AppRoutes.journeyPlan('test-calendar'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([calendarEntry]),
        ],
      );
      expect(find.byKey(const ValueKey('journey-plan-status')), findsOne);
      if (_folder != null) await _save(tester, '$tag-2-plan');
    });

    testWidgets('[$tag] session page', (tester) async {
      await pumpMadarApp(
        tester,
        deviceLocales: [locale],
        initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([sequential]),
          journeySessionContentProvider.overrideWith(
            (_, key) async => words(key.journeyId, key.sessionId),
          ),
        ],
      );
      expect(find.byKey(const ValueKey('journey-session-S1')), findsOne);
      if (_folder != null) await _save(tester, '$tag-3-session');
    });
  }
}
