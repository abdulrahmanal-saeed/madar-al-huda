import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/pump_app.dart';

/// The app's icon theme names a colour, and an icon button takes that colour
/// before its own. On a filled button it is the colour of text on the page,
/// drawn on the primary colour: a play sign that can hardly be seen.
void main() {
  testWidgets('the play sign of the Mushaf stands out from its button', (
    tester,
  ) async {
    addTearDown(tester.platformDispatcher.clearPlatformBrightnessTestValue);
    for (final mode in Brightness.values) {
      tester.platformDispatcher.platformBrightnessTestValue = mode;
      await pumpMadarApp(tester, initialLocation: AppRoutes.quran);
      final button = find.byKey(const Key('recitation-play'));
      final context = tester.element(button);
      expect(Theme.of(context).brightness, mode);
      final icon = find.descendant(
        of: button,
        matching: find.byIcon(Icons.play_arrow_rounded),
      );
      final color = IconTheme.of(tester.element(icon)).color!;
      final lights = [
        color.computeLuminance() + .05,
        Theme.of(context).colorScheme.primary.computeLuminance() + .05,
      ]..sort();
      expect(lights.last / lights.first, greaterThan(3), reason: '$mode');
    }
  });

  test('every filled icon button names the colour of its icon', () {
    final bare = <String>[];
    for (final file in Directory('lib').listSync(recursive: true)) {
      if (file is! File || !file.path.endsWith('.dart')) continue;
      final text = file.readAsStringSync();
      for (final m in RegExp(r'IconButton\.filled\(').allMatches(text)) {
        var depth = 1, end = m.end;
        while (depth > 0) {
          final c = text[end++];
          depth += c == '(' ? 1 : (c == ')' ? -1 : 0);
        }
        final call = text.substring(m.end, end).split(RegExp(r'\bicon:')).first;
        if (!RegExp(r'\b(color|foregroundColor):').hasMatch(call)) {
          bare.add(file.path);
        }
      }
    }
    expect(bare, isEmpty);
  });
}
