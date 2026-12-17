import 'package:flutter/services.dart';

/// Bridge to the Pilot-only Android MediaRecorder channel (AAC in M4A).
/// The public app never imports this file and does not declare RECORD_AUDIO.
class PilotAudioRecorder {
  PilotAudioRecorder({MethodChannel? channel})
    : _channel = channel ?? const MethodChannel('madar/pilot_audio');

  final MethodChannel _channel;

  Future<String> permissionStatus() async {
    try {
      return await _channel.invokeMethod<String>('permissionStatus') ??
          'denied';
    } on PlatformException {
      return 'unavailable';
    } on MissingPluginException {
      return 'unavailable';
    }
  }

  Future<String> requestPermission() async {
    try {
      return await _channel.invokeMethod<String>('requestPermission') ??
          'denied';
    } on PlatformException catch (error) {
      return error.code == 'busy' ? 'denied' : 'unavailable';
    } on MissingPluginException {
      return 'unavailable';
    }
  }

  Future<void> openSettings() async {
    try {
      await _channel.invokeMethod<void>('openSettings');
    } on PlatformException {
      // The settings screen is best effort.
    } on MissingPluginException {
      // Nothing to open on unsupported platforms.
    }
  }

  Future<PilotRecorderStatus> start({
    required String path,
    required Duration maxDuration,
    required int maxBytes,
  }) async {
    final map = await _invokeMap('start', {
      'path': path,
      'maxDurationMs': maxDuration.inMilliseconds,
      'maxBytes': maxBytes,
    });
    return PilotRecorderStatus.fromMap(map);
  }

  Future<PilotRecorderStatus> pause() async =>
      PilotRecorderStatus.fromMap(await _invokeMap('pause', const {}));

  Future<PilotRecorderStatus> resume() async =>
      PilotRecorderStatus.fromMap(await _invokeMap('resume', const {}));

  Future<PilotRecorderStatus> stop() async =>
      PilotRecorderStatus.fromMap(await _invokeMap('stop', const {}));

  Future<PilotRecorderStatus> cancel() async =>
      PilotRecorderStatus.fromMap(await _invokeMap('cancel', const {}));

  Future<PilotRecorderStatus?> status() async {
    try {
      final map = await _channel.invokeMapMethod<String, Object?>('status');
      return map == null ? null : PilotRecorderStatus.fromMap(map);
    } on PlatformException {
      return null;
    } on MissingPluginException {
      return null;
    }
  }

  Future<Map<Object?, Object?>> _invokeMap(
    String method,
    Map<String, Object?> args,
  ) async {
    try {
      final map = await _channel.invokeMapMethod<Object?, Object?>(
        method,
        args,
      );
      return map ?? const <Object?, Object?>{};
    } on PlatformException catch (error) {
      throw PilotAudioRecorderException(
        error.code,
        error.message ?? error.code,
      );
    } on MissingPluginException {
      throw const PilotAudioRecorderException(
        'unavailable',
        'Recorder unavailable',
      );
    }
  }
}

class PilotAudioRecorderException implements Exception {
  const PilotAudioRecorderException(this.code, this.message);

  final String code;
  final String message;

  @override
  String toString() => 'PilotAudioRecorderException($code): $message';
}

class PilotRecorderStatus {
  const PilotRecorderStatus({
    required this.state,
    required this.elapsed,
    required this.bytes,
    this.path,
    this.reason,
  });

  static const idle = PilotRecorderStatus(
    state: 'idle',
    elapsed: Duration.zero,
    bytes: 0,
  );

  final String state;
  final Duration elapsed;
  final int bytes;
  final String? path;
  final String? reason;

  bool get isActive => state == 'recording' || state == 'paused';
  bool get isRecording => state == 'recording';
  bool get isPaused => state == 'paused';
  bool get isStopped => state == 'stopped';
  bool get hasError => state == 'error';

  static PilotRecorderStatus fromMap(Map<Object?, Object?> map) {
    final elapsed = map['elapsedMs'] is num
        ? (map['elapsedMs'] as num).toInt()
        : 0;
    final bytes = map['bytes'] is num ? (map['bytes'] as num).toInt() : 0;
    return PilotRecorderStatus(
      state: map['state'] is String ? map['state'] as String : 'idle',
      elapsed: Duration(milliseconds: elapsed),
      bytes: bytes,
      path: map['path'] is String ? map['path'] as String : null,
      reason: map['reason'] is String ? map['reason'] as String : null,
    );
  }
}
