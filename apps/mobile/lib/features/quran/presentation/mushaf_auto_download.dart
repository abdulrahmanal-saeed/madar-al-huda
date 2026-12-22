import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../data/mushaf_source.dart';

/// Whether the default Mushaf downloads itself in the background. Off by
/// default (tests, the web); `main` turns it on for the phone app.
final mushafAutoDownloadProvider = Provider<bool>((_) => false);

/// Saves the default Mushaf (Tajweed) on the phone over Wi-Fi, a little
/// after start-up, resuming where it stopped on earlier launches. Mobile
/// data is never used for it; the download center can still start it.
class MushafAutoDownload extends ConsumerStatefulWidget {
  const MushafAutoDownload({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<MushafAutoDownload> createState() => _MushafAutoDownloadState();
}

class _MushafAutoDownloadState extends ConsumerState<MushafAutoDownload> {
  Timer? _start;
  StreamSubscription<List<ConnectivityResult>>? _network;

  static bool _wifi(List<ConnectivityResult> results) =>
      results.contains(ConnectivityResult.wifi) ||
      results.contains(ConnectivityResult.ethernet);

  @override
  void initState() {
    super.initState();
    if (!ref.read(mushafAutoDownloadProvider)) return;
    _start = Timer(const Duration(seconds: 20), _begin);
  }

  Future<void> _begin() async {
    final connectivity = Connectivity();
    try {
      if (_wifi(await connectivity.checkConnectivity())) _download();
      _network = connectivity.onConnectivityChanged.listen((results) {
        final downloads = ref.read(mushafDownloadProvider.notifier);
        const source = MushafSource.tajweed;
        if (_wifi(results)) {
          _download();
        } else if (downloads.running(source)) {
          downloads.pause(source);
        }
      });
    } on Object {
      // No connectivity information: leave it to the download center.
    }
  }

  void _download() {
    if (!mounted) return;
    unawaited(
      ref
          .read(mushafDownloadProvider.notifier)
          .start(MushafSource.tajweed, automatic: true),
    );
  }

  @override
  void dispose() {
    _start?.cancel();
    unawaited(_network?.cancel());
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
