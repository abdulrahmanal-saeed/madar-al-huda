import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_screen.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_test_fixture.dart';
import '../helpers/pump_app.dart';

Map<String, Object?> _shortcut(
  String id,
  String icon,
  String route,
  String en,
  String ar,
) => {
  'id': id,
  'label': {'ar': ar, 'en': en},
  'icon': icon,
  'route': route,
  'visible': true,
};

M3RuntimeConfig _runtime() {
  final home = m3TestHome(
    enabled: true,
    shortcuts: [
      _shortcut(
        'reading',
        'menu_book',
        '/worship/daily-reading',
        'Daily reading',
        'وردك اليومي',
      ),
      _shortcut('qibla', 'explore', '/worship/qibla', 'Qibla', 'القبلة'),
      _shortcut(
        'radio',
        'radio',
        '/worship/cairo-radio',
        'Quran radio',
        'إذاعة القرآن',
      ),
      _shortcut('academy', 'school', '/academy', 'Academy', 'الأكاديمية'),
      _shortcut('fiqh', 'balance', '/library/fiqh', 'Fiqh', 'الفقه'),
      _shortcut('tasbih', 'touch_app', '/worship/tasbih', 'Tasbih', 'المسبحة'),
      _shortcut('memorize', 'psychology', '/memorize', 'Memorize', 'الحفظ'),
      _shortcut(
        'morning',
        'wb_twilight',
        '/adhkar/morning',
        'Morning adhkar',
        'أذكار الصباح',
      ),
      _shortcut(
        'hadith',
        'format_quote',
        '/library/hadith',
        'Hadith',
        'الحديث',
      ),
      _shortcut(
        'stories',
        'auto_stories',
        '/library/prophet-stories',
        'Prophet stories',
        'قصص الأنبياء',
      ),
      _shortcut(
        'reminders',
        'notifications',
        '/settings/reminders',
        'Reminders',
        'التذكيرات',
      ),
    ],
  );
  return M3RuntimeConfig.fromPayload(
    m3TestPayload(home: home, designEnabled: true),
    now: DateTime.now().toUtc(),
  );
}

const _widths = [320.0, 360.0, 411.0];
const _scales = [1.0, 1.25, 1.5, 2.0];
const _locales = [Locale('en', 'US'), Locale('ar', 'EG')];
final _customLabels = <String, ({String en, String ar})>{
  'reading': (en: 'Daily reading', ar: 'وردك اليومي'),
  'qibla': (en: 'Qibla', ar: 'القبلة'),
  'radio': (en: 'Quran radio', ar: 'إذاعة القرآن'),
  'academy': (en: 'Academy', ar: 'الأكاديمية'),
  'fiqh': (en: 'Fiqh', ar: 'الفقه'),
  'tasbih': (en: 'Tasbih', ar: 'المسبحة'),
  'memorize': (en: 'Memorize', ar: 'الحفظ'),
  'morning': (en: 'Morning adhkar', ar: 'أذكار الصباح'),
  'hadith': (en: 'Hadith', ar: 'الحديث'),
  'stories': (en: 'Prophet stories', ar: 'قصص الأنبياء'),
  'reminders': (en: 'Reminders', ar: 'التذكيرات'),
};

void _checkTile(
  WidgetTester tester,
  Finder finder, {
  required double width,
  required String? expectedLabel,
}) {
  expect(finder, findsOneWidget);
  final rect = tester.getRect(finder);
  expect(rect.left, greaterThanOrEqualTo(-0.01));
  expect(rect.right, lessThanOrEqualTo(width + 0.01));
  expect(rect.width, greaterThanOrEqualTo(48));
  expect(rect.height, greaterThanOrEqualTo(48));
  expect(finder.hitTestable(), findsOneWidget);
  final semantics = tester.getSemantics(finder);
  expect(semantics.label, isNotEmpty);
  expect(semantics.flagsCollection.isButton, isTrue);
  if (expectedLabel != null) {
    expect(semantics.label, contains(expectedLabel));
  }
}

