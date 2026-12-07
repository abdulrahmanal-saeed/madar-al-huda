import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../downloads/data/download_usage.dart';
import '../data/academy_cache.dart';
import '../data/academy_data.dart';

/// Download-center card for the Academy: how the offline copy works, its size,
/// a refresh and a way to delete it. Progress is never touched here.
class AcademyOfflineCard extends ConsumerWidget {
  const AcademyOfflineCard({super.key});

  static const Key clearKey = ValueKey('academy-clear-copy');
  static const Key refreshKey = ValueKey('academy-refresh');

  Future<void> _clear(BuildContext context, WidgetRef ref) async {
    final l10n = context.l10n;
    final messenger = ScaffoldMessenger.of(context);
    final ok = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        content: Text(l10n.academyClearConfirm),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text(l10n.academyCancel),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: Text(l10n.academyClearCopy),
          ),
        ],
      ),
    );
    if (ok != true) return;
    await ref.read(academyCacheProvider).clear();
    ref.invalidate(academyCacheSizeProvider);
    ref.invalidate(academyCatalogProvider);
    messenger.showSnackBar(SnackBar(content: Text(l10n.academyCopyCleared)));
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final size = ref.watch(academyCacheSizeProvider).asData?.value ?? 0;
    final language = l10n.localeName;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              l10n.academyOfflineTitle,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: AppSpacing.xs),
            Text(l10n.academyOfflineBody),
            const SizedBox(height: AppSpacing.sm),
            Text(
              l10n.academyCacheSize(
                formatBytes(size, language, decimalFormat(language).format),
              ),
            ),
            Wrap(
              spacing: AppSpacing.sm,
              children: [
                TextButton(
                  key: refreshKey,
                  onPressed: () {
                    ref.invalidate(academyCatalogProvider);
                    ref.invalidate(academyCacheSizeProvider);
                  },
                  child: Text(l10n.academyRefreshNow),
                ),
                TextButton(
                  key: clearKey,
                  onPressed: () => unawaited(_clear(context, ref)),
                  child: Text(l10n.academyClearCopy),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
