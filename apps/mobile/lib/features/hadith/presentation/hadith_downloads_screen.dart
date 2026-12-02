import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/hadith_app_data.dart';
import '../data/local/hadith_content_store.dart';
import '../data/packages/hadith_package.dart';
import '../data/packages/hadith_package_manager.dart';
import '../domain/hadith_share.dart';
import 'hadith_errors.dart';
import 'hadith_ui.dart';

/// Installs, updates and removes hadith books. The size is shown before a
/// download; removing a book never touches favorites or progress.
class HadithDownloadsScreen extends ConsumerWidget {
  const HadithDownloadsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final manifest = ref.watch(hadithManifestProvider);
    final installed = {
      for (final p
          in ref.watch(hadithInstalledPackagesProvider).asData?.value ??
              const <InstalledHadithPackage>[])
        p.id: p,
    };
    final downloads = ref.watch(hadithDownloadsProvider);
    String digits(String text) => localizedDigits(text, language);

    Widget tile({
      required String id,
      required String title,
      required String subtitle,
      HadithManifestEntry? entry,
      HadithManifest? list,
    }) {
      final status = downloads[id];
      final have = installed[id];
      final outdated =
          entry != null &&
          have != null &&
          compareHadithVersions(have.version, entry.version) < 0;
      return Card(
        margin: const EdgeInsets.only(bottom: AppSpacing.sm),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Icon(
                    have == null
                        ? Icons.cloud_download_outlined
                        : Icons.offline_pin_outlined,
                    color: theme.colorScheme.primary,
                  ),
                  const SizedBox(width: AppSpacing.sm),
                  Expanded(
                    child: Text(title, style: theme.textTheme.titleMedium),
                  ),
                ],
              ),
              const SizedBox(height: AppSpacing.xs),
              Text(subtitle, style: theme.textTheme.bodyMedium),
              if (status != null && status.error == null) ...[
                const SizedBox(height: AppSpacing.sm),
                LinearProgressIndicator(
                  value: status.total > 0
                      ? status.received / status.total
                      : null,
                ),
                Text(
                  l10n.hadithDownloading(
                    digits(
                      '${status.total > 0 ? (100 * status.received / status.total).round() : 0}%',
                    ),
                  ),
                  style: theme.textTheme.bodySmall,
                ),
              ],
              if (status?.error != null) ...[
                const SizedBox(height: AppSpacing.xs),
                Text(
                  hadithErrorMessage(l10n, status!.error!),
                  key: Key('hadith-download-error-$id'),
                  style: TextStyle(color: theme.colorScheme.error),
                ),
              ],
              const SizedBox(height: AppSpacing.sm),
              Wrap(
                spacing: AppSpacing.sm,
                children: [
                  if (entry != null &&
                      list != null &&
                      (have == null || outdated) &&
                      (status == null || status.error != null))
                    FilledButton.icon(
                      key: Key('hadith-install-$id'),
                      onPressed: () => ref
                          .read(hadithDownloadsProvider.notifier)
                          .install(entry, list),
                      icon: const Icon(Icons.download_outlined),
                      label: Text(
                        have == null ? l10n.hadithDownload : l10n.hadithUpdate,
                      ),
                    ),
                  if (have != null && status == null)
                    OutlinedButton.icon(
                      key: Key('hadith-remove-$id'),
                      onPressed: () => _confirmRemove(context, ref, id, title),
                      icon: const Icon(Icons.delete_outline),
                      label: Text(l10n.hadithRemoveBook),
                    ),
                ],
              ),
            ],
          ),
        ),
      );
    }

    final list = manifest.asData?.value;
    final listed = {
      for (final p in list?.packages ?? const <HadithManifestEntry>[]) p.id,
    };
    return Scaffold(
      appBar: AppBar(title: Text(l10n.hadithDownloadsTitle)),
      body: ResponsiveContent(
        child: ListView(
          padding: const EdgeInsets.all(AppSpacing.lg),
          children: [
            Text(l10n.hadithDownloadsIntro, style: theme.textTheme.bodyMedium),
            const SizedBox(height: AppSpacing.md),
            HadithMetricPanel(
              key: const Key('hadith-download-summary'),
              metrics: [
                (
                  icon: Icons.library_books_outlined,
                  value: digits('${installed.length}'),
                  label: language == 'ar' ? 'حزم مثبتة' : 'Installed packages',
                ),
                (
                  icon: Icons.sd_storage_outlined,
                  value: hadithByteSize(
                    installed.values.fold<int>(0, (sum, p) => sum + p.bytes),
                    language,
                  ),
                  label: language == 'ar' ? 'حجم الحزم' : 'Package size',
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.md),
            for (final entry in list?.packages ?? const <HadithManifestEntry>[])
              tile(
                id: entry.id,
                title: entry.title.pick(language).isNotEmpty
                    ? entry.title.pick(language)
                    : entry.id,
                subtitle: [
                  if (installed[entry.id] case final have?)
                    l10n.hadithInstalledVersion(have.version),
                  if (installed[entry.id] != null &&
                      compareHadithVersions(
                            installed[entry.id]!.version,
                            entry.version,
                          ) <
                          0)
                    l10n.hadithNewVersion(entry.version),
                  l10n.hadithPackageSize(hadithByteSize(entry.bytes, language)),
                ].join(' · '),
                entry: entry,
                list: list,
              ),
            // Installed books the server no longer lists stay usable.
            for (final have in installed.values)
              if (!listed.contains(have.id))
                tile(
                  id: have.id,
                  title: have.title.pick(language).isNotEmpty
                      ? have.title.pick(language)
                      : have.id,
                  subtitle: l10n.hadithInstalledVersion(have.version),
                ),
            if (manifest.isLoading)
              const Padding(
                padding: EdgeInsets.all(AppSpacing.xl),
                child: Center(child: CircularProgressIndicator()),
              )
            else if (manifest.hasError)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: AppSpacing.md),
                child: Column(
                  children: [
                    Text(
                      l10n.hadithDownloadsOffline,
                      key: const Key('hadith-downloads-offline'),
                      textAlign: TextAlign.center,
                    ),
                    TextButton(
                      onPressed: () => ref.invalidate(hadithManifestProvider),
                      child: Text(l10n.readerRetry),
                    ),
                  ],
                ),
              )
            else if ((list?.packages.isEmpty ?? true) && installed.isEmpty)
              Padding(
                padding: const EdgeInsets.all(AppSpacing.xl),
                child: Text(
                  l10n.hadithDownloadsEmpty,
                  key: const Key('hadith-downloads-empty'),
                  textAlign: TextAlign.center,
                ),
              ),
          ],
        ),
      ),
    );
  }

  Future<void> _confirmRemove(
    BuildContext context,
    WidgetRef ref,
    String id,
    String title,
  ) async {
    final l10n = context.l10n;
    final yes = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(l10n.hadithRemoveBookTitle(title)),
        content: Text(l10n.hadithRemoveBookBody),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: Text(l10n.readerCancel),
          ),
          FilledButton(
            key: const Key('hadith-remove-confirm'),
            onPressed: () => Navigator.of(context).pop(true),
            child: Text(l10n.hadithRemoveBook),
          ),
        ],
      ),
    );
    if (yes == true) {
      await ref.read(hadithDownloadsProvider.notifier).remove(id);
    }
  }
}
