import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_io.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/dev_lab/lab_network.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';

/// R07B end-to-end integration against the real temporary lab server script.
/// It reads the actual APK defines (`defines.json` MADAR_CONFIG_URL), starts
/// `serve_r07_pack.py` on that loopback port, uses the real M3ConfigController
/// and production fetchers, and exercises config root/admin paths, 200/304/
/// 404/503/LKG, lab artwork, blocked origins, the fresh RAM-BEF-01 snapshot
/// (cache/sync/offline/legacy transition) and ETag changes on snapshot edits.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final workspace = Platform.environment['MADAR_R07_WORKSPACE'];
  if (workspace == null || workspace.isEmpty) {
    test(
      'R07B lab integration requires MADAR_R07_WORKSPACE',
      () {},
      skip: 'Temporary R07B lab workspace is outside the repository.',
    );
    return;
  }

  test('R07B actual APK config URL, lab images, LKG and fresh journey snapshot work end to end', () async {
    final ws = workspace.replaceAll('\\', '/');
    String join(String a, String b) => a.endsWith('/') ? '$a$b' : '$a/$b';
    final defines = (jsonDecode(
      File(join(ws, 'defines.json')).readAsStringSync(),
    ) as Map).cast<String, Object?>();
    final configUrl = defines['MADAR_CONFIG_URL'] as String;
    expect(defines['MADAR_BUILD'], '306');
    expect(defines['MADAR_CHANNEL'], 'dev');
    // This is the exact URL compiled into APK 306.
    expect(configUrl, 'http://127.0.0.1:58941/');
    final configBase = Uri.parse(configUrl);
    final port = configBase.port;
    final base = 'http://127.0.0.1:$port';
    final scriptPath = join(ws, 'scripts/serve_r07_pack.py');
    expect(File(scriptPath).existsSync(), isTrue);
    final fixturesDir = Directory(join(ws, 'fixtures'));
    final freshSnapshot = File(
      join(fixturesDir.path, 'journey_session_probe_r07b.json'),
    );
    expect(
      freshSnapshot.existsSync(),
      isTrue,
      reason: 'fresh released RAM-BEF-01 snapshot must exist in temp fixtures',
    );
    final freshBytes = freshSnapshot.readAsBytesSync();
    final freshJson =
        jsonDecode(utf8.decode(freshBytes)) as Map<String, dynamic>;
    expect((freshJson['documents'] as List).length, 10);
    final legacyPath = File('test/fixtures/r07/journey_session_probe.json')
        .absolute
        .path;
    final legacyRaw = File(legacyPath).readAsStringSync();

    // Copy the signed pack so the test never mutates the device-test pack.
    final tempRoot = Directory.systemTemp.createTempSync('madar-r07b-it-');
    addTearDown(() {
      try {
        tempRoot.deleteSync(recursive: true);
      } on Object {
        // Best-effort temp cleanup.
      }
    });
    Directory copyDir(Directory src, Directory dst) {
      dst.createSync(recursive: true);
      for (final entity in src.listSync(recursive: true)) {
        final rel = entity.path.substring(src.path.length + 1);
        final target = '${dst.path}${Platform.pathSeparator}$rel';
        if (entity is Directory) {
          Directory(target).createSync(recursive: true);
        } else if (entity is File) {
          File(target).parent.createSync(recursive: true);
          entity.copySync(target);
        }
      }
      return dst;
    }

    final packDir = copyDir(
      Directory(join(ws, 'pack')),
      Directory(join(tempRoot.path, 'pack')),
    );
    for (final name in ['events.txt', 'fault.txt', 'stop', 'mode.txt']) {
      final f = File('${packDir.path}${Platform.pathSeparator}$name');
      if (f.existsSync()) f.deleteSync();
    }
    File('${packDir.path}${Platform.pathSeparator}mode.txt')
        .writeAsStringSync('feature_remote_art');
    String python = Platform.environment['MADAR_R07_PYTHON'] ?? 'python';
    if (!Platform.environment.containsKey('MADAR_R07_PYTHON') &&
        Platform.isWindows) {
      final found = Process.runSync('where', ['python']);
      if (found.exitCode == 0) {
        final first = (found.stdout as String)
            .split(RegExp(r'\r?\n'))
            .first
            .trim();
        if (first.isNotEmpty) python = first;
      }
    }

    Future<Process> startServer({
      required Directory pack,
      required Directory fixtures,
      required int serverPort,
    }) async {
      final process = await Process.start(python, [
        '-B',
        scriptPath,
        '--pack',
        pack.path,
        '--fixtures',
        fixtures.path,
        '--port',
        '$serverPort',
        '--seconds',
        '180',
      ], workingDirectory: ws);
      process.stdout.listen((_) {});
      process.stderr.listen((_) {});
      return process;
    }

    Future<void> stopServer(Process process) async {
      try {
        process.kill();
        await process.exitCode.timeout(const Duration(seconds: 5));
      } on Object {
        try {
          process.kill(ProcessSignal.sigkill);
        } on Object {
          // Already gone.
        }
      }
    }

    Future<http.Response> waitServerReady(
      http.Client client,
      String root,
    ) async {
      Object? last;
      for (var i = 0; i < 60; i++) {
        try {
          final response = await client.get(
            Uri.parse('$root/admin/?feed=journeys'),
            headers: {'Accept': 'application/json'},
          );
          if (response.statusCode == 200) return response;
          last = 'HTTP ${response.statusCode}';
        } on Object catch (error) {
          last = error;
        }
        await Future<void>.delayed(const Duration(milliseconds: 100));
      }
      throw StateError('Lab server did not start: $last');
    }

    final previousOverrides = HttpOverrides.current;
    addTearDown(() => HttpOverrides.global = previousOverrides);
    HttpOverrides.global = LabHttpOverrides(localPort: port);
    final direct = http.Client();
    addTearDown(direct.close);

    Process? serverProcess;
    addTearDown(() async {
      if (serverProcess != null) await stopServer(serverProcess);
    });

    // -------------------------------------------------------------------
    // 1) Real controller against the actual APK root URL.
    // -------------------------------------------------------------------
    final meta = (jsonDecode(
      File('${packDir.path}${Platform.pathSeparator}cases.json')
          .readAsStringSync(),
    ) as Map).cast<String, Object?>();
    // Guard the signed generation order used by the device test plan:
    // accepted cases must be strictly ascending so anti-replay never rejects
    // a valid later step, and the fixed boundary fixtures stay at the end.
    final cases = (meta['cases'] as List)
        .map((item) => (item as Map).cast<String, Object?>())
        .toList();
    final acceptedGens = [
      for (final item in cases)
        if (item['outcome'] == 'accept') item['generation'] as int,
    ];
    expect(acceptedGens, [4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 27, 28, 29]);
    expect(
      cases.firstWhere(
        (item) => item['id'] == 'reject_equal_generation',
      )['generation'],
      27,
    );
    expect(
      cases.firstWhere((item) => item['id'] == 'replay_older')['generation'],
      4,
    );
    expect(
      cases
          .where((item) => item['role'] == 'reject')
          .map((item) => item['generation'] as int)
          .toList(),
      containsAll([15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 27]),
    );
    expect(cases.last['id'], 'boundary_expiry_edge');
    expect(cases.last['generation'], 32);
    final keys = M3KeyRegistry.fromJson(jsonEncode([meta['publicKeyJwk']]));
    final now = DateTime.fromMillisecondsSinceEpoch(
      (meta['evaluatedAtEpoch'] as int) * 1000,
      isUtc: true,
    );
    final cacheRoot = Directory('${tempRoot.path}/config-cache')..createSync();
    final cache = FileM3ConfigCache(() async => cacheRoot);
    final configStore = InMemoryKeyValueStore();
    serverProcess = await startServer(
      pack: packDir,
      fixtures: fixturesDir,
      serverPort: port,
    );
    await waitServerReady(direct, base);

    final configContainer = ProviderContainer(
      overrides: [
        keyValueStoreProvider.overrideWithValue(configStore),
        m3ConfigCacheProvider.overrideWithValue(cache),
        m3PinnedKeysProvider.overrideWithValue(keys),
        m3ClientContextProvider.overrideWithValue(
          const M3ClientContext(
            platform: 'android',
            channel: 'dev',
            build: 306,
            schemaVersion: 1,
            renderer: 'flutter',
          ),
        ),
        m3ConfigEndpointProvider.overrideWithValue(configBase),
        m3RefreshPolicyProvider.overrideWithValue(
          const M3RefreshPolicy(
            autoRefresh: false,
            refreshInterval: Duration(hours: 6),
            baseRetryDelay: Duration(seconds: 1),
            maxRetryDelay: Duration(minutes: 30),
          ),
        ),
      ],
    );
    addTearDown(configContainer.dispose);
    Future<void> waitForState(
      bool Function(M3ConfigState state) ready,
      String label,
    ) async {
      for (var i = 0; i < 250; i++) {
        if (ready(configContainer.read(m3ConfigControllerProvider))) return;
        await Future<void>.delayed(const Duration(milliseconds: 20));
      }
      throw StateError('Timed out waiting for $label');
    }

    final controller = configContainer.read(
      m3ConfigControllerProvider.notifier,
    );
    await controller.refresh(now: now);
    await waitForState(
      (state) =>
          state.generation == 7 &&
          state.artwork['logoLight'] != null &&
          state.artwork['logoDark'] != null,
      'feature_remote_art with artwork',
    );
    var state = configContainer.read(m3ConfigControllerProvider);
    expect(state.source, M3ConfigSource.remote);
    expect(state.generation, 7);
    expect(state.rejectedReason, isNull);
    final expectedLight = File(
      '${packDir.path}${Platform.pathSeparator}assets${Platform.pathSeparator}r07-logo-light.png',
    ).readAsBytesSync();
    final expectedDark = File(
      '${packDir.path}${Platform.pathSeparator}assets${Platform.pathSeparator}r07-logo-dark.png',
    ).readAsBytesSync();
    expect(state.artwork['logoLight'], expectedLight);
    expect(state.artwork['logoDark'], expectedDark);
    final activeEnvelope = await cache.readActiveEnvelope();
    expect(activeEnvelope, isNotNull);
    // Root path really handled the controller request.
    final eventsAfterConfig = File(
      '${packDir.path}${Platform.pathSeparator}events.txt',
    ).readAsStringSync();
    expect(
      eventsAfterConfig,
      contains('config path=/ feature_remote_art gen=7'),
    );

    // Direct requests: both valid config paths, strict query validation and
    // rejection of unapproved paths.
    final configQuery = {
      'feed': 'm3-config',
      'channel': 'dev',
      'platform': 'android',
      'renderer': 'flutter',
      'build': '306',
      'schema': '1',
    };
    final rootConfig = Uri.parse('$base/')
        .replace(queryParameters: configQuery);
    final adminConfig = Uri.parse('$base/admin/')
        .replace(queryParameters: configQuery);
    final root200 = await direct.get(rootConfig);
    final admin200 = await direct.get(adminConfig);
    expect(root200.statusCode, 200);
    expect(admin200.statusCode, 200);
    expect(admin200.body, root200.body);
    final configEtag = root200.headers['etag']!;
    expect(admin200.headers['etag'], configEtag);
    expect(root200.headers['content-type'], startsWith('application/json'));
    final root304 = await direct.get(
      rootConfig,
      headers: {'If-None-Match': configEtag},
    );
    final admin304 = await direct.get(
      adminConfig,
      headers: {'If-None-Match': configEtag},
    );
    expect(root304.statusCode, 304);
    expect(admin304.statusCode, 304);
    expect(root304.body, isEmpty);

    Future<int> status(Uri uri) async => (await direct.get(uri)).statusCode;
    expect(
      await status(
        rootConfig.replace(queryParameters: {...configQuery, 'build': '305'}),
      ),
      404,
    );
    expect(
      await status(
        adminConfig.replace(
          queryParameters: {...configQuery, 'channel': 'play'},
        ),
      ),
      404,
    );
    expect(
      await status(
        rootConfig.replace(queryParameters: {...configQuery, 'extra': '1'}),
      ),
      404,
    );
    expect(
      await status(
        adminConfig.replace(queryParameters: {...configQuery, 'extra': '1'}),
      ),
      404,
    );
    expect(
      await status(
        rootConfig.replace(queryParameters: {...configQuery}..remove('schema')),
      ),
      404,
    );
    expect(
      await status(
        Uri.parse(
          '$base/?feed=m3-config&channel=dev&platform=android&renderer=flutter&build=306&schema=',
        ),
      ),
      404,
    );
    expect(
      await status(
        Uri.parse(
          '$base/?feed=m3-config&feed=m3-config&channel=dev&platform=android&renderer=flutter&build=306&schema=1',
        ),
      ),
      404,
    );
    expect(await status(Uri.parse('$base/?feed=journeys')), 404);
    expect(await status(Uri.parse('$base/admin')), 404);
    expect(await status(Uri.parse('$base/other')), 404);
    expect(await status(Uri.parse('$base/admin/?feed=journeys&extra=1')), 404);
    expect(
      await status(
        Uri.parse(
          '$base/admin/?feed=journey-session&journey=ramadan-v2&session=WRONG',
        ),
      ),
      404,
    );
    expect(
      (await direct.get(Uri.parse('$base/__blocked_external__'))).statusCode,
      403,
    );

    // Lab images from the same real server (direct and via production reader).
    final imageResponse = await direct.get(
      Uri.parse('$base/madar-web/r07-logo-light.png'),
    );
    expect(imageResponse.statusCode, 200);
    expect(imageResponse.headers['content-type'], 'image/png');
    expect(imageResponse.bodyBytes, expectedLight);
    final labHttp = http.Client();
    addTearDown(labHttp.close);
    final validArt = await m3ReadArtwork(
      labHttp,
      Uri.parse(
        'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-dark.png',
      ),
    );
    expect(validArt, expectedDark);
    final blockedArt = await m3ReadArtwork(
      labHttp,
      Uri.parse('https://example.com/madar-web/r07-logo-dark.png'),
    );
    expect(blockedArt, isNull);
    final eventsAfterImages = File(
      '${packDir.path}${Platform.pathSeparator}events.txt',
    ).readAsStringSync();
    expect(eventsAfterImages, contains('blocked-external'));
    // Fault injection: wrong MIME is refused by the production reader.
    File('${packDir.path}${Platform.pathSeparator}fault.txt')
        .writeAsStringSync('wrong_mime_art');
    expect(
      await m3ReadArtwork(
        labHttp,
        Uri.parse(
          'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-light.png',
        ),
      ),
      isNull,
    );
    File('${packDir.path}${Platform.pathSeparator}fault.txt').deleteSync();

    // Controller 304 revalidation keeps generation 7.
    await controller.refresh(now: now.add(const Duration(seconds: 5)));
    state = configContainer.read(m3ConfigControllerProvider);
    expect(state.generation, 7);
    expect(state.artwork['logoLight'], expectedLight);
    expect(state.lastVerifiedAt, now.add(const Duration(seconds: 5)));

    // Service 404 and 503 keep LKG (generation 7, envelope and artwork).
    for (final fault in ['404', '503']) {
      File('${packDir.path}${Platform.pathSeparator}fault.txt')
          .writeAsStringSync(fault);
      await controller.refresh(now: now.add(const Duration(seconds: 6)));
      state = configContainer.read(m3ConfigControllerProvider);
      expect(state.generation, 7, reason: 'fault $fault');
      expect(state.artwork['logoLight'], expectedLight, reason: 'fault $fault');
      expect(
        await cache.readActiveEnvelope(),
        activeEnvelope,
        reason: 'fault $fault',
      );
    }
    File('${packDir.path}${Platform.pathSeparator}fault.txt').deleteSync();

    // A higher-generation rejected fixture also keeps LKG intact.
    File('${packDir.path}${Platform.pathSeparator}mode.txt')
        .writeAsStringSync('reject_expired');
    await controller.refresh(now: now.add(const Duration(seconds: 7)));
    state = configContainer.read(m3ConfigControllerProvider);
    expect(state.generation, 7);
    expect(state.rejectedReason, 'invalid_config:FormatException');
    expect(state.artwork['logoLight'], expectedLight);
    expect(await cache.readActiveEnvelope(), activeEnvelope);
    File('${packDir.path}${Platform.pathSeparator}mode.txt')
        .writeAsStringSync('feature_remote_art');

    // -------------------------------------------------------------------
    // 2) Fresh RAM-BEF-01 snapshot through HostedFeed: cache, sync, offline,
    //    legacy->fresh transition and progress preservation.
    // -------------------------------------------------------------------
    final journeyCacheDir = Directory('${tempRoot.path}/journey-cache')
      ..createSync();
    const sessionFileName = 'madar-journey-ramadan-v2-RAM-BEF-01.json';
    final sessionUrl = journeySessionUrl('ramadan-v2', 'RAM-BEF-01').toString();
    File('${journeyCacheDir.path}/$sessionFileName').writeAsStringSync(
      jsonEncode({
        'url': sessionUrl,
        'etag': '"legacy-r07"',
        'body': legacyRaw,
      }),
    );
    final progressStore = InMemoryKeyValueStore({
      journeysStorageKey: jsonEncode({
        'version': 1,
        'journeys': {
          'ramadan-v2': {
            'journeyId': 'ramadan-v2',
            'planId': 'ramadan',
            'sessions': {
              'RAM-BEF-01': {'completed': true},
            },
          },
        },
      }),
    });
    JourneyEnrollment? progress() =>
        JourneysStore(progressStore).read('ramadan-v2');
    expect(progress()!.completedSessions, contains('RAM-BEF-01'));

    Future<JourneySessionContent?> readSession({
      required int labPort,
      required Directory cacheDir,
    }) async {
      final previous = HttpOverrides.current;
      HttpOverrides.global = LabHttpOverrides(localPort: labPort);
      final container = ProviderContainer(
        overrides: [
          hostedFeedProvider.overrideWithValue(
            HostedFeed(http.Client(), () async => cacheDir),
          ),
        ],
      );
      try {
        return await container
            .read(
              journeySessionContentProvider((
                journeyId: 'ramadan-v2',
                sessionId: 'RAM-BEF-01',
              )).future,
            )
            .timeout(const Duration(seconds: 15));
      } finally {
        container.dispose();
        HttpOverrides.global = previous;
      }
    }

    // Closed loopback port simulates full offline for the app transport.
    final closedProbe = await ServerSocket.bind(
      InternetAddress.loopbackIPv4,
      0,
    );
    final closedPort = closedProbe.port;
    await closedProbe.close();

    // Offline with the legacy cache: 8 documents, no lesson.
    var content = await readSession(
      labPort: closedPort,
      cacheDir: journeyCacheDir,
    );
    expect(content, isNotNull);
    expect(content!.documents, hasLength(8));
    expect(content.documents.any((doc) => doc.kind == 'lesson'), isFalse);
    expect(content.lesson('en'), isNull);
    expect(progress()!.completedSessions, contains('RAM-BEF-01'));

    // Online: legacy cache is replaced with the fresh 10-document snapshot
    // (including real AR/EN lessons), and progress/done mark is intact.
    content = await readSession(labPort: port, cacheDir: journeyCacheDir);
    expect(content, isNotNull);
    expect(content!.documents, hasLength(10));
    expect(content.documents.where((doc) => doc.kind == 'lesson').length, 2);
    expect(content.lesson('ar')?.title, 'التوبة: الباب الذي تبدأ منه');
    expect(content.lesson('en')?.title, 'Repentance: The Door You Begin With');
    expect(content.lesson('ar')!.blocks, isNotEmpty);
    expect(content.lesson('en')!.blocks, isNotEmpty);
    expect(progress()!.completedSessions, contains('RAM-BEF-01'));
    final cachedFresh = jsonDecode(
      File('${journeyCacheDir.path}/$sessionFileName').readAsStringSync(),
    ) as Map<String, dynamic>;
    final cachedFreshBody =
        jsonDecode(cachedFresh['body'] as String) as Map<String, dynamic>;
    expect(cachedFreshBody['documents'], hasLength(10));
    expect(
      (cachedFreshBody['documents'] as List)
          .whereType<Map<String, dynamic>>()
          .where((doc) => doc['kind'] == 'lesson')
          .length,
      2,
    );
    expect(cachedFresh['etag'], isNot('"legacy-r07"'));
    final eventsAfterJourney = File(
      '${packDir.path}${Platform.pathSeparator}events.txt',
    ).readAsStringSync();
    expect(
      eventsAfterJourney,
      contains(
        'session ramadan-v2/RAM-BEF-01 file=journey_session_probe_r07b.json bytes=${freshBytes.length}',
      ),
    );

    // Offline again: fresh snapshot and lessons are read from the cache.
    content = await readSession(labPort: closedPort, cacheDir: journeyCacheDir);
    expect(content!.documents, hasLength(10));
    expect(content.lesson('en')?.title, 'Repentance: The Door You Begin With');
    expect(progress()!.completedSessions, contains('RAM-BEF-01'));

    // Direct session ETag/304 checks against the actual server.
    final sessionDirectUrl = Uri.parse(
      '$base/admin/?feed=journey-session&journey=ramadan-v2&session=RAM-BEF-01',
    );
    final session200 = await direct.get(sessionDirectUrl);
    expect(session200.statusCode, 200);
    expect(session200.bodyBytes, freshBytes);
    final sessionEtag = session200.headers['etag']!;
    expect(sessionEtag, isNotEmpty);
    final session304 = await direct.get(
      sessionDirectUrl,
      headers: {'If-None-Match': sessionEtag},
    );
    expect(session304.statusCode, 304);
    expect(session304.body, isEmpty);
    final sessionOldTag = await direct.get(
      sessionDirectUrl,
      headers: {'If-None-Match': '"stale-tag"'},
    );
    expect(sessionOldTag.statusCode, 200);
    expect(sessionOldTag.headers['etag'], sessionEtag);

    // Journeys feed still works at /admin/ with strict parameters.
    final journeysDirect = await direct.get(
      Uri.parse('$base/admin/?feed=journeys'),
    );
    expect(journeysDirect.statusCode, 200);
    final parsedJourneys = parseRemoteJourneys(jsonDecode(journeysDirect.body));
    expect(parsedJourneys, hasLength(1));
    expect(parsedJourneys.single.id, 'ramadan-v2');
    expect(parsedJourneys.single.definition.sessions, hasLength(97));

    // Stop the main server before starting the ETag-change server.
    await stopServer(serverProcess);
    serverProcess = null;

    // -------------------------------------------------------------------
    // 3) Changing the snapshot bytes changes the ETag and invalidates 304.
    // -------------------------------------------------------------------
    final fixturesCopy = copyDir(
      fixturesDir,
      Directory('${tempRoot.path}/fixtures-etag'),
    );
    File('${fixturesCopy.path}/journey_session_probe_r07b.json')
        .writeAsBytesSync(freshBytes);
    final server2 = await startServer(
      pack: packDir,
      fixtures: fixturesCopy,
      serverPort: port,
    );
    addTearDown(() => stopServer(server2));
    await waitServerReady(direct, base);
    final session2Url = Uri.parse(
      '$base/admin/?feed=journey-session&journey=ramadan-v2&session=RAM-BEF-01',
    );
    final beforeEdit = await direct.get(session2Url);
    expect(beforeEdit.statusCode, 200);
    final etagBefore = beforeEdit.headers['etag']!;
    expect(
      (await direct.get(
        session2Url,
        headers: {'If-None-Match': etagBefore},
      )).statusCode,
      304,
    );
    final edited = jsonDecode(beforeEdit.body) as Map<String, dynamic>;
    edited['_r07bVariant'] = 'etag-change-check';
    File('${fixturesCopy.path}/journey_session_probe_r07b.json')
        .writeAsStringSync(jsonEncode(edited));
    final afterEdit = await direct.get(
      session2Url,
      headers: {'If-None-Match': etagBefore},
    );
    expect(afterEdit.statusCode, 200);
    final etagAfter = afterEdit.headers['etag']!;
    expect(etagAfter, isNot(etagBefore));
    expect(afterEdit.body, contains('_r07bVariant'));
    expect(
      (await direct.get(
        session2Url,
        headers: {'If-None-Match': etagAfter},
      )).statusCode,
      304,
    );
    await stopServer(server2);
  }, timeout: const Timeout(Duration(minutes: 4)));
}
