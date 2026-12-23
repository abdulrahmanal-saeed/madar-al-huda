import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../worship/application/worship_location.dart';
import '../application/prayer_preferences.dart';
import '../domain/iqama.dart';
import '../domain/prayer_schedule.dart';
import 'next_prayer_card.dart';
import 'prayer_icons.dart';
import 'prayer_method_tile.dart';

/// The calculation method, the Asr rule and the iqama gaps on one line of the
/// prayer page; a tap opens them all in a sheet.
class PrayerSettingsTile extends ConsumerWidget {
  const PrayerSettingsTile({required this.place, super.key});

  final PrayerPlace place;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    return ListTile(
      key: const Key('prayer-settings'),
      leading: const MadarRowIcon(Icons.tune),
      title: Text(l10n.prayerSettingsRow),
      subtitle: Text(
        [
          l10n.prayerMethodName(place.method.name),
          '${l10n.prayerAsr}: ${ref.watch(hanafiAsrProvider) ? l10n.asrHanafi : l10n.asrStandard}',
        ].join(context.labelSeparator),
        maxLines: 2,
        overflow: TextOverflow.ellipsis,
      ),
      trailing: const Icon(Icons.expand_more),
      onTap: () => unawaited(
        showModalBottomSheet<void>(
          context: context,
          isScrollControlled: true,
          useSafeArea: true,
          showDragHandle: true,
          builder: (_) => const _PrayerSettingsSheet(),
        ),
      ),
    );
  }
}

class _PrayerSettingsSheet extends ConsumerStatefulWidget {
  const _PrayerSettingsSheet();

  @override
  ConsumerState<_PrayerSettingsSheet> createState() =>
      _PrayerSettingsSheetState();
}

class _PrayerSettingsSheetState extends ConsumerState<_PrayerSettingsSheet> {
  bool _saving = false;
  bool _failed = false;

  Future<void> _setHanafi(bool value) async {
    setState(() {
      _saving = true;
      _failed = false;
    });
    try {
      await ref.read(hanafiAsrProvider.notifier).select(value);
    } catch (_) {
      // A snack bar would sit under the sheet.
      if (mounted) setState(() => _failed = true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final place = ref.watch(prayerPlaceProvider);
    if (place == null) return const SizedBox.shrink();
    return DraggableScrollableSheet(
      expand: false,
      initialChildSize: 0.85,
      maxChildSize: 0.95,
      builder: (context, scroll) => ListView(
        controller: scroll,
        padding: const EdgeInsets.fromLTRB(
          AppSpacing.lg,
          0,
          AppSpacing.lg,
          AppSpacing.xl,
        ),
        children: [
          Text(l10n.prayerSettingsRow, style: theme.textTheme.titleLarge),
          PrayerMethodTile(place: place),
          const Divider(height: 1),
          const SizedBox(height: AppSpacing.md),
          Text(l10n.prayerAsrCalculation, style: theme.textTheme.titleSmall),
          const SizedBox(height: AppSpacing.sm),
          SegmentedButton<bool>(
            key: const Key('asr-method'),
            showSelectedIcon: false,
            segments: [
              ButtonSegment(value: false, label: Text(l10n.asrStandard)),
              ButtonSegment(value: true, label: Text(l10n.asrHanafi)),
            ],
            selected: {ref.watch(hanafiAsrProvider)},
            onSelectionChanged: _saving
                ? null
                : (value) => unawaited(_setHanafi(value.single)),
          ),
          if (_failed)
            Text(
              l10n.localSaveFailed,
              style: TextStyle(color: theme.colorScheme.error),
            ),
          MadarSectionTitle(l10n.iqamaSettingsTitle),
          _IqamaSettings(offsets: ref.watch(iqamaOffsetsProvider)),
        ],
      ),
    );
  }
}

/// Minutes between the adhan and the iqama, one row per prayer.
class _IqamaSettings extends ConsumerWidget {
  const _IqamaSettings({required this.offsets});

  final IqamaOffsets offsets;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final number = decimalFormat(Localizations.localeOf(context).languageCode)
        .format;
    final overrides = ref.watch(iqamaOverridesProvider);
    return MadarCard(
      key: const Key('iqama-settings'),
      padding: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
              child: Text(
                l10n.iqamaSettingsHint,
                style: theme.textTheme.bodySmall,
              ),
            ),
            for (final slot in iqamaPrayers)
              ListTile(
                key: ValueKey('iqama-${slot.name}'),
                leading: Icon(prayerIcon(slot)),
                title: Text(prayerName(slot, l10n)),
                trailing: DropdownButton<int>(
                  value: offsets.of(slot),
                  underline: const SizedBox.shrink(),
                  items: [
                    for (var m = 0; m <= maxIqamaMinutes; m += 5)
                      DropdownMenuItem(
                        value: m,
                        child: Text(
                          m == 0
                              ? l10n.iqamaNone
                              : l10n.iqamaMinutes(number(m)),
                        ),
                      ),
                    // Keep an odd saved value selectable.
                    if (offsets.of(slot) % 5 != 0)
                      DropdownMenuItem(
                        value: offsets.of(slot),
                        child: Text(
                          l10n.iqamaMinutes(number(offsets.of(slot))),
                        ),
                      ),
                  ],
                  onChanged: (minutes) {
                    if (minutes != null) {
                      unawaited(
                        ref
                            .read(iqamaOverridesProvider.notifier)
                            .set(slot, minutes),
                      );
                    }
                  },
                ),
              ),
            if (overrides.isNotEmpty)
              Align(
                alignment: AlignmentDirectional.centerEnd,
                child: Padding(
                  padding: const EdgeInsets.symmetric(
                    horizontal: AppSpacing.sm,
                  ),
                  child: TextButton.icon(
                    onPressed: () => unawaited(
                      ref.read(iqamaOverridesProvider.notifier).reset(),
                    ),
                    icon: const Icon(Icons.restart_alt),
                    label: Text(l10n.iqamaReset),
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}
