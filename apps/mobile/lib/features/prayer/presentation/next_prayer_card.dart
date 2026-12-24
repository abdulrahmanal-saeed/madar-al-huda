import 'dart:async';

import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/app_locales.dart';
import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_look.dart';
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

/// A wait in words, to the minute: a pill that read "11:44" looked like a
/// time of day.
String spokenDuration(AppLocalizations l10n, Duration value) {
  final total = value.inSeconds.abs();
  final hours = total ~/ 3600;
  // Rounded up, so the last minute still says one minute.
  var minutes = ((total % 3600) / 60).ceil();
  var whole = hours;
  if (minutes == 60) {
    whole++;
    minutes = 0;
  }
  if (whole == 0) {
    return l10n.digits(l10n.durationMinutes(minutes == 0 ? 1 : minutes));
  }
  final long = l10n.digits(l10n.durationHours(whole));
  if (minutes == 0) return long;
  return l10n.durationBoth(long, l10n.digits(l10n.durationMinutes(minutes)));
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
        borderRadius: context.corners(AppRadii.xl),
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
    final theme = Theme.of(context);
    final text = theme.textTheme;
    final scheme = theme.colorScheme;
    final left = event.time.difference(now);
    final passed = left.isNegative;
    final relative = passed
        ? l10n.prayerSince(spokenDuration(l10n, left))
        : l10n.prayerIn(spokenDuration(l10n, left));
    final color = next
        ? scheme.primary
        : passed
        ? scheme.onSurfaceVariant
        : scheme.onSurface;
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

/// The night card of the next prayer, as on the Today board: which prayer
/// and when, a coral pill with the live countdown, then the day's prayers
/// with the next one lit, and an optional [footer] (the remembrance due
/// now). With [showDay] off it is the prayer screen's compact card: the
/// countdown large and a ring over the wait. Between an adhan and its iqama
/// it counts down to the iqama instead.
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
    this.footer,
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

  /// Shown at the foot of the card, such as the remembrance due now.
  final Widget? footer;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final colors = madarHeroColors(context);
    final locale = Localizations.localeOf(context);
    final clock = DateFormat.jm(locale.toLanguageTag());
    final soft = colors.ink.withValues(alpha: .86);
    return MadarHero(
      key: const Key('prayer-hero'),
      onTap: onTap,
      child: _Ticking(
        start: now,
        builder: (context, now) {
          final next = schedule.next;
          final iqama = this.iqama;
          final target = iqama?.iqama ?? next.time;
          final left = target.difference(now);
          final name = iqama == null
              ? prayerName(next.slot, l10n)
              : l10n.iqamaOf(prayerName(iqama.event.slot, l10n));
          final kicker = Text(
            [?location, l10n.nextPrayer].join(context.labelSeparator),
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.bodySmall?.copyWith(color: soft),
          );
          if (!showDay) {
            final passed = schedule.today.where((e) => !e.time.isAfter(now));
            final from =
                iqama?.event.time ??
                previous ??
                (passed.isEmpty
                    ? target.subtract(const Duration(hours: 6))
                    : passed.last.time);
            final total = target.difference(from).inSeconds;
            final progress = total <= 0
                ? 0.0
                : (1 - left.inSeconds / total).clamp(0.0, 1.0);
            return Row(
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      kicker,
                      Text(
                        name,
                        style: theme.textTheme.titleMedium?.copyWith(
                          color: colors.ink,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                      Text(
                        clockDuration(left, locale.languageCode),
                        key: const Key('next-prayer-countdown'),
                        textDirection: TextDirection.ltr,
                        style: TextStyle(
                          color: colors.ink,
                          fontSize: 34,
                          height: 1.25,
                          fontWeight: FontWeight.w700,
                          fontFeatures: const [FontFeature.tabularFigures()],
                        ),
                      ),
                    ],
                  ),
                ),
                _WaitRing(progress: progress.toDouble()),
              ],
            );
          }
          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  Expanded(child: kicker),
                  const SizedBox(width: AppSpacing.sm),
                  _CountdownPill(
                    text: l10n.prayerIn(spokenDuration(l10n, left)),
                  ),
                ],
              ),
              const SizedBox(height: 2),
              // The prayer and its time get the whole width and one line, so
              // a long one («إقامة العشاء») never wraps or jumps as the
              // countdown changes; a narrow phone shrinks it instead.
              FittedBox(
                fit: BoxFit.scaleDown,
                alignment: AlignmentDirectional.centerStart,
                child: Text(
                  '${DateUtils.isSameDay(target, now) ? name : l10n.prayerTomorrow(name)} ${clock.format(target)}',
                  maxLines: 1,
                  style: TextStyle(
                    color: colors.ink,
                    fontSize: 30,
                    height: 1.3,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              const SizedBox(height: AppSpacing.md),
              Row(
                spacing: 4,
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
              ?footer,
            ],
          );
        },
      ),
    );
  }
}

