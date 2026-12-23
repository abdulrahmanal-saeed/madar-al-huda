import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/feature_preview.dart';
import '../../../core/content/library_defaults.dart';
import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../../worship/application/worship_location.dart';
import '../../worship/presentation/worship_location_picker.dart';
import '../application/prayer_preferences.dart';
import '../domain/iqama.dart';
import '../domain/prayer_schedule.dart';
import 'next_prayer_card.dart';
import 'occasions_tile.dart';
import 'prayer_method_tile.dart';

IconData prayerIcon(PrayerSlot slot) => switch (slot) {
  PrayerSlot.fajr => Icons.wb_twilight,
  PrayerSlot.sunrise => Icons.wb_sunny_outlined,
  PrayerSlot.dhuhr => Icons.light_mode_outlined,
  PrayerSlot.asr => Icons.filter_drama_outlined,
  PrayerSlot.maghrib => Icons.brightness_4_outlined,
  PrayerSlot.isha => Icons.nights_stay_outlined,
};

class PrayerTimesScreen extends StatelessWidget {
  const PrayerTimesScreen({this.showLocationOnOpen = false, super.key});

  final bool showLocationOnOpen;

  @override
  Widget build(BuildContext context) {
    if (AppSection.prayerTimes.status.isGated && !managedReleaseEnabled) {
      return const SectionDetailScaffold(section: AppSection.prayerTimes);
    }
    return _PrayerTimes(showLocationOnOpen: showLocationOnOpen);
  }
}

class _PrayerTimes extends ConsumerStatefulWidget {
  const _PrayerTimes({required this.showLocationOnOpen});

  final bool showLocationOnOpen;

  @override
  ConsumerState<_PrayerTimes> createState() => _PrayerTimesState();
}

class _PrayerTimesState extends ConsumerState<_PrayerTimes> {
  late final Timer _timer;
  bool _saving = false;

  /// Days from today shown in the timetable.
  int _offset = 0;

  @override
  void initState() {
    super.initState();
    _timer = Timer.periodic(const Duration(seconds: 1), (_) {
      if (TickerMode.valuesOf(context).enabled) setState(() {});
    });
    if (widget.showLocationOnOpen) _openLocation();
  }

