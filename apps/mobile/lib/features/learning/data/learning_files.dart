import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

import '../../../core/content/collection_downloads.dart';
import 'learning_catalog.dart';

final learningFilesProvider = Provider<LearningFiles>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  final configured = Uri.tryParse(
    const String.fromEnvironment(
      'MADAR_LEARNING_MEDIA_BASE_URL',
      defaultValue: 'https://quran.abdulrahmanalsaeed.com/Prophet%20Stories/',
    ),
  );
  return LearningFiles(
    getApplicationSupportDirectory,
    client,
    base:
        configured?.scheme == 'https' &&
            configured?.host.isNotEmpty == true &&
            configured?.userInfo.isEmpty == true
        ? configured
        : null,
  );
});

final lessonSavedProvider = FutureProvider.family<bool, LessonMedia>(
  (ref, media) async =>
      await ref.watch(learningFilesProvider).saved(media) != null,
);

class LearningFiles {
  LearningFiles(this._directory, this._client, {this.base});

  final Future<Directory> Function() _directory;
  final http.Client _client;
  final Uri? base;
  final Map<String, Future<void>> _downloads = {};
  static const _timeout = Duration(seconds: 30);

  Uri? source(LessonMedia media) {
    if (RegExp(r'^Library-[a-f0-9]{32}\.(mp3|mp4)$').hasMatch(media.fileName)) {
      return Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
        'library_media': media.fileName,
      });
    }
    if (RegExp(
      r'^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}-(AR|EN)\.(mp3|mp4|vtt)$',
    ).hasMatch(media.fileName)) {
      // Academy lesson media: served only while its lesson is published.
      return Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
        'feed': 'academy-media',
        'id': media.fileName,
      });
    }
    final made = RegExp(r'^(X-MD-[0-9A-HJKMNP-TV-Z]{8})\.(mp3|mp4)$')
        .firstMatch(media.fileName);
    if (made != null) {
      // A file of a lesson made in the dashboard, on the same terms.
      return Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
        'feed': 'academy-media',
        'id': made[1],
      });
    }
    final root = base;
    if (root == null) return null;
    return root.replace(
      pathSegments: [
        ...root.pathSegments.where((segment) => segment.isNotEmpty),
        media.fileName,
      ],
    );
  }

  Future<Uri> playable(LessonMedia media) async {
    final original = source(media);
    File? copy;
    try {
      copy = await saved(media);
    } on Exception {
      // Streaming can continue when app-private storage is unavailable.
    }
    return copy?.uri ??
        original ??
        (throw StateError('No learning media source'));
  }

  Future<File?> saved(LessonMedia media) async {
    final file = await _target(media);
    return await file.exists() && await file.length() == media.bytes
        ? file
        : null;
  }

  Future<void> remove(LessonMedia media) async {
    final file = await saved(media);
    if (file != null) await file.delete();
  }

  Future<File> _target(LessonMedia media) async {
    final root = await _directory();
    return File('${root.path}/learning-media-v1/${media.fileName}');
  }

  Future<void> download(LessonMedia media, {bool Function()? stopped}) =>
      _downloads.putIfAbsent(
        media.fileName,
        () => _download(media, stopped).whenComplete(() {
          _downloads.remove(media.fileName);
        }),
      );

  Future<void> _download(LessonMedia media, bool Function()? stopped) async {
    if (await saved(media) != null) return;
    final uri = source(media);
    if (uri == null) throw StateError('No learning media source');
    final target = await _target(media);
    await target.parent.create(recursive: true);
    final partial = File('${target.path}.part');
    try {
      final input = await _openMedia(uri, media);
      final sink = partial.openWrite();
      var written = 0;
      try {
        await sink.addStream(
          input.map((chunk) {
            if (stopped?.call() ?? false) throw const DownloadStopped();
            written += chunk.length;
            if (written > media.bytes) {
              throw const FormatException('Media exceeds catalog size');
            }
            return chunk;
          }),
        );
      } on Object {
        try {
          await sink.close();
        } on Object {
          // Closed already by the failure being reported.
        }
        rethrow;
      }
      await sink.close();
      if (written != media.bytes) {
        throw const FormatException('Incomplete episode download');
      }
      await partial.rename(target.path);
    } finally {
      if (await partial.exists()) await partial.delete();
    }
  }

  /// A small text file (subtitles): the saved copy when there is one,
  /// otherwise read from the server without saving it.
  Future<String> readText(LessonMedia media) async {
    final copy = await saved(media);
    if (copy != null) return copy.readAsString();
    final uri = source(media);
    if (uri == null) throw StateError('No learning media source');
    final bytes = <int>[];
    await for (final chunk in await _openMedia(uri, media)) {
      bytes.addAll(chunk);
      if (bytes.length > media.bytes) {
        throw const FormatException('Text exceeds catalog size');
      }
    }
    return utf8.decode(bytes);
  }

  Future<Stream<List<int>>> _openMedia(Uri uri, LessonMedia media) async {
    final request = http.Request('GET', uri)
      ..followRedirects = false
      ..headers['Accept'] = media.mimeType;
    final response = await _client.send(request).timeout(_timeout);
    final mime = response.headers['content-type']?.split(';').first.trim();
    if (response.statusCode != 200 ||
        (mime != media.mimeType && mime != 'application/octet-stream') ||
        (response.contentLength != null &&
            response.contentLength != media.bytes)) {
      await response.stream.listen(null).cancel();
      throw const FormatException('Unexpected episode response');
    }
    return response.stream.timeout(_timeout);
  }
}