/// The coral pill with a live dot that carries the countdown.
class _CountdownPill extends StatelessWidget {
  const _CountdownPill({required this.text});

  final String text;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    // The night palette's coral is too light under white text.
    final now = theme.brightness == Brightness.dark
        ? const Color(0xFFC43F23)
        : theme.colorScheme.secondary;
    return DecoratedBox(
      decoration: BoxDecoration(
        color: now,
        borderRadius: BorderRadius.circular(999),
      ),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          spacing: 6,
          children: [
            const DecoratedBox(
              decoration: BoxDecoration(
                color: Colors.white,
                shape: BoxShape.circle,
              ),
              child: SizedBox.square(dimension: 6),
            ),
            Text(
              text,
              key: const Key('next-prayer-countdown'),
              style: const TextStyle(
                color: Colors.white,
                fontSize: 12,
                fontWeight: FontWeight.w600,
                fontFeatures: [FontFeature.tabularFigures()],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// A thin white ring over the wait with its percentage inside.
class _WaitRing extends StatelessWidget {
  const _WaitRing({required this.progress});

  final double progress;

  @override
  Widget build(BuildContext context) {
    final colors = madarHeroColors(context);
    final language = Localizations.localeOf(context).languageCode;
    return SizedBox.square(
      dimension: 64,
      child: Stack(
        alignment: Alignment.center,
        children: [
          Positioned.fill(
            child: CircularProgressIndicator(
              value: progress,
              strokeWidth: 3,
              strokeCap: StrokeCap.round,
              color: colors.ink,
              backgroundColor: colors.ink.withValues(alpha: .3),
            ),
          ),
          // A number alone said nothing: how much of the wait has passed.
          Padding(
            padding: const EdgeInsets.all(8),
            child: FittedBox(
              fit: BoxFit.scaleDown,
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    localizedDigits('${(progress * 100).round()}%', language),
                    style: TextStyle(
                      color: colors.ink,
                      fontSize: 13,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  Text(
                    context.l10n.prayerWaitPassed,
                    style: TextStyle(color: colors.ink, fontSize: 10.5),
                  ),
                ],
              ),
            ),
          ),
        ],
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
    final colors = madarHeroColors(context);
    final faded = colors.ink.withValues(alpha: passed && !next ? .82 : 1);
    return Semantics(
      selected: next,
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 300),
        padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 2),
        decoration: BoxDecoration(
          color: next ? colors.ink.withValues(alpha: .16) : Colors.transparent,
          borderRadius: context.corners(12),
        ),
        child: Column(
          children: [
            FittedBox(
              fit: BoxFit.scaleDown,
              child: Text(
                name,
                maxLines: 1,
                style: TextStyle(color: faded, fontSize: 12),
              ),
            ),
            FittedBox(
              fit: BoxFit.scaleDown,
              child: Text(
                time,
                maxLines: 1,
                style: TextStyle(
                  color: colors.ink,
                  fontSize: 14,
                  fontWeight: FontWeight.w600,
                  fontFeatures: const [FontFeature.tabularFigures()],
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
