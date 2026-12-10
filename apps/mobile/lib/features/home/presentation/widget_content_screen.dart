import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/content/widget_content.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';

class HomeWidgetContentCard extends StatelessWidget {
  const HomeWidgetContentCard({required this.item, super.key});

  final WidgetContentItem item;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    return Card(
      margin: const EdgeInsets.only(top: AppSpacing.md),
      color: theme.colorScheme.primaryContainer,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => context.push('${AppRoutes.widgetContent}?surface=home'),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                item.title.isEmpty ? l10n.widgetFeaturedContent : item.title,
                style: theme.textTheme.titleMedium,
              ),
              const SizedBox(height: AppSpacing.sm),
              Text(
                item.text,
                maxLines: 4,
                overflow: TextOverflow.ellipsis,
                style: theme.textTheme.bodyLarge,
              ),
              if (item.source.isNotEmpty) ...[
                const SizedBox(height: AppSpacing.sm),
                Text(item.source, style: theme.textTheme.bodySmall),
              ],
              const SizedBox(height: AppSpacing.md),
              Text(
                l10n.widgetOpenContent,
                style: theme.textTheme.labelLarge?.copyWith(
                  color: theme.colorScheme.primary,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Full content for a tap on either of the dashboard-managed placements.
class WidgetContentScreen extends ConsumerWidget {
  const WidgetContentScreen({required this.fromHome, super.key});

  final bool fromHome;

  Future<void> _openLink(BuildContext context, Uri uri) async {
    try {
      if (await launchUrl(uri, mode: LaunchMode.externalApplication)) return;
    } catch (_) {
      // Report platform or browser failures below.
    }
    if (context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(context.l10n.librarySectionOpenFailed)),
      );
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final settings = ref.watch(appSettingsProvider);
    final panel = fromHome
        ? settings.homeWidgetContent
        : settings.androidWidgetContent;
    final item = panel.itemFor(
      DateTime.now(),
      Localizations.localeOf(context).languageCode,
    );
    final title = item == null || item.title.isEmpty
        ? l10n.widgetFeaturedContent
        : item.title;
    return Scaffold(
      appBar: AppBar(
        title: Text(title),
        leading: context.canPop()
            ? null
            : BackButton(onPressed: () => context.go(AppRoutes.home)),
      ),
      body: item == null
          ? Center(child: Text(l10n.widgetContentEmpty))
          : SafeArea(
              top: false,
              child: SingleChildScrollView(
                padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
                child: ResponsiveContent(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      SelectableText(
                        item.text,
                        style: Theme.of(context).textTheme.bodyLarge,
                      ),
                      if (item.source.isNotEmpty) ...[
                        const SizedBox(height: AppSpacing.md),
                        Text(
                          item.source,
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                      ],
                      if (item.url case final url?) ...[
                        const SizedBox(height: AppSpacing.lg),
                        OutlinedButton.icon(
                          onPressed: () => _openLink(context, url),
                          icon: const Icon(Icons.open_in_new),
                          label: Text(l10n.widgetOpenLink),
                        ),
                      ],
                    ],
                  ),
                ),
              ),
            ),
    );
  }
}
