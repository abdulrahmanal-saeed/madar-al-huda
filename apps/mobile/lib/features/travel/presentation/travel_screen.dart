import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../adhkar/data/adhkar_catalog.dart';
import '../../adhkar/presentation/adhkar_widgets.dart';
import '../../adhkar/presentation/hisn_screen.dart';
import '../../adhkar/presentation/merits_screen.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../prayer/presentation/next_prayer_card.dart';
import '../../worship/application/worship_location.dart';
import '../../worship/presentation/worship_location_picker.dart';
import '../application/travel_mode.dart';

/// The dashboard texts on praying while travelling; each shows only once it
/// is published.
const _rulingIds = ['travel-shortening', 'travel-joining', 'travel-duration'];

/// The travel topic of the Fortress of the Muslim.
const _travelTopic = 'travel';

/// Travel mode: switched by the user alone. It never decides whether someone
/// counts as a traveller.
class TravelScreen extends ConsumerWidget {
  const TravelScreen({super.key, this.clock = DateTime.now});

  final DateTime Function() clock;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final travel = ref.watch(travelModeProvider);
    final here = ref.watch(worshipLocationProvider).place;
    final herePlace = ref.watch(prayerPlaceProvider);
    final home = travel.home;
    final homePlace = home == null
        ? null
        : PrayerPlace(
            point: home.point,
            timeZone: home.timeZone,
            method:
                ref.watch(prayerMethodProvider) ??
                automaticPrayerMethod(
                  ref.watch(libraryDefaultsProvider),
                  home.country,
                ),
          );
    final catalog = ref.watch(adhkarCatalogProvider).asData?.value;
    final rulings = [
      for (final id in _rulingIds)
        ?catalog?.merits.where((merit) => merit.id == id).firstOrNull,
    ];
    final now = clock();
    void change(Future<void> Function(TravelModeController mode) action) =>
        unawaited(
          adhkarSave(context, action(ref.read(travelModeProvider.notifier))),
        );

    return Scaffold(
      appBar: AppBar(title: Text(l10n.travelTitle)),
      body: ListView(
        padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                MadarCard(
                  padding: EdgeInsets.zero,
                  child: SwitchListTile(
                    key: const Key('travel-switch'),
                    title: Text(l10n.travelOn),
                    subtitle: Text(l10n.travelHint),
                    value: travel.on,
                    onChanged: (on) => change((mode) => mode.set(on: on)),
                  ),
                ),
                MadarSectionTitle(l10n.travelHere),
                const WorshipLocationPicker(compact: true),
                if (herePlace != null) _Times(place: herePlace, now: now),
                if (travel.on) ...[
                  MadarSectionTitle(l10n.travelHome),
                  if (home != null && homePlace != null) ...[
                    Text(home.label(language) ?? l10n.deviceLocation),
                    _Times(
                      key: const Key('travel-home-times'),
                      place: homePlace,
                      now: now,
                    ),
                  ],
                  if (here != null)
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: TextButton(
                        key: const Key('travel-set-home'),
                        onPressed: () => change((mode) => mode.setHome(here)),
                        child: Text(l10n.travelSetHome),
                      ),
                    ),
                ],
                const SizedBox(height: AppSpacing.md),
                MadarCard(
                  padding: EdgeInsets.zero,
                  child: Column(
                    children: [
                      ListTile(
                        leading: const MadarRowIcon(Icons.explore_outlined),
                        title: Text(l10n.sectionQiblaTitle),
                        trailing: const Icon(Icons.chevron_right),
                        onTap: () => context.push(AppRoutes.qibla),
                      ),
                      if (catalog != null)
                        ListTile(
                          key: const Key('travel-duas'),
                          leading: const MadarRowIcon(Icons.luggage_outlined),
                          title: Text(l10n.travelDuas),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => openAdhkarPage(
                            context,
                            HisnScreen(
                              catalog: catalog,
                              initialTopicId: _travelTopic,
                            ),
                          ),
                        ),
                      for (final ruling in rulings)
                        ListTile(
                          key: ValueKey('travel-${ruling.id}'),
                          leading: const MadarRowIcon(Icons.balance_outlined),
                          title: Text(ruling.title.inLanguage(language)),
                          subtitle: switch (ruling.source) {
                            final source? => Text(
                              source.inLanguage(language),
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                            ),
                            null => null,
                          },
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => openAdhkarPage(
                            context,
                            MeritDetailScreen(entry: ruling),
                          ),
                        ),
                    ],
                  ),
                ),
                if (travel.on) ...[
                  const SizedBox(height: AppSpacing.md),
                  Text(
                    l10n.travelLogHint,
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                ],
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// Today's five prayers at one place, in that place's own time.
class _Times extends ConsumerWidget {
  const _Times({required this.place, required this.now, super.key});

  final PrayerPlace place;
  final DateTime now;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final clock = DateFormat.jm(
      Localizations.localeOf(context).toLanguageTag(),
    );
    final schedule = PrayerSchedule.calculate(
      place: place,
      now: now,
      hanafi: ref.watch(hanafiAsrProvider),
    );
    return MadarCard(
      margin: const EdgeInsets.only(top: AppSpacing.sm),
      padding: const EdgeInsets.symmetric(
        vertical: AppSpacing.md,
        horizontal: AppSpacing.sm,
      ),
      child: Row(
        children: [
          for (final event in schedule.today)
            if (event.slot != PrayerSlot.sunrise)
              Expanded(
                child: Column(
                  children: [
                    FittedBox(
                      fit: BoxFit.scaleDown,
                      child: Text(
                        prayerName(event.slot, l10n),
                        style: theme.textTheme.bodySmall,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.xs),
                    FittedBox(
                      fit: BoxFit.scaleDown,
                      child: Text(
                        clock.format(event.time),
                        style: theme.textTheme.titleSmall,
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
