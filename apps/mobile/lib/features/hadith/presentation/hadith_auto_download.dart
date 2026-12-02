import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../data/hadith_app_data.dart';

/// Enabled by the phone app. Web and widget previews have no package cache.
final hadithAutoDownloadProvider = Provider<bool>((_) => false);

final hadithWifiProvider = Provider<Stream<bool> Function()>(
  (_) => _wifiChanges,
);

Stream<bool> _wifiChanges() async* {
  final connectivity = Connectivity();
  bool onWifi(List<ConnectivityResult> networks) =>
      networks.contains(ConnectivityResult.wifi);

  yield onWifi(await connectivity.checkConnectivity());
  yield* connectivity.onConnectivityChanged.map(onWifi).distinct();
}

/// Prepares published books for offline reading without blocking startup,
/// following the same app lifecycle as the Tajweed Mushaf download.
class HadithAutoDownload extends ConsumerStatefulWidget {
  const HadithAutoDownload({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<HadithAutoDownload> createState() => _HadithAutoDownloadState();
}

class _HadithAutoDownloadState extends ConsumerState<HadithAutoDownload> {
  StreamSubscription<bool>? _network;
  AppLifecycleListener? _lifecycle;
  Completer<void>? _stop;
  bool? _wifi;

  @override
  void initState() {
    super.initState();
    if (!ref.read(hadithAutoDownloadProvider)) return;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _watchNetwork();
    });
    _lifecycle = AppLifecycleListener(onResume: _watchNetwork);
  }

  void _watchNetwork() {
    unawaited(_network?.cancel());
    _wifi = null;
    _network = ref
        .read(hadithWifiProvider)()
        .listen(_onWifi, onError: (Object _) => _onWifi(false));
  }

  void _onWifi(bool wifi) {
    if (!mounted || wifi == _wifi) return;
    _wifi = wifi;
    if (wifi) {
      unawaited(_download());
    } else {
      _cancelDownload();
    }
  }

  Future<void> _download() async {
    if (_stop != null) return;
    final stop = Completer<void>();
    _stop = stop;
    try {
      await ref.read(hadithDownloadsProvider.notifier).syncAvailable(stop);
    } on Object {
      // The next Wi-Fi connection or app resume retries the missing books.
    } finally {
      _stop = null;
      if (mounted && _wifi == true && stop.isCompleted) unawaited(_download());
    }
  }

  void _cancelDownload() {
    final stop = _stop;
    if (stop != null && !stop.isCompleted) stop.complete();
  }

  @override
  void dispose() {
    _lifecycle?.dispose();
    unawaited(_network?.cancel());
    _cancelDownload();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
