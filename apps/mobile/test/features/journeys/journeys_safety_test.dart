import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journey_offline_files.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_settings.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_repository.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_progress.dart';

/// The limits the journeys work promised, checked so a later change cannot
/// quietly drop one. The server's side is in hosting/tests/journeys_safety_test.php.

/// Names of AI services and SDKs. The public journey runtime calls none, so
/// no explanation shown to a learner is generated on the fly.
final _aiService = RegExp(
  r'openai|anthropic|gemini|generativelanguage|chat/completions|'
  r'huggingface|ollama|langchain|\bllm\b|google_generative_ai',
  caseSensitive: false,
);

Iterable<File> _dartFiles(String path) =>
    Directory(path)
        .listSync(recursive: true)
        .whereType<File>()
        .where((file) => file.path.endsWith('.dart'));

JourneyOfflineSession _session(Map<String, Object?> changes) {
  final body = {
    'journeyId': 'safety-test',
    'sessionId': 'S-01',
    'visibility': 'published',
    'editorial': 'approved',
    'rights': 'cleared',
    'offlineLicensed': true,
    'body': 'Synthetic fixture',
    ...changes,
  };
  return JourneyOfflineSession(
    journeyId: 'safety-test',
    sessionId: 'S-01',
    json: jsonEncode(body),
  );
}

void main() {
  group('switches', () {
    test('the Tafsir Journey stays off without the owner\'s build flag', () {
      expect(journeyPreviewEnabled, isFalse);
      expect(journeyReleaseEnabled, isFalse);
      final container = ProviderContainer();
      addTearDown(container.dispose);
      // Nothing is listed, so Home shows no journey and no reminder fires.
      expect(container.read(journeyCatalogProvider), isEmpty);
    });

    test('no journey switch is on in a release build by default', () {
      final flag = RegExp(
        r"bool\.fromEnvironment\(\s*'(MADAR_[A-Z_]*JOURNEY[A-Z_]*)'"
        r'(?:,\s*defaultValue:\s*([A-Za-z]+))?',
      );
      final found = <String, String>{};
      for (final file in _dartFiles('lib')) {
        for (final match in flag.allMatches(file.readAsStringSync())) {
          found[match.group(1)!] = match.group(2) ?? 'false';
        }
      }
      expect(found.keys, {
        'MADAR_JOURNEYS_HOME',
        'MADAR_TAFSIR_JOURNEY_PREVIEW',
        'MADAR_TAFSIR_JOURNEY_RELEASE',
      });
      // kDebugMode is false in release builds: the Home section can be
      // reviewed in debug builds and is off for everyone else.
      expect(found.values, everyElement(isIn(['false', 'kDebugMode'])));
    });

    test('the owner\'s dashboard switch shows or hides the journeys', () {
      final shown = Provider(journeysShown);
      final open = ProviderContainer();
      addTearDown(open.dispose);
      // No feed, or a feed without the key: shown, as in the first release.
      expect(open.read(shown), isTrue);
      final closed = ProviderContainer(
        overrides: [
          appSettingsProvider.overrideWithValue(
            const AppSettings(hidden: {AppFeature.journeys}),
          ),
        ],
      );
      addTearDown(closed.dispose);
      expect(closed.read(shown), isFalse);
      expect(closed.read(journeyCatalogProvider), isEmpty);
    });

    test('journey reminders are off until the learner turns them on', () {
      expect(const ReminderSettings().journeys, isFalse);
      expect(ReminderSettings.fromJson(const {}).journeys, isFalse);
    });
  });

  group('offline', () {
    test('only published, reviewed and licensed sessions are saved', () {
      expect(offlineLicensed(_session(const {})), isTrue);
      for (final change in <Map<String, Object?>>[
        {'visibility': 'draft'},
        {'visibility': 'in-review'},
        {'visibility': 'withdrawn'},
        {'visibility': 'private_staging'},
        {'editorial': 'pending'},
        {'rights': 'unknown'},
        {'offlineLicensed': false},
        {'offlineLicensed': null},
        {'sessionId': 'S-02'},
        {'journeyId': 'another-journey'},
      ]) {
        expect(offlineLicensed(_session(change)), isFalse, reason: '$change');
      }
      const broken = JourneyOfflineSession(
        journeyId: 'safety-test',
        sessionId: 'S-01',
        json: '{not json',
      );
      expect(offlineLicensed(broken), isFalse);
    });
  });

  group('no AI on the learner\'s side', () {
    test('the app depends on no AI service', () {
      final pubspec = File('pubspec.yaml').readAsStringSync();
      expect(_aiService.hasMatch(pubspec), isFalse);
      final offenders = [
        for (final file in _dartFiles('lib'))
          if (_aiService.hasMatch(file.readAsStringSync())) file.path,
      ];
      expect(offenders, isEmpty);
    });
  });

  group('privacy', () {
    test('journeys need no account and send progress nowhere', () {
      final remote = RegExp(r'supabase|package:http/|cloud_sync|signIn|login');
      final offenders = [
        for (final file in _dartFiles('lib/features/journeys'))
          // Offline downloads fetch published files; nothing is uploaded.
          if (!file.path.endsWith('journey_offline_files_io.dart') &&
              remote.hasMatch(file.readAsStringSync()))
            file.path,
      ];
      expect(offenders, isEmpty);
    });
  });
}
