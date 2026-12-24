import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../journeys/application/journeys_catalog.dart';
import '../../journeys/presentation/journeys_screens.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../worship/application/worship_location.dart';
import '../../worship_log/application/worship_log_controller.dart';
import '../../worship_log/domain/worship_log.dart';
import '../domain/ramadan.dart';

/// Ramadan days for the current location, or null outside Ramadan or
/// without a location.
final ramadanDaysProvider = Provider.autoDispose
    .family<List<RamadanDay>?, DateTime>((ref, now) {
      final dates = ramadanDates(
        now,
        hijriAdjust: ref.watch(hijriAdjustProvider),
      );
      if (dates == null) return null;
      final place = ref.watch(prayerPlaceProvider);
      if (place == null) return null;
      final hanafi = ref.watch(hanafiAsrProvider);
      return imsakiya(
        dates,
        (noon) =>
            PrayerSchedule.calculate(place: place, now: noon, hanafi: hanafi),
      );
    });

DateTime _today() {
  final now = DateTime.now();
  return DateTime(now.year, now.month, now.day);
}

String _countdown(Duration left, String Function(num) number) {
  final seconds = left.inSeconds.clamp(0, 86400 * 2);
  String two(int value) => number(value).padLeft(2, number(0));
  return '${number(seconds ~/ 3600)}:${two(seconds ~/ 60 % 60)}:${two(seconds % 60)}';
}

/// Shown on the home screen during Ramadan: the next iftar or imsak.
/// Ramadan's own night blue, used only in its sections.
const _night = Color(0xFF16204A);

/// The gold label the Ramadan sections carry, such as the day of the month.
class _GoldPill extends StatelessWidget {
  const _GoldPill(this.label);

  final String label;

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    return MadarPill(
      label,
      background: dark ? const Color(0xFF3A2E14) : const Color(0xFFF6EBD3),
      foreground: dark ? const Color(0xFFE8CB8A) : const Color(0xFF6E5420),
    );
  }
}

class RamadanHomeCard extends ConsumerWidget {
  const RamadanHomeCard({required this.now, super.key});

  final DateTime now;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final days = ref.watch(ramadanDaysProvider(_today()));
    final state = days == null ? null : ramadanNow(days, now);
    if (state == null) return const SizedBox.shrink();
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final time = DateFormat.jm(language);
    final left = state.at.difference(now);
    // The design's night-blue Ramadan card with its gold label.
    const ink = Colors.white;
    return Material(
      key: const ValueKey('ramadan-home-card'),
      color: _night,
      shape: RoundedRectangleBorder(borderRadius: context.corners(18)),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => context.push(AppRoutes.ramadan),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  spacing: 6,
                  children: [
                    _GoldPill(l10n.ramadanDay(number(state.day))),
                    Text(
                      state.target == RamadanCountdown.iftar
                          ? l10n.ramadanUntilIftar
                          : l10n.ramadanUntilImsak,
                      style: const TextStyle(
                        color: ink,
                        fontSize: 15,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                    Text(
                      '${number(left.inHours)}:${number(left.inMinutes % 60).padLeft(2, number(0))}'
                      '${context.labelSeparator}${time.format(state.at)}',
                      style: theme.textTheme.titleLarge?.copyWith(
                        color: ink,
                        fontWeight: FontWeight.w700,
                        fontFeatures: const [FontFeature.tabularFigures()],
                      ),
                    ),
                  ],
                ),
              ),
              const Icon(Icons.nightlight_round, color: Color(0xFFE8CB8A)),
            ],
          ),
        ),
      ),
    );
  }
}

class RamadanScreen extends ConsumerStatefulWidget {
  const RamadanScreen({super.key, this.clock = DateTime.now});

  final DateTime Function() clock;

  @override
  ConsumerState<RamadanScreen> createState() => _RamadanScreenState();
}

class _RamadanScreenState extends ConsumerState<RamadanScreen> {
  late final Timer _tick;

