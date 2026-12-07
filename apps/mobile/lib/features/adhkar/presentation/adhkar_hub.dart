import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../library/presentation/library_promo_carousel.dart';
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
          ratio: progress.groupGoal(group) == 0
              ? 0.0
              : progress.completedInGroup(day, group) /
                    progress.groupGoal(group),
          active: group == current,
          open: () => _openGroup(context, group),
        ),
      (
        title: routineTitle,
        icon: Icons.menu_book_outlined,
        progress: l10n.adhkarPosition(
          number(done.length),
          number(selected.length),
        ),
        ratio: selected.isEmpty ? 0.0 : done.length / selected.length,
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
      ],
      body: MadarBackdrop(
        child: ListView(
          padding: const EdgeInsets.symmetric(vertical: 12),
          children: [
            ResponsiveContent(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  // Between remembrance times the library fills the card.
                  if (current == null)
                    const LibraryPromoCarousel(height: 190)
                  else
                    _NowHero(
                      kicker: l10n.adhkarToday,
                      title: current.title.inLanguage(language),
                      done: progress.completedInGroup(day, current),
                      goal: progress.groupGoal(current),
                      onOpen: () => _openGroup(context, current),
                    ),
                  MadarSectionTitle(l10n.adhkarSectionsTitle),
                  _Grid(
                    children: [
                      for (final card in cards)
                        _HubCard(
                          title: card.title,
                          icon: card.icon,
                          subtitle: card.progress,
                          progress: card.ratio,
                          active: card.active,
                          onTap: card.open,
                        ),
                      for (final (id, icon, screen) in [
                        (
                          'hisn',
                          Icons.shield_outlined,
                          HisnScreen(catalog: catalog) as Widget,
                        ),
                        (
                          'merits',
                          Icons.auto_awesome_outlined,
                          MeritsScreen(catalog: catalog),
                        ),
                        (
                          'quranDuas',
                          Icons.menu_book_outlined,
                          const QuranDuas(),
                        ),
                      ])
                        _HubCard(
                          title: catalog.sections[id]!.inLanguage(language),
                          icon: icon,
                          onTap: () => openAdhkarPage(context, screen),
                        ),
                      _HubCard(
                        title: l10n.listeningDuasTitle,
                        icon: Icons.headphones_outlined,
                        onTap: () => context.push(AppRoutes.listeningDuas),
                      ),
                    ],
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

/// The remembrance of this time of day, with its progress and one button.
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
    final colors = madarHeroColors(context);
    final number = decimalFormat(context.adhkarLanguage).format;
    return MadarHero(
      key: const Key('adhkar-now'),
      onTap: onOpen,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            kicker,
            style: theme.textTheme.bodySmall?.copyWith(
              color: colors.glow,
              fontWeight: FontWeight.w600,
            ),
          ),
          const SizedBox(height: AppSpacing.xs),
          Text(
            title,
            style: theme.textTheme.headlineMedium
                ?.merge(AppTheme.headingStyle(FontWeight.w800))
                .copyWith(color: colors.ink),
          ),
          Text(
            l10n.adhkarResume,
            style: theme.textTheme.bodySmall?.copyWith(
              color: colors.ink.withValues(alpha: .8),
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          Row(
            children: [
              Expanded(
                child: MadarBar(
                  value: goal == 0 ? 0 : done / goal,
                  height: 6,
                  background: colors.ink.withValues(alpha: .18),
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Text(
                l10n.adhkarPosition(number(done), number(goal)),
                style: theme.textTheme.labelLarge?.copyWith(
                  color: colors.ink,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          FilledButton.icon(
            onPressed: onOpen,
            style: FilledButton.styleFrom(minimumSize: const Size(0, 48)),
            icon: const Icon(Icons.arrow_forward),
            label: Text(done == 0 ? l10n.homeNowStart : l10n.homeNowContinue),
          ),
        ],
      ),
    );
  }
}

/// Two equal columns that wrap.
class _Grid extends StatelessWidget {
  const _Grid({required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, size) {
      final width = (size.maxWidth - AppSpacing.sm) / 2;
      final rows = <Widget>[];
      for (var i = 0; i < children.length; i += 2) {
        rows.add(
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                SizedBox(width: width, child: children[i]),
                const SizedBox(width: AppSpacing.sm),
                if (i + 1 < children.length)
                  SizedBox(width: width, child: children[i + 1])
                else
                  SizedBox(width: width),
              ],
            ),
          ),
        );
      }
      return Column(spacing: AppSpacing.sm, children: rows);
    },
  );
}

class _HubCard extends StatelessWidget {
  const _HubCard({
    required this.title,
    required this.icon,
    required this.onTap,
    this.subtitle,
    this.progress,
    this.active = false,
  });

  final String title;
  final IconData icon;
  final String? subtitle;
  final double? progress;
  final bool active;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final tone = active ? MadarTone.warm : MadarTone.calm;
    return MadarCard(
      onTap: onTap,
      borderColor: active ? scheme.primary.withValues(alpha: .45) : null,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          MadarBadge(icon: icon, tone: tone, size: 42),
          const SizedBox(height: AppSpacing.sm),
          Text(
            title,
            style: theme.textTheme.titleSmall?.merge(
              AppTheme.headingStyle(FontWeight.w700),
            ),
          ),
          if (subtitle != null) ...[
            const SizedBox(height: AppSpacing.xxs),
            Text(
              subtitle!,
              style: theme.textTheme.bodySmall?.copyWith(
                color: scheme.onSurfaceVariant,
              ),
            ),
          ],
          const Spacer(),
          if (progress != null) ...[
            const SizedBox(height: AppSpacing.sm),
            MadarBar(value: progress!, color: tone.accent(scheme)),
          ],
        ],
      ),
    );
  }
}

/// The tasbih and today's count.
class _TasbihCard extends ConsumerWidget {
  const _TasbihCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final number = decimalFormat(context.adhkarLanguage).format;
    final today = ref.watch(tasbihProvider.select((s) => s.today));
    return MadarCard(
      key: const Key('adhkar-tasbih'),
      color: scheme.secondaryContainer,
      borderColor: Colors.transparent,
      onTap: () => context.push(AppRoutes.tasbih),
      child: Row(
        children: [
          MadarBadge(
            icon: Icons.touch_app_outlined,
            size: 48,
            background: scheme.surface,
            foreground: scheme.primary,
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  l10n.tasbihTitle,
                  style: theme.textTheme.titleMedium
                      ?.merge(AppTheme.headingStyle(FontWeight.w700))
                      .copyWith(color: scheme.onSecondaryContainer),
                ),
                Text(
                  l10n.tasbihToday(number(today)),
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.onSecondaryContainer,
                  ),
                ),
              ],
            ),
          ),
          Icon(
            Directionality.of(context) == TextDirection.rtl
                ? Icons.chevron_left
                : Icons.chevron_right,
            color: scheme.onSecondaryContainer,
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
                        l10n.adhkarPosition(number(finished), number(total)),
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

/// The page that opens a remembrance group: after-prayer groups first ask
/// which prayer, the others open the reader directly.
Widget adhkarGroupPage(DhikrGroup group) => group.isAfterPrayer
    ? _PrayerSessions(group: group)
    : DhikrReader(group: group);

class _PrayerSessions extends ConsumerWidget {
  const _PrayerSessions({required this.group});

  final DhikrGroup group;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final locale = context.adhkarLanguage;
    final number = decimalFormat(locale).format;
    final names = [
      l10n.prayerFajr,
      l10n.prayerDhuhr,
      l10n.prayerAsr,
      l10n.prayerMaghrib,
      l10n.prayerIsha,
    ];
    final day = adhkarDayKey(DateTime.now());
    final progress = ref.watch(adhkarProgressProvider);
    return AdhkarPage(
      title: group.title.inLanguage(locale),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          for (var i = 0; i < DhikrGroup.prayers.length; i++)
            Card(
              child: ListTile(
                title: Text(names[i]),
                subtitle: Text(
                  l10n.adhkarPosition(
                    number(
                      progress.completedEntries(
                        day,
                        group.prayerSession(DhikrGroup.prayers[i]),
                      ),
                    ),
                    number(group.entries.length),
                  ),
                ),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => openAdhkarPage(
                  context,
                  DhikrReader(
                    group: group.prayerSession(DhikrGroup.prayers[i]),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}
