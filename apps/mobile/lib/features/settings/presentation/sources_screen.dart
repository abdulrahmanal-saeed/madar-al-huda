import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/legal/content_sources.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../quran/data/hosted_mushaf.dart';

/// Every source and licence in one place.
class SourcesScreen extends ConsumerWidget {
  const SourcesScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final editions = ref.watch(publishedMushafsProvider).hosted;

    Widget entry(String title, String body, {VoidCallback? onTap}) => Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: MadarCard(
        padding: EdgeInsets.zero,
        child: ListTile(
          title: Text(title),
          subtitle: Text(body),
          trailing: onTap == null ? null : const Icon(Icons.open_in_new),
          onTap: onTap,
        ),
      ),
    );

    Widget heading(String text) => Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
      child: Text(text, style: theme.textTheme.titleMedium),
    );

    return Scaffold(
      appBar: AppBar(title: Text(l10n.sourcesTitle)),
      body: ResponsiveContent(
        child: ListView(
          padding: const EdgeInsets.all(AppSpacing.lg),
          children: [
            for (final source in contentSources)
              entry(source.name, arabic ? source.ar : source.en),
            for (final edition in editions)
              entry(
                arabic ? edition.arabicName : edition.englishName,
                arabic
                    ? '${edition.arabicAttribution}\nالترخيص: ${edition.license}'
                    : '${edition.englishAttribution}\nLicence: ${edition.license}',
              ),
            heading(l10n.sourcesAdhan),
            for (final recording in adhanRecordings)
              entry(
                recording.author,
                '${recording.license}${context.labelSeparator}'
                'Wikimedia Commons',
                onTap: () => launchUrl(
                  Uri.https(
                    'commons.wikimedia.org',
                    '/wiki/File:${recording.file}',
                  ),
                  mode: LaunchMode.externalApplication,
                ),
              ),
            const SizedBox(height: AppSpacing.sm),
            MadarCard(
              padding: EdgeInsets.zero,
              child: ListTile(
                key: const ValueKey('sources-licenses'),
                title: Text(l10n.settingsLicenses),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => showLicensePage(
                  context: context,
                  applicationName: l10n.appTitle,
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
