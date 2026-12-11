import 'dart:convert';

import '../domain/journey_content.dart';
import 'journey_offline.dart';
import 'journey_repository.dart';

String journeyDownloadSize(int bytes) {
  if (bytes >= 1024 * 1024) {
    return '${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB';
  }
  if (bytes >= 1024) return '${(bytes / 1024).toStringAsFixed(1)} KB';
  return '$bytes B';
}

class JourneyDownloadPlan {
  const JourneyDownloadPlan(this.text, this.media, this.unavailable);

  final Map<int, String> text;
  final List<JourneyMedia> media;
  final int unavailable;

  int get files => text.length + media.length;
  int get bytes =>
      text.values.fold(0, (total, json) => total + utf8.encode(json).length) +
      media.fold(0, (total, item) => total + item.bytes);

  static Future<JourneyDownloadPlan> prepare(
    JourneyRepository repository,
    JourneyOffline storage,
    Iterable<JourneyQuery> selection, {
    required String language,
    required bool includeMedia,
  }) async {
    if (!repository.configured ||
        repository.mode != JourneyVisibility.published ||
        !storage.available) {
      throw const FormatException('Journey downloads are unavailable');
    }
    final text = <int, String>{};
    final media = <(String, bool), JourneyMedia>{};
    var unavailable = 0;
    for (final query in selection) {
      try {
        final unit = await repository.read(query);
        if (unit == null || !unit.content.canDownload) {
          unavailable++;
          continue;
        }
        if (await storage.read(query.order) != unit.json) {
          text[query.order] = unit.json;
        } else {
          // Already saved and just confirmed by the server.
          await storage.confirm(query.order, unit.json, unit.content.media);
        }
        if (includeMedia) {
          for (final item in unit.content.media) {
            final key = (item.digest, item.video);
            if (item.offlineLicensed &&
                item.language == language &&
                !media.containsKey(key) &&
                await storage.mediaFile(item) == null) {
              media[key] = item;
            }
          }
        }
      } on Exception {
        unavailable++;
      }
    }
    return JourneyDownloadPlan(
      Map.unmodifiable(text),
      List.unmodifiable(media.values),
      unavailable,
    );
  }

  Future<int> save(JourneyOffline storage) async {
    var failed = 0;
    for (final MapEntry(key: order, value: json) in text.entries) {
      try {
        await storage.save(order, json);
      } on Exception {
        failed++;
      }
    }
    for (final item in media) {
      try {
        await storage.saveMedia(item);
      } on Exception {
        failed++;
      }
    }
    return failed;
  }
}
