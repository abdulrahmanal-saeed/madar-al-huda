import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/fit_longest_word.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/settings_button.dart';
import '../../library/presentation/library_promo_carousel.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../tasbih/application/tasbih_controller.dart';
import '../../worship/application/current_worship_moment.dart';
import '../data/adhkar_catalog.dart';
import '../data/adhkar_progress.dart';
import 'adhkar_widgets.dart';
import 'dhikr_reader.dart';
import 'hisn_screen.dart';
import 'merits_screen.dart';
import 'quran_duas.dart';

class AdhkarHub extends ConsumerWidget {
  const AdhkarHub({required this.catalog, super.key});

  final AdhkarCatalog catalog;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final language = context.adhkarLanguage;
    final l10n = context.l10n;
    final now = ref.watch(adhkarClockProvider).asData?.value ?? DateTime.now();
    final day = adhkarDayKey(now);
    final progress = ref.watch(adhkarProgressProvider);
    final moment = ref.watch(currentWorshipMomentProvider);
    final current = catalog.groups
        .where((group) => group.id == moment?.groupId)
        .firstOrNull;
    final groups = catalog.groups;
    final number = decimalFormat(language).format;
    final selected = groups.where(
      (group) => progress.groups.contains(group.id),
    );
    final done = selected.where(
      (group) =>
          progress.completedInGroup(day, group) == progress.groupGoal(group),
    );
    final routineTitle = catalog.sections['routine']!.inLanguage(language);
    final cards = [
      for (final group in groups)
        (
          title: group.title.inLanguage(language),
          icon: _dailyIcon(group.id),
          progress: l10n.adhkarPosition(
            number(progress.completedInGroup(day, group)),
            number(progress.groupGoal(group)),
          ),
          category: group.id == 'bedtime' ? null : MadarCategory.adhkar,
          active: group == current,
          open: () => _openGroup(context, group),
        ),
      (
        title: routineTitle,
        icon: Icons.menu_book_outlined,
        progress: selected.isEmpty
            ? l10n.adhkarWirdChoose
            : l10n.adhkarPosition(number(done.length), number(selected.length)),
        category: MadarCategory.adhkar,
        active: false,
        open: () => openAdhkarPage(context, AdhkarRoutine(catalog: catalog)),
      ),
    ];
    return AdhkarPage(
      title: l10n.adhkarHubTitle,
      actions: [
        IconButton(
          tooltip: l10n.adhkarFind,
          onPressed: () =>
              openAdhkarPage(context, HisnScreen(catalog: catalog)),
          icon: const Icon(Icons.search),
        ),
        const SettingsButton(),
      ],
      body: MadarBackdrop(
        child: ListView(
          padding: const EdgeInsets.symmetric(vertical: 12),
          children: [
            ResponsiveContent(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (current != null) ...[
                    _NowHero(
                      kicker: l10n.adhkarToday,
                      title: current.title.inLanguage(language),
                      done: progress.completedInGroup(day, current),
                      goal: progress.groupGoal(current),
                      onOpen: () => _openGroup(context, current),
                    ),
                    const SizedBox(height: AppSpacing.md),
                  ],
                  const LibraryPromoCarousel(),
                  MadarSectionTitle(l10n.adhkarSectionsTitle),
                  _Grid(
                    children: [
                      for (final card in cards)
                        _HubCard(
                          title: card.title,
                          icon: card.icon,
                          subtitle: card.progress,
                          category: card.category,
                          active: card.active,
                          onTap: card.open,
                        ),
                      for (final (id, icon, category, screen) in [
                        (
                          'hisn',
                          Icons.shield_outlined,
                          null,
                          HisnScreen(catalog: catalog) as Widget,
                        ),
                        (
                          'merits',
                          Icons.auto_awesome_outlined,
                          MadarCategory.adhkar,
                          MeritsScreen(catalog: catalog),
                        ),
                        (
                          'quranDuas',
                          Icons.menu_book_outlined,
                          MadarCategory.quran,
                          const QuranDuas(),
                        ),
                      ])
                        _HubCard(
                          title: catalog.sections[id]!.inLanguage(language),
                          icon: icon,
                          category: category,
                          onTap: () => openAdhkarPage(context, screen),
                        ),
                    ],
                  ),
                  const SizedBox(height: AppSpacing.md),
                  _RowCard(
                    key: const Key('adhkar-listening'),
                    icon: Icons.headphones_outlined,
                    title: l10n.listeningDuasTitle,
                    subtitle: l10n.listeningDuasSubtitle,
                    onTap: () => context.push(AppRoutes.listeningDuas),
                  ),
                  if (ref
                      .watch(appSettingsProvider)
                      .shows(AppFeature.tasbih)) ...[
                    const SizedBox(height: AppSpacing.md),
                    const _TasbihCard(),
                  ],
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// The remembrance of this time of day on the night card: what it
/// is, a white bar of progress and one button.
class _NowHero extends StatelessWidget {
  const _NowHero({
    required this.kicker,
    required this.title,
    required this.done,
    required this.goal,
    required this.onOpen,
  });

  final String kicker;
  final String title;
  final int done;
  final int goal;
  final VoidCallback onOpen;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final hero = madarHeroColors(context);
    final ink = hero.ink;
    final soft = ink.withValues(alpha: .86);
    final number = decimalFormat(context.adhkarLanguage).format;
    return MadarHero(
      key: const Key('adhkar-now'),
      onTap: onOpen,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        spacing: 8,
        children: [
          Text(kicker, style: theme.textTheme.bodySmall?.copyWith(color: soft)),
          FitLongestWord(
            child: Text(
              title,
              style: TextStyle(
                color: ink,
                fontSize: 22,
                height: 1.35,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
          Text(
            l10n.adhkarResume,
            style: theme.textTheme.bodySmall?.copyWith(color: soft),
          ),
          MadarBar(
            value: goal == 0 ? 0 : done / goal,
            color: ink,
            background: ink.withValues(alpha: .2),
          ),
          Row(
            children: [
              Expanded(
                child: Text(
                  l10n.adhkarPosition(number(done), number(goal)),
                  style: theme.textTheme.bodySmall?.copyWith(color: soft),
                ),
              ),
              FilledButton(
                onPressed: onOpen,
                style: FilledButton.styleFrom(
                  backgroundColor: ink,
                  foregroundColor: hero.start,
                  minimumSize: const Size(64, 40),
                  padding: const EdgeInsets.symmetric(horizontal: 14),
                  shape: RoundedRectangleBorder(
                    borderRadius: context.corners(12),
                  ),
                ),
                child: Text(
                  done == 0 ? l10n.homeNowStart : l10n.homeNowContinue,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// Three equal columns that wrap, as in the board's section grid.
class _Grid extends StatelessWidget {
  const _Grid({required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, size) {
      const gap = 10.0;
      final columns = size.maxWidth < 300 ? 2 : 3;
      final width = (size.maxWidth - gap * (columns - 1)) / columns;
      // A last row that is short shares the whole width, so no card is
      // left alone beside two holes.
      final rest = children.length % columns;
      final restWidth = rest == 0
          ? width
          : (size.maxWidth - gap * (rest - 1)) / rest;
      return Wrap(
        spacing: gap,
        runSpacing: gap,
        children: [
          for (final (index, child) in children.indexed)
            SizedBox(
              width: index >= children.length - rest ? restWidth : width,
              child: child,
            ),
        ],
      );
    },
  );
}

class _HubCard extends StatelessWidget {
  const _HubCard({
    required this.title,
    required this.icon,
    required this.onTap,
    this.subtitle,
    this.category,
    this.active = false,
  });

  final String title;
  final IconData icon;
  final String? subtitle;

  /// The tile's tint; without one it is the board's neutral grey.
  final MadarCategory? category;
  final bool active;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final tint = category?.colors(theme.brightness);
    return MadarCard(
      onTap: onTap,
      padding: const EdgeInsets.all(12),
      borderColor: active ? scheme.primary : null,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        spacing: 8,
        children: [
          MadarBadge(
            icon: icon,
            size: 40,
            background: tint?.background ?? neutralBadge(scheme),
            foreground: tint?.foreground ?? scheme.onSurfaceVariant,
          ),
          FitLongestWord(
            child: Text(
              title,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(
                fontSize: 13.5,
                height: 1.4,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
          if (subtitle case final subtitle?)
            Text(
              subtitle,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: theme.textTheme.bodySmall?.copyWith(
                fontSize: 11.5,
                color: scheme.onSurfaceVariant,
              ),
            ),
        ],
      ),
    );
  }
}

/// The tasbih and today's count, as one plain row.
class _TasbihCard extends ConsumerWidget {
  const _TasbihCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final number = decimalFormat(context.adhkarLanguage).format;
    final today = ref.watch(tasbihProvider.select((s) => s.today));
    return _RowCard(
      key: const Key('adhkar-tasbih'),
      icon: Icons.touch_app_outlined,
      title: l10n.tasbihTitle,
      subtitle: l10n.tasbihToday(number(today)),
      onTap: () => context.push(AppRoutes.tasbih),
    );
  }
}

/// A section that has a whole row to itself: its icon beside its name.
class _RowCard extends StatelessWidget {
  const _RowCard({
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.onTap,
    super.key,
  });

  final IconData icon;
  final String title;
  final String subtitle;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tint = MadarCategory.adhkar.colors(theme.brightness);
    return MadarCard(
      onTap: onTap,
      child: Row(
        children: [
          MadarBadge(
            icon: icon,
            size: 40,
            background: tint.background,
            foreground: tint.foreground,
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: theme.textTheme.titleSmall),
                Text(
                  subtitle,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

IconData _dailyIcon(String group) => switch (group) {
  'morning' => Icons.wb_sunny_outlined,
  'evening' => Icons.nights_stay_outlined,
  'after-prayer' => Icons.mosque_outlined,
  'bedtime' => Icons.bedtime_outlined,
  _ => Icons.alarm_outlined,
};

class AdhkarRoutine extends ConsumerWidget {
  const AdhkarRoutine({required this.catalog, super.key});

  final AdhkarCatalog catalog;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final catalog = this.catalog;
    final language = context.adhkarLanguage;
    final number = decimalFormat(language).format;
    final l10n = context.l10n;
    final date = DateTime.now();
    final day = adhkarDayKey(date);
    final progress = ref.watch(adhkarProgressProvider);
    final controller = ref.read(adhkarProgressProvider.notifier);
    final selected = [
      for (final group in catalog.groups)
        if (progress.groups.contains(group.id)) group,
      for (final entry in catalog.merits)
        if (progress.merits.contains(entry.id)) meritGroup(entry),
    ];
    final finished = selected
        .where(
          (group) =>
              progress.completedInGroup(day, group) ==
              progress.groupGoal(group),
        )
        .length;
    final total = selected.length;
    return AdhkarPage(
      title: catalog.sections['routine']!.inLanguage(language),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 20),
        children: [
          AdhkarHero(
            child: Row(
              children: [
                SizedBox.square(
                  dimension: 66,
                  child: CircularProgressIndicator(
                    value: total == 0 ? 0 : finished / total,
                    color: Theme.of(context).colorScheme.primary,
                    backgroundColor: Theme.of(context)
                        .colorScheme
                        .outlineVariant,
                  ),
                ),
                const SizedBox(width: 16),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        l10n.adhkarWirdToday(
                          DateFormat.EEEE(language).format(date),
                        ),
                      ),
                      Text(
                        total == 0
                            ? l10n.adhkarWirdEmpty
                            : l10n.adhkarPosition(
                                number(finished),
                                number(total),
                              ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 18),
          Text(
            l10n.adhkarWirdGroups,
            style: Theme.of(context).textTheme.titleMedium,
          ),
          const SizedBox(height: 8),
          Card(
            child: Column(
              children: [
                for (final group in catalog.groups)
                  SwitchListTile(
                    title: Text(group.title.inLanguage(language)),
                    value: progress.groups.contains(group.id),
                    onChanged: (checked) => adhkarSave(
                      context,
                      controller.setGroup(group.id, selected: checked),
                    ),
                  ),
              ],
            ),
          ),
          if (selected.isNotEmpty) ...[
            const SizedBox(height: 14),
            for (final group in selected)
              Card(
                child: ListTile(
                  title: Text(group.title.inLanguage(language)),
                  subtitle: Text(
                    l10n.adhkarPosition(
                      number(progress.completedInGroup(day, group)),
                      number(progress.groupGoal(group)),
                    ),
                  ),
                  trailing: const Icon(Icons.play_arrow_outlined),
                  onTap: () => _openGroup(context, group),
                ),
              ),
          ],
        ],
      ),
    );
  }
}

DhikrGroup meritGroup(DhikrEntry entry) =>
    DhikrGroup('merit-${entry.id}', entry.title, [entry]);

Future<void> _openGroup(BuildContext context, DhikrGroup group) =>
    openAdhkarPage(context, adhkarGroupPage(group));

/// The page that opens a remembrance group. The after-prayer group opens on
/// the prayer whose time began last.
Widget adhkarGroupPage(DhikrGroup group) => group.isAfterPrayer
    ? _AfterPrayerReader(group: group)
    : DhikrReader(group: group);

class _AfterPrayerReader extends ConsumerStatefulWidget {
  const _AfterPrayerReader({required this.group});

  final DhikrGroup group;

  @override
  ConsumerState<_AfterPrayerReader> createState() => _AfterPrayerReaderState();
}

class _AfterPrayerReaderState extends ConsumerState<_AfterPrayerReader> {
  late final _last = ref.read(lastPrayerProvider);
  late String _prayer = _last.slot.name;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final names = {
      PrayerSlot.fajr: l10n.prayerFajr,
      PrayerSlot.dhuhr: l10n.prayerDhuhr,
      PrayerSlot.asr: l10n.prayerAsr,
      PrayerSlot.maghrib: l10n.prayerMaghrib,
      PrayerSlot.isha: l10n.prayerIsha,
    };
    return DhikrReader(
      key: ValueKey('after-prayer-$_prayer'),
      group: widget.group.prayerSession(_prayer),
      day: _last.day,
      header: Padding(
        padding: const EdgeInsets.only(bottom: AppSpacing.md),
        child: Wrap(
          spacing: AppSpacing.sm,
          runSpacing: AppSpacing.xs,
          children: [
            for (final MapEntry(key: slot, value: name) in names.entries)
              ChoiceChip(
                key: ValueKey('after-prayer-choice-${slot.name}'),
                label: Text(name),
                selected: slot.name == _prayer,
                showCheckmark: false,
                visualDensity: VisualDensity.compact,
                onSelected: (_) => setState(() => _prayer = slot.name),
              ),
          ],
        ),
      ),
    );
  }
}
