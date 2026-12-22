import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../prayer/presentation/next_prayer_card.dart';
import '../../travel/application/travel_mode.dart';
import '../application/worship_log_controller.dart';
import '../domain/worship_log.dart';
import 'log_labels.dart';

/// Asks how [slot] of [day] was prayed and saves the answer. A missed prayer
/// is only added to the ones to make up when the user says so.
Future<void> choosePrayerMark(
  BuildContext context,
  WidgetRef ref,
  DateTime day,
  PrayerSlot slot,
) async {
  final l10n = context.l10n;
  final messenger = ScaffoldMessenger.of(context);
  final log = ref.read(worshipLogProvider.notifier);
  final current = ref.read(worshipLogProvider).value?.prayer(day, slot);
  final chosen = await showModalBottomSheet<(PrayerMark?,)>(
    context: context,
    useSafeArea: true,
    isScrollControlled: true,
    showDragHandle: true,
    builder: (sheet) => SingleChildScrollView(
      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            prayerName(slot, l10n),
            style: Theme.of(sheet).textTheme.titleLarge,
          ),
          if (ref.read(travelModeProvider).on)
            _TravelChips(day: day, slot: slot),
          for (final mark in PrayerMark.values)
            ListTile(
              key: ValueKey('mark-${mark.name}'),
              leading: Icon(mark.icon),
              title: Text(mark.title(l10n)),
              selected: mark == current,
              trailing: mark == current ? const Icon(Icons.check_circle) : null,
              onTap: () => Navigator.pop(sheet, (mark,)),
            ),
          if (current != null)
            ListTile(
              key: const ValueKey('mark-clear'),
              leading: const Icon(Icons.undo),
              title: Text(l10n.logClear),
              onTap: () => Navigator.pop(sheet, (null,)),
            ),
        ],
      ),
    ),
  );
  if (chosen == null) return;
  final (mark,) = chosen;
  await saveLog(messenger, l10n.localSaveFailed, () async {
    await log.markPrayer(day, slot, mark);
    if (mark == PrayerMark.missed && current != PrayerMark.missed) {
      messenger
        ..hideCurrentSnackBar()
        ..showSnackBar(
          SnackBar(
            content: Text(l10n.logMissedSaved),
            action: SnackBarAction(
              label: l10n.logAddToQada,
              onPressed: () => unawaited(
                saveLog(
                  messenger,
                  l10n.localSaveFailed,
                  () => log.changeOwed(Qada.of(slot), 1),
                ),
              ),
            ),
          ),
        );
    }
  });
}

/// On a journey: whether this prayer was shortened or joined. The app only
/// notes what the user says.
class _TravelChips extends ConsumerWidget {
  const _TravelChips({required this.day, required this.slot});

  final DateTime day;
  final PrayerSlot slot;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (slot == PrayerSlot.fajr) return const SizedBox.shrink();
    final l10n = context.l10n;
    final mark =
        ref.watch(worshipLogProvider).value?.travel(day, slot) ??
        (shortened: false, joined: false);
    void save(TravelMark next) => unawaited(
      saveLog(
        ScaffoldMessenger.of(context),
        l10n.localSaveFailed,
        () => ref.read(worshipLogProvider.notifier).markTravel(day, slot, next),
      ),
    );
    return Padding(
      padding: const EdgeInsets.all(AppSpacing.sm),
      child: Wrap(
        spacing: AppSpacing.sm,
        children: [
          // Only the four-rak'ah prayers are shortened.
          if (slot != PrayerSlot.maghrib)
            FilterChip(
              key: const Key('mark-shortened'),
              label: Text(l10n.travelShortened),
              selected: mark.shortened,
              onSelected: (on) => save((shortened: on, joined: mark.joined)),
            ),
          FilterChip(
            key: const Key('mark-joined'),
            label: Text(l10n.travelJoined),
            selected: mark.joined,
            onSelected: (on) => save((shortened: mark.shortened, joined: on)),
          ),
        ],
      ),
    );
  }
}

/// Runs a change of the log and says so when it could not be saved.
Future<void> saveLog(
  ScaffoldMessengerState messenger,
  String failed,
  Future<void> Function() change,
) async {
  try {
    await change();
  } on Object {
    messenger.showSnackBar(SnackBar(content: Text(failed)));
  }
}
