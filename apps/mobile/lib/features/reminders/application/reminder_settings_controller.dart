import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/storage/storage_providers.dart';
import '../domain/reminder_settings.dart';

final reminderSettingsProvider =
    NotifierProvider<ReminderSettingsController, ReminderSettings>(
      ReminderSettingsController.new,
    );

class ReminderSettingsController extends Notifier<ReminderSettings> {
  static const key = 'reminders.v1';
  Future<void> _save = Future.value();

  /// Chosen now and still being written.
  ReminderSettings? _chosen;

  @override
  ReminderSettings build() {
    final raw = ref.watch(keyValueStoreProvider).getString(key);
    if (raw != null) return ReminderSettings.decode(raw);
    // Someone who saved any reminder setting keeps all of theirs; only one
    // who never did starts from the owner's times. Every reminder stays off.
    final times = ref.watch(
      startingDefaultsProvider.select((d) => d.reminders.times),
    );
    return _chosen ?? ReminderSettings.starting(times);
  }

  /// Applies [next] at once and saves it in order; a failed save keeps the
  /// change for this session, like the other preferences.
  Future<void> update(ReminderSettings next) {
    state = _chosen = next;
    final store = ref.read(keyValueStoreProvider);
    final write = _save.then((_) => store.setString(key, next.encode()));
    _save = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }
}
