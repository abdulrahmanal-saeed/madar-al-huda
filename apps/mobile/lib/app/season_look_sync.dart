import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../core/config/m3_config_controller.dart';
import '../core/config/season_look.dart';
import '../features/settings/application/settings_controller.dart';
import 'season_view.dart';

/// Takes the coming season looks to the phone. The default does nothing, so
/// tests and other platforms never touch the launcher; `main` installs
/// [PhoneSeasonLooks] on Android.
final seasonLookTargetProvider = Provider<SeasonLookTarget>(
  (_) => const NoSeasonLooks(),
);

abstract interface class SeasonLookTarget {
  Future<void> plan(List<SeasonLookRun> runs);
}

final class NoSeasonLooks implements SeasonLookTarget {
  const NoSeasonLooks();

  @override
  Future<void> plan(List<SeasonLookRun> runs) async {}
}

/// `SeasonLooks.kt` keeps the days and applies them while the app is not on
/// screen, with no connection.
final class PhoneSeasonLooks implements SeasonLookTarget {
  const PhoneSeasonLooks();

  static const _channel = MethodChannel('madar/season_look');

  @override
  Future<void> plan(List<SeasonLookRun> runs) =>
      _channel.invokeMethod<void>('plan', [
        for (final run in runs)
          {
            'from': run.from,
            'to': run.to,
            'icon': run.icon,
            'widgets': run.widgets,
          },
      ]);
}

/// The days of the published configuration, or null while there is nothing to
/// say: a private preview, or a start on which no published configuration has
/// been read yet. The phone then keeps what it was told before.
final seasonLookPlanProvider = Provider<List<SeasonLookRun>?>((ref) {
  final config = ref.watch(m3ConfigControllerProvider);
  if (config.isPreview) return null;
  // A reader without seasonal decorations keeps the original icon too.
  if (!ref.watch(
    settingsControllerProvider.select((s) => s.seasonalDecorations),
  )) {
    return const [];
  }
  if (config.source == M3ConfigSource.bundled) return null;
  return seasonLookRuns(config.runtime, ref.watch(localDayProvider));
});

class SeasonLookSync extends ConsumerStatefulWidget {
  const SeasonLookSync({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<SeasonLookSync> createState() => _SeasonLookSyncState();
}

class _SeasonLookSyncState extends ConsumerState<SeasonLookSync> {
  String? _sent;

  Future<void> _send(SeasonLookTarget target, List<SeasonLookRun> runs) async {
    final what = '$runs';
    if (what == _sent) return;
    _sent = what;
    try {
      await target.plan(runs);
    } on Object catch (error, stack) {
      _sent = null;
      FlutterError.reportError(
        FlutterErrorDetails(exception: error, stack: stack),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final target = ref.watch(seasonLookTargetProvider);
    if (target is! NoSeasonLooks) {
      final runs = ref.watch(seasonLookPlanProvider);
      if (runs != null) unawaited(_send(target, runs));
    }
    return widget.child;
  }
}
