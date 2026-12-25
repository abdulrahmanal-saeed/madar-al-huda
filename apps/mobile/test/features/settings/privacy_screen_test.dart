import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/settings/data/privacy_policy.dart';
import 'package:madar_al_huda/features/settings/presentation/privacy_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

void main() {
  test('the policy shipped with the app reads', () {
    final shipped = PrivacyPolicy.parse(
      jsonDecode(File(privacyAsset).readAsStringSync()),
    );
    expect(shipped.effective, '2026-12-24');
    expect(shipped.arabic, contains('Firebase'));
    expect(shipped.english, contains('Firebase'));
  });

  testWidgets('Settings opens the policy inside the app', (tester) async {
    await pumpMadarApp(
      tester,
      size: const Size(412, 3200),
      initialLocation: '/settings',
      deviceLocales: const [Locale('ar')],
    );
    final row = find.text('سياسة الخصوصية');
    await tester.ensureVisible(row);
    await tester.pumpAndSettle();
    await tester.tap(row);
    for (var i = 0; i < 20; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 20)),
      );
      await tester.pump(const Duration(milliseconds: 100));
    }
    expect(find.byType(PrivacyScreen), findsOneWidget);
    expect(find.byKey(const ValueKey('privacy-policy')), findsOneWidget);
  });
}
