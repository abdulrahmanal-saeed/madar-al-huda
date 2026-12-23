import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/core/content/library_promo.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/fiqh/data/fiqh_catalog.dart';
import 'package:madar_al_huda/features/learning/data/learning_catalog.dart';
import 'package:madar_al_huda/features/learning/data/prophet_stories.dart';
import 'package:madar_al_huda/features/learning/presentation/episode_series_screen.dart';
import 'package:madar_al_huda/features/library/domain/library_sections.dart';
import 'package:madar_al_huda/features/library/presentation/library_promo_carousel.dart';
import 'package:madar_al_huda/features/names/names_screen.dart';
import 'package:material_ui/material_ui.dart';

final _today = DateTime(2026, 11, 30);

const _names = [
  DivineName(
    id: 'allah',
    number: 1,
    name: 'الله',
    transliteration: 'Allah',
    meaningAr: 'الإله الحق',
    meaningEn: 'The God',
  ),
  DivineName(
    id: 'rahman',
    number: 2,
    name: 'الرحمن',
    transliteration: 'Ar-Rahman',
    meaningAr: 'واسع الرحمة',
    meaningEn: 'The Most Merciful',
  ),
];

List<Override> _overrides({
  required Map<String, Object?> promo,
  List<Map<String, Object?>>? sections,
  List<LibraryEntry>? entries,
  List<LearningSeries> stories = const [],
  Map<String, Object?> features = const {},
}) => [
  appSettingsProvider.overrideWithValue(
    AppSettings.fromFeed({
      'app': {'features': features, 'promo': promo},
    }, _today),
  ),
  librarySectionsProvider.overrideWithValue(
    entries ??
        librarySectionsFrom(
          sections == null
              ? null
              : {
                  'version': 1,
                  'appearance': {'sections': sections},
                },
        ),
  ),
  divineNamesProvider.overrideWithValue(const AsyncValue.data(_names)),
  prophetStoriesProvider.overrideWith((ref) async => stories),
  fiqhCatalogProvider.overrideWith((ref) async => null),
  articleCatalogProvider.overrideWith((ref) async => null),
];

ProviderContainer _container({
  required Map<String, Object?> promo,
  List<Map<String, Object?>>? sections,
  List<LibraryEntry>? entries,
  Map<String, Object?> features = const {},
}) {
  final container = ProviderContainer(
    overrides: _overrides(
      promo: promo,
      sections: sections,
      entries: entries,
      features: features,
    ),
  );
  addTearDown(container.dispose);
  return container;
}

LearningSeries _season(String section, String id, String ar, int episodes) =>
    LearningSeries('$section-$id', ar, ar, [
      for (var n = 1; n <= episodes; n++)
        LessonEpisode(n, const {
          LessonFormat.audio: LessonMedia(
            'Library-00000000000000000000000000000000.mp3',
            2048,
            LessonFormat.audio,
          ),
        }),
    ]);

final _seerah = LinksEntry(
  'seerah',
  title: (ar: 'السيرة النبوية', en: 'Seerah'),
  subtitle: null,
  links: const [],
  seasons: [
    _season('seerah', 'season-aaaaaaaaaaaaaaaa', 'مكة', 3),
    _season('seerah', 'season-bbbbbbbbbbbbbbbb', 'المدينة', 2),
  ],
);
final _companions = LinksEntry(
  'companions',
  title: (ar: 'الصحابة', en: 'Companions'),
  subtitle: null,
  links: const [],
  seasons: [
    _season('companions', 'season-cccccccccccccccc', 'أبو بكر الصديق', 4),
    _season('companions', 'season-dddddddddddddddd', 'عمر بن الخطاب', 5),
  ],
);

List<String> _keys(ProviderContainer container) => [
  for (final card in container.read(libraryPromoCardsProvider)) card.key,
];

PromoCard _card(String key, List<String> opened) => (
  key: key,
  build: (context) => ColoredBox(
    color: Colors.teal,
    child: Center(child: Text('card $key')),
  ),
  open: (context, _) => opened.add(key),
);

