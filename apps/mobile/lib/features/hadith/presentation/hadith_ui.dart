import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_tokens.dart';

/// Shared adaptive overview of real library or learning metrics.
class HadithMetricPanel extends StatelessWidget {
  const HadithMetricPanel({required this.metrics, super.key});

  final List<({IconData icon, String value, String label})> metrics;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Card(
      color: scheme.secondaryContainer,
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: LayoutBuilder(
          builder: (context, constraints) {
            final largeText = MediaQuery.textScalerOf(context).scale(14) > 20;
            final columns = constraints.maxWidth < 280 || largeText
                ? 1
                : metrics.length;
            final width =
                (constraints.maxWidth - (columns - 1) * AppSpacing.sm) /
                columns;
            return Wrap(
              spacing: AppSpacing.sm,
              runSpacing: AppSpacing.sm,
              children: [
                for (final metric in metrics)
                  SizedBox(
                    width: width,
                    child: Column(
                      children: [
                        Icon(metric.icon, color: scheme.onSecondaryContainer),
                        const SizedBox(height: AppSpacing.xs),
                        Text(
                          metric.value,
                          textAlign: TextAlign.center,
                          style: theme.textTheme.headlineSmall?.copyWith(
                            color: scheme.onSecondaryContainer,
                          ),
                        ),
                        Text(
                          metric.label,
                          textAlign: TextAlign.center,
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: scheme.onSecondaryContainer,
                          ),
                        ),
                      ],
                    ),
                  ),
              ],
            );
          },
        ),
      ),
    );
  }
}
