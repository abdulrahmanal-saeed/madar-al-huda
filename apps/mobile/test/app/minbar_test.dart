import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_shell.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/minbar/minbar_data.dart';
import 'package:madar_al_huda/features/minbar/minbar_screen.dart';
import 'package:madar_al_huda/features/settings/domain/app_settings.dart';

import '../helpers/pump_app.dart';

void main() {
  test('black and dark preferences round trip independently', () {
    for (final value in AppThemePreference.values) {
      expect(AppThemePreference.fromStorage(value.storageValue), value);
    }
  });
  test('Minbar filters drafts and unsafe links', () {
    const row = {
      'source': 'eg',
      'friday': '2026-12-25',
      'title': 'Example',
      'url': 'https://awkafonline.gov.eg/friday-sermon/post/33/1/test',
      'first_part': 'First',
      'second_part': 'Second',
      'status': 'published',
    };
    expect(
      Sermon.published([
        row,
        {...row, 'status': 'draft', 'friday': '2026-12-18'},
        {...row, 'url': 'https://example.org', 'friday': '2026-12-11'},
      ]).single.id,
      'eg-2026-12-25',
    );
    expect(sermonFriday(DateTime(2026, 12, 31)), DateTime(2027, 1, 1));
  });
  for (final route in [AppRoutes.minbar, AppRoutes.libraryMinbar]) {
    testWidgets('Minbar keeps bottom navigation at $route', (tester) async {
      await pumpMadarApp(tester, initialLocation: route);
      expect(find.byType(MinbarScreen), findsOneWidget);
      expect(find.byKey(AppShell.navigationBarKey), findsOneWidget);
    });
  }
}
