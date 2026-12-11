import 'dart:async';

import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/app_locales.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../domain/prayer_schedule.dart';

String prayerName(PrayerSlot slot, AppLocalizations l10n) => switch (slot) {
  PrayerSlot.fajr => l10n.prayerFajr,
  PrayerSlot.sunrise => l10n.prayerSunrise,
  PrayerSlot.dhuhr => l10n.prayerDhuhr,
  PrayerSlot.asr => l10n.prayerAsr,
  PrayerSlot.maghrib => l10n.prayerMaghrib,
  PrayerSlot.isha => l10n.prayerIsha,
};

/// «2:05:09» or «5:09», in the language's digits.
String clockDuration(Duration value, String language, {bool seconds = true}) {
  final total = value.inSeconds.abs();
  String two(int n) => n.toString().padLeft(2, '0');
  final hours = total ~/ 3600;
  final minutes = total ~/ 60 % 60;
  final text = seconds
      ? (hours > 0
            ? '$hours:${two(minutes)}:${two(total % 60)}'
            : '$minutes:${two(total % 60)}')
      : '$hours:${two(minutes)}';
  return localizedDigits(text, language);
}

/// Rebuilds every second with the current time, counted from [start] so
/// tests can fix the clock.
class _Ticking extends StatefulWidget {
  const _Ticking({required this.start, required this.builder});

  final DateTime start;
  final Widget Function(BuildContext context, DateTime now) builder;

  @override
  State<_Ticking> createState() => _TickingState();
}

class _TickingState extends State<_Ticking> {
  final _watch = Stopwatch()..start();
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _timer = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted && TickerMode.valuesOf(context).enabled) setState(() {});
    });
  }

  @override
  void didUpdateWidget(_Ticking old) {
    super.didUpdateWidget(old);
    if (old.start != widget.start) _watch.reset();
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) =>
      widget.builder(context, widget.start.add(_watch.elapsed));
}

class NextPrayerCard extends StatelessWidget {
  const NextPrayerCard({
    required this.schedule,
    required this.now,
    required this.location,
    this.showOverview = false,
    super.key,
  });

  final PrayerSchedule schedule;
  final DateTime now;
  final String location;
  final bool showOverview;

  @override
  Widget build(BuildContext context) {
    final locale = Localizations.localeOf(context);
    final language = locale.languageCode;
    final clock = DateFormat.jm(locale.toLanguageTag());
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final text = theme.textTheme;
    final scheme = theme.colorScheme;
    return DecoratedBox(
      decoration: BoxDecoration(
        borderRadius: AppRadii.xlAll,
        gradient: LinearGradient(
          begin: AlignmentDirectional.topStart,
          end: AlignmentDirectional.bottomEnd,
          colors: [scheme.surfaceContainerHigh, scheme.surfaceContainer],
        ),
      ),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: DefaultTextStyle.merge(
          style: TextStyle(color: scheme.onSurface),
          child: _Ticking(
            start: now,
            builder: (context, now) {
              final next = schedule.next;
              return Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('${l10n.nextPrayer}${context.labelSeparator}$location'),
                  const SizedBox(height: AppSpacing.xs),
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.end,
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              prayerName(next.slot, l10n),
                              style: text.headlineMedium?.copyWith(
                                color: scheme.onSurface,
                              ),
                            ),
                            Text(
                              clock.format(next.time),
                              style: text.titleMedium?.copyWith(
                                color: scheme.onSurface,
                              ),
                            ),
                          ],
                        ),
                      ),
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.end,
                        children: [
                          Text(
                            l10n.prayerRemaining,
                            style: text.labelMedium?.copyWith(
                              color: scheme.onSurface.withValues(alpha: 0.8),
                            ),
                          ),
                          Text(
                            clockDuration(next.time.difference(now), language),
                            key: const Key('next-prayer-countdown'),
                            textDirection: TextDirection.ltr,
                            style: text.headlineSmall?.copyWith(
                              color: scheme.primary,
                              fontFeatures: const [
                                FontFeature.tabularFigures(),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                  if (showOverview) ...[
                    const SizedBox(height: AppSpacing.sm),
                    Divider(color: scheme.outlineVariant),
                    for (final event in schedule.today)
                      _PrayerLine(
                        event: event,
                        now: now,
                        next: event == next,
                        time: clock.format(event.time),
                      ),
                  ],
                ],
              );
            },
          ),
        ),
      ),
    );
  }
}

class _PrayerLine extends StatelessWidget {
  const _PrayerLine({
    required this.event,
    required this.now,
    required this.next,
    required this.time,
  });

