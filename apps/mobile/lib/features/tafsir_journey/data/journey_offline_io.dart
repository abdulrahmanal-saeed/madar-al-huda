import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

import '../domain/journey_content.dart';
import '../domain/journey_progress.dart';
import 'journey_offline.dart';

JourneyOffline createJourneyOffline(Ref ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return JourneyDeviceFiles(getApplicationSupportDirectory, client);
}

class JourneyDeviceFiles implements JourneyOffline {
  JourneyDeviceFiles(this.directory, this.client, {DateTime Function()? now})
    : clock = now ?? DateTime.now;

  final Future<Directory> Function() directory;
  final http.Client client;
  final DateTime Function() clock;
  static const _offlineWindow = Duration(days: 7);
  static const _timeout = Duration(seconds: 30);
  final _unitWrites = <int, Future<void>>{};
  final _mediaWrites = <String, Future<void>>{};

  @override
  bool get available => true;

  Future<File> _unit(int order) async {
    if (order < 1 || order > journeyUnitCount) throw ArgumentError.value(order);
    return File(
      '${(await directory()).path}/tafsir-journey-v1/${journeyUnitId(order)}.json',
    );
  }

  @override
  Future<String?> read(int order) async {
    try {
      final file = await _unit(order);
      if (!await file.exists()) return null;
      if (clock().difference(await file.lastModified()) > _offlineWindow ||
          await file.length() > JourneyUnitContent.maxBytes) {
        await remove(order);
        return null;
      }
      return await file.readAsString();
    } on FileSystemException {
      return null;
    }
  }

  @override
  Future<void> remove(int order) async {
    await _unitWrites[order];
    final target = await _unit(order);
    if (await target.exists()) await target.delete();
  }

  @override
  Future<void> save(int order, String json) {
    // Defense in depth: private documents never go to disk.
    final value = jsonDecode(json);
    if (value is! Map ||
        value['visibility'] != 'published' ||
        value['offlineLicensed'] != true ||
        value['editorial'] != 'approved' ||
        value['rights'] != 'cleared' ||
        value['id'] != journeyUnitId(order) ||
        utf8.encode(json).length > JourneyUnitContent.maxBytes) {
      throw const FormatException(
        'This Journey unit is not licensed for download',
      );
    }
    final previous = _unitWrites[order] ?? Future<void>.value();
    final pending = previous.then((_) async {
      final target = await _unit(order);
      await target.parent.create(recursive: true);
      final staged = File('${target.path}.part');
      try {
        await staged.writeAsString(json, flush: true);
        await staged.rename(target.path);
        await target.setLastModified(clock());
      } finally {
        if (await staged.exists()) await staged.delete();
      }
    });
    final drained = pending.then<void>(
      (_) {},
      onError: (Object _, StackTrace _) {},
    );
    _unitWrites[order] = drained;
    return pending.whenComplete(() {
      if (identical(_unitWrites[order], drained)) _unitWrites.remove(order);
    });
  }

