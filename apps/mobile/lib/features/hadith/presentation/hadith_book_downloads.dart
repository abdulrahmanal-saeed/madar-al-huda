import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../data/hadith_app_data.dart';
import '../data/local/hadith_content_store.dart';
import '../data/packages/hadith_package.dart';
import '../data/packages/hadith_package_manager.dart';
import 'hadith_errors.dart';

/// The Download Center's controls for offline hadith books.
class HadithBookDownloads extends ConsumerWidget {
  const HadithBookDownloads({super.key});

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
              if (subtitle.isNotEmpty) ...[
                const SizedBox(height: AppSpacing.xs),
                Text(subtitle, style: theme.textTheme.bodyMedium),
              ],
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
    final listed = <String, HadithManifestEntry>{};
    for (final entry in list?.packages ?? const <HadithManifestEntry>[]) {
      if (entry.isDelta && installed[entry.id]?.version != entry.baseVersion) {
        continue;
      }
      final previous = listed[entry.id];
      if (previous == null ||
          compareHadithVersions(previous.version, entry.version) < 0 ||
          (previous.version == entry.version && entry.isDelta)) {
        listed[entry.id] = entry;
      }
    }
    return Column(
      key: const Key('hadith-book-downloads'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final entry in listed.values)
          tile(
            id: entry.id,
            title: entry.title.pick(language).isNotEmpty
                ? entry.title.pick(language)
                : entry.id,
            subtitle: [
              if (installed[entry.id] case final have?) ...[
                l10n.hadithInstalledVersion(have.version),
                if (compareHadithVersions(have.version, entry.version) < 0)
                  l10n.hadithNewVersion(entry.version),
              ],
            ].join(' · '),
            entry: entry,
            list: list,
          ),
        // Installed books the server no longer lists stay usable.
        for (final have in installed.values)
          if (!listed.containsKey(have.id))
            tile(
              id: have.id,
              title: have.title.pick(language).isNotEmpty
                  ? have.title.pick(language)
                  : have.id,
              subtitle: l10n.hadithInstalledVersion(have.version),
            ),
        if (manifest.isLoading)
          const Padding(
            padding: EdgeInsets.all(AppSpacing.lg),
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
        else if (listed.isEmpty && installed.isEmpty)
          Padding(
            padding: const EdgeInsets.all(AppSpacing.lg),
            child: Text(
              l10n.hadithDownloadsEmpty,
              key: const Key('hadith-downloads-empty'),
              textAlign: TextAlign.center,
            ),
          ),
      ],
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
    if (yes == true && context.mounted) {
      await ref.read(hadithDownloadsProvider.notifier).remove(id);
    }
  }
}
