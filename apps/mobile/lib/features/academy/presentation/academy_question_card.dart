import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../domain/academy_models.dart';

/// One question with its options. After marking, [key] shows the right
/// option and the published feedback.
class AcademyQuestionCard extends StatelessWidget {
  const AcademyQuestionCard({
    required this.number,
    required this.question,
    required this.options,
    required this.selected,
    required this.l10n,
    super.key,
    this.onSelect,
    this.answerKey,
    this.marked = false,
  });

  final int number;
  final AcademyQuestion question;
  final List<AcademyOption> options;
  final String? selected;
  final AppLocalizations l10n;
  final ValueChanged<String>? onSelect;

  /// The key, once the quiz is marked (offline lesson quizzes).
  final AcademyQuestionKey? answerKey;
  final bool marked;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final lang = l10n.localeName;
    final right = answerKey?.answer;
    final status = !marked || right == null
        ? null
        : selected == null
        ? l10n.academyUnanswered
        : selected == right
        ? l10n.academyAnswerCorrect
        : l10n.academyAnswerWrong;
    String? text(String id) {
      for (final o in question.options) {
        if (o.id == id) return o.text.forLanguage(lang);
      }
      return null;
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
            const SizedBox(height: AppSpacing.sm),
            RadioGroup<String>(
              groupValue: selected,
              onChanged: (v) {
                if (v != null && !marked) onSelect?.call(v);
              },
              child: Column(
                children: [
                  for (final option in options)
                    RadioListTile<String>(
                      value: option.id,
                      enabled: !marked,
                      title: Text(option.text.forLanguage(lang) ?? option.id),
                    ),
                ],
              ),
            ),
            if (status != null) ...[
              Text(
                status,
                style: theme.textTheme.labelLarge?.copyWith(
                  color: selected == right
                      ? theme.colorScheme.primary
                      : theme.colorScheme.error,
                ),
              ),
              if (selected != right && text(right!) != null)
                Text(l10n.academyCorrectAnswerIs(text(right)!)),
              if (answerKey?.feedback?.forLanguage(lang) case final f?)
                Padding(
                  padding: const EdgeInsets.only(top: AppSpacing.xs),
                  child: Text(f),
                ),
            ],
          ],
        ),
      ),
    );
  }
}

/// "Score: x of y", the pass line and the pass mark.
class AcademyScoreSummary extends StatelessWidget {
  const AcademyScoreSummary({
    required this.score,
    required this.total,
    required this.l10n,
    super.key,
    this.passMark,
    this.passed,
  });

  final int score;
  final int total;
  final int? passMark;
  final bool? passed;
  final AppLocalizations l10n;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          l10n.digits(l10n.academyScoreLine(score, total)),
          style: theme.textTheme.headlineSmall,
        ),
        if (passMark != null)
          Text(l10n.digits(l10n.academyPassMarkLine(passMark!))),
        if (passed != null)
          Text(
            passed! ? l10n.academyPassed : l10n.academyNotPassed,
            style: theme.textTheme.titleMedium?.copyWith(
              color: passed!
                  ? theme.colorScheme.primary
                  : theme.colorScheme.error,
            ),
          ),
      ],
    );
  }
}

/// A "heading, then name: correct/total" list.
class AcademyBreakdown extends StatelessWidget {
  const AcademyBreakdown({required this.title, required this.rows, super.key});
  final String title;
  final Map<String, ({int correct, int total})> rows;

  @override
  Widget build(BuildContext context) {
    if (rows.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.md),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(title, style: theme.textTheme.titleSmall),
          for (final e in rows.entries)
            Text('${e.key}: ${e.value.correct}/${e.value.total}'),
        ],
      ),
    );
  }
}
