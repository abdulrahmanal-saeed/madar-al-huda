import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/platform/share_picture.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

void main() {
  testWidgets('the dua of the day is shared as a picture or as text', (
    tester,
  ) async {
    final pictures = <String>[];
    await pumpMadarApp(
      tester,
      size: const Size(412, 2400),
      deviceLocales: const [Locale('ar')],
      additionalOverrides: [
        pictureSharerProvider.overrideWithValue((png, name) async {
          pictures.add(name);
          return true;
        }),
      ],
    );
    final share = find.byKey(const Key('home-dua-share'));
    await tester.ensureVisible(share);
    await tester.pumpAndSettle();
    await tester.tap(share);
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('text-card')), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('verse-story')));
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);

    await tester.runAsync(() async {
      await tester.tap(find.byKey(const ValueKey('text-share-send')));
      for (var i = 0; i < 40; i++) {
        await Future<void>.delayed(const Duration(milliseconds: 50));
        await tester.pump();
      }
    });
    await tester.pumpAndSettle();
    expect(pictures, ['dua-of-the-day.png']);
    expect(find.byKey(const ValueKey('text-share-send')), findsNothing);

    await tester.tap(share);
    await tester.pumpAndSettle();
    await tester.tap(find.text('نص'));
    await tester.pumpAndSettle();
    expect(
      tester.widget<Text>(find.byKey(const ValueKey('text-share-text'))).data,
      contains('https://quran.abdulrahmanalsaeed.com/app/'),
    );
  });
}
