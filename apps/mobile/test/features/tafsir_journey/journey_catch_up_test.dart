import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/journey_catch_up.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  Future<Future<JourneyCatchUp?> Function()> open(
    WidgetTester tester, {
    DateTime? finish,
  }) async {
    late BuildContext context;
    await tester.pumpWidget(
      MaterialApp(
        locale: const Locale('en'),
        localizationsDelegates: const [
          AppLocalizations.delegate,
          ...GlobalMaterialLocalizations.delegates,
        ],
        supportedLocales: AppLocalizations.supportedLocales,
        home: Builder(
          builder: (inner) {
            context = inner;
            return const Scaffold();
          },
        ),
      ),
    );
    return () => showJourneyCatchUp(
      context,
      missed: 3,
      today: 4,
      postponedFinish: finish,
    );
  }

  testWidgets('the suggested choice spreads the missed units', (
    tester,
  ) async {
    final show = await open(tester, finish: DateTime(2027, 4, 3));
    final result = show();
    await tester.pumpAndSettle();
    expect(find.text('Welcome back'), findsOneWidget);
    expect(find.textContaining('3 units to catch up'), findsOneWidget);
    expect(find.text('4 units today'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('journey-catch-up-confirm')));
    await tester.pumpAndSettle();
    expect(await result, JourneyCatchUp.spread);
  });

  testWidgets('finishing later can be chosen when the plan has a date', (
    tester,
  ) async {
    final show = await open(tester, finish: DateTime(2027, 4, 3));
    final result = show();
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('journey-catch-up-postpone')));
    await tester.pump();
    await tester.ensureVisible(
      find.byKey(const ValueKey('journey-catch-up-confirm')),
    );
    await tester.tap(find.byKey(const ValueKey('journey-catch-up-confirm')));
    await tester.pumpAndSettle();
    expect(await result, JourneyCatchUp.postpone);
  });

  testWidgets('no later finish is offered without a date, and later is null', (
    tester,
  ) async {
    final show = await open(tester);
    final result = show();
    await tester.pumpAndSettle();
    expect(
      find.byKey(const ValueKey('journey-catch-up-postpone')),
      findsNothing,
    );
    await tester.tap(find.text('Decide later'));
    await tester.pumpAndSettle();
    expect(await result, isNull);
  });
}
