import 'dart:async';
import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/storage/storage_providers.dart';
import '../application/app_updates.dart';

final appUpdateInstallerProvider = Provider<AppUpdateInstaller>(
  (_) => AppUpdateInstaller(),
);

/// «Update now» for any build: shows the download progress and what to do
/// when Android first asks to allow installs from the app.
class AppUpdateButton extends ConsumerStatefulWidget {
  const AppUpdateButton({
    required this.status,
    this.expanded = false,
    super.key,
  });

  final AppUpdateStatus status;

  /// Full width, for the forced-update screen.
  final bool expanded;

  @override
  ConsumerState<AppUpdateButton> createState() => _AppUpdateButtonState();
}

class _AppUpdateButtonState extends ConsumerState<AppUpdateButton> {
  bool _busy = false;
  double? _progress;
  String? _message;

  Future<void> _update() async {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    setState(() {
      _busy = true;
      _progress = null;
      _message = null;
    });
    final outcome = await ref
        .read(appUpdateInstallerProvider)
        .update(
          widget.status,
          onProgress: (value) {
            if (mounted) setState(() => _progress = value);
          },
        );
    if (!mounted) return;
    setState(() {
      _busy = false;
      _message = switch (outcome) {
        AppUpdateOutcome.needsPermission =>
          ar
              ? 'فعّل «السماح من هذا المصدر» لمدار الهدى، ثم ارجع واضغط تحديث مرة أخرى.'
              : 'Allow installs from Madar Al-Huda, then come back and tap Update again.',
        AppUpdateOutcome.failed =>
          ar
              ? 'تعذّر التحديث. تحقق من الاتصال وحاول مرة أخرى.'
              : 'The update failed. Check your connection and try again.',
        _ => null,
      };
    });
  }

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final theme = Theme.of(context);
    final label = _busy
        ? (_progress == null
              ? (ar ? 'جارٍ التحديث…' : 'Updating…')
              : '${ar ? 'جارٍ التنزيل' : 'Downloading'} ${(_progress! * 100).clamp(0, 100).round()}%')
        : (ar ? 'تحديث الآن' : 'Update now');
    final button = FilledButton.icon(
      key: const Key('app-update-now'),
      style: widget.expanded
          ? FilledButton.styleFrom(minimumSize: const Size.fromHeight(52))
          : null,
      onPressed: _busy ? null : _update,
      icon: _busy
          ? SizedBox.square(
              dimension: 18,
              child: CircularProgressIndicator(
                strokeWidth: 2,
                value: _progress,
              ),
            )
          : const Icon(Icons.system_update_outlined),
      label: Text(label),
    );
    return Column(
      crossAxisAlignment: widget.expanded
          ? CrossAxisAlignment.stretch
          : CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        button,
        if (_busy && _progress != null) ...[
          const SizedBox(height: 8),
          LinearProgressIndicator(value: _progress),
        ],
        if (_message case final message?) ...[
          const SizedBox(height: 8),
          Text(
            message,
            key: const Key('app-update-message'),
            style: theme.textTheme.bodySmall?.copyWith(
              color: theme.colorScheme.error,
            ),
          ),
        ],
      ],
    );
  }
}

/// Blocks the app while the installed version is below the lowest one the
/// dashboard allows, until it is updated. The last known minimum is kept,
/// so going offline does not skip a required update.
class AppUpdateGate extends ConsumerStatefulWidget {
  const AppUpdateGate({
    required this.child,
    this.check = checkAppUpdate,
    super.key,
  });

  final Widget child;
  final Future<AppUpdateStatus?> Function() check;

  static const minimumKey = 'app.updateMinimum.v1';

  @override
  ConsumerState<AppUpdateGate> createState() => _AppUpdateGateState();
}

