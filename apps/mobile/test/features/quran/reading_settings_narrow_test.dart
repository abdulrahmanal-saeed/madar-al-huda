import 'package:flutter/rendering.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/quran/application/reading_preferences.dart';
import 'package:madar_al_huda/features/quran/presentation/reading_settings_sheet.dart';
import 'package:material_ui/material_ui.dart';

/// The four names of the reading modes stand side by side. None may break in
/// the middle of its word, on the narrowest phone and at large text.
void main() {
  for (final language in ['ar', 'en']) {
    for (final scale in [1.0, 1.3, 2.0]) {
      testWidgets('mode names stay whole: $language at 320 × $scale', (
        tester,
      ) async {
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = const Size(320, 640);
        addTearDown(tester.view.reset);
        final store = InMemoryKeyValueStore();
        await tester.pumpWidget(
          ProviderScope(
            overrides: [keyValueStoreProvider.overrideWithValue(store)],
            child: MaterialApp(
              locale: Locale(language),
              supportedLocales: AppLocalizations.supportedLocales,
              localizationsDelegates: const [
                AppLocalizations.delegate,
                ...GlobalMaterialLocalizations.delegates,
              ],
              builder: (context, child) => MediaQuery(
                data: MediaQuery.of(context)
                    .copyWith(textScaler: TextScaler.linear(scale)),
                child: child!,
              ),
              home: const Scaffold(body: ReadingSettingsSheet()),
            ),
          ),
        );
        await tester.pump();
        expect(tester.takeException(), isNull);
        final names = find.descendant(
          of: find.byKey(const Key('reading-mode')),
          matching: find.byWidgetPredicate(
            (w) => w is RichText && w.text.toPlainText().length > 1,
          ),
        );
        expect(names, findsNWidgets(ReadingMode.values.length));
        for (final element in names.evaluate()) {
          final text = element.renderObject! as RenderParagraph;
          final word = text.text.toPlainText();
          expect(
            text.getBoxesForSelection(
              TextSelection(baseOffset: 0, extentOffset: word.length),
            ),
            hasLength(1),
            reason: '«$word» is on one line',
          );
        }
      });
    }
  }
}
