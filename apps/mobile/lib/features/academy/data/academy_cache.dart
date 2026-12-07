/// The saved copy of the published Academy (manifest and verified parts) in
/// the app's support folder. Removing it never touches the learner's
/// progress, which lives in `academy_user.db`.
library;

import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../downloads/data/download_usage.dart';

class AcademyCache {
  AcademyCache(this._directory);

  final Future<Directory> Function() _directory;

  /// Cache files are `madar-academy-v2.json` and `madar-academy-part-*.json`.
  static const prefix = 'madar-academy';

  static bool isCacheFile(String name) =>
      name.startsWith(prefix) && name.endsWith('.json');

  Future<List<File>> _files() async {
    final root = await _directory();
    if (!await root.exists()) return const [];
    return [
      await for (final entry in root.list(followLinks: false))
        if (entry is File && isCacheFile(entry.uri.pathSegments.last)) entry,
    ];
  }

  Future<int> sizeBytes() async {
    var total = 0;
    for (final file in await _files()) {
      total += await file.length();
    }
    return total;
  }

  /// Deletes the saved copy. Returns how many files were removed.
  Future<int> clear() async {
    var removed = 0;
    for (final file in await _files()) {
      try {
        await file.delete();
        removed++;
      } on FileSystemException {
        // Already gone or locked: the next load replaces it anyway.
      }
    }
    return removed;
  }

  /// Deletes parts of older snapshots: every cached part not named in
  /// [keep] (names without the `.json` suffix). The manifest is kept.
  Future<int> pruneParts(Set<String> keep) async {
    var removed = 0;
    for (final file in await _files()) {
      final name = file.uri.pathSegments.last;
      if (!name.startsWith('$prefix-part-')) continue;
      if (keep.contains(name.substring(0, name.length - '.json'.length))) {
        continue;
      }
      try {
        await file.delete();
        removed++;
      } on FileSystemException {
        // Left for the next prune.
      }
    }
    return removed;
  }
}

final academyCacheProvider = Provider<AcademyCache>(
  (ref) => AcademyCache(ref.watch(downloadRootProvider)),
);

/// Size of the saved copy; refreshed after a clear or an update.
final academyCacheSizeProvider = FutureProvider.autoDispose<int>(
  (ref) => ref.watch(academyCacheProvider).sizeBytes(),
);
