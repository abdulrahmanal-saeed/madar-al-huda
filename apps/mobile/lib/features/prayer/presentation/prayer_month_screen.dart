import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/share_picture.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../worship/application/worship_location.dart';
import '../../worship/presentation/worship_location_picker.dart';
import '../application/prayer_preferences.dart';
import '../domain/prayer_month.dart';
import '../domain/prayer_schedule.dart';
import 'next_prayer_card.dart';

/// The prayer times of a whole Gregorian or Hijri month, to read and to share
/// as a picture.
class PrayerMonthScreen extends ConsumerStatefulWidget {
  const PrayerMonthScreen({super.key, this.clock = DateTime.now});

  final DateTime Function() clock;

  @override
  ConsumerState<PrayerMonthScreen> createState() => _PrayerMonthScreenState();
}

class _PrayerMonthScreenState extends ConsumerState<PrayerMonthScreen> {
  bool _hijri = false;

  /// Months from the current one.
  int _offset = 0;

  /// Today's row, brought into view once when this month is first shown.
  final _todayRow = GlobalKey();
  bool _findToday = true;

  void _showToday() {
    final row = _todayRow.currentContext;
    if (row == null) return;
    // Only up and down: a wide table keeps its place sideways.
    Scrollable.maybeOf(
      row,
      axis: Axis.vertical,
    )?.position.ensureVisible(row.findRenderObject()!, alignment: .5);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final place = ref.watch(prayerPlaceProvider);
    final language = Localizations.localeOf(context).languageCode;
    final city = ref.watch(worshipLocationProvider).place?.label(language);
    PrayerMonth? month;
    if (place != null) {
      final adjust = ref.watch(hijriAdjustProvider);
      final hanafi = ref.watch(hanafiAsrProvider);
      // Today where the prayer times are, not where the phone's clock is.
      final today = PrayerSchedule.calculate(
        place: place,
        now: widget.clock(),
        hanafi: hanafi,
      ).today.first.time;
      final days = monthDays(
        today,
        hijri: _hijri,
        offset: _offset,
        hijriAdjust: adjust,
      );
      month = PrayerMonth(
        hijri: _hijri,
        adjust: adjust,
        today: DateTime.utc(today.year, today.month, today.day),
        days: days,
        times: monthTimes(days, place: place, hanafi: hanafi),
        city: city ?? '',
        method: l10n.prayerMethodName(place.method.name),
      );
    }
    if (month != null && _findToday) {
      _findToday = false;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _showToday();
      });
    }

    return Scaffold(
      appBar: AppBar(
        title: Text(l10n.prayerMonthTitle),
        actions: [
          if (month case final month?)
            IconButton(
              key: const Key('prayer-month-share'),
              tooltip: l10n.prayerMonthShare,
              onPressed: () => unawaited(
                showDialog<void>(
                  context: context,
                  builder: (_) => _ShareDialog(month: month),
                ),
              ),
              icon: const Icon(Icons.share_outlined),
            ),
        ],
      ),
      body: ListView(
        padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                if (month == null)
                  const WorshipLocationPicker(compact: true)
                else ...[
                  SegmentedButton<bool>(
                    key: const Key('prayer-month-calendar'),
                    showSelectedIcon: false,
                    segments: [
                      ButtonSegment(
                        value: false,
                        label: Text(l10n.calendarGregorian),
                      ),
                      ButtonSegment(
                        value: true,
                        label: Text(l10n.calendarHijri),
                      ),
                    ],
                    selected: {_hijri},
                    onSelectionChanged: (value) => setState(() {
                      _hijri = value.single;
                      _offset = 0;
                      _findToday = true;
                    }),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  _MonthBar(
                    month: month,
                    offset: _offset,
                    onChange: (offset) => setState(() => _offset = offset),
                  ),
                  const SizedBox(height: AppSpacing.sm),
                  MadarCard(
                    padding: const EdgeInsets.symmetric(vertical: 6),
                    child: LayoutBuilder(
                      builder: (context, box) {
                        // Large text gets a wider table that scrolls sideways
                        // instead of broken times.
                        final wanted =
                            MediaQuery.textScalerOf(context).scale(13) * 25;
                        return SingleChildScrollView(
                          scrollDirection: Axis.horizontal,
                          child: SizedBox(
                            width: wanted > box.maxWidth
                                ? wanted
                                : box.maxWidth,
                            child: PrayerMonthTable(
                              month: month!,
                              todayKey: _todayRow,
                            ),
                          ),
                        );
                      },
                    ),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  Text(
                    [month.city, month.method].join(context.labelSeparator),
                    textAlign: TextAlign.center,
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

/// One month of prayer times with what a reader needs to know about them.
class PrayerMonth {
  const PrayerMonth({
    required this.hijri,
    required this.adjust,
    required this.today,
    required this.days,
    required this.times,
    required this.city,
    required this.method,
  });

  final bool hijri;
  final int adjust;
  final DateTime today;
  final List<DateTime> days;
  final List<PrayerSchedule> times;
  final String city;
  final String method;

  /// «ديسمبر ٢٠٢٦» or «رجب ١٤٤٨ هـ».
  String title(String language) => hijri
      ? civilHijriMonth(days.first, language, adjust: adjust)
      : DateFormat.yMMMM(language).format(days.first);

  /// The months of the other calendar that this one falls in.
  String subtitle(String language) {
    final names = [
      for (final day in [days.first, days.last])
        hijri
            ? DateFormat.yMMMM(language).format(day)
            : civilHijriMonth(day, language, adjust: adjust),
    ];
    return names.toSet().join(' – ');
  }

  (int, int) numbers(DateTime day) {
    final other = civilHijri(day, adjust: adjust)!.day;
    return hijri ? (other, day.day) : (day.day, other);
  }
}

class _MonthBar extends StatelessWidget {
  const _MonthBar({
    required this.month,
    required this.offset,
    required this.onChange,
  });

  final PrayerMonth month;
  final int offset;
  final ValueChanged<int> onChange;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    return Row(
      children: [
        IconButton.outlined(
          key: const Key('prayer-month-previous'),
          tooltip: l10n.prayerMonthPrevious,
          onPressed: offset > -12 ? () => onChange(offset - 1) : null,
          icon: const Icon(Icons.chevron_left),
        ),
        Expanded(
          child: Column(
            children: [
              Text(
                month.title(language),
                key: const Key('prayer-month-name'),
                textAlign: TextAlign.center,
                style: theme.textTheme.titleMedium?.copyWith(
                  fontWeight: FontWeight.w700,
                ),
              ),
              Text(
                month.subtitle(language),
                textAlign: TextAlign.center,
                style: theme.textTheme.bodySmall?.copyWith(
                  color: theme.colorScheme.onSurfaceVariant,
                ),
              ),
            ],
          ),
        ),
        IconButton.outlined(
          key: const Key('prayer-month-next'),
          tooltip: l10n.prayerMonthNext,
          onPressed: offset < 12 ? () => onChange(offset + 1) : null,
          icon: const Icon(Icons.chevron_right),
        ),
      ],
    );
  }
}

/// The table itself, shared by the page and the picture.
class PrayerMonthTable extends StatelessWidget {
  const PrayerMonthTable({
    required this.month,
    super.key,
    this.markToday = true,
    this.todayKey,
  });

  final PrayerMonth month;
  final bool markToday;

  /// Put on today's row, so the page can scroll to it.
  final Key? todayKey;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final clock = DateFormat('h:mm', language);
    final weekday = DateFormat.E(language);
    final highlight = MadarCategory.now.colors(theme.brightness);
    final cell = theme.textTheme.bodySmall?.copyWith(
      fontSize: 13,
      fontFeatures: const [FontFeature.tabularFigures()],
    );

    Widget box(Widget child) => Padding(
      padding: const EdgeInsets.symmetric(horizontal: 2, vertical: 5),
      child: Center(child: child),
    );

    return Table(
      key: const Key('prayer-month-table'),
      columnWidths: const {0: FlexColumnWidth(1.35)},
      defaultVerticalAlignment: TableCellVerticalAlignment.middle,
      children: [
        TableRow(
          children: [
            for (final header in [
              l10n.ramadanColumnDay,
              for (final slot in PrayerSlot.values) prayerName(slot, l10n),
            ])
              box(
                FittedBox(
                  fit: BoxFit.scaleDown,
                  child: Text(
                    header,
                    style: theme.textTheme.labelMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                ),
              ),
          ],
        ),
        for (final (index, day) in month.days.indexed)
          () {
            final today = markToday && day == month.today;
            final (main, other) = month.numbers(day);
            final ink = today ? highlight.foreground : null;
            return TableRow(
              key: ValueKey('prayer-month-$main'),
              decoration: BoxDecoration(
                color: today ? highlight.background : null,
                border: Border(top: BorderSide(color: scheme.outlineVariant)),
              ),
              children: [
                box(
                  Semantics(
                    key: today ? todayKey : null,
                    selected: today,
                    child: FittedBox(
                      fit: BoxFit.scaleDown,
                      child: Column(
                        children: [
                          Text.rich(
                            TextSpan(
                              text: number(main),
                              children: [
                                TextSpan(
                                  text: '  ${number(other)}',
                                  style: theme.textTheme.labelSmall?.copyWith(
                                    color: ink ?? scheme.onSurfaceVariant,
                                  ),
                                ),
                              ],
                            ),
                            style: cell?.copyWith(
                              color: ink,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                          Text(
                            weekday.format(day),
                            style: theme.textTheme.labelSmall?.copyWith(
                              color:
                                  ink ??
                                  (day.weekday == DateTime.friday
                                      ? scheme.primary
                                      : scheme.onSurfaceVariant),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
                for (final event in month.times[index].today)
                  box(
                    Text(
                      clock.format(event.time),
                      maxLines: 1,
                      softWrap: false,
                      style: cell?.copyWith(
                        color: ink,
                        fontWeight: today ? FontWeight.w700 : null,
                      ),
                    ),
                  ),
              ],
            );
          }(),
      ],
    );
  }
}

/// The picture that is shared: the month, the city and how it was worked out.
class PrayerMonthPicture extends StatelessWidget {
  const PrayerMonthPicture({required this.month, super.key});

  final PrayerMonth month;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    return MediaQuery.withNoTextScaling(
      child: Container(
        width: 460,
        color: scheme.surfaceContainerLow,
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(
              month.title(language),
              textAlign: TextAlign.center,
              style: TextStyle(
                fontFamily: AppTheme.headingFontFamily,
                fontSize: 24,
                fontWeight: FontWeight.w700,
                color: scheme.primary,
              ),
            ),
            Text(
              month.subtitle(language),
              textAlign: TextAlign.center,
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: AppSpacing.xs),
            Text(
              month.city,
              textAlign: TextAlign.center,
              style: theme.textTheme.titleMedium,
            ),
            const SizedBox(height: AppSpacing.md),
            PrayerMonthTable(month: month, markToday: false),
            const SizedBox(height: AppSpacing.md),
            Text(
              month.method,
              textAlign: TextAlign.center,
              style: theme.textTheme.bodySmall,
            ),
            Text(
              context.l10n.appTitle,
              style: TextStyle(
                fontFamily: AppTheme.headingFontFamily,
                fontSize: 15,
                color: scheme.onSurfaceVariant,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _ShareDialog extends ConsumerStatefulWidget {
  const _ShareDialog({required this.month});

  final PrayerMonth month;

  @override
  ConsumerState<_ShareDialog> createState() => _ShareDialogState();
}

class _ShareDialogState extends ConsumerState<_ShareDialog> {
  final _boundary = GlobalKey();
  bool _busy = false;

  Future<void> _share() async {
    setState(() => _busy = true);
    final failed = context.l10n.readerShareFailed;
    final messenger = ScaffoldMessenger.of(context);
    final navigator = Navigator.of(context);
    final day = widget.month.days.first;
    var shared = false;
    try {
      shared = await ref.read(pictureSharerProvider)(
        await pictureOf(_boundary),
        'prayer-times-${day.year}-${day.month}.png',
      );
    } on Object {
      // Reported below, as when there is nothing to share with.
    }
    if (!mounted) return;
    if (shared) {
      navigator.pop();
    } else {
      messenger.showSnackBar(SnackBar(content: Text(failed)));
      setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    contentPadding: const EdgeInsets.all(AppSpacing.md),
    content: SingleChildScrollView(
      child: FittedBox(
        child: RepaintBoundary(
          key: _boundary,
          child: PrayerMonthPicture(month: widget.month),
        ),
      ),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: Text(MaterialLocalizations.of(context).cancelButtonLabel),
      ),
      FilledButton.icon(
        key: const Key('prayer-month-share-now'),
        onPressed: _busy ? null : () => unawaited(_share()),
        icon: const Icon(Icons.share_outlined),
        label: Text(context.l10n.readerShare),
      ),
    ],
  );
}
