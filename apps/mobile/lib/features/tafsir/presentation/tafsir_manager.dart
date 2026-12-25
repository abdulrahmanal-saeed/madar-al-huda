/// The tafsir download manager: what each book costs, what is installed, and
/// the download controls (pause, resume, cancel, retry, update, delete).
library;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../application/tafsir_providers.dart';
import '../domain/tafsir_models.dart';
import 'tafsir_view.dart';

class TafsirManagerScreen extends ConsumerWidget {
  const TafsirManagerScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final manifest = ref.watch(tafsirManifestProvider).asData?.value;
    final installed =
        ref.watch(tafsirInstalledProvider).asData?.value ??
        const <InstalledTafsir>[];
    final installedById = {for (final entry in installed) entry.id: entry};
    final downloads = ref.watch(tafsirDownloadsProvider);
    final wifiOnly = ref.watch(tafsirWifiOnlyProvider);
    final lastRead = ref.watch(tafsirLastReadProvider);
    final books = manifest?.ordered ?? const <TafsirBook>[];
    final listed = {for (final book in books) book.id};
    final orphaned = installed
        .where((entry) => !listed.contains(entry.id))
        .toList();
    final lastAyah = lastRead == null
        ? null
        : TafsirAyah.tryParse(lastRead.ayah);

    return Scaffold(
      appBar: AppBar(title: Text(l10n.tafsirManagerTitle)),
      body: ListView(
        padding: const EdgeInsets.all(AppSpacing.md),
        children: [
          Text(
            l10n.tafsirManagerIntro,
            style: Theme.of(context).textTheme.bodyMedium,
          ),
          if (lastRead != null && lastAyah != null) ...[
            const SizedBox(height: AppSpacing.md),
            MadarCard(
              key: const Key('tafsir-continue'),
              padding: EdgeInsets.zero,
              child: ListTile(
                leading: const MadarRowIcon(
                  Icons.bookmark_added_outlined,
                  category: MadarCategory.quran,
                ),
                title: Text(
                  l10n.tafsirContinue,
                  style: const TextStyle(
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                subtitle: Text(
                  '${lastRead.book}${context.labelSeparator}${lastRead.ayah}',
                ),
                onTap: () {
                  Navigator.of(context).pop();
                  context.go(AppRoutes.verse(lastAyah.surah, lastAyah.ayah));
                },
              ),
            ),
          ],
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: Text(l10n.tafsirWifiOnly),
            value: wifiOnly,
            onChanged: (value) =>
                ref.read(tafsirWifiOnlyProvider.notifier).set(value),
          ),
          const Divider(),
          if (books.isEmpty)
            Padding(
              padding: const EdgeInsets.all(AppSpacing.lg),
              child: Text(l10n.tafsirNoBooks, textAlign: TextAlign.center),
            ),
          for (final book in books)
            _BookCard(
              book: book,
              installed: installedById[book.id],
              status: downloads[book.id],
              language: language,
            ),
          for (final entry in orphaned)
            Card(
              margin: const EdgeInsets.only(bottom: AppSpacing.sm),
              child: ListTile(
                leading: const Icon(Icons.offline_pin_outlined),
                title: Text(entry.id),
                subtitle: Text(l10n.tafsirInstalledVersion(entry.version)),
                trailing: IconButton(
                  tooltip: l10n.tafsirRemoveDownload,
                  icon: const Icon(Icons.delete_outline),
                  onPressed: () =>
                      _confirmRemove(context, ref, entry.id, entry.id),
                ),
              ),
            ),
        ],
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
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(l10n.tafsirRemoveDownload),
        content: Text(l10n.downloadsRemoveConfirm(title)),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text(l10n.downloadsCancel),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: Text(l10n.downloadsConfirmRemove),
          ),
        ],
      ),
    );
    if (confirmed == true) {
      await ref.read(tafsirDownloadsProvider.notifier).remove(id);
    }
  }
}

class _BookCard extends ConsumerWidget {
  const _BookCard({
    required this.book,
    required this.installed,
    required this.status,
    required this.language,
  });

