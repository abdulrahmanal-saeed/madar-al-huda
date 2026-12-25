import 'dart:async';
import 'dart:io';

import 'package:flutter/services.dart' show rootBundle;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/downloads/data/download_usage.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart'
    as hadith
    show LocalizedText;
import 'package:madar_al_huda/features/hadith/presentation/hadith_auto_download.dart';
import 'package:madar_al_huda/features/learning/data/learning_catalog.dart';
import 'package:madar_al_huda/features/learning/data/learning_files.dart';
import 'package:madar_al_huda/features/learning/data/prophet_stories.dart';
import 'package:madar_al_huda/features/quran/data/chapter_reciters.dart';
import 'package:madar_al_huda/features/quran/data/offline_recitations.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import '../hadith/fakes.dart';

HadithManifestEntry _package(String id, {String version = '1.0.0'}) =>
    HadithManifestEntry(
      id: id,
      version: version,
      bytes: 100,
      sha256: '',
      url: Uri.https('example.com', '/$id'),
      title: hadith.LocalizedText(en: id),
    );

class _InterruptedPackages extends FakePackages {
  _InterruptedPackages() : super(listed: [_package('first'), _package('next')]);

  final attempts = <String>[];
  bool firstRequestAborted = false;

  @override
  Future<void> install(
    HadithManifestEntry entry,
    HadithManifest manifest, {
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  }) async {
    attempts.add(entry.id);
    if (attempts.length == 1) {
      await abortTrigger!;
      firstRequestAborted = true;
      throw http.RequestAbortedException();
    }
    await super.install(entry, manifest, onProgress: onProgress);
  }
}