  Future<File> _media(JourneyMedia item) async {
    if (!RegExp(r'^[a-f0-9]{64}
    return File(
      '${(await directory()).path}/tafsir-journey-v1/media/${item.digest}.${item.video ? 'mp4' : 'mp3'}',
    );
  }

  @override
  Future<Uri?> mediaFile(JourneyMedia media) async {
    if (!media.offlineLicensed) return null;
    try {
      final file = await _media(media);
      if (!await file.exists()) return null;
      if (clock().difference(await file.lastModified()) > _offlineWindow ||
          await file.length() != media.bytes ||
          (await sha256.bind(file.openRead()).first).toString() !=
              media.digest) {
        await file.delete();
        return null;
      }
      return file.uri;
    } on FileSystemException {
      return null;
    }
  }

  @override
  Future<void> removeMedia(JourneyMedia media) async {
    final pending = _mediaWrites[media.digest];
    if (pending != null) {
      try {
        await pending;
      } on Exception {
        // A failed download may still be removed.
      }
    }
    final file = await _media(media);
    if (await file.exists()) await file.delete();
  }

  @override
  Future<void> saveMedia(JourneyMedia media) => _mediaWrites.putIfAbsent(
    media.digest,
    () => _download(media).whenComplete(() {
      _mediaWrites.remove(media.digest);
    }),
  );

  Future<void> _download(JourneyMedia media) async {
    if (!media.offlineLicensed) {
      throw const FormatException('This media is not licensed for download');
    }
    if (await mediaFile(media) != null) return;
    final request = http.Request('GET', media.url)..followRedirects = false;
    final response = await client.send(request).timeout(_timeout);
    final mime = response.headers['content-type']?.split(';').first.trim();
    if (response.statusCode != 200 ||
        mime != (media.video ? 'video/mp4' : 'audio/mpeg') ||
        (response.contentLength != null &&
            response.contentLength != media.bytes)) {
      await response.stream.listen(null).cancel();
      throw const FormatException('Unexpected Tafsir Journey media response');
    }
    final target = await _media(media);
    await target.parent.create(recursive: true);
    final staged = File('${target.path}.part');
    var written = 0;
    try {
      final sink = staged.openWrite();
      try {
        await sink.addStream(
          response.stream.timeout(_timeout).map((chunk) {
            written += chunk.length;
            if (written > media.bytes) {
              throw const FormatException('Media exceeded its declared size');
            }
            return chunk;
          }),
        );
      } finally {
        await sink.close();
      }
      if (written != media.bytes ||
          (await sha256.bind(staged.openRead()).first).toString() !=
              media.digest) {
        throw const FormatException('Media failed its integrity check');
      }
      await staged.rename(target.path);
      await target.setLastModified(clock());
    } finally {
      if (await staged.exists()) await staged.delete();
    }
  }
}
).hasMatch(item.digest)) {
      throw const FormatException('Invalid media digest');
    }
    return File(
      '${(await directory()).path}/tafsir-journey-v1/media/${item.digest}.${item.video ? 'mp4' : 'mp3'}',
    );
  }

  @override
  Future<Uri?> mediaFile(JourneyMedia media) async {
    if (!media.offlineLicensed) return null;
    try {
      final file = await _media(media);
      if (!await file.exists()) return null;
      if (clock().difference(await file.lastModified()) > _offlineWindow ||
          await file.length() != media.bytes ||
          (await sha256.bind(file.openRead()).first).toString() !=
              media.digest) {
        await file.delete();
        return null;
      }
      return file.uri;
    } on FileSystemException {
      return null;
    }
  }

  @override
  Future<void> removeMedia(JourneyMedia media) async {
    final pending = _mediaWrites[media.digest];
    if (pending != null) {
      try {
        await pending;
      } on Exception {
        // A failed download may still be removed.
      }
    }
    final file = await _media(media);
    if (await file.exists()) await file.delete();
  }

  @override
  Future<void> saveMedia(JourneyMedia media) => _mediaWrites.putIfAbsent(
    media.digest,
    () => _download(media).whenComplete(() {
      _mediaWrites.remove(media.digest);
    }),
  );

  Future<void> _download(JourneyMedia media) async {
    if (!media.offlineLicensed)
      throw const FormatException('This media is not licensed for download');
    if (await mediaFile(media) != null) return;
    final request = http.Request('GET', media.url)..followRedirects = false;
    final response = await client.send(request).timeout(_timeout);
    final mime = response.headers['content-type']?.split(';').first.trim();
    if (response.statusCode != 200 ||
        mime != (media.video ? 'video/mp4' : 'audio/mpeg') ||
        (response.contentLength != null &&
            response.contentLength != media.bytes)) {
      await response.stream.listen(null).cancel();
      throw const FormatException('Unexpected Tafsir Journey media response');
    }
    final target = await _media(media);
    await target.parent.create(recursive: true);
    final staged = File('${target.path}.part');
    var written = 0;
    try {
      final sink = staged.openWrite();
      try {
        await sink.addStream(
          response.stream.timeout(_timeout).map((chunk) {
            written += chunk.length;
            if (written > media.bytes)
              throw const FormatException('Media exceeded its declared size');
            return chunk;
          }),
        );
      } finally {
        await sink.close();
      }
      if (written != media.bytes ||
          (await sha256.bind(staged.openRead()).first).toString() !=
              media.digest) {
        throw const FormatException('Media failed its integrity check');
      }
      await staged.rename(target.path);
      await target.setLastModified(clock());
    } finally {
      if (await staged.exists()) await staged.delete();
    }
  }
}
