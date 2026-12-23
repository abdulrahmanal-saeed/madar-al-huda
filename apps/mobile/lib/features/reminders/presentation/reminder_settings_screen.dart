import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../journeys/application/journeys_catalog.dart';
import '../../worship/application/worship_location.dart';
import '../application/reminder_settings_controller.dart';
import '../data/reminder_scheduler.dart';
import '../domain/reminder_settings.dart';
import 'reminder_settings_sections.dart';

/// Opt-in reminders: prayer times, remembrance and supplications.
class ReminderSettingsScreen extends ConsumerStatefulWidget {
  const ReminderSettingsScreen({super.key});

  @override
  ConsumerState<ReminderSettingsScreen> createState() =>
      _ReminderSettingsScreenState();
}

class _ReminderSettingsScreenState
    extends ConsumerState<ReminderSettingsScreen> {
  ReminderPermissions? _permissions;
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    unawaited(_refreshPermissions());
    // Returning from Android settings may have changed a permission.
    _lifecycle = AppLifecycleListener(onResume: _refreshPermissions);
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  Future<void> _refreshPermissions() async {
    final permissions = await ref.read(reminderSchedulerProvider).permissions();
    if (mounted) setState(() => _permissions = permissions);
  }

  /// Saves [next]; the first reminder turned on asks for permission.
  Future<void> _change(ReminderSettings next) async {
    final current = ref.read(reminderSettingsProvider);
    final controller = ref.read(reminderSettingsProvider.notifier);
    if (next.anyEnabled &&
        (!current.anyEnabled || _permissions?.notifications == false)) {
      await ref.read(reminderSchedulerProvider).requestNotifications();
      await _refreshPermissions();
    }
    try {
      await controller.update(next);
    } on Object {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(context.l10n.localSaveFailed)));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final settings = ref.watch(reminderSettingsProvider);
    final location = ref.watch(worshipLocationProvider);
    final permissions = _permissions;

    return Scaffold(
      appBar: AppBar(title: Text(l10n.remindersTitle)),
      body: ListView(
        padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                Text(l10n.remindersIntro, style: theme.textTheme.bodyMedium),
                if (location.point == null)
                  _Notice(
                    icon: Icons.location_off_outlined,
                    text: l10n.remindersNeedsLocation,
                  ),
                if (settings.anyEnabled &&
                    permissions != null &&
                    !permissions.notifications)
                  _Notice(
                    icon: Icons.notifications_off_outlined,
                    text: l10n.remindersPermissionDenied,
                  ),
                if (settings.anyEnabled &&
                    permissions != null &&
                    permissions.notifications &&
                    !permissions.exactAlarms)
                  _Notice(
                    icon: Icons.alarm_outlined,
                    text: l10n.remindersExactAlarm,
                    action: TextButton(
                      onPressed: () async {
                        await ref
                            .read(reminderSchedulerProvider)
                            .requestExactAlarms();
                        await _refreshPermissions();
                      },
                      child: Text(l10n.remindersExactAlarmAllow),
                    ),
                  ),
                if (settings.anyEnabled)
                  _Notice(
                    icon: Icons.volume_up_outlined,
                    text: Localizations.localeOf(context).languageCode == 'ar'
                        ? 'التذكيرات تستخدم مستوى صوت المنبّه، والأذان حسب اختيارك في «الأذان والهاتف صامت». وكلها تحترم إعدادات عدم الإزعاج. السماح بالمنبّهات الدقيقة مطلوب لبدء التسجيل الكامل في الخلفية.'
                        : 'Reminders use alarm volume, and the adhan follows your choice for a silent phone. All follow Do Not Disturb settings. Exact alarm access lets full recordings start in the background.',
                  ),
                ReminderSettingsSections(
                  settings: settings,
                  onChanged: _change,
                  showJourneys:
                      journeysHomeEnabled &&
                      ref.watch(journeyCatalogProvider).isNotEmpty,
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _Notice extends StatelessWidget {
  const _Notice({required this.icon, required this.text, this.action});

  final IconData icon;
  final String text;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.md),
      child: Card(
        color: scheme.secondaryContainer,
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Row(
            children: [
              Icon(icon, color: scheme.onSecondaryContainer),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Text(
                  text,
                  style: TextStyle(color: scheme.onSecondaryContainer),
                ),
              ),
              ?action,
            ],
          ),
        ),
      ),
    );
  }
}
