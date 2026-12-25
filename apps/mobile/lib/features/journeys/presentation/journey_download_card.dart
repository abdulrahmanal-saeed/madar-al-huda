import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../downloads/data/download_usage.dart';
import '../data/journey_reading.dart';
import 'journey_sections.dart';

/// Saving one journey for reading offline, its progress and its removal. It
/// takes no space for a journey that cannot be saved.
class JourneyDownloadCard extends ConsumerWidget {
  const JourneyDownloadCard({
    required this.journeyId,
    this.title,
    this.framed = true,
    super.key,
  });

  final String journeyId;

  /// The journey's name where several are listed; on the journey's own page
  /// the card says what it does instead.
  final String? title;
  final bool framed;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final kept = ref
        .watch(journeyReadingStateProvider(journeyId))
        .asData
        ?.value;
    if (kept == null || kept.total == 0) return const SizedBox.shrink();
    final download = ref.watch(journeyDownloadsProvider)[journeyId];
    final downloads = ref.read(journeyDownloadsProvider.notifier);
    final running = download?.running == true;
    final saved = running ? download!.saved : kept.saved;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final count = journeyCopy(
      context,
      '${number(saved)} من ${number(kept.total)}',
      '${number(saved)} of ${number(kept.total)}',
    );
    final String line;
    if (running) {
      line = journeyCopy(context, 'يتم الحفظ… $count', 'Saving… $count');
    } else if ((download?.failed ?? 0) > 0) {
      line = journeyCopy(
        context,
        'تعذّر إكمال الحفظ ($count). تأكد من الإنترنت ثم أعد المحاولة.',
        'Saving stopped ($count). Check your connection and try again.',
      );
    } else if (kept.complete) {
      final size = formatBytes(kept.bytes, language, number);
      line = journeyCopy(
        context,
        'محمّلة على جهازك${context.labelSeparator}$size',
        'On your device · $size',
      );
    } else if (saved > 0) {
      line = journeyCopy(context, 'محفوظ $count', '$count saved');
    } else {
      line = journeyCopy(
        context,
        'للقراءة دون إنترنت',
        'For reading without a connection',
      );
    }
    final scheme = Theme.of(context).colorScheme;
    final tile = Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        ListTile(
          leading: MadarRowIcon(
            kept.complete && !running
                ? Icons.offline_pin
                : Icons.download_for_offline_outlined,
            category: MadarCategory.library,
          ),
          title: Text(
            title ??
                journeyCopy(context, 'تحميل الرحلة', 'Download this journey'),
          ),
          subtitle: Text(line),
          trailing: running
              ? IconButton(
                  key: ValueKey('journey-stop-$journeyId'),
                  tooltip: journeyCopy(context, 'إيقاف', 'Stop'),
                  icon: const Icon(Icons.stop_circle_outlined),
                  onPressed: () => downloads.stop(journeyId),
                )
              : kept.complete
              ? IconButton(
                  key: ValueKey('journey-remove-$journeyId'),
                  tooltip: journeyCopy(context, 'حذف', 'Remove'),
                  icon: const Icon(Icons.delete_outline),
                  onPressed: () async {
                    if (await _confirmRemove(context)) {
                      await downloads.remove(journeyId);
                    }
                  },
                )
              : IconButton.filledTonal(
                  key: ValueKey('journey-download-$journeyId'),
                  tooltip: journeyCopy(context, 'تحميل', 'Download'),
                  icon: const Icon(Icons.download),
                  onPressed: () => downloads.start(journeyId),
                ),
        ),
        if (running)
          Padding(
            padding: const EdgeInsets.fromLTRB(
              AppSpacing.lg,
              0,
              AppSpacing.lg,
              AppSpacing.md,
            ),
            child: LinearProgressIndicator(
              value: saved / kept.total,
              backgroundColor: scheme.surfaceContainerHighest,
            ),
          ),
      ],
    );
    return framed ? MadarCard(padding: EdgeInsets.zero, child: tile) : tile;
  }

  Future<bool> _confirmRemove(BuildContext context) async =>
      await showDialog<bool>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text(
            journeyCopy(
              context,
              'حذف الرحلة المحمّلة؟',
              'Remove the download?',
            ),
          ),
          content: Text(
            journeyCopy(
              context,
              'تُحذف الملفات المحفوظة لهذه الرحلة فقط. تقدمك يبقى كما هو.',
              'Only the saved files of this journey are removed. Your progress '
                  'stays.',
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: Text(journeyCopy(context, 'إلغاء', 'Cancel')),
            ),
            FilledButton(
              key: const ValueKey('journey-remove-confirm'),
              onPressed: () => Navigator.pop(context, true),
              child: Text(journeyCopy(context, 'حذف', 'Remove')),
            ),
          ],
        ),
      ) ??
      false;
}
