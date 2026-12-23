import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../data/academy_data.dart';
import '../domain/academy_activity_engine.dart';
import '../domain/academy_models.dart';
import 'academy_activity_open.dart';

/// A lesson's practice activities. Items can be dragged onto their group, and
/// every drag has a menu or arrow-button equivalent, so each activity works by
/// tap, keyboard and screen reader too. Results are kept on this device and
/// never count toward a certificate; a reflection is not kept at all.
class AcademyActivityPanel extends ConsumerWidget {
  const AcademyActivityPanel({
    required this.lessonId,
    required this.activities,
    super.key,
  });

  final String lessonId;
  final List<AcademyActivity> activities;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    // A practice area of its own: tinted, with a badge, so it reads apart
    // from the lesson text above and the quiz below.
    return DecoratedBox(
      key: const ValueKey('academy-practice'),
      decoration: BoxDecoration(
        color: MadarTone.calm.container(scheme).withValues(alpha: .55),
        borderRadius: context.corners(26),
        border: Border.all(
          color: MadarTone.calm.accent(scheme).withValues(alpha: .25),
        ),
      ),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                const MadarBadge(icon: Icons.fitness_center_rounded, size: 44),
                const SizedBox(width: AppSpacing.md),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        l10n.academyActivitiesHeading,
                        style: theme.textTheme.titleMedium?.copyWith(
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      Text(
                        l10n.academyActivityNotGraded,
                        style: theme.textTheme.bodySmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
            for (final activity in activities)
              Padding(
                padding: const EdgeInsets.only(top: AppSpacing.md),
                child: AcademyActivityCard(
                  lessonId: lessonId,
                  activity: activity,
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class AcademyActivityCard extends ConsumerStatefulWidget {
  const AcademyActivityCard({
    required this.lessonId,
    required this.activity,
    super.key,
  });

  final String lessonId;
  final AcademyActivity activity;

  static Key checkKey(String id) => ValueKey('academy-activity-check-$id');
  static Key pickKey(String activityId, String itemId) =>
      ValueKey('academy-activity-pick-$activityId-$itemId');
  static Key dragKey(String activityId, String itemId) =>
      ValueKey('academy-activity-drag-$activityId-$itemId');
  static Key dropKey(String activityId, String targetId) =>
      ValueKey('academy-activity-drop-$activityId-$targetId');
  static Key upKey(String activityId, String itemId) =>
      ValueKey('academy-activity-up-$activityId-$itemId');
  static Key textKey(String activityId) =>
      ValueKey('academy-activity-text-$activityId');

  @override
  ConsumerState<AcademyActivityCard> createState() =>
      _AcademyActivityCardState();
}

class _AcademyActivityCardState extends ConsumerState<AcademyActivityCard> {
  final _answers = <String, String>{};
  final _text = TextEditingController();
  late final List<String> _order = academyActivityStartOrder(widget.activity);
  AcademyActivityOutcome? _outcome;
  bool _keyShown = false;
  bool _done = false;

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  void _assign(String itemId, String targetId) => setState(() {
    _answers[itemId] = targetId;
    _outcome = null;
  });

  void _move(int from, int to) => setState(() {
    final id = _order.removeAt(from);
    _order.insert(to.clamp(0, _order.length), id);
    _outcome = null;
  });

  void _checkOrder() {
    final outcome = academyActivityCheckOrder(widget.activity, _order);
    setState(() => _outcome = outcome);
    unawaited(_save(academyActivityResultText(outcome)));
  }

  Future<void> _save(String result) async {
    final store = await ref.read(academyUserStoreProvider.future);
    await store?.saveActivity(
      widget.activity.id,
      widget.lessonId,
      result: result,
    );
  }

  void _check() {
    final outcome = academyActivityCheck(widget.activity, _answers);
    setState(() => _outcome = outcome);
    unawaited(_save(academyActivityResultText(outcome)));
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final activity = widget.activity;
    final lang = l10n.localeName;
    final mode = academyActivityMode(activity);
    final targets = academyActivityTargets(activity);
    final outcome = _outcome;
    return Card(
      margin: EdgeInsets.zero,
      elevation: 0,
      color: theme.colorScheme.surface,
      shape: RoundedRectangleBorder(borderRadius: context.corners(20)),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (activity.title?.forLanguage(lang) case final title?)
              Text(
                title,
                style: theme.textTheme.titleMedium?.copyWith(
                  fontWeight: FontWeight.w700,
                ),
              ),
            // An activity without instructions shows none; its internal id
            // is not for learners.
            if (activity.instructions?.forLanguage(lang) case final text?)
              Text(
                text,
                style: activity.title == null
                    ? theme.textTheme.titleMedium
                    : theme.textTheme.bodyMedium,
              ),
            if (activity.objective?.forLanguage(lang) case final objective?)
              Padding(
                padding: const EdgeInsets.only(top: AppSpacing.xs),
                child: Text(
                  objective,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ),
            const SizedBox(height: AppSpacing.sm),
            ...switch (mode) {
              AcademyActivityMode.assign => _assignView(
                context,
                targets,
                outcome,
              ),
              AcademyActivityMode.choice => _choiceView(context, outcome),
              AcademyActivityMode.order => _orderView(context, outcome),
              AcademyActivityMode.write => _writeView(context, private: false),
              AcademyActivityMode.reflect => _writeView(context, private: true),
              AcademyActivityMode.study => _studyView(context),
              AcademyActivityMode.open => [
                AcademyOpenActivity(
                  lessonId: widget.lessonId,
                  activity: activity,
                ),
              ],
              AcademyActivityMode.fill => [
                AcademyFillActivity(
                  lessonId: widget.lessonId,
                  activity: activity,
                ),
              ],
            },
          ],
        ),
      ),
    );
  }

  String _string(String name, String fallback) =>
      widget.activity.strings[name]?.forLanguage(context.l10n.localeName) ??
      fallback;

  List<Widget> _resultLine(BuildContext context, AcademyActivityOutcome? o) => [
    if (o != null)
      Padding(
        padding: const EdgeInsets.only(top: AppSpacing.sm),
        child: Semantics(
          liveRegion: true,
          child: Text(
            o.correct == o.total && widget.activity.strings['complete'] != null
                ? _string('complete', '')
                : context.l10n.digits(
                    context.l10n.academyActivityResult(o.correct, o.total),
                  ),
            style: Theme.of(context).textTheme.titleSmall,
          ),
        ),
      ),
  ];

  List<Widget> _assignView(
    BuildContext context,
    List<AcademyOption> targets,
    AcademyActivityOutcome? outcome,
  ) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final activity = widget.activity;
    final lang = l10n.localeName;
    final placeable = academyActivityPlaceable(activity);
    return [
      Text(l10n.academyActivityDragHint, style: theme.textTheme.bodySmall),
      const SizedBox(height: AppSpacing.sm),
      Wrap(
        spacing: AppSpacing.xs,
        runSpacing: AppSpacing.xs,
        children: [
          for (final item in placeable)
            if (!_answers.containsKey(item.id))
              Draggable<String>(
                key: AcademyActivityCard.dragKey(activity.id, item.id),
                data: item.id,
                feedback: Material(
                  color: Colors.transparent,
                  child: Chip(label: Text(item.text.forLanguage(lang) ?? '')),
                ),
                childWhenDragging: Opacity(
                  opacity: .4,
                  child: Chip(label: Text(item.text.forLanguage(lang) ?? '')),
                ),
                child: Chip(label: Text(item.text.forLanguage(lang) ?? '')),
              ),
        ],
      ),
      const SizedBox(height: AppSpacing.sm),
      for (final t in targets)
        DragTarget<String>(
          key: AcademyActivityCard.dropKey(activity.id, t.id),
          onAcceptWithDetails: (d) => _assign(d.data, t.id),
          builder: (context, candidate, rejected) => Container(
            width: double.infinity,
            margin: const EdgeInsets.only(bottom: AppSpacing.xs),
            padding: const EdgeInsets.all(AppSpacing.sm),
            decoration: BoxDecoration(
              border: Border.all(
                color: candidate.isNotEmpty
                    ? theme.colorScheme.primary
                    : theme.colorScheme.outlineVariant,
                width: candidate.isNotEmpty ? 2 : 1,
              ),
              borderRadius: context.corners(12),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  t.text.forLanguage(lang) ?? t.id,
                  style: theme.textTheme.labelLarge,
                ),
                for (final item in placeable)
                  if (_answers[item.id] == t.id)
                    Text('• ${item.text.forLanguage(lang) ?? item.id}'),
              ],
            ),
          ),
        ),
      const SizedBox(height: AppSpacing.sm),
      for (final item in placeable)
        Padding(
          padding: const EdgeInsets.only(bottom: AppSpacing.sm),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(item.text.forLanguage(lang) ?? item.id),
              DropdownButton<String>(
                key: AcademyActivityCard.pickKey(activity.id, item.id),
                isExpanded: true,
                hint: Text(l10n.academyActivityPick),
                value: _answers[item.id],
                items: [
                  for (final t in targets)
                    DropdownMenuItem(
                      value: t.id,
                      child: Text(
                        t.text.forLanguage(lang) ?? t.id,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                ],
                onChanged: (v) {
                  if (v != null) _assign(item.id, v);
                },
              ),
              if (outcome != null)
                _ItemFeedback(
                  right: outcome.perItem[item.id] ?? false,
                  text: _feedback(activity, item.id, outcome, lang),
                ),
            ],
          ),
        ),
      Wrap(
        spacing: AppSpacing.sm,
        children: [
          FilledButton(
            key: AcademyActivityCard.checkKey(activity.id),
            onPressed: _check,
            child: Text(_string('check', l10n.academyActivityCheck)),
          ),
          if (outcome != null && outcome.correct < outcome.total)
            TextButton(
              onPressed: () => setState(() {
                _answers.clear();
                _outcome = null;
              }),
              child: Text(_string('retry', l10n.academyActivityRetry)),
            ),
        ],
      ),
      ..._resultLine(context, outcome),
    ];
  }

  List<Widget> _choiceView(
    BuildContext context,
    AcademyActivityOutcome? outcome,
  ) {
    final l10n = context.l10n;
    final activity = widget.activity;
    final lang = l10n.localeName;
    return [
      for (final item in activity.items)
        Padding(
          padding: const EdgeInsets.only(bottom: AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(item.text.forLanguage(lang) ?? item.id),
              const SizedBox(height: AppSpacing.xs),
              for (final option in activity.itemOptions[item.id]!)
                Padding(
                  padding: const EdgeInsets.only(bottom: AppSpacing.xs),
                  child: ChoiceChip(
                    key: ValueKey(
                      'academy-choice-${activity.id}-${item.id}-${option.id}',
                    ),
                    label: Text(option.text.forLanguage(lang) ?? option.id),
                    selected: _answers[item.id] == option.id,
                    onSelected: (selected) {
                      if (selected) _assign(item.id, option.id);
                    },
                  ),
                ),
              if (outcome != null)
                _ItemFeedback(
                  right: outcome.perItem[item.id] ?? false,
                  text: _feedback(activity, item.id, outcome, lang),
                ),
            ],
          ),
        ),
      Wrap(
        spacing: AppSpacing.sm,
        children: [
          FilledButton(
            key: AcademyActivityCard.checkKey(activity.id),
            onPressed: _check,
            child: Text(_string('check', l10n.academyActivityCheck)),
          ),
          if (outcome != null && outcome.correct < outcome.total)
            TextButton(
              onPressed: () => setState(() {
                _answers.clear();
                _outcome = null;
              }),
              child: Text(_string('retry', l10n.academyActivityRetry)),
            ),
        ],
      ),
      ..._resultLine(context, outcome),
    ];
  }

