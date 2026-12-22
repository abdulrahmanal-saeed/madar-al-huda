import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/core/widgets/reading_design.dart';
import 'package:material_ui/material_ui.dart';

/// The title of a library section is not broken in the middle of a word on a
/// narrow phone with large text and a count beside it.
void main() {
  for (final (title, stat) in [
    ('Articles for your day', '12'),
    ('مقالات تنفعك في يومك', '١٢'),
  ]) {
    testWidgets('keeps the words of "$title" whole', (tester) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(320, 640);
      tester.platformDispatcher.textScaleFactorTestValue = 1.3;
      addTearDown(tester.view.reset);
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light(),
          home: Scaffold(
            body: Padding(
              padding: const EdgeInsets.all(16),
              child: SectionHero(
                icon: Icons.article_outlined,
                title: title,
                subtitle: 'text',
                stat: stat,
              ),
            ),
          ),
        ),
      );
      expect(tester.takeException(), isNull);
      final words = tester.renderObject<RenderParagraph>(find.text(title));
      expect(
        words.size.width,
        greaterThanOrEqualTo(words.getMinIntrinsicWidth(double.infinity) - .5),
      );
    });
  }
}