  final PrayerEvent event;
  final DateTime now;
  final bool next;
  final String time;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final theme = Theme.of(context);
    final text = theme.textTheme;
    final scheme = theme.colorScheme;
    final left = event.time.difference(now);
    final passed = left.isNegative;
    final relative = passed
        ? l10n.prayerSince(clockDuration(left, language, seconds: false))
        : l10n.prayerIn(clockDuration(left, language));
    final color = next
        ? scheme.primary
        : scheme.onSurface.withValues(alpha: passed ? 0.6 : 1);
    final style = text.bodyMedium?.copyWith(
      color: color,
      fontWeight: next ? FontWeight.w700 : null,
    );
    return Padding(
      key: ValueKey('home-prayer-${event.slot.name}'),
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        children: [
          SizedBox(
            width: 64,
            child: Text(prayerName(event.slot, l10n), style: style),
          ),
          SizedBox(width: 72, child: Text(time, style: style)),
          Expanded(
            child: Text(
              relative,
              textAlign: TextAlign.end,
              style: style?.copyWith(
                fontFeatures: const [FontFeature.tabularFigures()],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// The night card of the next prayer: where, which prayer, a live countdown
/// and a ring over the wait; optionally the day's five prayers below it.
/// Between an adhan and its iqama it counts down to the iqama instead.
class PrayerHeroCard extends StatelessWidget {
  const PrayerHeroCard({
    required this.schedule,
    required this.now,
    super.key,
    this.location,
    this.iqama,
    this.previous,
    this.onTap,
    this.showDay = true,
  });

  final PrayerSchedule schedule;
  final DateTime now;
  final String? location;
  final ({PrayerEvent event, DateTime iqama})? iqama;

  /// When the current wait began, for the ring. Without it the ring spans
  /// the time since the last prayer of the day, or six hours.
  final DateTime? previous;
  final VoidCallback? onTap;
  final bool showDay;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final colors = madarHeroColors(context);
    final locale = Localizations.localeOf(context);
    final clock = DateFormat.jm(locale.toLanguageTag());
    return MadarHero(
      key: const Key('prayer-hero'),
      onTap: onTap,
      padding: const EdgeInsets.fromLTRB(18, 18, 18, 16),
      child: _Ticking(
        start: now,
        builder: (context, now) {
          final next = schedule.next;
          final iqama = this.iqama;
          final target = iqama?.iqama ?? next.time;
          final passed = schedule.today.where((e) => !e.time.isAfter(now));
          final from =
              iqama?.event.time ??
              previous ??
              (passed.isEmpty
                  ? target.subtract(const Duration(hours: 6))
                  : passed.last.time);
          final total = target.difference(from).inSeconds;
          final left = target.difference(now);
          final progress = total <= 0
              ? 0.0
              : (1 - left.inSeconds / total).clamp(0.0, 1.0);
          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  Icon(Icons.place_outlined, size: 16, color: colors.glow),
                  const SizedBox(width: AppSpacing.xs),
                  Expanded(
                    child: Text(
                      [?location, l10n.nextPrayer].join(context.labelSeparator),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: colors.glow,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: AppSpacing.xs),
              Row(
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          iqama == null
                              ? prayerName(next.slot, l10n)
                              : l10n.iqamaOf(
                                  prayerName(iqama.event.slot, l10n),
                                ),
                          style: theme.textTheme.headlineLarge
                              ?.merge(AppTheme.headingStyle(FontWeight.w800))
                              .copyWith(color: colors.ink),
                        ),
                        Text(
                          l10n.prayerIn(
                            clockDuration(left, locale.languageCode),
                          ),
                          key: const Key('next-prayer-countdown'),
                          style: theme.textTheme.bodyMedium?.copyWith(
                            color: colors.ink,
                            fontWeight: FontWeight.w600,
                            fontFeatures: const [FontFeature.tabularFigures()],
                          ),
                        ),
                      ],
                    ),
                  ),
                  SizedBox.square(
                    dimension: 60,
                    child: CircularProgressIndicator(
                      value: progress.toDouble(),
                      strokeWidth: 6,
                      strokeCap: StrokeCap.round,
                      color: theme.colorScheme.primary,
                      backgroundColor: colors.ink.withValues(alpha: .16),
                    ),
                  ),
                ],
              ),
              if (showDay) ...[
                const SizedBox(height: AppSpacing.md),
                Divider(height: 1, color: colors.ink.withValues(alpha: .16)),
                const SizedBox(height: AppSpacing.md),
                Row(
                  children: [
                    // Sunrise too: it ends the time of Fajr.
                    for (final event in schedule.today)
                      Expanded(
                        child: _DayDot(
                          key: ValueKey('hero-prayer-${event.slot.name}'),
                          name: prayerName(event.slot, l10n),
                          time: clock.format(event.time),
                          next: iqama == null && event == next,
                          passed: !event.time.isAfter(now),
                        ),
                      ),
                  ],
                ),
              ],
            ],
          );
        },
      ),
    );
  }
}

class _DayDot extends StatelessWidget {
  const _DayDot({
    required this.name,
    required this.time,
    required this.next,
    required this.passed,
    super.key,
  });

  final String name;
  final String time;
  final bool next;
  final bool passed;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = madarHeroColors(context);
    final accent = theme.colorScheme.primary;
    final faded = colors.ink.withValues(alpha: passed ? .55 : .85);
    return Semantics(
      selected: next,
      child: Column(
        children: [
          Container(
            width: 10,
            height: 10,
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              color: next
                  ? accent
                  : passed
                  ? colors.ink.withValues(alpha: .4)
                  : Colors.transparent,
              border: next || passed
                  ? null
                  : Border.all(
                      color: colors.ink.withValues(alpha: .4),
                      width: 2,
                    ),
              boxShadow: next
                  ? [
                      BoxShadow(
                        color: accent.withValues(alpha: .35),
                        spreadRadius: 4,
                      ),
                    ]
                  : null,
            ),
          ),
          const SizedBox(height: 6),
          FittedBox(
            fit: BoxFit.scaleDown,
            child: Text(
              name,
              maxLines: 1,
              style: theme.textTheme.labelMedium?.copyWith(
                color: next ? colors.glow : faded,
                fontWeight: next ? FontWeight.w700 : FontWeight.w500,
              ),
            ),
          ),
          FittedBox(
            fit: BoxFit.scaleDown,
            child: Text(
              time,
              maxLines: 1,
              style: theme.textTheme.labelSmall?.copyWith(
                color: next ? colors.ink : faded,
              ),
            ),
          ),
        ],
      ),
    );
  }
}
