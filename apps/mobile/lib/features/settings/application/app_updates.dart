import 'dart:async';
import 'dart:convert';
import 'dart:io' show Directory, File;

import 'package:crypto/crypto.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'package:url_launcher/url_launcher.dart';

const updatesChannel = MethodChannel('madar/updates');
const updatesHost = 'quran.abdulrahmanalsaeed.com';
const _maxUpdateFeedBytes = 64 * 1024;
const _maxApkBytes = 200 * 1024 * 1024;

/// What the update feed says about the installed build.
class AppUpdateStatus {
  const AppUpdateStatus(
    this.channel,
    this.notifications,
    this.available,
    this.unreachable, {
    this.installed = 0,
    this.minimumCode = 0,
  });

  /// `dev`, `preview` (installed from an APK) or `play` (the store build).
  final String channel;
  final bool notifications;

  /// A newer published APK (dev and preview only; Play offers its own).
  final PublishedAppUpdate? available;
  final bool unreachable;
  final int installed;

  /// The lowest version allowed to open the app; 0 when nothing is required.
  final int minimumCode;

  /// The app must be updated before it can be used.
  bool get forced => minimumCode > installed;

  bool get isPlay => channel == 'play';
}

class PublishedAppUpdate {
  const PublishedAppUpdate(
    this.code,
    this.name,
    this.arabicNotes,
    this.englishNotes, {
    this.sha256,
    this.bytes,
    this.required = false,
  });

  final int code;
  final String name;
  final String arabicNotes;
  final String englishNotes;

  /// Checked after the in-app download; older feeds may lack them.
  final String? sha256;
  final int? bytes;
  final bool required;

  static PublishedAppUpdate? parse(Object? value, int installed) {
    if (value is! Map<String, Object?> || value['version'] != 1) {
      throw const FormatException('Unexpected release feed');
    }
    final release = value['release'];
    if (release == null) return null;
    if (release is! Map<String, Object?>) {
      throw const FormatException('Unexpected release');
    }
    final code = release['code'];
    final name = release['name'];
    final notes = release['notes'];
    if (code is! int ||
        code < 1 ||
        code > 2100000000 ||
        name is! String ||
        name.isEmpty ||
        name.length > 80 ||
        notes is! Map<String, Object?>) {
      throw const FormatException('Invalid release metadata');
    }
    if (code <= installed) return null;
    final sha = release['sha256'];
    final bytes = release['bytes'];
    return PublishedAppUpdate(
      code,
      name,
      notes['ar'] as String,
      notes['en'] as String,
      sha256: sha is String && RegExp(r'^[0-9a-f]{64}$').hasMatch(sha)
          ? sha
          : null,
      bytes: bytes is int && bytes > 0 && bytes <= _maxApkBytes ? bytes : null,
      required: release['required'] == true,
    );
  }
}

/// The feed's lowest allowed version, or 0.
int parseMinimumCode(Object? value) {
  if (value is! Map<String, Object?>) return 0;
  final minimum = value['minimumCode'];
  return minimum is int && minimum >= 0 && minimum <= 2100000000 ? minimum : 0;
}

/// Reads the installed build and the update feed. Null off Android (the
/// website is always current) or when the platform cannot answer.
Future<AppUpdateStatus?> checkAppUpdate() async {
  if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) return null;
  Map<String, Object?>? info;
  try {
    info = await updatesChannel.invokeMapMethod<String, Object?>('installed');
  } on MissingPluginException {
    return null;
  } on PlatformException {
    return null;
  }
  final channel = info?['channel'];
  final installed = info?['code'];
  if (channel is! String ||
      !const {'dev', 'preview', 'play'}.contains(channel) ||
      installed is! int) {
    return null;
  }
  final notifications = info?['notifications'] == true;
  AppUpdateStatus unreachable() =>
      AppUpdateStatus(channel, notifications, null, true, installed: installed);
  try {
    final query = {'feed': 'updates', 'channel': channel};
    final uri = Uri.https(updatesHost, '/admin/', query);
    final response = await http.get(uri).timeout(const Duration(seconds: 8));
    // The update notice is a few hundred bytes; anything far larger is not
    // a genuine response and is treated like an unreachable server.
    if (response.statusCode != 200 ||
        response.bodyBytes.length > _maxUpdateFeedBytes) {
      return unreachable();
    }
    final feed = jsonDecode(utf8.decode(response.bodyBytes));
    return AppUpdateStatus(
      channel,
      notifications,
      channel == 'play' ? null : PublishedAppUpdate.parse(feed, installed),
      false,
      installed: installed,
      minimumCode: parseMinimumCode(feed),
    );
  } catch (_) {
    return unreachable();
  }
}

