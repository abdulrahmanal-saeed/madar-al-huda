import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show ProviderListenable;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/managed_library.dart';
import '../../articles/data/article_catalog.dart';
import '../../fiqh/data/fiqh_catalog.dart';
import '../../learning/data/episode_texts.dart';
import '../../learning/data/prophet_stories.dart';

/// Whether the library's reading keeps itself on the device. Off by default
/// (tests, the web, which has no file cache); `main` turns it on for the app.
final libraryTextsSyncProvider = Provider<bool>((_) => false);

/// Keeps everything the library has to read on the phone, so it opens
/// offline: the library feed (Divine Names, sections and seasons), the
/// stories catalog, every article and fiqh issue, and the written text of
/// every episode. It runs a little after start-up and again when the app
/// returns after [_every]; each feed is cached by the loader itself and
/// unchanged ones cost the server a 304.
class LibraryTextsSync extends ConsumerStatefulWidget {
  const LibraryTextsSync({
    required this.child,
    this.online = _online,
    super.key,
  });

  final Widget child;

  /// False only when the phone reports no network at all.
  final Future<bool> Function() online;

  static Future<bool> _online() async {
    try {
      final network = await Connectivity().checkConnectivity();
      return network.isEmpty ||
          network.any((result) => result != ConnectivityResult.none);
    } on Object {
      // Unknown: try anyway; failures only leave the last copies in place.
      return true;
    }
  }

  @override
  ConsumerState<LibraryTextsSync> createState() => _LibraryTextsSyncState();
}

class _LibraryTextsSyncState extends ConsumerState<LibraryTextsSync> {
  static const _every = Duration(hours: 12);
  static const _parallel = 4;

  Timer? _start;
  AppLifecycleListener? _lifecycle;
  DateTime? _lastRun;
  bool _running = false;

  @override
  void initState() {
    super.initState();
    if (!ref.read(libraryTextsSyncProvider)) return;
    _start = Timer(const Duration(seconds: 8), _run);
    _lifecycle = AppLifecycleListener(
      onResume: () {
        final last = _lastRun;
        if (last == null || DateTime.now().difference(last) >= _every) _run();
      },
    );
  }

  /// Waits for [provider]'s value, keeping it alive meanwhile.
  Future<T> _load<T>(ProviderListenable<Future<T>> provider) async {
    final subscription = ref.listenManual(provider, (_, _) {});
    try {
      return await subscription.read();
    } finally {
      subscription.close();
    }
  }

  Future<void> _run() async {
    if (_running || !mounted || !await widget.online()) return;
    _running = true;
    try {
      await Future.wait<Object?>([
        _load(managedLibraryProvider.future),
        _load(articleCatalogProvider.future),
        _load(fiqhCatalogProvider.future),
        _load(prophetStoriesProvider.future),
      ]);
      final keys = [
        for (final key in (await _load(episodeTextIndexProvider.future)).keys)
          if (key.lastIndexOf(':') case final colon when colon > 0)
            if (int.tryParse(key.substring(colon + 1)) case final episode?)
              (series: key.substring(0, colon), episode: episode),
      ];
      for (var i = 0; i < keys.length && mounted; i += _parallel) {
        await Future.wait([
          for (final key in keys.skip(i).take(_parallel))
            _load(episodeTextProvider(key).future),
        ]);
      }
      _lastRun = DateTime.now();
    } on Object {
      // Offline or a server problem: the next start or resume tries again.
    } finally {
      _running = false;
    }
  }

  @override
  void dispose() {
    _start?.cancel();
    _lifecycle?.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
