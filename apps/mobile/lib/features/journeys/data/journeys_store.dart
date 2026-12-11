import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/storage/key_value_store.dart';
import '../../../core/storage/storage_providers.dart';
import '../domain/journey_definition.dart';
import '../domain/journey_enrollment.dart';

/// One document on the device holds the learner's progress in every
/// journey, keyed by journey id, so several journeys can run at once.
const journeysStorageKey = 'journeys.v1';

class JourneysStore {
  JourneysStore(this._store);

  final KeyValueStore _store;
  Future<void> _pending = Future.value();

  /// Every journey's saved document, as stored. Entries this version cannot
  /// read are kept so a newer app version does not lose them.
  Map<String, Object?> _documents() {
    final raw = _store.getString(journeysStorageKey);
    if (raw == null) return const {};
    try {
      final data = jsonDecode(raw);
      if (data is! Map<String, dynamic> || data['version'] != 1) {
        return const {};
      }
      final journeys = data['journeys'];
      return journeys is Map<String, dynamic>
          ? Map.unmodifiable(journeys)
          : const {};
    } on FormatException {
      return const {};
    }
  }

  JourneyEnrollment? read(String journeyId) {
    final enrollment = JourneyEnrollment.parse(_documents()[journeyId]);
    return enrollment?.journeyId == journeyId ? enrollment : null;
  }

  List<JourneyEnrollment> all() => [
    for (final entry in _documents().entries)
      if (JourneyEnrollment.parse(entry.value) case final enrollment?
          when enrollment.journeyId == entry.key)
        enrollment,
  ];

  /// Saves one journey's progress and leaves the others as they were.
  /// Writes run one after another so two quick saves never overwrite each
  /// other's journeys.
  Future<void> write(JourneyEnrollment enrollment) {
    final write = _pending.then((_) {
      final documents = {
        ..._documents(),
        enrollment.journeyId: enrollment.toJson(),
      };
      return _store.setString(
        journeysStorageKey,
        jsonEncode({'version': 1, 'journeys': documents}),
      );
    });
    _pending = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }

  /// Removes one journey's progress; used only when the learner asks.
  Future<void> forget(String journeyId) {
    if (!isJourneyId(journeyId)) return Future.value();
    final write = _pending.then((_) {
      final documents = {..._documents()}..remove(journeyId);
      return _store.setString(
        journeysStorageKey,
        jsonEncode({'version': 1, 'journeys': documents}),
      );
    });
    _pending = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }
}

final journeysStoreProvider = Provider<JourneysStore>(
  (ref) => JourneysStore(ref.watch(keyValueStoreProvider)),
);