/// How an update attempt ended.
enum AppUpdateOutcome {
  /// Android's installer or Play's update screen is open.
  started,

  /// The user must allow installs from this app first, then tap again.
  needsPermission,

  /// The store page or the browser download opened instead.
  openedElsewhere,
  failed,
}

/// Updates the app from inside it: Play's in-app update for the store
/// build, or download → SHA-256 check → Android's installer for builds
/// installed from an APK. Falls back to the browser download.
class AppUpdateInstaller {
  AppUpdateInstaller({
    http.Client? client,
    this.directory = getTemporaryDirectory,
  }) : _client = client ?? http.Client();

  final http.Client _client;
  final Future<Directory> Function() directory;

  Future<AppUpdateOutcome> update(
    AppUpdateStatus status, {
    void Function(double? progress)? onProgress,
  }) async {
    if (status.isPlay) {
      try {
        final result = await updatesChannel.invokeMethod<String>('playUpdate');
        return result == 'started'
            ? AppUpdateOutcome.started
            : result == 'store'
            ? AppUpdateOutcome.openedElsewhere
            : AppUpdateOutcome.failed;
      } on Object {
        return AppUpdateOutcome.failed;
      }
    }
    final release = status.available;
    if (release == null) return AppUpdateOutcome.failed;
    if (release.sha256 == null) return _browser(status.channel, release.code);
    try {
      final file = await download(status.channel, release, onProgress);
      final result = await updatesChannel.invokeMethod<String>(
        'installApk',
        file.path,
      );
      if (result == 'started') return AppUpdateOutcome.started;
      if (result == 'permission') return AppUpdateOutcome.needsPermission;
      return await _browser(status.channel, release.code);
    } on Object {
      return _browser(status.channel, release.code);
    }
  }

  /// Downloads the release APK into cache/updates/ and checks its size and
  /// SHA-256; a file already there and intact is reused.
  Future<File> download(
    String channel,
    PublishedAppUpdate release,
    void Function(double? progress)? onProgress,
  ) async {
    final folder = Directory('${(await directory()).path}/updates');
    await folder.create(recursive: true);
    final target = File('${folder.path}/madar-${release.code}.apk');
    if (await target.exists() && await _matches(target, release.sha256!)) {
      return target;
    }
    // Earlier downloads are no longer needed.
    await for (final old in folder.list()) {
      if (old is File) await old.delete();
    }
    final partial = File('${target.path}.part');
    final request = http.Request(
      'GET',
      Uri.https(updatesHost, '/admin/', {'apk': '$channel-${release.code}'}),
    );
    final response = await _client.send(request);
    if (response.statusCode != 200) {
      throw StateError('Download failed: ${response.statusCode}');
    }
    final expected = release.bytes ?? response.contentLength;
    final sink = partial.openWrite();
    final digest = _DigestSink();
    final hasher = sha256.startChunkedConversion(digest);
    var received = 0;
    try {
      await for (final chunk in response.stream.timeout(
        const Duration(seconds: 60),
      )) {
        received += chunk.length;
        if (received > _maxApkBytes) throw StateError('Update too large');
        sink.add(chunk);
        hasher.add(chunk);
        onProgress?.call(
          expected == null || expected == 0 ? null : received / expected,
        );
      }
    } finally {
      await sink.close();
    }
    hasher.close();
    if ((release.bytes != null && received != release.bytes) ||
        digest.value.toString() != release.sha256) {
      await partial.delete();
      throw StateError('Update failed its integrity check');
    }
    return partial.rename(target.path);
  }

  static Future<bool> _matches(File file, String expected) async =>
      (await sha256.bind(file.openRead()).first).toString() == expected;

  Future<AppUpdateOutcome> _browser(String channel, int code) async {
    final uri = Uri.https(updatesHost, '/admin/', {'apk': '$channel-$code'});
    try {
      if (await launchUrl(uri, mode: LaunchMode.externalApplication)) {
        return AppUpdateOutcome.openedElsewhere;
      }
    } on Object {
      // Reported as a failure below.
    }
    return AppUpdateOutcome.failed;
  }
}

class _DigestSink implements Sink<Digest> {
  late Digest value;

  @override
  void add(Digest data) => value = data;

  @override
  void close() {}
}