  final TafsirBook book;
  final InstalledTafsir? installed;
  final TafsirDownloadStatus? status;
  final String language;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final downloads = ref.read(tafsirDownloadsProvider.notifier);
    final have = installed;
    final outdated = tafsirNeedsUpdate(have, book);
    final busy = status != null && status!.error == null;
    return Padding(
      key: Key('tafsir-card-${book.id}'),
      padding: const EdgeInsets.only(bottom: 10),
      child: MadarCard(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                MadarRowIcon(
                  have == null
                      ? Icons.cloud_download_outlined
                      : Icons.offline_pin_outlined,
                  category: MadarCategory.quran,
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        book.name(language),
                        style: theme.textTheme.titleMedium?.copyWith(
                          fontSize: 15,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                      Text(
                        [
                              book.author(language),
                              book.language == 'ar' ? 'العربية' : 'English',
                            ]
                            .where((part) => part.isNotEmpty)
                            .join(context.labelSeparator),
                        style: theme.textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
                Text('v${book.version}', style: theme.textTheme.labelMedium),
              ],
            ),
            if (have != null) ...[
              const SizedBox(height: AppSpacing.xs),
              Text(
                l10n.tafsirInstalledVersion(have.version),
                key: Key('tafsir-installed-${book.id}'),
                style: theme.textTheme.bodySmall?.copyWith(
                  color: theme.colorScheme.secondary,
                ),
              ),
              if (outdated)
                Text(
                  l10n.tafsirUpdate,
                  key: Key('tafsir-update-${book.id}'),
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.colorScheme.tertiary,
                  ),
                ),
            ],
            if (busy) ...[
              const SizedBox(height: AppSpacing.sm),
              LinearProgressIndicator(
                value: status!.total > 0
                    ? status!.received / status!.total
                    : null,
                minHeight: 6,
                borderRadius: BorderRadius.circular(3),
                color: MadarCategory.quran.colors(theme.brightness).foreground,
              ),
              Text(
                l10n.tafsirDownloading(
                  '${status!.total > 0 ? (100 * status!.received / status!.total).round() : 0}%',
                ),
                style: theme.textTheme.bodySmall,
              ),
            ],
            if (status?.error != null && !busy) ...[
              const SizedBox(height: AppSpacing.xs),
              Text(
                tafsirErrorMessage(context, status!.error!),
                key: Key('tafsir-error-${book.id}'),
                style: TextStyle(color: theme.colorScheme.error),
              ),
            ],
            const SizedBox(height: AppSpacing.sm),
            Wrap(
              spacing: AppSpacing.sm,
              runSpacing: AppSpacing.xs,
              children: [
                if (!busy && (have == null || outdated))
                  FilledButton.icon(
                    key: Key('tafsir-install-${book.id}'),
                    onPressed: () => downloads.install(book),
                    icon: const Icon(Icons.download_outlined),
                    label: Text(
                      have == null ? l10n.tafsirDownload : l10n.tafsirUpdate,
                    ),
                  ),
                if (busy && !status!.paused)
                  OutlinedButton.icon(
                    key: Key('tafsir-pause-${book.id}'),
                    onPressed: () => downloads.pause(book.id),
                    icon: const Icon(Icons.pause),
                    label: Text(l10n.tafsirPause),
                  ),
                if (busy && status!.paused)
                  OutlinedButton.icon(
                    key: Key('tafsir-resume-${book.id}'),
                    onPressed: () => downloads.install(book),
                    icon: const Icon(Icons.play_arrow),
                    label: Text(l10n.tafsirResume),
                  ),
                if (busy)
                  TextButton.icon(
                    key: Key('tafsir-cancel-${book.id}'),
                    onPressed: () => downloads.cancel(book.id),
                    icon: const Icon(Icons.close),
                    label: Text(l10n.tafsirCancel),
                  ),
                if (!busy && status?.error != null)
                  TextButton.icon(
                    key: Key('tafsir-retry-${book.id}'),
                    onPressed: () => downloads.install(book),
                    icon: const Icon(Icons.refresh),
                    label: Text(l10n.tafsirRetry),
                  ),
                if (have != null && !busy)
                  TextButton.icon(
                    key: Key('tafsir-remove-${book.id}'),
                    onPressed: () => ref
                        .read(tafsirDownloadsProvider.notifier)
                        .remove(book.id),
                    icon: const Icon(Icons.delete_outline),
                    label: Text(l10n.tafsirRemoveDownload),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

/// The Download Center's entry point for tafsir.
class TafsirDownloadCard extends ConsumerWidget {
  const TafsirDownloadCard({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final installed =
        ref.watch(tafsirInstalledProvider).asData?.value ??
        const <InstalledTafsir>[];
    return Card(
      key: const Key('tafsir-download-card'),
      child: ListTile(
        leading: Icon(
          Icons.menu_book_outlined,
          color: theme.colorScheme.primary,
        ),
        title: Text(l10n.sectionTafsirTitle),
        subtitle: Text(
          installed.isEmpty
              ? l10n.tafsirManagerIntro
              : l10n.tafsirInstalledVersion(
                  localizedDigits(
                    installed.map((entry) => entry.version).toSet().join('، '),
                    Localizations.localeOf(context).languageCode,
                  ),
                ),
        ),
        trailing: const Icon(Icons.chevron_right),
        onTap: () => Navigator.of(context).push(
          MaterialPageRoute<void>(builder: (_) => const TafsirManagerScreen()),
        ),
      ),
    );
  }
}
