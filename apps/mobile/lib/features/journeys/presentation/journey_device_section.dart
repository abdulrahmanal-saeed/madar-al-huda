import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/numbers.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/theme/app_tokens.dart';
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

/// A journey page's privacy panel: where progress is kept, and a way to
/// remove it from the device.
class JourneyPrivacyPanel extends ConsumerWidget {
  const JourneyPrivacyPanel({
    required this.entry,
    required this.started,
    required this.onForgotten,
    super.key,
  });

  final JourneyEntry entry;
  final bool started;
  final VoidCallback onForgotten;

  Widget _kept(BuildContext context, IconData icon, String text) => Padding(
    padding: const EdgeInsets.only(top: AppSpacing.sm),
    child: Row(
      children: [
        Icon(icon, size: 20, color: Theme.of(context).colorScheme.primary),
        const SizedBox(width: AppSpacing.sm),
        Expanded(child: Text(text)),
      ],
    ),
  );

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final saved = ref
        .watch(journeyOfflineUsageProvider)
        .asData
        ?.value
        .journeys[entry.id];
    return MadarCard(
      key: const ValueKey('journey-privacy'),
      padding: const EdgeInsets.all(AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            journeyCopy(context, 'خصوصيتك', 'Your privacy'),
            style: theme.textTheme.labelLarge?.copyWith(color: scheme.primary),
          ),
          const SizedBox(height: AppSpacing.sm),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              DecoratedBox(
                decoration: BoxDecoration(
                  color: scheme.primary.withValues(alpha: .12),
                  shape: BoxShape.circle,
                ),
                child: Padding(
                  padding: const EdgeInsets.all(10),
                  child: Icon(Icons.shield_outlined, color: scheme.primary),
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      journeyCopy(
                        context,
                        'تقدمك على جهازك فقط',
                        'Your progress stays on this device',
                      ),
                      style: theme.textTheme.titleSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.xs),
                    Text(
                      journeyCopy(
                        context,
                        'تقدمك في الرحلة محفوظ على جهازك فقط، ولا يحتاج حسابًا. لا نسألك عن أي شيء شخصي، ولا تُحفظ إجاباتك إلا صحيحة أو غير صحيحة.',
                        'Your progress in this journey is kept on this device only and '
                            'needs no account. Nothing personal is asked, and answers '
                            'are kept only as right or not yet.',
                      ),
                      style: theme.textTheme.bodyMedium,
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          Text(
            journeyCopy(context, 'ما يُحفظ على جهازك', 'Kept on this device'),
            style: theme.textTheme.titleSmall,
          ),
          _kept(
            context,
            Icons.check_circle_outline,
            journeyCopy(
              context,
              'ما أتممته من الرحلة ومكانك فيها',
              'What you finished and where you are',
            ),
          ),
          _kept(
            context,
            Icons.quiz_outlined,
            journeyCopy(context, 'إجاباتك على الأسئلة', 'Your answers'),
          ),
          _kept(
            context,
            Icons.event_note_outlined,
            journeyCopy(context, 'خطتك', 'Your plan'),
          ),
          if (saved != null)
            Padding(
              padding: const EdgeInsets.only(top: AppSpacing.sm),
              child: Row(
                children: [
                  Icon(
                    Icons.download_done_outlined,
                    size: 20,
                    color: scheme.primary,
                  ),
                  const SizedBox(width: AppSpacing.sm),
                  Expanded(
                    child: Text(
                      journeyCopy(
                        context,
                        'محفوظ للاستخدام دون إنترنت: ${_size(context, saved.bytes)}',
                        'Saved for offline use: ${_size(context, saved.bytes)}',
                      ),
                      key: const ValueKey('journey-offline-size'),
                    ),
                  ),
                ],
              ),
            ),
          const SizedBox(height: AppSpacing.md),
          DecoratedBox(
            decoration: BoxDecoration(
              color: scheme.surfaceContainerHighest.withValues(alpha: .6),
              borderRadius: BorderRadius.circular(14),
            ),
            child: Padding(
              padding: const EdgeInsets.all(AppSpacing.md),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Icon(
                    Icons.info_outline,
                    size: 20,
                    color: scheme.onSurfaceVariant,
                  ),
                  const SizedBox(width: AppSpacing.sm),
                  Expanded(
                    child: Text(
                      journeyCopy(
                        context,
                        'إذا غيّرت هاتفك أو حذفت التطبيق، لا ينتقل تقدمك معك.',
                        'If you change phones or remove the app, your progress does not move with you.',
                      ),
                      style: theme.textTheme.bodySmall,
                    ),
                  ),
                ],
              ),
            ),
          ),
          if (started) ...[
            const SizedBox(height: AppSpacing.md),
            Text(
              journeyCopy(
                context,
                'يُحذف تقدمك في هذه الرحلة، وتبقى الملفات المنزّلة. سنسألك مرة أخرى قبل الحذف.',
                'This removes your progress in this journey; downloaded files stay. '
                    'You are asked again before anything is removed.',
              ),
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: AppSpacing.xs),
            OutlinedButton.icon(
              key: const ValueKey('journey-forget'),
              style: OutlinedButton.styleFrom(
                foregroundColor: scheme.error,
                side: BorderSide(color: scheme.error.withValues(alpha: .5)),
                minimumSize: const Size.fromHeight(46),
              ),
              onPressed: () async {
                final ok = await _confirm(
                  context,
                  title: journeyCopy(
                    context,
                    'حذف تقدمك في الرحلة؟',
                    'Remove your progress?',
                  ),
                  body: journeyCopy(
                    context,
                    'يُحذف تقدمك في هذه الرحلة من جهازك، ولا يمكن استرجاعه.',
                    'Your progress in this journey is removed from this '
                        'device and cannot be brought back.',
                  ),
                  action: journeyCopy(context, 'حذف التقدم', 'Remove'),
                );
                if (!ok) return;
                await entry.forget(
                  ref.read(keyValueStoreProvider),
                  ref.read(journeysStoreProvider),
                );
                onForgotten();
              },
              icon: const Icon(Icons.delete_outline),
              label: Text(
                journeyCopy(context, 'حذف تقدمي', 'Remove my progress'),
              ),
            ),
          ],
        ],
      ),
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
