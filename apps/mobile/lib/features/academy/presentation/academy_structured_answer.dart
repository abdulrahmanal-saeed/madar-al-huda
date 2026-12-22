import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../domain/academy_models.dart';

/// Answers that are not one option: several options (multiple_select), an
/// order (ordering) or pairs (matching). The answer travels as the canonical
/// text the server compares: "a,c" (sorted), "c,a,b" (in order), "1:y,2:z".
/// After grading, [answerKey] is the server's canonical key for display.
class AcademyStructuredQuestionCard extends StatelessWidget {
  const AcademyStructuredQuestionCard({
    required this.number,
    required this.question,
    required this.value,
    required this.l10n,
    required this.onChanged,
    super.key,
    this.marked = false,
    this.answerKey,
    this.feedback,
  });

  final int number;
  final AcademyQuestion question;
  final String? value;
  final AppLocalizations l10n;
  final ValueChanged<String?> onChanged;
  final bool marked;
  final String? answerKey;
  final AcademyText? feedback;

  static const types = {'multiple_select', 'ordering', 'matching'};

  static List<String> split(String? value) => value == null || value.isEmpty
      ? const []
      : value.split(',').where((s) => s.isNotEmpty).toList();

  static Map<String, String> pairs(String? value) => {
    for (final p in split(value))
      if (p.contains(':')) p.split(':').first: p.split(':').skip(1).join(':'),
  };

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final lang = l10n.localeName;
    String label(List<AcademyOption> list, String id) {
      for (final o in list) {
        if (o.id == id) return o.text.forLanguage(lang) ?? id;
      }
      return id;
    }

    final status = !marked || answerKey == null
        ? null
        : value == null || value!.isEmpty
        ? l10n.academyUnanswered
        : value == answerKey
        ? l10n.academyAnswerCorrect
        : l10n.academyAnswerWrong;

    final Widget input = switch (question.type) {
      'multiple_select' => _MultipleSelect(
        question: question,
        selected: split(value).toSet(),
        enabled: !marked,
        lang: lang,
        onChanged: (ids) {
          final sorted = ids.toList()..sort();
          onChanged(sorted.isEmpty ? null : sorted.join(','));
        },
      ),
      'ordering' => _Ordering(
        question: question,
        order: split(value).isEmpty
            ? [for (final o in question.options) o.id]
            : split(value),
        answered: value != null,
        enabled: !marked,
        lang: lang,
        l10n: l10n,
        onChanged: (ids) => onChanged(ids.join(',')),
      ),
      _ => _Matching(
        question: question,
        chosen: pairs(value),
        enabled: !marked,
        lang: lang,
        l10n: l10n,
        onChanged: (map) {
          final keys = map.keys.toList()..sort();
          onChanged(
            keys.isEmpty ? null : keys.map((k) => '$k:${map[k]}').join(','),
          );
        },
      ),
    };

    String keyText() {
      final key = answerKey ?? '';
      return switch (question.type) {
        'matching' =>
          pairs(key).entries
              .map(
                (e) =>
                    '${label(question.options, e.key)} ← ${label(question.matches, e.value)}',
              )
              .join('؛ '),
        _ => split(key).map((id) => label(question.options, id)).join('، '),
      };
    }

    return Card(
      margin: const EdgeInsets.only(bottom: AppSpacing.md),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '${l10n.digits('$number.')} ${question.prompt.forLanguage(lang) ?? question.id}',
              style: theme.textTheme.titleMedium,
            ),
            const SizedBox(height: AppSpacing.xs),
            Text(switch (question.type) {
              'multiple_select' => l10n.academyChooseAllThatApply,
              'ordering' => l10n.academyPutInOrder,
              _ => l10n.academyMatchItems,
            }, style: theme.textTheme.bodySmall),
            const SizedBox(height: AppSpacing.sm),
            input,
            if (status != null) ...[
              const SizedBox(height: AppSpacing.sm),
              Text(status, style: theme.textTheme.labelLarge),
              if (value != answerKey)
                Text(
                  l10n.academyCorrectAnswerIs(keyText()),
                  style: theme.textTheme.bodyMedium,
                ),
              if (feedback?.forLanguage(lang) case final text?)
                Padding(
                  padding: const EdgeInsets.only(top: AppSpacing.xs),
                  child: Text(text, style: theme.textTheme.bodyMedium),
                ),
            ],
          ],
        ),
      ),
    );
  }
}

