import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/section_detail_scaffold.dart';

/// The Academy tab.
///
/// It stays on the gated «قيد المراجعة العلمية» page until the owner turns the
/// Academy on in the dashboard. Every lesson is a draft until named
/// reviewers approve it, so the switch alone never publishes anything: the
/// published feed only carries approved lessons.
class AcademyScreen extends ConsumerWidget {
  const AcademyScreen({super.key});

  static const Key switchedOnKey = ValueKey('academy-switched-on');

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final enabled = ref.watch(appSettingsProvider).academyEnabled;
    if (!enabled) {
      return const SectionDetailScaffold(section: AppSection.academy);
    }
    final l10n = context.l10n;
    final theme = Theme.of(context);
    return Scaffold(
      key: switchedOnKey,
      appBar: AppBar(title: Text(AppSection.academy.title(l10n))),
      body: SafeArea(
        top: false,
        child: SingleChildScrollView(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
          child: ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  AppSection.academy.subtitle(l10n),
                  style: theme.textTheme.bodyLarge?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
                const SizedBox(height: AppSpacing.xl),
                Text(l10n.academyNothingPublished),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