void main() {
  for (final layout in ['custom', 'legacy']) {
    for (final locale in _locales) {
      testWidgets(
        'R07 quick access $layout ${locale.languageCode} 320/360/411 x 100/125/150/200%',
        (tester) async {
          final semantics = tester.ensureSemantics();
          addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
          try {
            for (final width in _widths) {
              for (final scale in _scales) {
                tester.platformDispatcher.textScaleFactorTestValue = scale;
                final runtime = layout == 'custom' ? _runtime() : null;
                await pumpMadarApp(
                  tester,
                  size: Size(width, 780),
                  deviceLocales: [locale],
                  store: InMemoryKeyValueStore({firstRunDoneKey: true}),
                  additionalOverrides: [
                    if (runtime != null)
                      m3RuntimeOverrideProvider.overrideWithValue(runtime),
                    if (runtime != null)
                      m3ClientContextProvider.overrideWithValue(
                        const M3ClientContext(
                          platform: 'android',
                          channel: 'dev',
                          build: 306,
                        ),
                      ),
                  ],
                );
                expect(
                  Directionality.of(tester.element(find.byType(HomeScreen))),
                  locale.languageCode == 'ar'
                      ? TextDirection.rtl
                      : TextDirection.ltr,
                  reason: '$layout $locale $width $scale',
                );
                expect(
                  tester.takeException(),
                  isNull,
                  reason: '$layout $locale $width $scale',
                );
                final quick = find.byKey(const ValueKey('home-quick-access'));
                if (quick.evaluate().isEmpty) {
                  await tester.scrollUntilVisible(
                    quick,
                    180,
                    scrollable: find
                        .descendant(
                          of: find.byType(HomeScreen),
                          matching: find.byType(Scrollable),
                        )
                        .first,
                  );
                  await tester.pumpAndSettle();
                }
                expect(
                  tester.takeException(),
                  isNull,
                  reason: '$layout $locale $width $scale',
                );
                final keys = layout == 'custom'
                    ? [
                        for (final entry in _customLabels.entries)
                          (
                            key: ValueKey('m3-shortcut-${entry.key}'),
                            label: locale.languageCode == 'ar'
                                ? entry.value.ar
                                : entry.value.en,
                          ),
                      ]
                    : [
                        (
                          key: const ValueKey('quick-access-reading'),
                          label: lookupAppLocalizations(locale).homeWird,
                        ),
                        (
                          key: const ValueKey('quick-access-AppSection.qibla'),
                          label: lookupAppLocalizations(locale)
                              .sectionQiblaTitle,
                        ),
                        (
                          key: const ValueKey('home-radio'),
                          label: lookupAppLocalizations(locale).homeRadio,
                        ),
                        (
                          key: const ValueKey('quick-access-academy'),
                          label: lookupAppLocalizations(locale).navAcademy,
                        ),
                      ];
                for (final item in keys) {
                  final finder = find.byKey(item.key);
                  expect(
                    finder,
                    findsOneWidget,
                    reason: '${item.key} $layout $locale $width $scale',
                  );
                  await tester.ensureVisible(finder);
                  await tester.pumpAndSettle();
                  expect(
                    tester.takeException(),
                    isNull,
                    reason: '${item.key} $layout $locale $width $scale',
                  );
                  _checkTile(
                    tester,
                    finder,
                    width: width,
                    expectedLabel: item.label,
                  );
                }
              }
            }
          } finally {
            semantics.dispose();
          }
        },
        timeout: const Timeout(Duration(minutes: 4)),
      );
    }
  }

  for (final locale in _locales) {
    testWidgets(
      'R07 Academy quick-access button opens Academy at 360dp and 125% (${locale.languageCode})',
      (tester) async {
        tester.platformDispatcher.textScaleFactorTestValue = 1.25;
        addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
        await pumpMadarApp(
          tester,
          size: const Size(360, 780),
          deviceLocales: [locale],
          store: InMemoryKeyValueStore({firstRunDoneKey: true}),
          additionalOverrides: [
            m3RuntimeOverrideProvider.overrideWithValue(_runtime()),
            m3ClientContextProvider.overrideWithValue(
              const M3ClientContext(
                platform: 'android',
                channel: 'dev',
                build: 306,
              ),
            ),
          ],
        );
        final academy = find.byKey(const ValueKey('m3-shortcut-academy'));
        expect(academy, findsOneWidget);
        await tester.ensureVisible(academy);
        await tester.pumpAndSettle();
        _checkTile(
          tester,
          academy,
          width: 360,
          expectedLabel: locale.languageCode == 'ar' ? 'الأكاديمية' : 'Academy',
        );
        await tester.tap(academy);
        await tester.pumpAndSettle();
        expect(find.byType(AcademyScreen), findsOneWidget);
      },
    );
  }
}
