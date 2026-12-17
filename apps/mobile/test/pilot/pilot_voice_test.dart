import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart' show sha256;
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/pilot/pilot_review.dart';
import 'package:madar_al_huda/pilot/pilot_voice_composer.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

const _channel = MethodChannel('madar/pilot_audio');
final _ownerKey = 'mpk_${'b' * 40}';

class _FakeRecorderChannel {
  String permission = 'granted';
  String requestResult = 'granted';
  bool micAvailable = true;
  String state = 'idle';
  int elapsedMs = 0;
  String? path;
  int durationOnStop = 1500;
  int bytesOnStop = 480;
  bool stopThrowsTooShort = false;
  int openSettingsCalls = 0;

  Map<Object?, Object?> status() => {
    'state': state,
    'elapsedMs': elapsedMs,
    'bytes': path == null
        ? 0
        : (File(path!).existsSync() ? File(path!).lengthSync() : 0),
    'path': path,
    'reason': null,
  };

  Future<Object?> handle(MethodCall call) async {
    switch (call.method) {
      case 'permissionStatus':
        return micAvailable ? permission : 'unavailable';
      case 'requestPermission':
        permission = requestResult;
        return micAvailable ? requestResult : 'unavailable';
      case 'openSettings':
        openSettingsCalls++;
        return null;
      case 'start':
        final args = (call.arguments as Map).cast<Object?, Object?>();
        path = args['path'] as String;
        final file = File(path!);
        file.parent.createSync(recursive: true);
        file.writeAsBytesSync(List<int>.filled(64, 1));
        state = 'recording';
        elapsedMs = 0;
        return status();
      case 'pause':
        state = 'paused';
        elapsedMs = 500;
        return status();
      case 'resume':
        state = 'recording';
        return status();
      case 'stop':
        if (stopThrowsTooShort) {
          throw PlatformException(code: 'too_short', message: 'short');
        }
        state = 'stopped';
        elapsedMs = durationOnStop;
        if (path != null) {
          File(path!).writeAsBytesSync(List<int>.filled(bytesOnStop, 2));
        }
        return {...status(), 'durationMs': durationOnStop};
      case 'cancel':
        if (path != null) {
          final file = File(path!);
          if (file.existsSync()) file.deleteSync();
        }
        state = 'idle';
        elapsedMs = 0;
        path = null;
        return status();
      case 'status':
        return status();
    }
    return null;
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('feed parses audio limits and own audio metadata; old payloads stay valid', () {
    final feed = PilotFeed.parse(
      jsonEncode({
        'person': {'name': 'Reviewer', 'role': 'tester', 'label': 'Tester'},
        'stage': 'translation_review',
        'audioLimits': {
          'maxDurationMs': 120000,
          'maxBytes': 5000000,
          'maxNoteLength': 800,
        },
        'lessons': [
          {
            'id': 'lesson:test:T-1',
            'version': 2,
            'hash': 'h2',
            'ar': '@title أ\n## التطبيق\n- خطوة\n## الخلاصة\nنص\n[^1]: مصدر',
            'en':
                '@title A\n## Practice\n- Step\n## Summary\nText\n[^1]: Source',
            'reviews': [
              {
                'stage': 'translation_review',
                'decision': 'note',
                'reviewer': 'Reviewer',
                'at': 10,
                'notes': null,
                'audio': {
                  'id': 'pa_${'a' * 32}',
                  'mime': 'audio/mp4',
                  'format': 'm4a',
                  'bytes': 1234,
                  'durationMs': 4200,
                  'createdAt': 10,
                },
              },
            ],
          },
        ],
      }),
    );
    expect(feed, isNotNull);
    expect(feed!.audioLimits.maxDuration, const Duration(minutes: 2));
    expect(feed.audioLimits.maxBytes, 5000000);
    expect(feed.audioLimits.maxNoteLength, 800);
    final entry = PilotReviewEntry.fromJson(
      ((feed.lessons.first['reviews'] as List).first),
    );
    expect(entry!.audio?.id, 'pa_${'a' * 32}');
    expect(entry.audio?.duration, const Duration(milliseconds: 4200));

    final oldFeed = PilotFeed.parse(
      jsonEncode({
        'person': {'name': 'Old', 'role': 'tester', 'label': 'Tester'},
        'stage': 'translation_review',
        'lessons': const [],
      }),
    );
    expect(oldFeed!.audioLimits.maxDuration, const Duration(minutes: 10));
    expect(oldFeed.audioLimits.maxBytes, 15 * 1024 * 1024);
    final legacyEntry = PilotReviewEntry.fromJson({
      'stage': 'translation_review',
      'decision': 'note',
      'reviewer': 'Old',
      'at': 1,
      'notes': 'text only',
    });
    expect(legacyEntry!.audio, isNull);
  });

  test(
    'uploadAudio sends multipart fields, key header, idempotency and progress',
    () async {
      final dir = Directory.systemTemp.createTempSync('pilot-upload-test');
      addTearDown(() => dir.deleteSync(recursive: true));
      final file = File('${dir.path}/voice.m4a')
        ..writeAsBytesSync(List<int>.generate(4000, (index) => index % 251));
      http.Request? captured;
      final client = MockClient((request) async {
        captured = request;
        return http.Response.bytes(
          utf8.encode(
            jsonEncode({
              'lesson': {'id': 'lesson:test:T-1', 'version': 3},
              'audio': {'id': 'pa_${'c' * 32}', 'durationMs': 1500},
              'replayed': false,
            }),
          ),
          200,
          headers: {'content-type': 'application/json; charset=utf-8'},
        );
      });
      final progress = <int>[];
      var total = 0;
      final api = PilotApi(client, _ownerKey);
      final (lesson, error) = await api.uploadAudio(
        path: file.path,
        lessonId: 'lesson:test:T-1',
        version: 3,
        hash: 'h3',
        idempotencyKey: 'idem-upload-0001',
        notes: 'combined note',
        onProgress: (sent, all) {
          progress.add(sent);
          total = all;
        },
      );
      expect(error, isNull);
      expect(lesson?['id'], 'lesson:test:T-1');
      expect(captured, isNotNull);
      expect(captured!.headers['X-Pilot-Key'], _ownerKey);
      expect(
        captured!.headers['content-type'],
        contains('multipart/form-data'),
      );
      final body = utf8.decode(captured!.bodyBytes, allowMalformed: true);
      expect(body, contains('name="lessonId"'));
      expect(body, contains('lesson:test:T-1'));
      expect(body, contains('name="idempotencyKey"'));
      expect(body, contains('idem-upload-0001'));
      expect(body, contains('name="notes"'));
      expect(body, contains('combined note'));
      expect(body, contains('filename="voice.m4a"'));
      expect(progress, isNotEmpty);
      expect(progress.last, total);
      expect(total, greaterThan(4000));
    },
  );

  testWidgets(
    'records, pauses, stops, previews state and uploads text with voice',
    (tester) async {
      SharedPreferencesAsyncPlatform.instance =
          InMemorySharedPreferencesAsync.withData({});
      final prefs = await SharedPreferencesWithCache.create(
        cacheOptions: const SharedPreferencesWithCacheOptions(),
      );
      final dir = Directory.systemTemp.createTempSync('pilot-composer-test');
      addTearDown(() => dir.deleteSync(recursive: true));
      final fake = _FakeRecorderChannel();
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        _channel,
        (call) => fake.handle(call),
      );
      addTearDown(
        () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
          _channel,
          null,
        ),
      );
      Map<String, Object?>? uploadArgs;
      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          home: Scaffold(
            body: SingleChildScrollView(
              child: PilotVoiceComposer(
                lessonId: 'lesson:test:T-1',
                lessonVersion: 3,
                lessonHash: 'h3',
                ownerKey: _ownerKey,
                limits: const PilotAudioLimits(),
                audioDirectory: dir,
                preferences: prefs,
                onUpload:
                    ({
                      required lessonId,
                      required version,
                      required hash,
                      required path,
                      required idempotencyKey,
                      required notes,
                      required onProgress,
                    }) async {
                      uploadArgs = {
                        'lessonId': lessonId,
                        'version': version,
                        'hash': hash,
                        'path': path,
                        'idempotencyKey': idempotencyKey,
                        'notes': notes,
                      };
                      onProgress(50, 100);
                      onProgress(100, 100);
                      return (
                        {
                          'id': lessonId,
                          'version': version,
                          'hash': hash,
                          'ar': '@title أ\n## التطبيق\n- خطوة\n## الخلاصة\nنص\n[^1]: مصدر',
                          'en': '@title A\n## Practice\n- Step\n## Summary\nText\n[^1]: Source',
                          'reviews': <Object?>[],
                        },
                        null,
                      );
                    },
                onUploaded: (_) {},
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Record voice note'), findsOneWidget);

      await tester.tap(find.text('Record voice note'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 50));
      expect(find.text('Pause'), findsOneWidget);
      expect(find.text('Stop'), findsOneWidget);
      expect(find.text('Cancel'), findsOneWidget);

      await tester.tap(find.text('Pause'));
      await tester.pump();
      expect(find.text('Resume'), findsOneWidget);
      await tester.tap(find.text('Resume'));
      await tester.pump();
      expect(find.text('Pause'), findsOneWidget);

      await tester.tap(find.text('Stop'));
      await tester.pumpAndSettle();
      expect(find.text('Send voice note'), findsOneWidget);
      expect(find.text('Preview recording'), findsOneWidget);
      expect(find.text('Re-record'), findsOneWidget);
      expect(find.text('Delete'), findsOneWidget);
      expect(find.textContaining('00:01'), findsWidgets);

      await tester.enterText(find.byType(TextField), 'Written plus voice');
      await tester.tap(find.text('Send voice note'));
      await tester.pumpAndSettle();
      expect(uploadArgs, isNotNull);
      expect(uploadArgs!['lessonId'], 'lesson:test:T-1');
      expect(uploadArgs!['version'], 3);
      expect(uploadArgs!['hash'], 'h3');
      expect(uploadArgs!['notes'], 'Written plus voice');
      expect(uploadArgs!['idempotencyKey'], startsWith('vn_'));
      expect(File(uploadArgs!['path'] as String).existsSync(), isFalse);
      expect(find.text('Voice note sent.'), findsOneWidget);
      expect(find.text('Record voice note'), findsOneWidget);
      final draftKey =
          'pilot.audioDraft.${sha256.convert(utf8.encode(_ownerKey)).toString().substring(0, 12)}.lesson:test:T-1';
      expect(prefs.getString(draftKey), isNull);
    },
  );

  testWidgets(
    'offline failure keeps the draft and retries with the same idempotency key',
    (tester) async {
      SharedPreferencesAsyncPlatform.instance =
          InMemorySharedPreferencesAsync.withData({});
      final prefs = await SharedPreferencesWithCache.create(
        cacheOptions: const SharedPreferencesWithCacheOptions(),
      );
      final dir = Directory.systemTemp.createTempSync('pilot-offline-test');
      addTearDown(() => dir.deleteSync(recursive: true));
      final fake = _FakeRecorderChannel();
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        _channel,
        (call) => fake.handle(call),
      );
      addTearDown(
        () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
          _channel,
          null,
        ),
      );
      final keys = <String>[];
      var fail = true;
      final widget = PilotVoiceComposer(
        lessonId: 'lesson:test:T-1',
        lessonVersion: 3,
        lessonHash: 'h3',
        ownerKey: _ownerKey,
        limits: const PilotAudioLimits(),
        audioDirectory: dir,
        preferences: prefs,
        onUpload:
            ({
              required lessonId,
              required version,
              required hash,
              required path,
              required idempotencyKey,
              required notes,
              required onProgress,
            }) async {
              keys.add(idempotencyKey);
              if (fail) return (null, 'offline');
              return (
                {
                  'id': lessonId,
                  'version': version,
                  'hash': hash,
                  'ar': '@title أ\n## التطبيق\n- خطوة\n## الخلاصة\nنص\n[^1]: مصدر',
                  'en': '@title A\n## Practice\n- Step\n## Summary\nText\n[^1]: Source',
                  'reviews': <Object?>[],
                },
                null,
              );
            },
        onUploaded: (_) {},
      );
      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          home: Scaffold(body: SingleChildScrollView(child: widget)),
        ),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.text('Record voice note'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 50));
      await tester.tap(find.text('Stop'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Send voice note'));
      await tester.pumpAndSettle();

      expect(keys, hasLength(1));
      expect(find.textContaining('Offline'), findsWidgets);
      expect(find.textContaining('Pending upload'), findsOneWidget);
      expect(find.text('Retry upload'), findsOneWidget);
      final draftKey =
          'pilot.audioDraft.${sha256.convert(utf8.encode(_ownerKey)).toString().substring(0, 12)}.lesson:test:T-1';
      final saved = prefs.getString(draftKey);
      expect(saved, isNotNull);
      final savedJson = jsonDecode(saved!) as Map<String, Object?>;
      expect(savedJson['pendingUpload'], isTrue);
      final savedPath = savedJson['path'] as String;
      expect(File(savedPath).existsSync(), isTrue);

      fail = false;
      await tester.tap(find.text('Retry upload'));
      await tester.pumpAndSettle();
      expect(keys, hasLength(2));
      expect(keys[0], keys[1]);
      expect(prefs.getString(draftKey), isNull);
      expect(File(savedPath).existsSync(), isFalse);
      expect(find.text('Voice note sent.'), findsOneWidget);
    },
  );

