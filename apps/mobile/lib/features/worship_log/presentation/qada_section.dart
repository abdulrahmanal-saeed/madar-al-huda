import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../application/worship_log_controller.dart';
import '../domain/worship_log.dart';
import 'log_labels.dart';
import 'mark_prayer.dart';

/// What is left to make up: a counter for each prayer and for fasting, moved
/// only by the user.
class QadaSection extends ConsumerWidget {
  const QadaSection({required this.log, super.key});

  final WorshipLog log;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final number = decimalFormat(Localizations.localeOf(context).languageCode)
        .format;
    void change(Qada what, int by) => unawaited(
      saveLog(
        ScaffoldMessenger.of(context),
        l10n.localSaveFailed,
        () => ref.read(worshipLogProvider.notifier).changeOwed(what, by),
      ),
    );

    return MadarCard(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          for (final what in Qada.values)
            ListTile(
              key: ValueKey('qada-${what.name}'),
              title: Text(what.title(l10n)),
              trailing: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  IconButton(
                    key: ValueKey('qada-less-${what.name}'),
                    tooltip: l10n.qadaMadeUp,
                    onPressed: log.owed(what) == 0
                        ? null
                        : () => change(what, -1),
                    icon: const Icon(Icons.check_circle_outline),
                  ),
                  ConstrainedBox(
                    constraints: const BoxConstraints(minWidth: 44),
                    child: Text(
                      number(log.owed(what)),
                      key: ValueKey('qada-count-${what.name}'),
                      textAlign: TextAlign.center,
                      style: theme.textTheme.titleMedium,
                    ),
                  ),
                  IconButton(
                    key: ValueKey('qada-more-${what.name}'),
                    tooltip: l10n.qadaAddOne,
                    onPressed: () => change(what, 1),
                    icon: const Icon(Icons.add_circle_outline),
                  ),
                ],
              ),
            ),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
            child: OutlinedButton.icon(
              key: const Key('qada-calculator'),
              onPressed: () => unawaited(
                showModalBottomSheet<void>(
                  context: context,
                  isScrollControlled: true,
                  useSafeArea: true,
                  showDragHandle: true,
                  builder: (_) => const _Calculator(),
                ),
              ),
              icon: const Icon(Icons.calculate_outlined),
              label: Text(l10n.qadaCalculator),
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
        ],
      ),
    );
  }
}

/// Turns a length of time into an estimate the user can correct, then adds it
/// to the counters.
class _Calculator extends ConsumerStatefulWidget {
  const _Calculator();

  @override
  ConsumerState<_Calculator> createState() => _CalculatorState();
}

class _CalculatorState extends ConsumerState<_Calculator> {
  bool _fasting = false;
  int _years = 0;
  int _months = 0;
  int _excused = 0;
  final _amount = TextEditingController(text: '0');

  @override
  void dispose() {
    _amount.dispose();
    super.dispose();
  }

  void _change(VoidCallback change) => setState(() {
    change();
    _amount.text =
        '${_fasting ? _years * 30 : estimateDays(years: _years, months: _months, excusedPerMonth: _excused)}';
  });

  int get _value => (int.tryParse(_amount.text) ?? 0).clamp(0, 99999);

  Future<void> _add() async {
    final messenger = ScaffoldMessenger.of(context);
    final navigator = Navigator.of(context);
    final failed = context.l10n.localSaveFailed;
    final log = ref.read(worshipLogProvider.notifier);
    final amount = _value;
    await saveLog(messenger, failed, () async {
      for (final what in Qada.values) {
        if ((what == Qada.fast) == _fasting) await log.changeOwed(what, amount);
      }
    });
    navigator.pop();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final number = decimalFormat(Localizations.localeOf(context).languageCode)
        .format;
    Widget stepper(
      String key,
      String label,
      int value,
      int max,
      ValueChanged<int> set,
    ) => Row(
      children: [
        Expanded(child: Text(label)),
        IconButton(
          key: ValueKey('qada-$key-less'),
          tooltip: l10n.qadaLess(label),
          onPressed: value == 0 ? null : () => _change(() => set(value - 1)),
          icon: const Icon(Icons.remove),
        ),
        SizedBox(
          width: 40,
          child: Text(number(value), textAlign: TextAlign.center),
        ),
        IconButton(
          key: ValueKey('qada-$key-more'),
          tooltip: l10n.qadaMore(label),
          onPressed: value == max ? null : () => _change(() => set(value + 1)),
          icon: const Icon(Icons.add),
        ),
      ],
    );

    return SingleChildScrollView(
      padding: EdgeInsets.fromLTRB(
        AppSpacing.lg,
        0,
        AppSpacing.lg,
        AppSpacing.lg + MediaQuery.viewInsetsOf(context).bottom,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            l10n.qadaCalculator,
            style: Theme.of(context).textTheme.titleLarge,
          ),
          const SizedBox(height: AppSpacing.md),
          SegmentedButton<bool>(
            showSelectedIcon: false,
            segments: [
              ButtonSegment(value: false, label: Text(l10n.qadaPrayers)),
              ButtonSegment(value: true, label: Text(l10n.qadaFast)),
            ],
            selected: {_fasting},
            onSelectionChanged: (value) =>
                _change(() => _fasting = value.single),
          ),
          const SizedBox(height: AppSpacing.sm),
          stepper('years', l10n.qadaYears, _years, 80, (v) => _years = v),
          if (!_fasting) ...[
            stepper('months', l10n.qadaMonths, _months, 11, (v) => _months = v),
            stepper(
              'excused',
              l10n.qadaExcusedDays,
              _excused,
              15,
              (v) => _excused = v,
            ),
          ],
          const SizedBox(height: AppSpacing.md),
          TextField(
            key: const Key('qada-amount'),
            controller: _amount,
            keyboardType: TextInputType.number,
            inputFormatters: [
              FilteringTextInputFormatter.digitsOnly,
              LengthLimitingTextInputFormatter(5),
            ],
            decoration: InputDecoration(
              labelText: _fasting ? l10n.qadaFastAmount : l10n.qadaPrayerAmount,
            ),
            onChanged: (_) => setState(() {}),
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(
            l10n.qadaEstimateNote,
            style: Theme.of(context).textTheme.bodySmall,
          ),
          const SizedBox(height: AppSpacing.md),
          FilledButton(
            key: const Key('qada-add'),
            onPressed: _value == 0 ? null : () => unawaited(_add()),
            child: Text(l10n.logAddToQada),
          ),
        ],
      ),
    );
  }
}
