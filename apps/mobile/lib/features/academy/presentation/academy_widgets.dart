import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../domain/academy_models.dart';

/// Page frame shared by the Academy's browsing screens: loads the catalog and
/// shows a spinner, a retry message or an empty note instead of [builder].
class AcademyPage extends ConsumerWidget {
  const AcademyPage({
    required this.title,
    required this.builder,
    super.key,
    this.showWhenEmpty = false,
  });

  final String title;
  final Widget Function(
    BuildContext context,
    WidgetRef ref,
    AcademyCatalog catalog,
  )
  builder;

  /// Whether [builder] also runs for an empty catalog.
  final bool showWhenEmpty;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final catalog = ref.watch(academyCatalogProvider);
    return Scaffold(
      appBar: AppBar(title: Text(title)),
      body: SafeArea(
        top: false,
        child: catalog.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (_, _) => Center(child: Text(l10n.academyCouldNotLoad)),
          data: (data) => data.isEmpty && !showWhenEmpty
              ? Padding(
                  padding: const EdgeInsets.all(AppSpacing.gutter),
                  child: Center(child: Text(l10n.academyNothingPublished)),
                )
              : SingleChildScrollView(
                  padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
                  child: ResponsiveContent(child: builder(context, ref, data)),
                ),
        ),
      ),
    );
  }
}

/// A tappable row card with a title, a subtitle line and optional progress.
class AcademyTile extends StatelessWidget {
  const AcademyTile({
    required this.title,
    required this.subtitle,
    required this.route,
    super.key,
    this.progress,
    this.done = false,
  });

  final String title;
  final String subtitle;
  final String route;
  final double? progress;
  final bool done;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card(
      margin: const EdgeInsets.only(bottom: AppSpacing.md),
      child: InkWell(
        onTap: () => context.push(route),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(title, style: theme.textTheme.titleMedium),
                    const SizedBox(height: AppSpacing.xs),
                    Text(
                      subtitle,
                      style: theme.textTheme.bodyMedium?.copyWith(
                        color: theme.colorScheme.onSurfaceVariant,
                      ),
                    ),
                    if (progress != null) ...[
                      const SizedBox(height: AppSpacing.sm),
                      LinearProgressIndicator(value: progress),
                    ],
                  ],
                ),
              ),
              if (done)
                Icon(Icons.check_circle, color: theme.colorScheme.primary),
            ],
          ),
        ),
      ),
    );
  }
}