  List<Widget> _orderView(BuildContext context, AcademyActivityOutcome? o) {
    final l10n = context.l10n;
    final activity = widget.activity;
    final lang = l10n.localeName;
    final byId = {for (final i in activity.items) i.id: i};
    return [
      Text(
        l10n.academyActivityOrderHint,
        style: Theme.of(context).textTheme.bodySmall,
      ),
      ReorderableListView(
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        buildDefaultDragHandles: true,
        onReorderItem: _move,
        children: [
          for (var i = 0; i < _order.length; i++)
            ListTile(
              key: ValueKey('order-${_order[i]}'),
              leading: Text(context.l10n.digits('${i + 1}')),
              title: Text(byId[_order[i]]?.text.forLanguage(lang) ?? _order[i]),
              subtitle: o == null
                  ? null
                  : _ItemFeedback(
                      right: o.perItem[_order[i]] ?? false,
                      text: _feedback(activity, _order[i], o, lang),
                    ),
              trailing: IconButton(
                key: AcademyActivityCard.upKey(activity.id, _order[i]),
                tooltip: l10n.academyActivityMoveUp,
                icon: const Icon(Icons.arrow_upward),
                onPressed: i == 0 ? null : () => _move(i, i - 1),
              ),
            ),
        ],
      ),
      FilledButton(
        key: AcademyActivityCard.checkKey(activity.id),
        onPressed: _checkOrder,
        child: Text(_string('check', l10n.academyActivityCheck)),
      ),
      ..._resultLine(context, o),
    ];
  }

