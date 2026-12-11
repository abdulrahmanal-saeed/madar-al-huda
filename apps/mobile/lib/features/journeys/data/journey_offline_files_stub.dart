import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'journey_offline_files.dart';

JourneyOfflineFiles createJourneyOfflineFiles(Ref ref) => const _Unavailable();

/// The web keeps nothing offline.
class _Unavailable implements JourneyOfflineFiles {
  const _Unavailable();

  @override
  bool get available => false;
  @override
  Future<String?> readSession(String journeyId, String sessionId) async => null;
  @override
  Future<void> saveSession(JourneyOfflineSession session) async =>
      throw UnsupportedError('Offline storage');
  @override
  Future<void> confirm(JourneyOfflineSession session) async {}
  @override
  Future<Uri?> mediaFile(JourneyOfflineMedia media) async => null;
  @override
  Future<void> saveMedia(JourneyOfflineMedia media) async =>
      throw UnsupportedError('Offline storage');
  @override
  Future<JourneyOfflineUsage> usage() async => const JourneyOfflineUsage();
  @override
  Future<void> removeJourney(String journeyId) async {}
}
