import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app.dart';
import 'package:madar_al_huda/app/preview_asks.dart';
import 'package:madar_al_huda/app/season_view.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/library/presentation/library_hub_screen.dart';
import 'package:madar_al_huda/features/worship/presentation/worship_hub_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_test_fixture.dart';
import '../helpers/pump_app.dart';

/// What the dashboard asks of the owner's private preview (M7-05). None of it
/// may reach a reader's app.
M3RuntimeConfig _arranged(Map<String, Object?> layouts) =>
    M3EnvelopeVerifier.verifyJson(
      jsonEncode(
        m3TestEnvelope(
          issuedAt: DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000,
          layouts: layouts,
        ),
      ),
      keys: m3TestRegistry,
      context: m3TestClient,
      maxGeneration: 0,
    ).config;

Map<String, Object?> _link(String id, {Map<String, Object?>? when}) =>
    m3TestBlock(
      'link',
      id: id,
      ar: 'زر $id',
      en: 'Go $id',
      icon: 'menu_book',
      target: '/quran',
      when: when,
    );

/// The preview arrives after the app has started, as from the network.
class _Preview extends M3ConfigController {
  _Preview(this.config);

  final M3RuntimeConfig config;

  @override
  M3ConfigState build() => M3ConfigState(
    runtime: config,
    source: M3ConfigSource.bundled,
    generation: 0,
    installId: 'test',
  );

  void arrive() => state = state.copyWith(source: M3ConfigSource.preview);
}

class _Pictured extends M3ConfigController {
  _Pictured(this.source);

  final M3ConfigSource source;

  @override
  M3ConfigState build() => M3ConfigState(
    runtime: M3RuntimeConfig.bundled,
    source: source,
    generation: 0,
    installId: 'test',
    artwork: {'picture': m3TestPng()},
  );
}