class _AppUpdateGateState extends ConsumerState<AppUpdateGate> {
  AppUpdateStatus? _status;
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    unawaited(_refresh());
    _lifecycle = AppLifecycleListener(onResume: _refresh);
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  Future<void> _refresh() async {
    final status = await widget.check();
    if (!mounted || status == null) return;
    final store = ref.read(keyValueStoreProvider);
    var effective = status;
    try {
      if (status.unreachable) {
        // Offline: keep enforcing what the server last required.
        final saved = jsonDecode(
          store.getString(AppUpdateGate.minimumKey) ?? '{}',
        );
        if (saved is Map && saved['channel'] == status.channel) {
          final minimum = saved['minimum'];
          if (minimum is int) {
            effective = AppUpdateStatus(
              status.channel,
              status.notifications,
              null,
              true,
              installed: status.installed,
              minimumCode: minimum,
            );
          }
        }
      } else {
        await store.setString(
          AppUpdateGate.minimumKey,
          jsonEncode({
            'channel': status.channel,
            'minimum': status.minimumCode,
          }),
        );
      }
    } on Object {
      // Storage problems never block the app.
    }
    if (mounted) setState(() => _status = effective);
  }

  @override
  Widget build(BuildContext context) {
    final status = _status;
    if (status == null || !status.forced) return widget.child;
    return ForcedUpdateScreen(status: status, onRetry: _refresh);
  }
}

class ForcedUpdateScreen extends StatelessWidget {
  const ForcedUpdateScreen({required this.status, this.onRetry, super.key});

  final AppUpdateStatus status;
  final Future<void> Function()? onRetry;

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final release = status.available;
    final notes = release == null
        ? ''
        : (ar ? release.arabicNotes : release.englishNotes).trim();
    // Without a connection a sideloaded build cannot download its update.
    final canUpdate = status.isPlay || release != null;
    return PopScope(
      canPop: false,
      child: Scaffold(
        key: const Key('forced-update'),
        body: SafeArea(
          child: Center(
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(24),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 420),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Center(
                      child: Container(
                        width: 88,
                        height: 88,
                        decoration: BoxDecoration(
                          color: scheme.primaryContainer,
                          shape: BoxShape.circle,
                        ),
                        child: Icon(
                          Icons.system_update_outlined,
                          size: 44,
                          color: scheme.onPrimaryContainer,
                        ),
                      ),
                    ),
                    const SizedBox(height: 24),
                    Text(
                      ar ? 'تحديث مطلوب' : 'Update required',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.headlineSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: 12),
                    Text(
                      ar
                          ? 'يتوفر إصدار جديد من مدار الهدى لا بد منه لمتابعة استخدام التطبيق. التحديث سريع، وتبقى بياناتك وإعداداتك كما هي.'
                          : 'A new version of Madar Al-Huda is needed to keep using the app. It only takes a moment, and your data and settings stay as they are.',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodyLarge?.copyWith(height: 1.6),
                    ),
                    if (release != null) ...[
                      const SizedBox(height: 16),
                      Card(
                        margin: EdgeInsets.zero,
                        color: scheme.surfaceContainerLow,
                        child: Padding(
                          padding: const EdgeInsets.all(16),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                release.name,
                                textDirection: TextDirection.ltr,
                                style: theme.textTheme.titleSmall,
                              ),
                              if (notes.isNotEmpty) ...[
                                const SizedBox(height: 6),
                                Text(notes),
                              ],
                            ],
                          ),
                        ),
                      ),
                    ],
                    const SizedBox(height: 24),
                    if (canUpdate)
                      AppUpdateButton(status: status, expanded: true)
                    else ...[
                      Text(
                        ar
                            ? 'اتصل بالإنترنت لتنزيل التحديث.'
                            : 'Connect to the internet to download the update.',
                        textAlign: TextAlign.center,
                      ),
                      const SizedBox(height: 12),
                      OutlinedButton.icon(
                        key: const Key('forced-update-retry'),
                        onPressed: onRetry,
                        icon: const Icon(Icons.refresh),
                        label: Text(ar ? 'إعادة المحاولة' : 'Try again'),
                      ),
                    ],
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
