import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';

/// Shared adaptive overview of real library or learning metrics.
class HadithMetricPanel extends StatelessWidget {
  const HadithMetricPanel({required this.metrics, super.key});

  final List<({IconData icon, String value, String label})> metrics;

  @override
  Widget build(BuildContext context) {
    final tint = MadarCategory.library.colors(Theme.of(context).brightness);
    return LayoutBuilder(
      builder: (context, constraints) {
        final largeText = MediaQuery.textScalerOf(context).scale(14) > 20;
        final columns = constraints.maxWidth < 280 || largeText
            ? 1
            : metrics.length;
        final width =
            (constraints.maxWidth - (columns - 1) * AppSpacing.sm) / columns;
        return Wrap(
          spacing: AppSpacing.sm,
          runSpacing: AppSpacing.sm,
          children: [
            for (final metric in metrics)
              SizedBox(
                width: width,
                child: MadarCard(
                  padding: const EdgeInsets.symmetric(
                    horizontal: AppSpacing.sm,
                    vertical: AppSpacing.md,
                  ),
                  child: Column(
                    children: [
                      Icon(metric.icon, size: 20, color: tint.foreground),
                      const SizedBox(height: AppSpacing.xs),
                      Text(
                        metric.value,
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontSize: 22,
                          fontWeight: FontWeight.w700,
                          color: tint.foreground,
                        ),
                      ),
                      Text(
                        metric.label,
                        textAlign: TextAlign.center,
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
              ),
          ],
        );
      },
    );
  }
}