  @override
  void didUpdateWidget(covariant _PrayerTimes oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.showLocationOnOpen && !oldWidget.showLocationOnOpen) {
      _openLocation();
    }
  }

  void _openLocation() {
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      if (!mounted) return;
      await showWorshipLocationSheet(context);
      if (mounted && widget.showLocationOnOpen) {
        context.replace(AppRoutes.prayerTimes);
      }
    });
  }

  @override
  void dispose() {
    _timer.cancel();
    super.dispose();
  }

  Future<void> _setHanafi(bool value) async {
    setState(() => _saving = true);
    try {
      await ref.read(hanafiAsrProvider.notifier).select(value);
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(context.l10n.localSaveFailed)));
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final place = ref.watch(prayerPlaceProvider);
    final now = DateTime.now();
    final hanafi = ref.watch(hanafiAsrProvider);
    final offsets = ref.watch(iqamaOffsetsProvider);
    final schedule = place == null
        ? null
        : PrayerSchedule.calculate(place: place, now: now, hanafi: hanafi);
    final shown = place == null || _offset == 0
        ? schedule
        : PrayerSchedule.calculate(
            place: place,
            now: now.add(Duration(days: _offset)),
            hanafi: hanafi,
          );

    return Scaffold(
      appBar: AppBar(
        title: Text(l10n.sectionPrayerTimesTitle),
        actions: [
          IconButton(
            tooltip: l10n.sectionQiblaTitle,
            onPressed: () => context.push(AppRoutes.qibla),
            icon: const Icon(Icons.explore_outlined),
          ),
          if (phoneOnlyFeatures)
            IconButton(
              tooltip: l10n.remindersTitle,
              onPressed: () => context.push(AppRoutes.reminders),
              icon: const Icon(Icons.notifications_none),
            ),
        ],
      ),
      body: MadarBackdrop(
        child: CustomScrollView(
          slivers: [
            SliverResponsiveContent(
              sliver: SliverList.list(
                children: [
                  const WorshipLocationPicker(compact: true),
                  if (schedule != null && shown != null && place != null) ...[
                    const SizedBox(height: AppSpacing.md),
                    PrayerHeroCard(
                      key: const Key('next-prayer-hero'),
                      schedule: schedule,
                      previous: _previousEvent(schedule, place, now, hanafi),
                      iqama: pendingIqama(schedule, now, offsets),
                      location: ref
                          .watch(worshipLocationProvider)
                          .place
                          ?.label(Localizations.localeOf(context).languageCode),
                      now: now,
                      showDay: false,
                    ),
                    const SizedBox(height: AppSpacing.md),
                    _DayBar(
                      date: shown.today.first.time,
                      offset: _offset,
                      onChange: (offset) => setState(() => _offset = offset),
                    ),
                    if (_offset == 0) ...[
                      const SizedBox(height: AppSpacing.sm),
                      OccasionsTile(today: shown.today.first.time),
                    ],
                    const SizedBox(height: AppSpacing.sm),
                    _Timetable(
                      schedule: shown,
                      today: _offset == 0,
                      offsets: offsets,
                      now: now,
                    ),
                    MadarSectionTitle(l10n.prayerSettingsTitle),
                    MadarCard(
                      padding: EdgeInsets.zero,
                      child: Padding(
                        padding: const EdgeInsets.symmetric(
                          horizontal: AppSpacing.lg,
                          vertical: AppSpacing.sm,
                        ),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            PrayerMethodTile(place: place),
                            const Divider(height: 1),
                            const SizedBox(height: AppSpacing.md),
                            Text(
                              l10n.prayerAsrCalculation,
                              style: theme.textTheme.titleSmall,
                            ),
                            const SizedBox(height: AppSpacing.sm),
                            SegmentedButton<bool>(
                              key: const Key('asr-method'),
                              showSelectedIcon: false,
                              segments: [
                                ButtonSegment(
                                  value: false,
                                  label: Text(l10n.asrStandard),
                                ),
                                ButtonSegment(
                                  value: true,
                                  label: Text(l10n.asrHanafi),
                                ),
                              ],
                              selected: {hanafi},
                              onSelectionChanged: _saving
                                  ? null
                                  : (value) => _setHanafi(value.single),
                            ),
                            const SizedBox(height: AppSpacing.md),
                          ],
                        ),
                      ),
                    ),
                    MadarSectionTitle(l10n.iqamaSettingsTitle),
                    _IqamaSettings(offsets: offsets),
                  ],
                  if (AppSection.prayerTimes.status.isGated) ...[
                    const SizedBox(height: AppSpacing.lg),
                    Text(l10n.prayerPreview, style: theme.textTheme.bodySmall),
                  ],
                  const SizedBox(height: AppSpacing.xl),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  /// The prayer time that started the current interval, for the ring.
  DateTime _previousEvent(
    PrayerSchedule schedule,
    PrayerPlace place,
    DateTime now,
    bool hanafi,
  ) {
    final passed = schedule.today.where((event) => !event.time.isAfter(now));
    if (passed.isNotEmpty) return passed.last.time;
    return PrayerSchedule.calculate(
      place: place,
      now: now.subtract(const Duration(days: 1)),
      hanafi: hanafi,
    ).today.last.time;
  }
}

class _DayBar extends ConsumerWidget {
  const _DayBar({
    required this.date,
    required this.offset,
    required this.onChange,
  });

  final DateTime date;
  final int offset;
  final ValueChanged<int> onChange;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final locale = Localizations.localeOf(context);
    final hijri = civilHijriDate(
      date,
      locale.languageCode,
      adjust: ref.watch(
        libraryDefaultsProvider.select((d) => d.calendar.adjust),
      ),
    );
    final title = offset == 0
        ? l10n.prayerToday
        : DateFormat.MMMEd(locale.toLanguageTag()).format(date);
    final round = IconButton.styleFrom(
      fixedSize: const Size.square(44),
      backgroundColor: theme.colorScheme.surfaceContainerLow,
      side: BorderSide(color: theme.colorScheme.outlineVariant),
    );
    return Row(
      key: const Key('prayer-day-bar'),
      children: [
        IconButton(
          style: round,
          tooltip: l10n.prayerPreviousDay,
          onPressed: offset > -30 ? () => onChange(offset - 1) : null,
          icon: const Icon(Icons.chevron_left),
        ),
        Expanded(
          child: InkWell(
            borderRadius: context.corners(AppRadii.lg),
            onTap: offset == 0 ? null : () => onChange(0),
            child: Padding(
              padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
              child: Column(
                children: [
                  Text(
                    title,
                    style: theme.textTheme.titleSmall?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  Text(
                    [
                      if (offset == 0)
                        DateFormat.MMMEd(locale.toLanguageTag()).format(date),
                      ?hijri,
                    ].join(context.labelSeparator),
                    textAlign: TextAlign.center,
                    style: theme.textTheme.bodySmall?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
        IconButton(
          style: round,
          tooltip: l10n.prayerNextDay,
          onPressed: offset < 30 ? () => onChange(offset + 1) : null,
          icon: const Icon(Icons.chevron_right),
        ),
      ],
    );
  }
}

class _Timetable extends StatelessWidget {
  const _Timetable({
    required this.schedule,
    required this.today,
    required this.offsets,
    required this.now,
  });

  final PrayerSchedule schedule;
  final bool today;
  final IqamaOffsets offsets;
  final DateTime now;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final clock = DateFormat.jm(
      Localizations.localeOf(context).toLanguageTag(),
    );
    final line = Theme.of(context).colorScheme.outlineVariant;
    final rows = schedule.today.toList();
    return MadarCard(
      padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 6),
      child: Column(
        children: [
          for (final (index, entry) in rows.indexed) ...[
            if (index > 0)
              Divider(height: 1, indent: 12, endIndent: 12, color: line),
            _PrayerTimeRow(
              key: ValueKey('prayer-row-${entry.slot.name}'),
              title: prayerName(entry.slot, l10n),
              time: clock.format(entry.time),
              iqama: switch (iqamaTime(entry, offsets)) {
                final DateTime at => l10n.iqamaAt(clock.format(at)),
                null => null,
              },
              active: today && entry == schedule.next,
              passed: today && !entry.time.isAfter(now),
            ),
          ],
        ],
      ),
    );
  }
}

/// One prayer: its name and iqama under it, the time at the end; the next
/// prayer sits on a soft coral band with a «Next» pill, as on the board.
class _PrayerTimeRow extends StatelessWidget {
  const _PrayerTimeRow({
    required this.title,
    required this.time,
    required this.active,
    required this.passed,
    this.iqama,
    super.key,
  });

  final String title;
  final String time;

  /// «Iqama 12:35», or null for sunrise and Friday's Dhuhr.
  final String? iqama;
  final bool active;
  final bool passed;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final now = MadarCategory.now.colors(theme.brightness);
    return Semantics(
      selected: active,
      child: Opacity(
        opacity: passed && !active ? .55 : 1,
        child: Container(
          constraints: const BoxConstraints(minHeight: 56),
          decoration: active
              ? BoxDecoration(
                  color: now.background,
                  borderRadius: context.corners(14),
                )
              : null,
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          child: Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Wrap(
                      spacing: AppSpacing.sm,
                      crossAxisAlignment: WrapCrossAlignment.center,
                      children: [
                        Text(
                          title,
                          style: theme.textTheme.titleSmall?.copyWith(
                            fontSize: 15,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                        if (active)
                          MadarPill(
                            context.l10n.prayerNextBadge,
                            background: now.foreground,
                            foreground: Colors.white,
                          ),
                      ],
                    ),
                    if (iqama case final iqama?)
                      Text(
                        iqama,
                        style: theme.textTheme.bodySmall?.copyWith(
                          fontSize: 12.5,
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                  ],
                ),
              ),
              Text(
                time,
                style: theme.textTheme.titleMedium?.copyWith(
                  fontSize: 18,
                  fontWeight: FontWeight.w600,
                  fontFeatures: const [FontFeature.tabularFigures()],
                ),
              ),
            ],
          ),
        ),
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