class _MultipleSelect extends StatelessWidget {
  const _MultipleSelect({
    required this.question,
    required this.selected,
    required this.enabled,
    required this.lang,
    required this.onChanged,
  });

  final AcademyQuestion question;
  final Set<String> selected;
  final bool enabled;
  final String lang;
  final ValueChanged<Set<String>> onChanged;

  @override
  Widget build(BuildContext context) => Column(
    children: [
      for (final o in question.options)
        CheckboxListTile(
          value: selected.contains(o.id),
          enabled: enabled,
          controlAffinity: ListTileControlAffinity.leading,
          title: Text(o.text.forLanguage(lang) ?? o.id),
          onChanged: (v) => onChanged(
            v == true ? {...selected, o.id} : ({...selected}..remove(o.id)),
          ),
        ),
    ],
  );
}

/// Ordering with explicit up/down buttons: works with a screen reader and
/// without dragging.
class _Ordering extends StatelessWidget {
  const _Ordering({
    required this.question,
    required this.order,
    required this.answered,
    required this.enabled,
    required this.lang,
    required this.l10n,
    required this.onChanged,
  });

  final AcademyQuestion question;
  final List<String> order;
  final bool answered;
  final bool enabled;
  final String lang;
  final AppLocalizations l10n;
  final ValueChanged<List<String>> onChanged;

  @override
  Widget build(BuildContext context) {
    String text(String id) {
      for (final o in question.options) {
        if (o.id == id) return o.text.forLanguage(lang) ?? id;
      }
      return id;
    }

    void move(int from, int to) {
      final next = [...order];
      final item = next.removeAt(from);
      next.insert(to, item);
      onChanged(next);
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final (i, id) in order.indexed)
          ListTile(
            leading: CircleAvatar(child: Text(l10n.digits('${i + 1}'))),
            title: Text(text(id)),
            trailing: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                IconButton(
                  tooltip: l10n.academyMoveUp,
                  onPressed: enabled && i > 0 ? () => move(i, i - 1) : null,
                  icon: const Icon(Icons.arrow_upward_rounded),
                ),
                IconButton(
                  tooltip: l10n.academyMoveDown,
                  onPressed: enabled && i < order.length - 1
                      ? () => move(i, i + 1)
                      : null,
                  icon: const Icon(Icons.arrow_downward_rounded),
                ),
              ],
            ),
          ),
        if (enabled && !answered)
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: TextButton(
              onPressed: () => onChanged(order),
              child: Text(l10n.academyKeepThisOrder),
            ),
          ),
      ],
    );
  }
}

class _Matching extends StatelessWidget {
  const _Matching({
    required this.question,
    required this.chosen,
    required this.enabled,
    required this.lang,
    required this.l10n,
    required this.onChanged,
  });

  final AcademyQuestion question;
  final Map<String, String> chosen;
  final bool enabled;
  final String lang;
  final AppLocalizations l10n;
  final ValueChanged<Map<String, String>> onChanged;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      for (final left in question.options)
        Padding(
          padding: const EdgeInsets.only(bottom: AppSpacing.sm),
          child: DropdownButtonFormField<String>(
            initialValue: chosen[left.id],
            isExpanded: true,
            decoration: InputDecoration(
              labelText: left.text.forLanguage(lang) ?? left.id,
            ),
            hint: Text(l10n.academyChooseMatch),
            items: [
              for (final right in question.matches)
                DropdownMenuItem(
                  value: right.id,
                  child: Text(right.text.forLanguage(lang) ?? right.id),
                ),
            ],
            onChanged: enabled
                ? (v) => onChanged({...chosen, left.id: ?v})
                : null,
          ),
        ),
    ],
  );
}
