import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/storage/storage_providers.dart';
import '../data/reminder_scheduler.dart';

/// Set once the app has asked for exact alarms when it opens.
const exactAlarmAskedKey = 'app.exactAlarmAsked.v1';

/// Explains «Alarms & reminders», then opens its page in Android's settings:
/// Android has no small permission window for it.
Future<void> askExactAlarms(
  BuildContext context,
  ReminderScheduler scheduler,
) async {
  final allow = await showDialog<bool>(
    context: context,
    builder: (context) {
      final l10n = context.l10n;
      return AlertDialog(
        key: const Key('exact-alarm-prompt'),
        icon: const Icon(Icons.alarm_on_outlined),
        title: Text(l10n.exactAlarmPromptTitle),
        content: SingleChildScrollView(child: Text(l10n.exactAlarmPromptBody)),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text(l10n.accountBackupLater),
          ),
          FilledButton(
            key: const Key('exact-alarm-allow'),
            onPressed: () => Navigator.pop(context, true),
            child: Text(l10n.remindersExactAlarmAllow),
          ),
        ],
      );
    },
  );
  if (allow == true) await scheduler.requestExactAlarms();
}

/// Asks once when the app opens, if something that must come on time is on
/// ([wanted]) and Android does not allow it yet.
Future<void> askExactAlarmsAtStartup(
  WidgetRef ref,
  BuildContext? Function() dialogContext, {
  required bool wanted,
}) async {
  if (!wanted) return;
  try {
    final store = ref.read(keyValueStoreProvider);
    if (store.getBool(exactAlarmAskedKey) ?? false) return;
    final scheduler = ref.read(reminderSchedulerProvider);
    final permissions = await scheduler.permissions();
    // Without notices there is nothing to deliver on time yet.
    if (!permissions.notifications || permissions.exactAlarms) return;
    final context = dialogContext();
    if (context == null || !context.mounted) return;
    await store.setBool(exactAlarmAskedKey, value: true);
    if (context.mounted) await askExactAlarms(context, scheduler);
  } on Object {
    // The app opens normally; Settings keeps offering the same permission.
  }
}