  testWidgets(
    'stale draft is preserved but cannot be submitted to a newer lesson version',
    (tester) async {
      SharedPreferencesAsyncPlatform.instance =
          InMemorySharedPreferencesAsync.withData({});
      final prefs = await SharedPreferencesWithCache.create(
        cacheOptions: const SharedPreferencesWithCacheOptions(),
      );
      final dir = Directory.systemTemp.createTempSync('pilot-stale-test');
      addTearDown(() => dir.deleteSync(recursive: true));
      final pendingDir = Directory('${dir.path}/pending')
        ..createSync(recursive: true);
      final file = File('${pendingDir.path}/vn_saved.m4a')
        ..writeAsBytesSync(List<int>.filled(200, 3));
      final draftKey =
          'pilot.audioDraft.${sha256.convert(utf8.encode(_ownerKey)).toString().substring(0, 12)}.lesson:test:T-1';
      await prefs.setString(
        draftKey,
        jsonEncode({
          'idempotencyKey': 'vn_saved',
          'path': file.path,
          'durationMs': 1200,
          'bytes': 200,
          'lessonId': 'lesson:test:T-1',
          'lessonVersion': 3,
          'lessonHash': 'old-hash',
          'notes': '',
          'createdAt': 1,
          'pendingUpload': false,
        }),
      );
      var uploads = 0;
      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          home: Scaffold(
            body: SingleChildScrollView(
              child: PilotVoiceComposer(
                lessonId: 'lesson:test:T-1',
                lessonVersion: 4,
                lessonHash: 'new-hash',
                ownerKey: _ownerKey,
                limits: const PilotAudioLimits(),
                audioDirectory: dir,
                preferences: prefs,
                onUpload:
                    ({
                      required lessonId,
                      required version,
                      required hash,
                      required path,
                      required idempotencyKey,
                      required notes,
                      required onProgress,
                    }) async {
                      uploads++;
                      return (null, 'error');
                    },
                onUploaded: (_) {},
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(
        find.textContaining('Warning: the current lesson version differs'),
        findsOneWidget,
      );
      expect(find.text('Send voice note'), findsOneWidget);
      final send = tester.widget<FilledButton>(
        find.widgetWithText(FilledButton, 'Send voice note'),
      );
      expect(send.onPressed, isNull);
      expect(file.existsSync(), isTrue);
      expect(prefs.getString(draftKey), isNotNull);
      expect(uploads, 0);

      await tester.tap(find.text('Delete'));
      await tester.pumpAndSettle();
      expect(file.existsSync(), isFalse);
      expect(prefs.getString(draftKey), isNull);
      expect(find.text('Record voice note'), findsOneWidget);
    },
  );

  testWidgets(
    'permanently denied microphone shows settings guidance without recording',
    (tester) async {
      SharedPreferencesAsyncPlatform.instance =
          InMemorySharedPreferencesAsync.withData({});
      final prefs = await SharedPreferencesWithCache.create(
        cacheOptions: const SharedPreferencesWithCacheOptions(),
      );
      final dir = Directory.systemTemp.createTempSync('pilot-perm-test');
      addTearDown(() => dir.deleteSync(recursive: true));
      final fake = _FakeRecorderChannel()
        ..permission = 'denied'
        ..requestResult = 'permanently_denied';
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        _channel,
        (call) => fake.handle(call),
      );
      addTearDown(
        () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
          _channel,
          null,
        ),
      );
      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          home: Scaffold(
            body: SingleChildScrollView(
              child: PilotVoiceComposer(
                lessonId: 'lesson:test:T-1',
                lessonVersion: 3,
                lessonHash: 'h3',
                ownerKey: _ownerKey,
                limits: const PilotAudioLimits(),
                audioDirectory: dir,
                preferences: prefs,
                onUpload: ({
                  required lessonId,
                  required version,
                  required hash,
                  required path,
                  required idempotencyKey,
                  required notes,
                  required onProgress,
                }) async => (null, 'error'),
                onUploaded: (_) {},
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.text('Record voice note'));
      await tester.pumpAndSettle();
      expect(find.textContaining('permanently denied'), findsOneWidget);
      expect(find.text('Open Settings'), findsOneWidget);
      expect(find.text('Stop'), findsNothing);
      await tester.tap(find.text('Open Settings'));
      await tester.pump();
      expect(fake.openSettingsCalls, 1);
    },
  );
}