  List<Widget> _writeView(BuildContext context, {required bool private}) {
    final l10n = context.l10n;
    final activity = widget.activity;
    final lang = l10n.localeName;
    final model = [
      for (final f in activity.feedback.values)
        if (f.correct?.forLanguage(lang) case final t? when t.isNotEmpty) t,
    ];
    return [
      for (final item in activity.items)
        Padding(
          padding: const EdgeInsets.only(bottom: AppSpacing.xs),
          child: Text(item.text.forLanguage(lang) ?? item.id),
        ),
      TextField(
        key: AcademyActivityCard.textKey(activity.id),
        controller: _text,
        minLines: 2,
        maxLines: 6,
        decoration: InputDecoration(
          labelText: l10n.academyActivityYourAnswer,
          helperText: private ? l10n.academyActivityReflectionPrivate : null,
          helperMaxLines: 3,
          border: const OutlineInputBorder(),
        ),
      ),
      if (model.isNotEmpty || (!private && activity.key.isNotEmpty))
        TextButton(
          onPressed: () => setState(() => _keyShown = !_keyShown),
          child: Text(l10n.academyActivityShowKey),
        ),
      if (_keyShown)
        for (final line in model.isNotEmpty ? model : _keyLines(lang))
          Text(line),
      const SizedBox(height: AppSpacing.sm),
      _doneButton(context),
    ];
  }

