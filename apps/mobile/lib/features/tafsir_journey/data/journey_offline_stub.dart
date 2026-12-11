import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../domain/journey_content.dart';
import 'journey_offline.dart';

JourneyOffline createJourneyOffline(Ref ref) => const _Unavailable();

class _Unavailable implements JourneyOffline {
  const _Unavailable();

  @override
  bool get available => false;

  @override
  Future<String?> read(int order) async => null;
  @override
  Future<void> save(int order, String json) async =>
      throw UnsupportedError('Offline storage');
  @override
  Future<void> remove(int order) async {}
  @override
  Future<void> confirm(
    int order,
    String json,
    Iterable<JourneyMedia> media,
  ) async {}
  @override
  Future<Uri?> mediaFile(JourneyMedia media) async => null;
  @override
  Future<void> saveMedia(JourneyMedia media) async =>
      throw UnsupportedError('Offline storage');
  @override
  Future<void> removeMedia(JourneyMedia media) async {}
}
