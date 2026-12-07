import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../data/academy_data.dart';
import '../domain/academy_activity_engine.dart';
import '../domain/academy_models.dart';

/// A lesson's practice activities. Items are assigned from a menu, so every
/// activity works by tap, keyboard and screen reader; nothing needs dragging.
/// Results are kept on this device and never count toward a certificate.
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
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(l10n.academyActivitiesHeading, style: theme.textTheme.titleLarge),
        const SizedBox(height: AppSpacing.xs),
        Text(
          l10n.academyActivityNotGraded,
          style: theme.textTheme.bodySmall?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
        for (final activity in activities)
          Padding(
            padding: const EdgeInsets.only(top: AppSpacing.md),
            child: AcademyActivityCard(lessonId: lessonId, activity: activity),
          ),
      ],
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

  @override
  ConsumerState<AcademyActivityCard> createState() =>
      _AcademyActivityCardState();
}

class _AcademyActivityCardState extends ConsumerState<AcademyActivityCard> {
  final _answers = <String, String>{};
  AcademyActivityOutcome? _outcome;
  bool _keyShown = false;
  bool _done = false;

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
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              activity.instructions?.forLanguage(lang) ?? activity.id,
              style: theme.textTheme.titleMedium,
            ),
            const SizedBox(height: AppSpacing.sm),
            if (mode == AcademyActivityMode.assign) ...[
              for (final item in academyActivityPlaceable(activity))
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
                        onChanged: (v) => setState(() {
                          if (v != null) _answers[item.id] = v;
                          _outcome = null;
                        }),
                      ),
                      if (outcome != null)
                        _ItemFeedback(
                          right: outcome.perItem[item.id] ?? false,
                          text: _feedback(activity, item.id, outcome, lang),
                        ),
                    ],
                  ),
                ),
              FilledButton(
                key: AcademyActivityCard.checkKey(activity.id),
                onPressed: _check,
                child: Text(l10n.academyActivityCheck),
              ),
              if (outcome != null)
                Padding(
                  padding: const EdgeInsets.only(top: AppSpacing.sm),
                  child: Text(
                    l10n.academyActivityResult(outcome.correct, outcome.total),
                    style: theme.textTheme.titleSmall,
                  ),
                ),
            ] else ...[
              for (final item in activity.items)
                Padding(
                  padding: const EdgeInsets.only(bottom: AppSpacing.xs),
                  child: Text(item.text.forLanguage(lang) ?? item.id),
                ),
              if (activity.key.isNotEmpty)
                TextButton(
                  onPressed: () => setState(() => _keyShown = !_keyShown),
                  child: Text(l10n.academyActivityShowKey),
                ),
              if (_keyShown)
                for (final entry in activity.key.entries)
                  Text(
                    '${_label(activity, entry.key, lang)} → '
                    '${entry.value.map((t) => _label(activity, t, lang)).join('، ')}',
                  ),
              const SizedBox(height: AppSpacing.sm),
              FilledButton.tonal(
                key: AcademyActivityCard.checkKey(activity.id),
                onPressed: _done
                    ? null
                    : () {
                        setState(() => _done = true);
                        unawaited(_save('done'));
                      },
                child: Text(
                  _done
                      ? l10n.academyActivityDone
                      : l10n.academyActivityMarkDone,
                ),
              ),
            ],
          ],
        ),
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
