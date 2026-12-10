import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../application/tafsir_providers.dart';

/// Enabled by the phone app. Web and widget previews have no package cache.
final tafsirAutoDownloadProvider = Provider<bool>((_) => false);

final tafsirWifiProvider = Provider<Stream<bool> Function()>(
  (_) => _wifiChanges,
);

Stream<bool> _wifiChanges() async* {
  final connectivity = Connectivity();
  bool onWifi(List<ConnectivityResult> networks) =>
      networks.contains(ConnectivityResult.wifi);

  yield onWifi(await connectivity.checkConnectivity());
  yield* connectivity.onConnectivityChanged.map(onWifi).distinct();
}

/// Downloads the published tafsir books for offline reading without blocking
/// startup, on Wi-Fi only. Losing Wi-Fi cancels the request in flight; the next
/// Wi-Fi connection or app resume continues from the partial file.
class TafsirAutoDownload extends ConsumerStatefulWidget {
  const TafsirAutoDownload({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<TafsirAutoDownload> createState() => _TafsirAutoDownloadState();
}

class _TafsirAutoDownloadState extends ConsumerState<TafsirAutoDownload> {
  StreamSubscription<bool>? _network;
  AppLifecycleListener? _lifecycle;
  Completer<void>? _stop;
  bool? _wifi;

  @override
  void initState() {
    super.initState();
    if (!ref.read(tafsirAutoDownloadProvider)) return;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _watchNetwork();
    });
    _lifecycle = AppLifecycleListener(onResume: _watchNetwork);
  }

  void _watchNetwork() {
    unawaited(_network?.cancel());
    _wifi = null;
    _network = ref
        .read(tafsirWifiProvider)()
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
      await ref.read(tafsirDownloadsProvider.notifier).syncAvailable(stop);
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
