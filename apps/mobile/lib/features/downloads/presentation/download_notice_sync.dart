import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/collection_downloads.dart';
import '../../../core/content/download_notice.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../quran/data/mushaf_source.dart';
import '../../quran/data/offline_recitations.dart';

typedef _Download = ({
  String id,
  String label,
  int done,
  int total,
  bool percent,
  void Function() stop,
});

/// Keeps the download notification in step with the downloads the user
/// started: a Mushaf edition, a batch of recitations or episodes, or one
/// surah. The background Mushaf download stays silent.
class DownloadNoticeSync extends ConsumerStatefulWidget {
  const DownloadNoticeSync({required this.child, super.key});

  final Widget child;

  /// A download shorter than this shows nothing.
  static const settle = Duration(seconds: 1);

  /// Android drops notifications updated more often.
  static const every = Duration(seconds: 1);

  /// The notification removes itself when this stops coming (the app was
  /// closed or paused by the system), so it never shows a dead download.
  static const heartbeat = Duration(seconds: 30);

  @override
  ConsumerState<DownloadNoticeSync> createState() => _DownloadNoticeSyncState();
}

class _DownloadNoticeSyncState extends ConsumerState<DownloadNoticeSync> {
  final _stopping = <String>{};
  Timer? _next;
  Timer? _heartbeat;
  DownloadNotice? _shown;

  @override
  void initState() {
    super.initState();
    ref.read(downloadNoticesProvider).listen(_stopAll);
    ref.listenManual(mushafDownloadProvider, (_, _) => _changed());
    ref.listenManual(collectionDownloadsProvider, (_, _) => _changed());
    ref.listenManual(audioDownloadProvider, (_, _) => _changed());
  }

  String get _language => Localizations.localeOf(context).languageCode;

  List<_Download> _active() {
    final language = _language;
    final mushaf = ref.read(mushafDownloadProvider.notifier);
    final batch = ref.read(collectionDownloadsProvider);
    final surah = ref.read(audioDownloadProvider);
    final surahs = ref.read(audioDownloadProvider.notifier);
    return [
      for (final entry in ref.read(mushafDownloadProvider).values)
        if (entry.running && !mushaf.automatic(entry.source))
          (
            id: 'mushaf:${entry.source.name}',
            label: language == 'ar' ? entry.source.ar : entry.source.en,
            done: entry.saved,
            total: entry.source.pages,
            percent: false,
            stop: () => mushaf.stop(entry.source),
          ),
      if (batch != null && batch.running)
        (
          id: 'batch',
          label: batch.label,
          done: batch.completed,
          total: batch.total,
          percent: false,
          stop: ref.read(collectionDownloadsProvider.notifier).stop,
        )
      else if (surah != null)
        (
          id: 'surah',
          label: surahs.title ?? '',
          done: ((surah.progress ?? 0) * 100).floor(),
          total: surah.progress == null ? 0 : 100,
          percent: true,
          stop: surahs.stop,
        ),
    ];
  }

  void _stopAll() {
    if (!mounted) return;
    for (final download in _active()) {
      _stopping.add(download.id);
      download.stop();
    }
    _show();
  }

  void _changed() {
    if (!mounted) return;
    final ids = {for (final download in _active()) download.id};
    _stopping.retainAll(ids);
    if (ids.isEmpty) {
      _next?.cancel();
      _next = null;
      _hide();
      return;
    }
    _next ??= Timer(
      _shown == null ? DownloadNoticeSync.settle : DownloadNoticeSync.every,
      () {
        _next = null;
        _show();
      },
    );
  }

  void _hide() {
    _heartbeat?.cancel();
    _heartbeat = null;
    if (_shown == null) return;
    _shown = null;
    unawaited(ref.read(downloadNoticesProvider).hide());
  }

  void _show({bool again = false}) {
    if (!mounted) return;
    final active = _active();
    if (active.isEmpty) return _hide();
    final notice = _notice(active);
    if (!again && notice == _shown) return;
    _shown = notice;
    unawaited(
      ref
          .read(downloadNoticesProvider)
          .show(notice, route: AppRoutes.downloads),
    );
    _heartbeat ??= Timer.periodic(
      DownloadNoticeSync.heartbeat,
      (_) => _show(again: true),
    );
  }

  DownloadNotice _notice(List<_Download> active) {
    final language = _language;
    final arabic = language == 'ar';
    final number = decimalFormat(language).format;
    final going = [
      for (final download in active)
        if (!_stopping.contains(download.id)) download,
    ];
    if (going.isEmpty) {
      return (
        title: arabic ? 'جارٍ إيقاف التنزيل…' : 'Stopping the download…',
        text: arabic ? 'ما اكتمل يبقى على جهازك' : 'What is saved stays',
        done: 0,
        total: 0,
        stop: null,
      );
    }
    final stop = arabic ? 'إلغاء التنزيل' : 'Cancel download';
    String percent(int done, int total) =>
        '${number(done * 100 ~/ total)}${arabic ? '٪' : '%'}';
    if (going case [final one]) {
      return (
        title: arabic ? 'جارٍ تنزيل ${one.label}' : 'Downloading ${one.label}',
        text: one.total == 0
            ? ''
            : one.percent
            ? percent(one.done, one.total)
            : arabic
            ? '${number(one.done)} من ${number(one.total)}'
            : '${number(one.done)} of ${number(one.total)}',
        done: one.done,
        total: one.total,
        stop: stop,
      );
    }
    // Several at once: the average, since their units differ.
    final known = going.where((one) => one.total > 0);
    final done = known.isEmpty
        ? 0
        : known.fold(0, (sum, one) => sum + one.done * 100 ~/ one.total) ~/
              known.length;
    return (
      title: arabic
          ? 'جارٍ التنزيل: ${number(going.length)}'
          : 'Downloading: ${number(going.length)}',
      text: joinLabels(language, [for (final one in going) one.label]),
      done: done,
      total: known.isEmpty ? 0 : 100,
      stop: stop,
    );
  }

  @override
  void dispose() {
    _next?.cancel();
    _heartbeat?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
