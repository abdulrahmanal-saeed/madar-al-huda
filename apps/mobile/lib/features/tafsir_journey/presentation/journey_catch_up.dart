import 'package:material_ui/material_ui.dart';

import 'journey_design.dart';
import 'journey_unit_label.dart';

/// How the learner chooses to catch up on missed units.
enum JourneyCatchUp {
  /// A little more each day until back on plan (the plan's own behaviour).
  spread,

  /// Study the missed units today.
  today,

  /// Keep the usual amount and finish later.
  postpone,
}

/// A count of units with the noun Arabic grammar asks for.
String journeyUnitsLabel(BuildContext context, int count) {
  final number = journeyNumber(context, count);
  return journeyText(context, switch (count) {
    1 => 'وحدة واحدة',
    2 => 'وحدتان',
    >= 3 && <= 10 => '$number وحدات',
    _ => '$number وحدة',
  }, count == 1 ? '$number unit' : '$number units');
}

/// Asks, without blame, how to catch up on missed units. Returns the
/// learner's choice, or null for "decide later".
Future<JourneyCatchUp?> showJourneyCatchUp(
  BuildContext context, {
  required int missed,
  required int today,
  required DateTime? postponedFinish,
}) => showModalBottomSheet<JourneyCatchUp>(
  context: context,
  isScrollControlled: true,
  showDragHandle: true,
  useSafeArea: true,
  builder: (_) => JourneyCatchUpSheet(
    missed: missed,
    today: today,
    postponedFinish: postponedFinish,
  ),
);

class JourneyCatchUpSheet extends StatefulWidget {
  const JourneyCatchUpSheet({
    required this.missed,
    required this.today,
    required this.postponedFinish,
    super.key,
  });

  /// Units missed on earlier days.
  final int missed;

  /// Units to study today to be back on plan.
  final int today;

  /// The plan's finish if the learner keeps the usual amount.
  final DateTime? postponedFinish;

  @override
  State<JourneyCatchUpSheet> createState() => _JourneyCatchUpSheetState();
}

class _JourneyCatchUpSheetState extends State<JourneyCatchUpSheet> {
  var _choice = JourneyCatchUp.spread;

  String _text(String ar, String en) => journeyText(context, ar, en);

  Widget _option(
    JourneyCatchUp value,
    IconData icon,
    String title,
    String detail, {
    String? badge,
  }) {
    final theme = Theme.of(context);
    final accent = journeyAccent(context);
    final selected = _choice == value;
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Material(
        key: ValueKey('journey-catch-up-${value.name}'),
        color: selected
            ? accent.withValues(alpha: .08)
            : theme.colorScheme.surfaceContainerLow,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(18),
          side: BorderSide(
            color: selected
                ? accent
                : theme.colorScheme.outlineVariant.withValues(alpha: .6),
            width: selected ? 1.6 : 1,
          ),
        ),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: () => setState(() => _choice = value),
          child: Semantics(
            selected: selected,
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Icon(icon, color: accent),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Wrap(
                          spacing: 8,
                          crossAxisAlignment: WrapCrossAlignment.center,
                          children: [
                            Text(
                              title,
                              style: theme.textTheme.titleSmall?.copyWith(
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                            if (badge != null)
                              Text(
                                badge,
                                style: theme.textTheme.labelSmall?.copyWith(
                                  color: accent,
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                          ],
                        ),
                        const SizedBox(height: 2),
                        Text(detail, style: theme.textTheme.bodySmall),
                      ],
                    ),
                  ),
                  Icon(
                    selected
                        ? Icons.radio_button_checked
                        : Icons.radio_button_unchecked,
                    color: selected ? accent : theme.colorScheme.outline,
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final accent = journeyAccent(context);
    final finish = widget.postponedFinish;
    final date = finish == null
        ? null
        : MaterialLocalizations.of(context).formatMediumDate(finish);
    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Icon(Icons.explore_outlined, color: accent, size: 36),
          const SizedBox(height: 8),
          Text(
            _text('أهلًا بعودتك', 'Welcome back'),
            textAlign: TextAlign.center,
            style: theme.textTheme.titleLarge?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            _text(
              'فاتتك ${journeyUnitsLabel(context, widget.missed)}. اختر الطريقة التي تريحك ونكمل.',
              '${journeyUnitsLabel(context, widget.missed)} to catch up. Pick what suits you and carry on.',
            ),
            textAlign: TextAlign.center,
          ),
          const SizedBox(height: 16),
          _option(
            JourneyCatchUp.spread,
            Icons.layers_outlined,
            _text(
              'وزّعها على الأيام القادمة',
              'Spread them over the coming days',
            ),
            _text(
              'تزيد قليلًا كل يوم حتى تعود إلى الخطة، ولا تزيد عن ضعف اليوم المعتاد',
              'A little more each day until you are back on plan, never more than double a usual day',
            ),
            badge: _text('مقترحة', 'Suggested'),
          ),
          _option(
            JourneyCatchUp.today,
            Icons.wb_sunny_outlined,
            _text('عوّضها اليوم', 'Catch up today'),
            _text(
              '${journeyUnitsLabel(context, widget.today)} اليوم',
              '${journeyUnitsLabel(context, widget.today)} today',
            ),
          ),
          if (date != null)
            _option(
              JourneyCatchUp.postpone,
              Icons.event_outlined,
              _text('أخّر يوم الختم', 'Finish later'),
              _text(
                'تكمل بالوتيرة نفسها، ويصبح الختم $date',
                'Keep your usual pace and finish on $date',
              ),
            ),
          const SizedBox(height: 6),
          FilledButton(
            key: const ValueKey('journey-catch-up-confirm'),
            style: FilledButton.styleFrom(
              minimumSize: const Size.fromHeight(50),
            ),
            onPressed: () => Navigator.pop(context, _choice),
            child: Text(_text('تمام، نكمل', 'Done, carry on')),
          ),
          TextButton(
            onPressed: () => Navigator.pop(context),
            child: Text(_text('أقرّر لاحقًا', 'Decide later')),
          ),
        ],
      ),
    );
  }
}
