import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/app_settings.dart';
import 'academy_cache.dart';
import 'academy_data.dart';

typedef AcademyDownloadState = ({int saved, int total, bool busy, bool failed});

final academyDownloadProvider =
    NotifierProvider<AcademyDownload, AcademyDownloadState>(
      AcademyDownload.new,
    );

/// Explicit, resumable download. Only the current group can finish after a
/// cancellation. Validated lessons are reused on retry, including those read
/// before the full download was started.
class AcademyDownload extends Notifier<AcademyDownloadState> {
  bool _cancelled = false;

  @override
  AcademyDownloadState build() =>
      (saved: 0, total: 0, busy: false, failed: false);

  void cancel() => _cancelled = true;

  Future<void> start() async {
    if (state.busy || !ref.read(appSettingsProvider).academyEnabled) return;
    final reader = ref.read(academyReaderProvider);
    _cancelled = false;
    var saved = 0;
    var total = 0;
    var failed = false;
    void report(bool busy) {
      if (ref.mounted) {
        state = (saved: saved, total: total, busy: busy, failed: failed);
      }
    }

    report(true);
    try {
      final index = await reader.outline(download: true);
      final ids = index.lessons.keys.toList();
      total = ids.length;
      if (total == 0) throw const FormatException('Empty Academy');
      if (ref.mounted &&
          ref.read(academyCatalogProvider.exists) &&
          ref.read(academyCatalogProvider).asData?.value.outlineVersion !=
              index.outlineVersion) {
        ref.invalidate(academyCatalogProvider);
      }
      report(true);
      for (var i = 0; i < total; i += 4) {
        if (!ref.mounted ||
            _cancelled ||
            !ref.read(appSettingsProvider).academyEnabled) {
          break;
        }
        await Future.wait(
          ids.skip(i).take(4).map((id) async {
            await reader.lesson(index, id, download: true);
            saved++;
            report(true);
          }),
        );
      }
    } on Object {
      failed = true;
    } finally {
      if (ref.mounted) {
        ref.invalidate(academyCacheSizeProvider);
        report(false);
      }
    }
  }
}