void main() {
  final layouts = {
    'home': [
      m3TestBlock('header'),
      for (var i = 0; i < 11; i++) _link('n$i'),
      m3TestBlock('row', columns: 2, items: [_link('left'), _link('right')]),
      _link(
        'later',
        when: {
          'season': 'ramadan',
          'weekdays': <int>[],
          'from': null,
          'to': null,
        },
      ),
      for (var i = 14; i < 19; i++) _link('n$i'),
    ],
    'library': [m3TestBlock('main'), _link('shelf')],
  };

  Future<_Preview> open(
    WidgetTester tester,
    String asks, {
    bool preview = true,
    Size size = phoneSize,
  }) async {
    final controller = _Preview(_arranged(layouts));
    await pumpMadarApp(
      tester,
      size: size,
      additionalOverrides: [
        m3ConfigControllerProvider.overrideWith(() => controller),
        localDayProvider.overrideWithValue(DateTime(2026, 12, 23)),
        previewAddressProvider.overrideWithValue(
          Uri.parse('https://x.test/?$asks'),
        ),
      ],
    );
    if (preview) controller.arrive();
    await tester.pumpAndSettle();
    // The search for a block looks every quarter of a second.
    for (var i = 0; i < 40; i++) {
      await tester.pump(const Duration(milliseconds: 250));
    }
    await tester.pumpAndSettle();
    return controller;
  }

  final frame = find.byKey(PreviewFocus.frameKey);
  Finder block(String id) => find.byKey(ValueKey('block-$id'));
  BuildContext page(WidgetTester tester) =>
      tester.element(find.byType(Scaffold).hitTestable().first);

  test('only known words are taken', () {
    final none = PreviewAsks.of(
      Uri.parse(
        'https://x.test/?m3_lang=fr&m3_mode=blue&m3_text=9&m3_open=/settings'
        '&m3_focus=${Uri.encodeQueryComponent("a b<'")}&m3_pictures=no',
      ),
    );
    expect(none.language, isNull);
    expect(none.mode, isNull);
    expect(none.text, isNull);
    expect(none.open, isNull);
    expect(none.focus, isNull);
    expect(none.pictures, isTrue);
    expect(
      PreviewAsks.of(Uri.parse('https://x.test/?m3_text=NaN')).text,
      isNull,
    );
  });

  testWidgets('language, side and text size', (tester) async {
    await open(tester, 'm3_lang=ar&m3_mode=dark&m3_text=2');
    final context = page(tester);
    expect(Localizations.localeOf(context).languageCode, 'ar');
    expect(Directionality.of(context), TextDirection.rtl);
    expect(Theme.of(context).brightness, Brightness.dark);
    expect(MediaQuery.textScalerOf(context).scale(10), 20);
    expect(tester.takeException(), isNull);
  });

  testWidgets('a reader is never asked', (tester) async {
    await open(
      tester,
      'm3_lang=ar&m3_mode=dark&m3_text=2&m3_open=library&m3_focus=n3',
      preview: false,
    );
    final context = page(tester);
    expect(Localizations.localeOf(context).languageCode, 'en');
    expect(Theme.of(context).brightness, Brightness.light);
    expect(MediaQuery.textScalerOf(context).scale(10), 10);
    expect(find.byType(HomeScreen).hitTestable(), findsOneWidget);
    expect(find.byType(PreviewFocus), findsNothing);
    expect(frame, findsNothing);
  });

  testWidgets('a block far down is found and framed', (tester) async {
    await open(tester, 'm3_focus=right');
    expect(block('right').hitTestable(), findsOneWidget);
    final around = tester.getRect(frame);
    expect(around, tester.getRect(block('right')).inflate(4));
    // The frame follows the page, and takes no tap.
    await tester.drag(pageScrollable.first, const Offset(0, 60));
    await tester.pumpAndSettle();
    expect(tester.getRect(frame), tester.getRect(block('right')).inflate(4));
    expect(tester.getRect(frame), isNot(around));
    await tester.tapAt(tester.getCenter(block('right')));
    await tester.pumpAndSettle();
    expect(find.byType(HomeScreen).hitTestable(), findsNothing);
  });

  testWidgets('a block that is not built yet is looked for below', (
    tester,
  ) async {
    // A short screen, so the last block starts several screens away.
    await open(tester, 'm3_focus=n18', size: const Size(390, 440));
    final scroll = tester.state<ScrollableState>(pageScrollable.first);
    expect(scroll.position.pixels, greaterThan(440));
    expect(block('n18').hitTestable(), findsOneWidget);
    expect(tester.getRect(frame), tester.getRect(block('n18')).inflate(4));
  });

  testWidgets('a block that shows nothing now leaves the page at its top', (
    tester,
  ) async {
    await open(tester, 'm3_focus=later');
    expect(frame, findsNothing);
    final scroll = tester.state<ScrollableState>(pageScrollable.first);
    expect(scroll.position.maxScrollExtent, greaterThan(0));
    expect(scroll.position.pixels, 0);
  });

  testWidgets('another screen opens first', (tester) async {
    await open(tester, 'm3_open=library&m3_focus=shelf');
    expect(find.byType(LibraryHubScreen).hitTestable(), findsOneWidget);
    expect(block('shelf').hitTestable(), findsOneWidget);
    expect(frame, findsOneWidget);
    await tester.pumpWidget(const SizedBox());
    await open(tester, 'm3_open=worship');
    expect(find.byType(WorshipHubScreen).hitTestable(), findsOneWidget);
    expect(frame, findsNothing);
  });

  test('pictures that never arrived, in a private preview only', () {
    for (final (source, held) in [
      (M3ConfigSource.preview, 0),
      (M3ConfigSource.bundled, 1),
    ]) {
      final container = ProviderContainer(
        overrides: [
          keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
          localDayProvider.overrideWithValue(DateTime(2026, 12, 23)),
          m3ConfigControllerProvider.overrideWith(() => _Pictured(source)),
          previewAddressProvider.overrideWithValue(
            Uri.parse('https://x.test/?m3_pictures=off'),
          ),
        ],
      );
      addTearDown(container.dispose);
      expect(container.read(seasonViewProvider).artwork, hasLength(held));
    }
  });

  testWidgets('the state of the app is kept when a preview arrives', (
    tester,
  ) async {
    final controller = await open(tester, '', preview: false);
    final app = tester.state(find.byType(MadarApp));
    controller.arrive();
    await tester.pumpAndSettle();
    expect(tester.state(find.byType(MadarApp)), same(app));
    expect(tester.takeException(), isNull);
  });
}
