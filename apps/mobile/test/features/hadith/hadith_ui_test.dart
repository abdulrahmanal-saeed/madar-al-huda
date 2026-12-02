import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/features/hadith/presentation/hadith_ui.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  for (final brightness in Brightness.values) {
    for (final direction in TextDirection.values) {
      testWidgets('metric panel fits $brightness and $direction', (
        tester,
      ) async {
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = const Size(320, 640);
        tester.platformDispatcher.textScaleFactorTestValue = 2;
        addTearDown(tester.view.reset);
        addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
        await tester.pumpWidget(
          MaterialApp(
            theme: AppTheme.light(),
            darkTheme: AppTheme.dark(),
            themeMode: brightness == Brightness.dark
                ? ThemeMode.dark
                : ThemeMode.light,
            home: Directionality(
              textDirection: direction,
              child: const Scaffold(
                body: SingleChildScrollView(
                  child: HadithMetricPanel(
                    metrics: [
                      (
                        icon: Icons.menu_book_outlined,
                        value: '١٠٠',
                        label: 'Recent reads / آخر الأحاديث المقروءة',
                      ),
                      (
                        icon: Icons.psychology_outlined,
                        value: '٢٠',
                        label: 'In progress / أحفظ الآن',
                      ),
                      (
                        icon: Icons.verified_outlined,
                        value: '١',
                        label: 'Learned / تم حفظها',
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
        );
        await tester.pumpAndSettle();
        expect(find.byType(HadithMetricPanel), findsOneWidget);
        expect(tester.takeException(), isNull);
      });
    }
  }
}
