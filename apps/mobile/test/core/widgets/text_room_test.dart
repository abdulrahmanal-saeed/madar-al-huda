import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/core/widgets/text_room.dart';
import 'package:madar_al_huda/features/library/presentation/library_hub_screen.dart';
import 'package:material_ui/material_ui.dart';

/// Android 14 and later: small text grows by the chosen factor, sizes from 30
/// up hardly at all.
class _AndroidScaler extends TextScaler {
  const _AndroidScaler();

  @override
  double scale(double fontSize) =>
      fontSize >= 30 ? fontSize : fontSize * (1.5 - .5 * fontSize / 30);

  @override
  double get textScaleFactor => 1.5;
}

Widget _app(Widget home, {String language = 'ar'}) => ProviderScope(
  overrides: [keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore())],
  child: MaterialApp(
    theme: AppTheme.light(),
    locale: Locale(language),
    supportedLocales: AppLocalizations.supportedLocales,
    localizationsDelegates: const [
      AppLocalizations.delegate,
      ...GlobalMaterialLocalizations.delegates,
    ],
    builder: (context, child) => MediaQuery(
      data: MediaQuery.of(context).copyWith(textScaler: const _AndroidScaler()),
      child: child!,
    ),
    home: home,
  ),
);

void main() {
  testWidgets('the room grows with small text, not with its own number', (
    tester,
  ) async {
    late double room;
    await tester.pumpWidget(
      _app(
        Builder(
          builder: (context) {
            room = textRoom(context, 144);
            return const SizedBox();
          },
        ),
      ),
    );
    expect(room, closeTo(144 * 1.3, .01));
  });

  // Seen on the owner's phone: the second line of a tile was cut off.
  for (final language in ['ar', 'en']) {
    testWidgets('library tiles hold their text: $language', (tester) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(360, 1600);
      addTearDown(tester.view.reset);
      await tester.pumpWidget(
        _app(const LibraryHubScreen(), language: language),
      );
      await tester.pump(const Duration(seconds: 1));
      expect(tester.takeException(), isNull);
      expect(find.byType(SliverGrid), findsOneWidget);
    });
  }
}
