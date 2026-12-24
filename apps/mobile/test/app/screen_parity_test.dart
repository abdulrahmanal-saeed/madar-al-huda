import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/season_view.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_test_fixture.dart';
import '../helpers/pump_app.dart';

/// One arrangement over every width, language, side and text size the
/// dashboard compares (M7-05): the same blocks in the same order, inside the
/// page, readable by a screen reader and answering a tap. This is Flutter's
/// own renderer on a test machine. It is not a picture of an Android phone.
M3RuntimeConfig _config() => M3EnvelopeVerifier.verifyJson(
  jsonEncode(
    m3TestEnvelope(
      issuedAt: DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000,
      layouts: {
        'home': [
          m3TestBlock('header'),
          _link('first', 'اقرأ القرآن الكريم الآن', 'Read the Quran now'),
          m3TestBlock(
            'row',
            columns: 2,
            ar: 'أدوات يومك',
            en: 'Tools for your day',
            items: [
              _link(
                'one',
                'أذكار الصباح والمساء',
                'Morning and evening adhkar',
              ),
              _link('two', 'متابعة الختمة', 'Follow your khatma'),
            ],
          ),
          {..._link('gone', 'مخفي', 'Hidden'), 'visible': false},
          _link('last', 'المكتبة', 'The library'),
        ],
      },
    ),
  ),
  keys: m3TestRegistry,
  context: m3TestClient,
  maxGeneration: 0,
).config;

Map<String, Object?> _link(String id, String ar, String en) => m3TestBlock(
  'link',
  id: id,
  ar: ar,
  en: en,
  icon: 'menu_book',
  target: '/quran',
  surface: 'soft',
);

class _Preview extends M3ConfigController {
  @override
  M3ConfigState build() => M3ConfigState(
    runtime: _config(),
    source: M3ConfigSource.preview,
    generation: 0,
    installId: 'test',
  );
}

void main() {
  const shown = ['first', 'one', 'two', 'last'];
  for (final size in const [Size(320, 640), Size(390, 780), Size(820, 900)]) {
    for (final language in ['ar', 'en']) {
      for (final mode in ['light', 'dark']) {
        for (final text in ['1', '1.5', '2']) {
          final name = '${size.width.toInt()} $language $mode $text';
          testWidgets(name, (tester) async {
            final semantics = tester.ensureSemantics();
            await pumpMadarApp(
              tester,
              size: size,
              additionalOverrides: [
                m3ConfigControllerProvider.overrideWith(_Preview.new),
                localDayProvider.overrideWithValue(DateTime(2026, 12, 23)),
                previewAddressProvider.overrideWithValue(
                  Uri.parse(
                    'https://x.test/?m3_lang=$language&m3_mode=$mode'
                    '&m3_text=$text',
                  ),
                ),
              ],
            );
            await tester.pumpAndSettle();
            // An overflowing line or row is an exception in a test.
            expect(tester.takeException(), isNull, reason: 'nothing clipped');

            Finder block(String id) => find.byKey(ValueKey('block-$id'));
            expect(block('gone'), findsNothing);
            final scroll = tester.state<ScrollableState>(pageScrollable.first);
            final at = <String, Rect>{};
            for (final id in shown) {
              await tester.scrollUntilVisible(
                block(id),
                120,
                scrollable: pageScrollable.first,
              );
              await tester.pumpAndSettle();
              at[id] = tester
                  .getRect(block(id))
                  .shift(Offset(0, scroll.position.pixels));
              expect(at[id]!.left, greaterThanOrEqualTo(0), reason: id);
              expect(at[id]!.right, lessThanOrEqualTo(size.width), reason: id);
              expect(at[id]!.height, greaterThanOrEqualTo(48), reason: id);
            }
            expect(tester.takeException(), isNull, reason: 'nor further down');
            expect(at['first']!.bottom, lessThan(at['one']!.top));
            expect(at['one']!.bottom, lessThan(at['last']!.top));
            if (at['one']!.top == at['two']!.top) {
              expect(
                at['one']!.left > at['two']!.left,
                language == 'ar',
                reason: 'the first is at the start of the line',
              );
            } else {
              expect(at['one']!.bottom, lessThanOrEqualTo(at['two']!.top));
            }
            expect(
              find.semantics.byLabel(
                RegExp(language == 'ar' ? 'المكتبة' : 'The library'),
              ),
              findsAtLeast(1),
            );
            await tester.tap(block('last'));
            await tester.pumpAndSettle();
            expect(find.byType(HomeScreen).hitTestable(), findsNothing);
            semantics.dispose();
          });
        }
      }
    }
  }
}
