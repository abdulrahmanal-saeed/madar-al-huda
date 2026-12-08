import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/widgets/madar_loader.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  Future<void> show(WidgetTester tester, {bool still = false}) =>
      tester.pumpWidget(
        MediaQuery(
          data: MediaQueryData(disableAnimations: still),
          child: const MaterialApp(
            locale: Locale('en'),
            localizationsDelegates: AppLocalizations.localizationsDelegates,
            supportedLocales: AppLocalizations.supportedLocales,
            home: Scaffold(body: Center(child: MadarLoader())),
          ),
        ),
      );

  testWidgets('the emblem stays still and only the orbit moves', (
    tester,
  ) async {
    await show(tester);
    // Emblem, faint orbit, and the orbit under a moving light.
    expect(find.byType(Image), findsNWidgets(3));
    expect(find.byType(ShaderMask), findsOneWidget);
    expect(find.bySemanticsLabel('Loading'), findsOneWidget);
    final emblem = tester.widget<Image>(find.byType(Image).first);
    expect((emblem.image as AssetImage).assetName, MadarLoader.emblemAsset);
    expect(tester.hasRunningAnimations, isTrue);
  });

  testWidgets('with reduced motion the orbit is drawn whole and still', (
    tester,
  ) async {
    await show(tester, still: true);
    expect(find.byType(ShaderMask), findsNothing);
    expect(find.byType(Image), findsNWidgets(2));
    expect(tester.hasRunningAnimations, isFalse);
  });
}
