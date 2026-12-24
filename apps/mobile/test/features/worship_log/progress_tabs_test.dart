import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

void main() {
  testWidgets('without a tracker the statistics stand alone', (tester) async {
    await pumpMadarApp(tester, initialLocation: AppRoutes.stats);
    await tester.pumpAndSettle();
    expect(find.byType(TabBar), findsNothing);
    expect(find.byKey(const Key('stats-month')), findsOneWidget);
  });
}
