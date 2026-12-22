import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/widgets/fit_longest_word.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  Future<RenderBox> show(
    WidgetTester tester,
    String words,
    double width, {
    TextDirection direction = TextDirection.ltr,
  }) async {
    await tester.pumpWidget(
      Directionality(
        textDirection: direction,
        child: Align(
          alignment: AlignmentDirectional.topStart,
          child: SizedBox(
            width: width,
            child: IntrinsicHeight(
              child: FitLongestWord(
                child: Text(words, style: const TextStyle(fontSize: 20)),
              ),
            ),
          ),
        ),
      ),
    );
    expect(tester.takeException(), isNull);
    return tester.renderObject<RenderBox>(find.byType(FitLongestWord));
  }

  RenderParagraph text(WidgetTester tester) =>
      tester.renderObject<RenderParagraph>(find.byType(RichText));

  testWidgets('words that fit are drawn as they are', (tester) async {
    // Test letters are squares: 20 wide each.
    final box = await show(tester, 'one two', 100);
    expect(box.size.height, 40);
    expect(tester.getRect(find.byType(RichText)).width, 100);
  });

  testWidgets('a word wider than its place is drawn whole and smaller', (
    tester,
  ) async {
    for (final direction in TextDirection.values) {
      final box = await show(
        tester,
        'abcdefghij kl',
        100,
        direction: direction,
      );
      // 200 of letters in 100 of place: half the size, two lines of 10.
      expect(box.size.width, closeTo(100, .1));
      expect(box.size.height, closeTo(20, .1));
      final lines = text(tester).getBoxesForSelection(
        const TextSelection(baseOffset: 0, extentOffset: 10),
      );
      expect(lines, hasLength(1), reason: 'the long word is on one line');
      final drawn = tester.getRect(find.byType(RichText));
      expect(
        drawn.left,
        closeTo(tester.getRect(find.byType(SizedBox)).left, .1),
      );
      expect(drawn.width, closeTo(100, .1));
    }
  });
}
