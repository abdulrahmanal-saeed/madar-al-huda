import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/madar_surfaces.dart';
import '../application/app_updates.dart';
import 'app_update_widgets.dart';

export '../application/app_updates.dart'
    show AppUpdateStatus, PublishedAppUpdate;

class SettingsUpdates extends StatefulWidget {
  const SettingsUpdates({super.key, this.leading});

  /// Shown above the rows, only when there are any.
  final Widget? leading;

  @override
  State<SettingsUpdates> createState() => _SettingsUpdatesState();
}

class _SettingsUpdatesState extends State<SettingsUpdates> {
  late Future<AppUpdateStatus?> _status;
  late final AppLifecycleListener _lifecycle;
  bool _changingPermission = false;

  @override
  void initState() {
    super.initState();
    _status = checkAppUpdate();
    _lifecycle = AppLifecycleListener(onResume: _refresh);
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  void _refresh() {
    final status = checkAppUpdate();
    setState(() {
      _status = status;
    });
  }

  Future<void> _setNotifications(bool enabled, bool ar) async {
    setState(() => _changingPermission = true);
    try {
      final allowed = await updatesChannel.invokeMethod<bool>(
        'notifications',
        enabled,
      );
      if (mounted && enabled && allowed != true) {
        _message(
          ar
              ? 'اسمح بإشعارات مدار الهدى من إعدادات Android.'
              : 'Allow Madar Al-Huda notifications in Android settings.',
        );
      }
    } on PlatformException {
      if (mounted) {
        _message(
          ar ? 'تعذّر ضبط الإشعارات.' : 'Could not change notifications.',
        );
      }
    } finally {
      if (mounted) {
        setState(() => _changingPermission = false);
        _refresh();
      }
    }
  }

  void _message(String message) =>
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(message)));

  @override
  Widget build(BuildContext context) => FutureBuilder(
    future: _status,
    builder: (context, snapshot) {
      final status = snapshot.data;
      // Google Play updates the store build and sends its own notices.
      if (status == null || status.isPlay) return const SizedBox.shrink();
      final ar = Localizations.localeOf(context).languageCode == 'ar';
      final update = status.available;
      final notes = ar ? update?.arabicNotes : update?.englishNotes;
      return Column(
        children: [
          ?widget.leading,
          ListTile(
            leading: const MadarRowIcon(Icons.system_update_outlined),
            title: Text(ar ? 'تحديث التطبيق' : 'App update'),
            subtitle: Text(
              update != null
                  ? '${update.name}${notes?.isNotEmpty == true ? '\n$notes' : ''}'
                  : status.unreachable
                  ? (ar
                        ? 'تعذّر التحقق من التحديثات.'
                        : 'Could not check for updates.')
                  : (ar ? 'لا يوجد تحديث جديد.' : 'No update available.'),
            ),
            trailing: update == null
                ? IconButton(
                    icon: const Icon(Icons.refresh),
                    tooltip: ar ? 'تحقق من التحديثات' : 'Check for updates',
                    onPressed:
                        snapshot.connectionState == ConnectionState.waiting
                        ? null
                        : _refresh,
                  )
                : null,
          ),
          if (update != null)
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
              child: Align(
                alignment: AlignmentDirectional.centerStart,
                child: AppUpdateButton(status: status),
              ),
            ),
          SwitchListTile(
            secondary: const Icon(Icons.notifications_outlined),
            title: Text(ar ? 'إشعارات التحديثات' : 'Update notifications'),
            subtitle: Text(
              ar ? 'يتحقق Android من التحديثات دوريًا عندما يتاح الاتصال.' : 'Android checks periodically when an internet connection is available.',
            ),
            value: status.notifications,
            onChanged: _changingPermission
                ? null
                : (value) => _setNotifications(value, ar),
          ),
        ],
      );
    },
  );
}

/// The home notice uses the same channel and version-code check as Settings.
class HomeUpdateBanner extends StatefulWidget {
  const HomeUpdateBanner({super.key, this.check = checkAppUpdate});

  final Future<AppUpdateStatus?> Function() check;

  @override
  State<HomeUpdateBanner> createState() => _HomeUpdateBannerState();
}

class _HomeUpdateBannerState extends State<HomeUpdateBanner> {
  late Future<AppUpdateStatus?> _status;
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    _status = widget.check();
    _lifecycle = AppLifecycleListener(onResume: _refresh);
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  void _refresh() {
    final status = widget.check();
    setState(() {
      _status = status;
    });
  }

  @override
  Widget build(BuildContext context) => FutureBuilder(
    future: _status,
    builder: (context, snapshot) {
      final status = snapshot.data;
      final update = status?.available;
      if (snapshot.connectionState != ConnectionState.done ||
          status == null ||
          status.unreachable ||
          update == null) {
        return const SizedBox.shrink();
      }
      final ar = Localizations.localeOf(context).languageCode == 'ar';
      final theme = Theme.of(context);
      return Padding(
        padding: const EdgeInsets.only(bottom: 16),
        child: Card(
          color: theme.colorScheme.primaryContainer,
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  ar ? 'تحديث جديد متاح' : 'New update available',
                  style: theme.textTheme.titleMedium,
                ),
                Text(update.name),
                const SizedBox(height: 8),
                Text(
                  ar
                      ? 'يتوفر إصدار جديد من مدار الهدى. اضغط «تحديث الآن» ليتحدّث التطبيق من داخله.'
                      : 'A new version of Madar Al-Huda is available. Tap Update now to update from inside the app.',
                ),
                const SizedBox(height: 8),
                AppUpdateButton(status: status),
              ],
            ),
          ),
        ),
      );
    },
  );
}