  @override
  void initState() {
    super.initState();
    _tick = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted) setState(() {});
    });
  }

  @override
  void dispose() {
    _tick.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final time = DateFormat.jm(language);
    final now = widget.clock();
    final today = DateTime(now.year, now.month, now.day);
    final days = ref.watch(ramadanDaysProvider(today));
    final location = ref.watch(worshipLocationProvider);
    final edition = ref.watch(mushafEditionProvider).asData?.value;
    final state = days == null ? null : ramadanNow(days, now);
    final upcoming = days == null
        ? ramadanDates(
            now,
            upcoming: true,
            hijriAdjust: ref.watch(hijriAdjustProvider),
          )
        : null;
    final place = ref.watch(prayerPlaceProvider);
    final hanafi = ref.watch(hanafiAsrProvider);
    final next = upcoming == null || place == null
        ? null
        : imsakiya(
            upcoming,
            (noon) => PrayerSchedule.calculate(
              place: place,
              now: noon,
              hanafi: hanafi,
            ),
          );

    return Scaffold(
      appBar: AppBar(title: Text(l10n.ramadanTitle)),
      body: ListView(
        padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                if (location.point == null) ...[
                  Text(
                    l10n.ramadanGreeting,
                    style: theme.textTheme.headlineMedium?.copyWith(
                      color: theme.colorScheme.secondary,
                    ),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  Text(l10n.remindersNeedsLocation),
                ] else if (days == null) ...[
                  Text(
                    l10n.ramadanGreeting,
                    style: theme.textTheme.headlineMedium?.copyWith(
                      color: theme.colorScheme.secondary,
                    ),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  if (upcoming != null)
                    MadarHero(
                      color: _night,
                      child: Column(
                        key: const ValueKey('ramadan-days-left'),
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            l10n.digits(
                              l10n.ramadanDaysLeft(
                                upcoming.first
                                    .difference(
                                      DateTime.utc(
                                        now.year,
                                        now.month,
                                        now.day,
                                      ),
                                    )
                                    .inDays,
                              ),
                            ),
                            style: const TextStyle(
                              color: Colors.white,
                              fontSize: 26,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                          const SizedBox(height: AppSpacing.xs),
                          Text(
                            l10n.ramadanNotNow(
                              DateFormat.yMMMMd(language)
                                  .format(upcoming.first),
                            ),
                            style: const TextStyle(
                              color: Color(0xDBFFFFFF),
                              fontSize: 13,
                            ),
                          ),
                        ],
                      ),
                    ),
                ] else ...[
                  if (state != null)
                    // The design's night-blue countdown with the gold day.
                    MadarHero(
                      color: _night,
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          _GoldPill(l10n.ramadanDay(number(state.day))),
                          const SizedBox(height: AppSpacing.sm),
                          Text(
                            state.target == RamadanCountdown.iftar
                                ? l10n.ramadanUntilIftar
                                : l10n.ramadanUntilImsak,
                            style: const TextStyle(
                              color: Color(0xDBFFFFFF),
                              fontSize: 13,
                              fontWeight: FontWeight.w600,
                            ),
                          ),
                          Text(
                            _countdown(state.at.difference(now), number),
                            key: const ValueKey('ramadan-countdown'),
                            style: const TextStyle(
                              color: Colors.white,
                              fontSize: 34,
                              fontWeight: FontWeight.w700,
                              fontFeatures: [FontFeature.tabularFigures()],
                            ),
                          ),
                          Text(
                            state.target == RamadanCountdown.iftar
                                ? l10n.ramadanMaghrib(time.format(state.at))
                                : l10n.ramadanImsak(time.format(state.at)),
                            style: const TextStyle(
                              color: Color(0xDBFFFFFF),
                              fontSize: 12.5,
                            ),
                          ),
                        ],
                      ),
                    ),
                  if (edition != null && state != null) ...[
                    const SizedBox(height: AppSpacing.md),
                    _Khatma(day: state.day, edition: edition),
                    const SizedBox(height: AppSpacing.md),
                    _LastTen(day: state.day, edition: edition),
                  ],
                  ..._imsakiyaTable(
                    l10n.ramadanImsakiya,
                    days,
                    highlighted: state?.day,
                  ),
                ],
                for (final summary in readJourneySummaries(
                  ref,
                ).where((s) => ramadanJourney(s.definition))) ...[
                  const SizedBox(height: AppSpacing.md),
                  JourneyHomeCard(summary: summary),
                ],
                const SizedBox(height: AppSpacing.md),
                const _QadaCard(),
                if (days == null && next != null)
                  ..._imsakiyaTable(l10n.ramadanNextImsakiya, next),
              ],
            ),
          ),
        ],
      ),
    );
  }

  /// The month's days with the end of the night meal and the two prayers
  /// that open and close the fast.
  List<Widget> _imsakiyaTable(
    String title,
    List<RamadanDay> days, {
    int? highlighted,
  }) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final time = DateFormat.jm(language);
    final highlight = MadarCategory.now.colors(theme.brightness).background;
    return [
      MadarSectionTitle(title),
      Text(l10n.ramadanImsakNote, style: theme.textTheme.bodySmall),
      const SizedBox(height: AppSpacing.sm),
      MadarCard(
        padding: const EdgeInsets.symmetric(vertical: 6),
        child: Table(
          key: const ValueKey('ramadan-imsakiya'),
          columnWidths: const {0: FlexColumnWidth(1.4)},
          children: [
            TableRow(
              children: [
                for (final header in [
                  l10n.ramadanColumnDay,
                  l10n.ramadanColumnImsak,
                  l10n.prayerFajr,
                  l10n.prayerMaghrib,
                ])
                  _cell(header, theme.textTheme.labelMedium),
              ],
            ),
            for (final day in days)
              TableRow(
                decoration: BoxDecoration(
                  color: highlighted == day.day ? highlight : null,
                ),
                children: [
                  _cell(
                    '${number(day.day)}${context.labelSeparator}${DateFormat.MMMd(language).format(day.date)}',
                    theme.textTheme.bodySmall,
                  ),
                  _cell(time.format(day.imsak), theme.textTheme.bodySmall),
                  _cell(time.format(day.fajr), theme.textTheme.bodySmall),
                  _cell(time.format(day.maghrib), theme.textTheme.bodySmall),
                ],
              ),
          ],
        ),
      ),
    ];
  }

  static Widget _cell(String text, TextStyle? style) => Padding(
    padding: const EdgeInsets.symmetric(
      horizontal: AppSpacing.sm,
      vertical: AppSpacing.sm,
    ),
    child: Text(text, style: style, textAlign: TextAlign.center),
  );
}

