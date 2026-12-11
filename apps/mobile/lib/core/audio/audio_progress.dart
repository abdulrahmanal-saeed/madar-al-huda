import 'dart:async';
import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:just_audio/just_audio.dart';

import '../storage/key_value_store.dart';
import '../storage/storage_providers.dart';
import 'audio_playback.dart';

/// How far a lesson or story episode got, listened to or watched.
typedef EpisodeProgress = ({Duration position, Duration duration, int at});

extension EpisodeProgressState on EpisodeProgress {
  /// Counted as heard once all but the last tenth has played.
  bool get finished =>
      duration > Duration.zero &&
      position.inMilliseconds >= duration.inMilliseconds * .9;

  double get fraction => duration <= Duration.zero
      ? 0
      : (position.inMilliseconds / duration.inMilliseconds).clamp(0, 1);

  Duration get remaining =>
      duration > position ? duration - position : Duration.zero;
}

/// Saved progress of lesson and story episodes, by their track id
/// (`learning:<series>:<episode>`). Audio is followed while it plays;
/// video records through [AudioProgress.record].
final audioProgressProvider =
    NotifierProvider<AudioProgress, Map<String, EpisodeProgress>>(
      AudioProgress.new,
    );

class AudioProgress extends Notifier<Map<String, EpisodeProgress>> {
  static const key = 'learning.progress.v1';

  /// Older entries are dropped past this many, oldest first.
  static const _limit = 400;

  StreamSubscription<Duration>? _positions;
  DateTime _savedAt = DateTime.fromMillisecondsSinceEpoch(0);

  static bool followed(String id) => id.startsWith('learning:');

  @override
  Map<String, EpisodeProgress> build() {
    ref.onDispose(() => unawaited(_positions?.cancel()));
    ref.listen(audioPlaybackProvider, (_, next) {
      final id = next.track?.id;
      if (id != null && followed(id)) _follow();
    }, fireImmediately: true);
    try {
      return _read(ref.read(keyValueStoreProvider));
    } on Object {
      // No device storage (a preview or a test): progress lasts the session.
      return const {};
    }
  }

  void _follow() {
    if (_positions != null) return;
    final player = ref.read(audioPlayerProvider);
    _positions = player.positionStream.listen((position) {
      final id = ref.read(audioPlaybackProvider).track?.id;
      final duration = player.duration;
      if (id == null || !followed(id) || duration == null) return;
      final ended = player.processingState == ProcessingState.completed;
      record(id, ended ? duration : position, duration);
    });
  }

  /// Keeps [position] of [id]; written to the device every few seconds.
  void record(String id, Duration position, Duration duration) {
    if (duration <= Duration.zero) return;
    final now = DateTime.now();
    final entry = (
      position: position,
      duration: duration,
      at: now.millisecondsSinceEpoch,
    );
    final previous = state[id];
    state = {...state, id: entry};
    final crossed = previous == null || previous.finished != entry.finished;
    if (crossed || now.difference(_savedAt) > const Duration(seconds: 5)) {
      _savedAt = now;
      unawaited(_save());
    }
  }

  /// The most recent entry among [ids], if any.
  ({String id, EpisodeProgress progress})? latest(Iterable<String> ids) {
    ({String id, EpisodeProgress progress})? best;
    for (final id in ids) {
      final progress = state[id];
      if (progress == null) continue;
      if (best == null || progress.at > best.progress.at) {
        best = (id: id, progress: progress);
      }
    }
    return best;
  }

  Future<void> _save() async {
    final entries = state.entries.toList()
      ..sort((a, b) => b.value.at.compareTo(a.value.at));
    final kept = {
      for (final entry in entries.take(_limit))
        entry.key: [
          entry.value.position.inMilliseconds,
          entry.value.duration.inMilliseconds,
          entry.value.at,
        ],
    };
    try {
      await ref.read(keyValueStoreProvider).setString(key, jsonEncode(kept));
    } on Object {
      // Progress is a convenience; a failed write keeps it for this session.
    }
  }

  static Map<String, EpisodeProgress> _read(KeyValueStore store) {
    try {
      final raw = store.getString(key);
      if (raw == null) return const {};
      final data = jsonDecode(raw);
      if (data is! Map<String, Object?>) return const {};
      final progress = <String, EpisodeProgress>{};
      for (final MapEntry(:key, :value) in data.entries) {
        if (value is! List<Object?> || value.length != 3) continue;
        final [position, duration, at] = value;
        if (position is int && duration is int && at is int) {
          progress[key] = (
            position: Duration(milliseconds: position),
            duration: Duration(milliseconds: duration),
            at: at,
          );
        }
      }
      return progress;
    } on Object {
      return const {};
    }
  }
}