/// Lets real file I/O finish between frames; widget tests run on fake time.
Future<void> _settleIo(WidgetTester tester) async {
  for (var i = 0; i < 40; i++) {
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 25)),
    );
    await tester.pump();
  }
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('startup installs missing or updated books only on Wi-Fi', (
    tester,
  ) async {
    final networks = StreamController<bool>.broadcast();
    addTearDown(networks.close);
    final first = _package('first');
    final older = _package('older', version: '1.1.0');
    final excluded = _package('excluded');
    final packages = FakePackages(
      installed: {'older': '1.0.0', 'current': '1.0.0'},
      listed: [first, older, excluded, _package('current')],
    );
    final store = InMemoryKeyValueStore({
      HadithDownloads.excludedKey: 'excluded',
    });
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.home,
      store: store,
      additionalOverrides: [
        hadithPackagesProvider.overrideWith((_) => packages),
        hadithAutoDownloadProvider.overrideWithValue(true),
        hadithWifiProvider.overrideWithValue(() => networks.stream),
      ],
    );
    networks.add(false);
    await tester.pumpAndSettle();
    expect(packages.installs, isEmpty);

    networks.add(true);
    await tester.pumpAndSettle();
    expect(packages.installs, ['first', 'older']);
    expect(packages.versions['older'], '1.1.0');

    final downloads = ProviderScope.containerOf(
      tester.element(find.byType(HadithAutoDownload)),
    ).read(hadithDownloadsProvider.notifier);
    await downloads.remove(first.id);
    networks.add(false);
    await tester.pumpAndSettle();
    networks.add(true);
    await tester.pumpAndSettle();
    expect(packages.installs, ['first', 'older']);
    expect(packages.versions, isNot(contains(first.id)));

    await downloads.install(first, HadithManifest(packages.listed));
    expect(packages.versions[first.id], first.version);
    expect(store.getString(HadithDownloads.excludedKey), excluded.id);
  });

  testWidgets('losing Wi-Fi stops the current request and pauses the queue', (
    tester,
  ) async {
    final networks = StreamController<bool>.broadcast();
    addTearDown(networks.close);
    final packages = _InterruptedPackages();
    await pumpMadarApp(
      tester,
      additionalOverrides: [
        hadithPackagesProvider.overrideWith((_) => packages),
        hadithAutoDownloadProvider.overrideWithValue(true),
        hadithWifiProvider.overrideWithValue(() => networks.stream),
      ],
    );
    networks.add(true);
    await tester.pumpAndSettle();
    expect(packages.attempts, ['first']);

    networks.add(false);
    await tester.pumpAndSettle();
    expect(packages.firstRequestAborted, isTrue);
    expect(packages.installs, isEmpty);
    expect(packages.attempts, ['first']);

    networks.add(true);
    await tester.pumpAndSettle();
    expect(packages.attempts, ['first', 'first', 'next']);
    expect(packages.installs, ['first', 'next']);
  });

  test('sizes read as people say them', () {
    String fmt(int bytes, String language) =>
        formatBytes(bytes, language, (value) => '$value');
    expect(fmt(512, 'en'), '512 B');
    expect(fmt(340 * 1024 * 1024, 'en'), '340 MB');
    expect(fmt((1.25 * 1024 * 1024 * 1024).round(), 'en'), '1.3 GB');
    expect(fmt(5 * 1024 * 1024, 'ar'), '5 ميجابايت');
  });

  testWidgets('shows what is saved and removes a reciter after confirming', (
    tester,
  ) async {
    final root = (await tester.runAsync(
      () => Directory.systemTemp.createTemp('madar-downloads'),
    ))!;
    addTearDown(() => root.delete(recursive: true));
    final reader = publishedChapterReciters.firstWhere(
      (reader) => reader.hasOfflineAudio,
    );
    final audio = File('${root.path}/recitation-audio-v1/${reader.key}_1.mp3');
    await tester.runAsync(() async {
      await audio.parent.create(recursive: true);
      await audio.writeAsBytes([73, 68, 51, 0, 0, 0, 0, 0]);
    });
    final stories = (await tester.runAsync(
      () async => parseLearningSeries(
        await rootBundle.loadString('assets/learning/prophet_stories.json'),
      ),
    ))!;
    final client = http.Client();
    addTearDown(client.close);

    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.downloads,
      additionalOverrides: [
        downloadRootProvider.overrideWithValue(() async => root),
        offlineAudioStoreProvider.overrideWithValue(
          OfflineAudioStore(
            () async => Directory('${root.path}/recitation-audio-v1'),
            client,
          ),
        ),
        learningFilesProvider.overrideWithValue(
          LearningFiles(() async => root, client),
        ),
        prophetStoriesProvider.overrideWith((_) => stories),
      ],
    );
    await _settleIo(tester);

    final l10n = lookupAppLocalizations(const Locale('en'));
    expect(find.text(l10n.downloadsTitle), findsOneWidget);
    expect(find.byKey(const ValueKey('downloads-used')), findsNothing);
    // Each kind of download is a section, closed until it is tapped.
    Future<void> toggle(String name) async {
      final section = find.byKey(Key('downloads-section-$name'));
      final header = find
          .descendant(of: section, matching: find.byType(ListTile))
          .first;
      await tester.ensureVisible(header);
      await tester.pumpAndSettle();
      await tester.tap(header);
      await _settleIo(tester);
    }

    final row = find.byKey(ValueKey('downloads-reciter-${reader.key}'));
    expect(row, findsNothing);
    await toggle('recitations');
    expect(
      find.descendant(
        of: row,
        matching: find.textContaining(RegExp(r'^1 of \d+ surahs saved$')),
      ),
      findsOneWidget,
    );
    // The library section only shows real downloadable content.
    expect(find.text(l10n.downloadsOnlineOnlyBody), findsNothing);
    await toggle('library');
    expect(find.text(l10n.downloadsOnlineOnly), findsNothing);
    expect(find.text(l10n.downloadsOnlineOnlyBody), findsNothing);
    expect(find.byKey(const Key('hadith-book-downloads')), findsOneWidget);
    await toggle('library');

    final remove = find.descendant(
      of: row,
      matching: find.byIcon(Icons.delete_outline),
    );
    await tester.ensureVisible(remove);
    await tester.pumpAndSettle();
    await tester.tap(remove);
    await tester.pumpAndSettle();
    expect(
      find.text(l10n.downloadsRemoveConfirm(reader.name('en'))),
      findsOneWidget,
    );
    await tester.tap(find.text(l10n.downloadsConfirmRemove));
    await _settleIo(tester);

    expect(await tester.runAsync(audio.exists), isFalse);
  });
}