/// The fasts still to be made up, with the way to the page that keeps them.
class _QadaCard extends ConsumerWidget {
  const _QadaCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final owed =
        ref.watch(worshipLogProvider).asData?.value?.owed(Qada.fast) ?? 0;
    return MadarCard(
      key: const ValueKey('ramadan-qada'),
      padding: EdgeInsets.zero,
      child: ListTile(
        leading: const MadarRowIcon(
          Icons.event_repeat_outlined,
          category: MadarCategory.now,
        ),
        title: Text(l10n.ramadanQadaTitle),
        subtitle: Text(
          owed > 0
              ? l10n.digits(l10n.ramadanQadaOwed(owed))
              : l10n.ramadanQadaNone,
          style: theme.textTheme.bodySmall,
        ),
        trailing: const Icon(Icons.chevron_right),
        onTap: () => context.push(AppRoutes.progress),
      ),
    );
  }
}

/// A juz a day finishes the Quran in the month.
class _Khatma extends StatelessWidget {
  const _Khatma({required this.day, required this.edition});

  final int day;
  final MushafEdition edition;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final juz = day.clamp(1, edition.juzStarts.length);
    final start = edition.verses[edition.juzStarts[juz - 1]].ref;
    final theme = Theme.of(context);
    void open() => context.go(AppRoutes.verse(start.surah, start.ayah));
    return MadarCard(
      onTap: open,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  l10n.ramadanKhatma,
                  style: theme.textTheme.titleMedium?.copyWith(
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
              TextButton(onPressed: open, child: Text(l10n.ramadanOpenJuz)),
            ],
          ),
          _GoldPill(l10n.ramadanKhatmaToday(number(juz))),
          const SizedBox(height: AppSpacing.md),
          MadarBar(value: juz / edition.juzStarts.length),
        ],
      ),
    );
  }
}

class _LastTen extends StatelessWidget {
  const _LastTen({required this.day, required this.edition});

  final int day;
  final MushafEdition edition;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final inLastTen = day >= 20;
    // Al-Qadr 97:3, from the verified bundled edition.
    final verse = edition.surahs[96].verses[2];
    final theme = Theme.of(context);
    return MadarCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const MadarRowIcon(
                Icons.nightlight_round,
                category: MadarCategory.now,
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      l10n.ramadanLastTen,
                      style: theme.textTheme.titleMedium?.copyWith(
                        fontSize: 15,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                    Text(
                      inLastTen
                          ? l10n.ramadanLastTenNow
                          : l10n.ramadanLastTenIn(number(20 - day)),
                      style: theme.textTheme.bodySmall?.copyWith(
                        fontSize: 12.5,
                        color: theme.colorScheme.onSurfaceVariant,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(
            verse,
            textDirection: TextDirection.rtl,
            style: const TextStyle(
              fontFamily: AppTheme.quranFontFamily,
              fontSize: 22,
              height: 1.8,
            ),
          ),
        ],
      ),
    );
  }
}