Future<void> _pumpCarousel(
  WidgetTester tester,
  List<PromoCard> cards, {
  int seconds = 3,
  bool still = false,
}) async {
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        libraryPromoCardsProvider.overrideWithValue(cards),
        appSettingsProvider.overrideWithValue(
          AppSettings(promo: LibraryPromo(seconds: seconds)),
        ),
      ],
      child: MaterialApp(
        home: MediaQuery(
          data: MediaQueryData(disableAnimations: still),
          child: const Scaffold(body: LibraryPromoCarousel()),
        ),
      ),
    ),
  );
}

void main() {
  group('LibraryPromo.fromJson', () {
    test('without settings every kind shows every three seconds', () {
      final promo = LibraryPromo.fromJson(null, _today);
      expect(promo.enabled, isTrue);
      expect(promo.seconds, 3);
      expect(promo.slots.map((s) => s.kind), PromoKind.values);
      expect(promo.custom, isEmpty);
    });

    test('reads the dashboard order, pins and custom cards', () {
      final promo = LibraryPromo.fromJson({
        'enabled': true,
        'seconds': 5,
        'slots': [
          {'kind': 'story', 'pin': 'nuh'},
          {'kind': 'name'},
          {'kind': 'story'},
          {'kind': 'rocket'},
          {'kind': 'fiqh', 'pin': '<bad pin>'},
        ],
        'custom': [
          {
            'ar': 'حملة',
            'subtitle_ar': 'وصف',
            'tone': 2,
            'icon': 'book',
            'route': 'quran',
          },
          {'ar': 'انتهت', 'route': 'quran', 'until': '2026-11-29'},
          {'ar': 'بلا وجهة'},
          {'ar': 'رابط غير آمن', 'link': 'http://example.org'},
          {'ar': 'قسم', 'section': 'seerah', 'until': '2026-11-30'},
          {'ar': 'رابط', 'link': 'https://example.org/x'},
        ],
      }, _today);
      expect(promo.seconds, 5);
      expect(promo.slots, [
        (kind: PromoKind.story, pin: 'nuh', section: null),
        (kind: PromoKind.name, pin: null, section: null),
        (kind: PromoKind.fiqh, pin: null, section: null),
      ]);
      expect(promo.custom.map((c) => c.ar), ['حملة', 'قسم', 'رابط']);
      expect(promo.custom.first.en, 'حملة');
      expect(promo.custom.first.subtitleEn, 'وصف');
      expect(promo.custom.first.tone, 2);
      expect(promo.custom[1].section, 'seerah');
      expect(promo.custom[2].link, Uri.parse('https://example.org/x'));
    });

    test('odd values fall back to safe defaults', () {
      final promo = LibraryPromo.fromJson({
        'enabled': false,
        'seconds': 60,
        'slots': [],
      }, _today);
      expect(promo.enabled, isFalse);
      expect(promo.seconds, 3);
      expect(promo.slots, isEmpty);
    });
  });

  group('cards', () {
    test('follow the dashboard order, with custom cards last', () {
      final container = _container(
        promo: {
          'slots': [
            {'kind': 'radio'},
            {'kind': 'name', 'pin': '2'},
          ],
          'custom': [
            {'ar': 'حملة', 'route': 'quran'},
          ],
        },
      );
      expect(_keys(container), ['radio', 'name', 'custom-0']);
    });

    test('leave out sections hidden in the library or switched off', () {
      final container = _container(
        promo: const {},
        sections: [
          {'id': 'names', 'kind': 'builtin', 'visible': false},
        ],
        features: {'radio': false},
      );
      expect(_keys(container), isNot(contains('name')));
      expect(_keys(container), isNot(contains('radio')));
    });

    test('kinds without content are skipped', () {
      final container = _container(promo: const {});
      // No stories, fiqh or articles are loaded in this test.
      expect(_keys(container), ['name', 'radio']);
    });

    test('one card per series, each showing one of its seasons', () {
      final container = _container(
        promo: {
          'slots': [
            {
              'kind': 'series',
              'section': 'companions',
              'pin': 'season-dddddddddddddddd',
            },
            {'kind': 'series', 'section': 'seerah'},
            {'kind': 'series', 'section': 'companions'},
          ],
        },
        entries: [_seerah, _companions],
      );
      expect(_keys(container), ['series-companions', 'series-seerah']);
    });

    test('a series slot without a section shows every series', () {
      final container = _container(
        promo: {
          'slots': [
            {'kind': 'series', 'section': 'seerah'},
            {'kind': 'series'},
          ],
        },
        entries: [_seerah, _companions],
      );
      expect(_keys(container), ['series-seerah', 'series-companions']);
    });

    test('switched off on the dashboard, nothing shows', () {
      final container = _container(promo: {'enabled': false});
      expect(_keys(container), isEmpty);
    });
  });

  group('carousel', () {
    testWidgets('turns to the next card every few seconds and wraps', (
      tester,
    ) async {
      final opened = <String>[];
      await _pumpCarousel(tester, [
        _card('a', opened),
        _card('b', opened),
        _card('c', opened),
      ]);
      expect(find.text('card a'), findsOneWidget);
      await tester.pump(const Duration(seconds: 3));
      await tester.pumpAndSettle();
      expect(find.text('card b'), findsOneWidget);
      expect(find.text('card a'), findsNothing);
      await tester.pump(const Duration(seconds: 3));
      await tester.pumpAndSettle();
      expect(find.text('card c'), findsOneWidget);
      await tester.pump(const Duration(seconds: 3));
      await tester.pumpAndSettle();
      expect(find.text('card a'), findsOneWidget);
    });

    testWidgets('a withdrawn card leaves a whole carousel', (tester) async {
      final opened = <String>[];
      List<PromoCard> cards(String keys) => [
        for (final key in keys.split('')) _card(key, opened),
      ];
      // The lit dot is the wide one: it must stand for the card on screen.
      (int, int) dots() {
        final widths = [
          for (final box in tester.widgetList<AnimatedContainer>(
            find.byType(AnimatedContainer),
          ))
            box.constraints!.maxWidth,
        ];
        return (widths.indexWhere((w) => w > 6), widths.length);
      }

      await _pumpCarousel(tester, cards('abc'), still: true);
      await tester.drag(find.byType(PageView), const Offset(-800, 0));
      await tester.pumpAndSettle();
      expect(find.text('card b'), findsOneWidget);
      // From the middle, while it is the one shown.
      await _pumpCarousel(tester, cards('ac'), still: true);
      await tester.pumpAndSettle();
      expect(find.text('card c'), findsOneWidget);
      expect(dots(), (1, 2));
      // Then the last one, also while shown.
      await _pumpCarousel(tester, cards('a'), still: true);
      await tester.pumpAndSettle();
      expect(find.text('card a'), findsOneWidget);
      expect(dots().$2, 0, reason: 'one card needs no dots');
      await tester.tap(find.text('card a'));
      expect(opened, ['a']);
      // The last of three, with two left: a card and its dot still agree.
      await _pumpCarousel(tester, cards('abc'), still: true);
      await tester.pumpAndSettle();
      for (var i = 0; i < 2; i++) {
        await tester.drag(find.byType(PageView), const Offset(-800, 0));
        await tester.pumpAndSettle();
      }
      expect(find.text('card c'), findsOneWidget);
      await _pumpCarousel(tester, cards('ab'), still: true);
      await tester.pumpAndSettle();
      final shown = find.text('card a').evaluate().isEmpty ? 1 : 0;
      expect(dots(), (shown, 2));
      await _pumpCarousel(tester, const []);
      await tester.pumpAndSettle();
      expect(find.byType(PageView), findsNothing);
      expect(tester.takeException(), isNull);
    });

    testWidgets('keeps still with reduced motion', (tester) async {
      await _pumpCarousel(tester, [
        _card('a', []),
        _card('b', []),
      ], still: true);
      await tester.pump(const Duration(seconds: 10));
      await tester.pumpAndSettle();
      expect(find.text('card a'), findsOneWidget);
      expect(find.text('card b'), findsNothing);
    });

    for (final scale in [1.0, 1.5, 2.0]) {
      testWidgets('text × $scale keeps beside the action, inside the strip', (
        tester,
      ) async {
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = const Size(360, 800);
        tester.platformDispatcher.textScaleFactorTestValue = scale;
        addTearDown(tester.view.reset);
        addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
        await tester.pumpWidget(
          ProviderScope(
            overrides: _overrides(
              promo: {
                'slots': [
                  {'kind': 'story'},
                ],
              },
              stories: [
                _season('stories', 'adam', 'Adam, peace be upon him', 6),
              ],
            ),
            child: MaterialApp(
              theme: AppTheme.light(),
              locale: const Locale('en'),
              localizationsDelegates: AppLocalizations.localizationsDelegates,
              supportedLocales: AppLocalizations.supportedLocales,
              home: const Scaffold(body: LibraryPromoCarousel()),
            ),
          ),
        );
        await tester.pump();
        expect(tester.takeException(), isNull);
        final strip = tester.getRect(find.byKey(const Key('library-promo')));
        final title = tester.getRect(find.text('Adam, peace be upon him'));
        final action = tester.getRect(find.text('Listen or read'));
        expect(title.right, lessThanOrEqualTo(action.left));
        for (final part in [title, action]) {
          expect(part.top, greaterThanOrEqualTo(strip.top));
          expect(part.bottom, lessThanOrEqualTo(strip.bottom));
        }
        if (scale == 1.0) expect(strip.height, 88);
      });
    }

    testWidgets('a tap opens the card', (tester) async {
      final opened = <String>[];
      await _pumpCarousel(tester, [_card('a', opened), _card('b', opened)]);
      await tester.tap(find.byKey(const ValueKey('library-promo-a')));
      expect(opened, ['a']);
    });

    Future<void> pumpReal(
      WidgetTester tester,
      Map<String, Object?> promo, {
      List<LearningSeries> stories = const [],
      List<LibraryEntry>? entries,
    }) async {
      await tester.pumpWidget(
        ProviderScope(
          overrides: _overrides(
            promo: promo,
            stories: stories,
            entries: entries,
          ),
          child: const MaterialApp(
            locale: Locale('en'),
            localizationsDelegates: AppLocalizations.localizationsDelegates,
            supportedLocales: AppLocalizations.supportedLocales,
            home: Scaffold(body: LibraryPromoCarousel()),
          ),
        ),
      );
      await tester.pump();
    }

    testWidgets('a name card opens that name', (tester) async {
      await pumpReal(tester, {
        'slots': [
          {'kind': 'name', 'pin': '2'},
        ],
      });
      await tester.tap(find.byKey(const ValueKey('library-promo-name')));
      await tester.pumpAndSettle();
      final detail = tester.widget<NameDetailScreen>(
        find.byType(NameDetailScreen),
      );
      expect(detail.name.name, 'الرحمن');
    });

    testWidgets('a story card opens that prophet\'s episodes', (tester) async {
      await pumpReal(
        tester,
        {
          'slots': [
            {'kind': 'story', 'pin': 'nuh'},
          ],
        },
        stories: [
          _season('stories', 'adam', 'سيدنا آدم', 2),
          LearningSeries('nuh', 'سيدنا نوح', 'Nuh', [
            ..._season('x', 'y', 'z', 3).episodes,
          ]),
        ],
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('library-promo-story')));
      await tester.pumpAndSettle();
      final screen = tester.widget<EpisodeSeriesScreen>(
        find.byType(EpisodeSeriesScreen),
      );
      expect(screen.series.id, 'nuh');
    });

    testWidgets('shows nothing without cards', (tester) async {
      await _pumpCarousel(tester, const []);
      expect(find.byKey(const Key('library-promo')), findsNothing);
    });
  });
}