  List<Widget> _studyView(BuildContext context) {
    final l10n = context.l10n;
    final activity = widget.activity;
    final lang = l10n.localeName;
    return [
      for (final item in activity.items)
        Padding(
          padding: const EdgeInsets.only(bottom: AppSpacing.xs),
          child: Text(item.text.forLanguage(lang) ?? item.id),
        ),
      if (activity.type == 'study_cards')
        for (final target in activity.categories)
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.xs),
            child: Text(target.text.forLanguage(lang) ?? target.id),
          ),
      if (activity.key.isNotEmpty)
        TextButton(
          onPressed: () => setState(() => _keyShown = !_keyShown),
          child: Text(l10n.academyActivityShowKey),
        ),
      if (_keyShown)
        for (final line in _keyLines(lang)) Text(line),
      if (_keyShown && activity.type == 'study_cards')
        for (final item in activity.items)
          if (activity.feedback[item.id]?.correct?.forLanguage(lang)
              case final reference? when reference.isNotEmpty)
            Text('${item.text.forLanguage(lang) ?? item.id}: $reference'),
      const SizedBox(height: AppSpacing.sm),
      _doneButton(context),
    ];
  }

  List<String> _keyLines(String lang) => [
    for (final entry in widget.activity.key.entries)
      '${_label(widget.activity, entry.key, lang)} → '
          '${entry.value.map((t) => _label(widget.activity, t, lang)).join('، ')}',
  ];

  Widget _doneButton(BuildContext context) {
    final l10n = context.l10n;
    return FilledButton.tonal(
      key: AcademyActivityCard.checkKey(widget.activity.id),
      onPressed: _done
          ? null
          : () {
              // A reflection's text is never saved: only that it was done.
              setState(() => _done = true);
              if (widget.activity.trackCompletion) {
                unawaited(_save('done'));
              }
            },
      child: Text(
        _done ? l10n.academyActivityDone : l10n.academyActivityMarkDone,
      ),
    );
  }

  static String _label(AcademyActivity a, String id, String lang) {
    for (final o in [...a.items, ...a.categories]) {
      if (o.id == id) return o.text.forLanguage(lang) ?? id;
    }
    return id;
  }

  static String? _feedback(
    AcademyActivity a,
    String itemId,
    AcademyActivityOutcome outcome,
    String lang,
  ) {
    final f = a.feedback[itemId];
    if (f == null) return null;
    return (outcome.perItem[itemId] ?? false)
        ? f.correct?.forLanguage(lang)
        : f.incorrect?.forLanguage(lang);
  }
}

class _ItemFeedback extends StatelessWidget {
  const _ItemFeedback({required this.right, this.text});
  final bool right;
  final String? text;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Row(
      children: [
        Icon(
          right ? Icons.check_circle : Icons.cancel,
          size: 18,
          color: right ? scheme.primary : scheme.error,
        ),
        if (text != null && text!.isNotEmpty) ...[
          const SizedBox(width: AppSpacing.xs),
          Expanded(child: Text(text!)),
        ],
      ],
    );
  }
}
