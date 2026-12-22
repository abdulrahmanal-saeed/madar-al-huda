import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/qibla/presentation/qibla_screen.dart';
import 'package:madar_al_huda/features/tools/domain/app_tools.dart';
import 'package:madar_al_huda/features/tools/presentation/tools_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

void main() {
  const tall = Size(412, 2600);

  test('every tool has its own id and route', () {
    expect({for (final tool in appTools) tool.id}, hasLength(appTools.length));
    expect({
      for (final tool in appTools) tool.route,
    }, hasLength(appTools.length));
  });

  testWidgets('Home opens every tool on one page', (tester) async {
    await pumpMadarApp(tester, size: tall);
    await tester.tap(find.byKey(const Key('home-all-tools')));
    await tester.pumpAndSettle();
    expect(find.byType(ToolsScreen), findsOneWidget);
    for (final tool in appTools) {
      expect(find.byKey(ValueKey('tool-${tool.id}')), findsOneWidget);
    }
  });

  testWidgets('finds a tool in Arabic with or without vowel marks', (
    tester,
  ) async {
    await pumpMadarApp(tester, size: tall, initialLocation: AppRoutes.tools);
    for (final query in ['القبلة', 'القِبْلَة', 'compass']) {
      await tester.enterText(find.byKey(const Key('tools-search')), query);
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('tool-qibla')), findsOneWidget);
      expect(find.byKey(const ValueKey('tool-zakat')), findsNothing);
    }
    await tester.tap(find.byKey(const ValueKey('tool-qibla')));
    await tester.pumpAndSettle();
    expect(find.byType(QiblaScreen), findsOneWidget);
  });

  testWidgets('says so when nothing matches', (tester) async {
    await pumpMadarApp(tester, size: tall, initialLocation: AppRoutes.tools);
    await tester.enterText(find.byKey(const Key('tools-search')), 'zzzz');
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('tools-nothing')), findsOneWidget);
  });

  testWidgets('leaves out what the dashboard hid', (tester) async {
    await pumpMadarApp(
      tester,
      size: tall,
      initialLocation: AppRoutes.tools,
      additionalOverrides: [
        appSettingsProvider.overrideWithValue(
          const AppSettings(hidden: {AppFeature.zakat}),
        ),
      ],
    );
    expect(find.byKey(const ValueKey('tool-zakat')), findsNothing);
    expect(find.byKey(const ValueKey('tool-tasbih')), findsOneWidget);
  });
}
