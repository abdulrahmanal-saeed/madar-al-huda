import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/numbers.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../downloads/data/download_usage.dart';
import '../application/journeys_catalog.dart';
import '../data/journey_offline_files.dart';
import '../data/journeys_store.dart';
import 'journey_sections.dart';

/// What the journeys keep on the device for offline use.
final journeyOfflineUsageProvider =
    FutureProvider.autoDispose<JourneyOfflineUsage>((ref) async {
      final files = ref.watch(journeyOfflineFilesProvider);
      if (!files.available) return const JourneyOfflineUsage();
      return files.usage();
    });

String _size(BuildContext context, int bytes) {
  final language = Localizations.localeOf(context).languageCode;
  return formatBytes(bytes, language, decimalFormat(language).format);
}

Future<bool> _confirm(
  BuildContext context, {
  required String title,
  required String body,
  required String action,
}) async =>
    await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(title),
        content: Text(body),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text(journeyCopy(context, 'إلغاء', 'Cancel')),
          ),
          FilledButton(
            key: const ValueKey('journey-confirm'),
            onPressed: () => Navigator.pop(context, true),
            child: Text(action),
          ),
        ],
      ),
    ) ??
    false;

/// Asks before a journey download, with its size first. Media already on
/// the device for another journey is reused and not counted again.
Future<bool> confirmJourneyDownload(
  BuildContext context,
  JourneyOfflinePlan plan,
) {
  final size = _size(context, plan.bytes);
  final reused = plan.reusedBytes > 0
      ? journeyCopy(
          context,
          '\nملفات بحجم ${_size(context, plan.reusedBytes)} موجودة على جهازك من قبل ولن تُنزَّل مرة أخرى.',
          '\n${_size(context, plan.reusedBytes)} is already on your device '
              'and will not be downloaded again.',
        )
      : '';
  return _confirm(
    context,
    title: journeyCopy(context, 'التنزيل للاستخدام دون إنترنت', 'Save offline'),
    body:
        journeyCopy(
          context,
          'سيُحفظ $size على جهازك.',
          '$size will be saved on your device.',
        ) +
        reused,
    action: journeyCopy(context, 'تنزيل', 'Download'),
  );
}

/// The journeys page's storage list: each journey's offline files, the
/// media they share, and a way to remove a journey's files.
class JourneyStorageSection extends ConsumerWidget {
  const JourneyStorageSection({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final usage = ref.watch(journeyOfflineUsageProvider).asData?.value;
    if (usage == null || usage.isEmpty) return const SizedBox.shrink();
    final language = Localizations.localeOf(context).languageCode;
    final titles = {
      for (final entry in ref.watch(journeyCatalogProvider))
        entry.id: entry.definition.title.of(language),
    };
    final theme = Theme.of(context);
    return Column(
      key: const ValueKey('journey-storage'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        MadarSectionTitle(
          journeyCopy(context, 'المحفوظ على الجهاز', 'Saved on this device'),
          trailing: Text(
            _size(context, usage.totalBytes),
            style: theme.textTheme.labelLarge,
          ),
        ),
        for (final MapEntry(key: id, value: use) in usage.journeys.entries)
          ListTile(
            key: ValueKey('journey-storage-$id'),
            contentPadding: EdgeInsets.zero,
            leading: const Icon(Icons.download_done_outlined),
            title: Text(titles[id] ?? id),
            subtitle: Text(_size(context, use.bytes)),
            trailing: IconButton(
              key: ValueKey('journey-storage-remove-$id'),
              tooltip: journeyCopy(context, 'حذف الملفات', 'Remove files'),
              icon: const Icon(Icons.delete_outline),
              onPressed: () async {
                final ok = await _confirm(
                  context,
                  title: journeyCopy(
                    context,
                    'حذف ملفات الرحلة؟',
                    'Remove this journey’s files?',
                  ),
                  body: journeyCopy(
                    context,
                    'تُحذف الملفات المحفوظة لهذه الرحلة فقط. تقدمك يبقى كما هو.',
                    'Only the files saved for this journey are removed. '
                        'Your progress stays as it is.',
                  ),
                  action: journeyCopy(context, 'حذف', 'Remove'),
                );
                if (!ok) return;
                await ref.read(journeyOfflineFilesProvider).removeJourney(id);
                ref.invalidate(journeyOfflineUsageProvider);
              },
            ),
          ),
        if (usage.sharedBytes > 0)
          Text(
            journeyCopy(
              context,
              'ملفات مشتركة بين الرحلات: ${_size(context, usage.sharedBytes)}',
              'Files shared by journeys: ${_size(context, usage.sharedBytes)}',
            ),
            style: theme.textTheme.bodySmall,
          ),
      ],
    );
  }
}

/// Only started journeys offer a reset. The confirmation names its target.
class JourneyOptions extends ConsumerWidget {
  const JourneyOptions({required this.entry, super.key});

  final JourneyEntry entry;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final name = entry.definition.title.of(
      Localizations.localeOf(context).languageCode,
    );
    return PopupMenuButton<String>(
      key: ValueKey('journey-options-${entry.id}'),
      tooltip: journeyCopy(context, 'خيارات $name', '$name options'),
      icon: const Icon(Icons.more_horiz),
      itemBuilder: (context) => [
        PopupMenuItem(
          key: const ValueKey('journey-forget'),
          value: 'forget',
          child: Text(journeyCopy(context, 'حذف تقدمي', 'Remove my progress')),
        ),
      ],
      onSelected: (_) async {
        final ok = await _confirm(
          context,
          title: journeyCopy(
            context,
            'حذف تقدمك في «$name»؟',
            'Remove progress in “$name”?',
          ),
          body: journeyCopy(
            context,
            'لا يمكن استرجاع تقدمك بعد حذفه. ستبقى الملفات المنزّلة.',
            'This cannot be undone. Downloaded files will stay.',
          ),
          action: journeyCopy(context, 'حذف التقدم', 'Remove'),
        );
        if (!ok || !context.mounted) return;
        final version = ref.read(journeyProgressVersionProvider.notifier);
        await entry.forget(
          ref.read(keyValueStoreProvider),
          ref.read(journeysStoreProvider),
        );
        version.bump();
      },
    );
  }
}

/// Starts a download after the learner has seen its size. Returns how many
/// files failed, or null when the learner said no.
Future<int?> downloadJourneyFiles(
  BuildContext context,
  JourneyOfflineFiles files,
  JourneyOfflinePlan plan,
) async {
  if (plan.isEmpty) return 0;
  if (!await confirmJourneyDownload(context, plan)) return null;
  return plan.save(files);
}
