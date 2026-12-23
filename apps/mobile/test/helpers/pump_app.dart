import 'dart:convert';

import 'package:flutter/services.dart' show rootBundle;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:just_audio/just_audio.dart';
import 'package:madar_al_huda/app/app.dart';
import 'package:madar_al_huda/app/app_router.dart';
import 'package:madar_al_huda/app/deep_links.dart';
import 'package:madar_al_huda/core/audio/audio_playback.dart';
import 'package:madar_al_huda/core/connectivity/offline_banner.dart';
import 'package:madar_al_huda/core/content/managed_library.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_made_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_made.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_catalog.dart';
import 'package:madar_al_huda/features/adhkar/data/quran_dua_index.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/fiqh/data/fiqh_catalog.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/online/hadith_online_source.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/worship/application/cairo_radio_stream.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:madar_al_huda/features/worship_log/application/worship_log_controller.dart';
import 'package:madar_al_huda/features/worship_log/data/worship_log_store.dart';
import 'package:material_ui/material_ui.dart';

import 'places.dart';

/// HadeethEnc without network or disk: tests that show hadiths override
/// the hadith providers themselves.
class OfflineHadeethEnc extends HadeethEnc {
  OfflineHadeethEnc()
    : super(http.Client(), () async => throw UnsupportedError('no disk'));

  @override
  Future<Object?> get(
    String path,
    Map<String, String> fields, {
    Duration fresh = Duration.zero,
  }) async => throw StateError('HadeethEnc unavailable in tests');

  @override
  Future<Object?> fetch(String path, Map<String, String> fields) async =>
      throw StateError('HadeethEnc unavailable in tests');
}

/// What the owner made in the dashboard, already loaded.
class LoadedAcademyMade extends AcademyMade {
  LoadedAcademyMade(this.outline);
  final AcademyMadeOutline outline;

  @override
  Future<AcademyMadeOutline> build() async {
    await Future<void>.value();
    ref.read(academyCoreProvider.notifier).use(outline.core);
    return outline;
  }
}

/// Phone-sized logical viewport (Pixel-class device).
const Size phoneSize = Size(412, 915);

/// Tablet-sized logical viewport (triggers the navigation rail).
const Size tabletSize = Size(1024, 768);

/// Pumps the full app with an in-memory preferences store.
///
/// [deviceLocales] simulates the device language list; [store] lets a test
/// pre-seed or inspect persisted preferences.
MushafEdition? _testMushaf;
AdhkarCatalog? _testAdhkar;

Future<InMemoryKeyValueStore> pumpMadarApp(
  WidgetTester tester, {
  InMemoryKeyValueStore? store,
  List<Locale> deviceLocales = const [Locale('en', 'US')],
  bool offline = false,
  Size size = phoneSize,
  bool showStartupSplash = false,
  String? initialLocation,
  QuranApi? quranApi,
  AudioPlayer? audioPlayer,
  AdhkarCatalog? adhkarCatalog,
  FiqhCatalog? fiqhCatalog,
  ArticleCatalog? articleCatalog,
  Uri? cairoRadioStream,
  HadithOnlineSource? hadithOnline,
  Map<String, Object?>? managedLibrary,
  AcademyCatalog academyCatalog = AcademyCatalog.empty,
  AcademyUserStore? academyStore,
  AcademyMadeOutline? academyMade,
  WorshipLogStore? worshipLog,
  Stream<Uri> appLinks = const Stream.empty(),
  Future<Uri?>? initialAppLink,
  List<Override> additionalOverrides = const [],
}) async {
  final kv = store ?? InMemoryKeyValueStore();
  _testMushaf ??= await tester.runAsync(() => MushafEdition.load(rootBundle));
  _testAdhkar ??= await tester.runAsync(() async {
    final source = await rootBundle.loadString('assets/adhkar/catalog.json');
    return AdhkarCatalog.fromJson(jsonDecode(source) as Map<String, Object?>);
  });

  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = size;
  tester.platformDispatcher.localesTestValue = deviceLocales;
  addTearDown(tester.view.reset);
  addTearDown(tester.platformDispatcher.clearLocalesTestValue);

  await tester.pumpWidget(
    ProviderScope(
      // Fresh scope (and router) on every pump, even within one test.
      key: UniqueKey(),
      overrides: [
        keyValueStoreProvider.overrideWithValue(kv),
        mushafEditionProvider.overrideWith((_) => _testMushaf!),
        adhkarCatalogProvider.overrideWith(
          (_) => adhkarCatalog ?? _testAdhkar!,
        ),
        quranDuaIndexProvider.overrideWith((_) => quranDuaIndex),
        managedLibraryProvider.overrideWith((_) => managedLibrary),
        articleCatalogProvider.overrideWith((_) => articleCatalog),
        // Widget tests must not wait on the hosted fiqh feed or disk cache.
        fiqhCatalogProvider.overrideWith((_) => fiqhCatalog),
        worldCitiesProvider.overrideWith((_) => testCities()),
        offlineProvider.overrideWith((_) => Stream.value(offline)),
        hadeethEncProvider.overrideWithValue(OfflineHadeethEnc()),
        // No device database in widget tests; store tests open their own.
        hadithLocalProvider.overrideWith((_) => null),
        // Nor the network: online reading is tested with its own fake.
        hadithOnlineSourceProvider.overrideWithValue(hadithOnline),
        // Nothing published and no device database unless a test supplies them.
        academyCatalogProvider.overrideWith((_) => academyCatalog),
        academyUserStoreProvider.overrideWith((_) => academyStore),
        worshipLogStoreProvider.overrideWith((_) => worshipLog),
        academyMadeProvider.overrideWith(
          () => LoadedAcademyMade(academyMade ?? AcademyMadeOutline.empty),
        ),
        // No platform link plugin in widget tests.
        appLinkStreamProvider.overrideWithValue(appLinks),
        initialAppLinkProvider.overrideWithValue(() async => initialAppLink),
        if (quranApi != null) quranApiProvider.overrideWithValue(quranApi),
        if (audioPlayer != null)
          audioPlayerProvider.overrideWithValue(audioPlayer),
        if (cairoRadioStream != null)
          cairoRadioStreamProvider.overrideWithValue(cairoRadioStream),
        if (initialLocation != null)
          appRouterProvider.overrideWith((ref) {
            final router = buildAppRouter(initialLocation: initialLocation);
            ref.onDispose(router.dispose);
            return router;
          }),
        ...additionalOverrides,
      ],
      child: MadarApp(showStartupSplash: showStartupSplash),
    ),
  );
  await tester.pumpAndSettle();
  return kv;
}

/// The text direction in effect at the app's home content.
TextDirection appDirection(WidgetTester tester) =>
    Directionality.of(tester.element(find.byType(Scaffold).first));

/// The page's own vertical list. Between remembrance times the Today and
/// Adhkar pages also show the library carousel, a sideways scrollable, so
/// `scrollUntilVisible` needs to be told which one to scroll.
Finder get pageScrollable => find
    .byWidgetPredicate(
      (widget) =>
          widget is Scrollable && widget.axisDirection == AxisDirection.down,
    )
    .first;
