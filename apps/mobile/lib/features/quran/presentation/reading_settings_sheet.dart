import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/fit_longest_word.dart';
import '../application/reading_preferences.dart';
import '../data/mushaf_source.dart';

Future<void> showReadingSettings(BuildContext context) =>
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      builder: (_) => const ReadingSettingsSheet(),
    );

/// Text size and page background for the Mushaf, applied as they change.
class ReadingSettingsSheet extends ConsumerWidget {
  const ReadingSettingsSheet({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final preferences = ref.watch(readingPreferencesProvider);
    final controller = ref.read(readingPreferencesProvider.notifier);
    final source = ref.watch(mushafSourceProvider);
    final editions = ref.watch(mushafCatalogProvider);
    final wholePage = preferences.mode == ReadingMode.page;
    final papers = {
      ReadingPaper.auto: l10n.readerPaperAuto,
      ReadingPaper.light: l10n.readerPaperLight,
      ReadingPaper.warm: l10n.readerPaperWarm,
      ReadingPaper.night: l10n.readerPaperNight,
      ReadingPaper.amber: l10n.readerPaperAmber,
    };
    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(
          AppSpacing.lg,
          0,
          AppSpacing.lg,
          AppSpacing.lg,
        ),
        child: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(l10n.readerAppearance, style: theme.textTheme.titleLarge),
              const SizedBox(height: AppSpacing.lg),
              Text(
                language == 'ar' ? 'طريقة التصفح' : 'Page turning',
                style: theme.textTheme.titleSmall,
              ),
              const SizedBox(height: AppSpacing.sm),
              SegmentedButton<ReadingMode>(
                key: const Key('reading-mode'),
                showSelectedIcon: false,
                style: SegmentedButton.styleFrom(
                  padding: const EdgeInsets.symmetric(
                    horizontal: AppSpacing.xs,
                    vertical: AppSpacing.sm,
                  ),
                ),
                segments: [
                  for (final (mode, icon, arabic, english) in const [
                    (
                      ReadingMode.page,
                      Icons.fit_screen_outlined,
                      'صفحة',
                      'Page',
                    ),
                    (ReadingMode.scroll, Icons.swap_vert, 'تمرير', 'Scroll'),
                    (ReadingMode.swipe, Icons.swipe, 'سحب', 'Swipe'),
                    (
                      ReadingMode.flip,
                      Icons.auto_stories_outlined,
                      'تقليب',
                      'Flip',
                    ),
                  ])
                    // Four names side by side have no room beside their
                    // pictures on a narrow phone, so each stands under its own.
                    ButtonSegment(
                      value: mode,
                      label: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(icon, size: 20),
                          const SizedBox(height: AppSpacing.xs),
                          FitLongestWord(
                            child: Text(
                              language == 'ar' ? arabic : english,
                              textAlign: TextAlign.center,
                            ),
                          ),
                        ],
                      ),
                    ),
                ],
                selected: {preferences.mode},
                onSelectionChanged: (value) => controller.setMode(value.single),
              ),
              const SizedBox(height: AppSpacing.lg),
              Text(l10n.readerFontSize, style: theme.textTheme.titleSmall),
              if (wholePage)
                Text(
                  language == 'ar'
                      ? 'في وضع الصفحة يملأ المصحف الشاشة كما في المطبوع. للتكبير المؤقت استخدم إصبعين.'
                      : 'In Page mode the whole printed page fills the screen. Pinch to enlarge it for a moment.',
                  style: theme.textTheme.bodySmall,
                ),
              Row(
                children: [
                  IconButton(
                    tooltip: l10n.readerSmaller,
                    onPressed:
                        !wholePage && preferences.fontSize > minReadingFontSize
                        ? () => controller.setFontSize(preferences.fontSize - 2)
                        : null,
                    icon: const Icon(Icons.text_decrease),
                  ),
                  Expanded(
                    child: Slider(
                      key: const ValueKey('reader-font-size'),
                      min: minReadingFontSize,
                      max: maxReadingFontSize,
                      divisions: ((maxReadingFontSize - minReadingFontSize) / 2)
                          .round(),
                      value: preferences.fontSize,
                      label: number(preferences.fontSize.round()),
                      onChanged: wholePage ? null : controller.setFontSize,
                    ),
                  ),
                  IconButton(
                    tooltip: l10n.readerLarger,
                    onPressed:
                        !wholePage && preferences.fontSize < maxReadingFontSize
                        ? () => controller.setFontSize(preferences.fontSize + 2)
                        : null,
                    icon: const Icon(Icons.text_increase),
                  ),
                ],
              ),
              const SizedBox(height: AppSpacing.md),
              Text(l10n.readerPaper, style: theme.textTheme.titleSmall),
              const SizedBox(height: AppSpacing.sm),
              Wrap(
                key: const ValueKey('reader-paper'),
                spacing: AppSpacing.sm,
                runSpacing: AppSpacing.sm,
                children: [
                  for (final entry in papers.entries)
                    Builder(
                      builder: (context) {
                        final colors = paperColors(entry.key, theme);
                        final selected = preferences.paper == entry.key;
                        return ChoiceChip(
                          showCheckmark: false,
                          selected: selected,
                          avatar: Container(
                            width: 22,
                            height: 22,
                            alignment: Alignment.center,
                            decoration: BoxDecoration(
                              color: colors.paper,
                              shape: BoxShape.circle,
                              border: Border.all(
                                color: colors.border,
                                width: 2,
                              ),
                            ),
                            child: Text(
                              'ب',
                              style: TextStyle(
                                color: colors.ink,
                                fontSize: 12,
                                height: 1,
                              ),
                            ),
                          ),
                          label: Text(entry.value),
                          onSelected: (_) => controller.setPaper(entry.key),
                        );
                      },
                    ),
                ],
              ),
              const SizedBox(height: AppSpacing.md),
              DropdownButtonFormField<MushafSource>(
                key: ValueKey('mushaf-source-${source.folder}'),
                initialValue: editions
                    .where((edition) => edition.name == source.name)
                    .firstOrNull,
                isExpanded: true,
                decoration: InputDecoration(
                  labelText: language == 'ar' ? 'مصدر المصحف' : 'Mushaf source',
                ),
                items: [
                  for (final edition in editions)
                    DropdownMenuItem(
                      value: edition,
                      child: Text(
                        language == 'ar' ? edition.ar : edition.en,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                ],
                onChanged: (value) {
                  if (value != null) {
                    ref.read(mushafSourceProvider.notifier).select(value);
                  }
                },
              ),
              if (ref.read(mushafSourceProvider.notifier).choiceStopped)
                Padding(
                  padding: const EdgeInsets.only(top: AppSpacing.sm),
                  child: Text(
                    language == 'ar'
                        ? 'المصحف الذي اخترته متوقف الآن. اختيارك وما حمّلته محفوظان، ويعود تلقائيًا عند إتاحته.'
                        : 'The Mushaf you chose is paused now. Your choice and downloads are kept, and it returns by itself when available.',
                    style: theme.textTheme.bodySmall,
                  ),
                ),
              if (source == MushafSource.tajweed)
                SwitchListTile(
                  key: const Key('tajweed-colors'),
                  contentPadding: EdgeInsets.zero,
                  title: Text(
                    language == 'ar'
                        ? 'إظهار ألوان التجويد'
                        : 'Show tajweed colors',
                  ),
                  value: ref.watch(tajweedColorsProvider),
                  onChanged: (on) =>
                      ref.read(tajweedColorsProvider.notifier).select(on),
                ),
              if (source != MushafSource.tanzil)
                Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: TextButton.icon(
                    onPressed: () => showAboutMushafSource(
                      context,
                      source: source,
                      arabic: language == 'ar',
                    ),
                    icon: const Icon(Icons.info_outline),
                    label: Text(
                      language == 'ar' ? 'عن مصدر المصحف' : 'About this source',
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

Future<void> showAboutMushafSource(
  BuildContext context, {
  required MushafSource source,
  required bool arabic,
}) => showDialog<void>(
  context: context,
  builder: (dialogContext) => AlertDialog(
    title: Text(arabic ? 'مصدر المصحف' : 'Mushaf source'),
    content: Text(switch (source.hosted) {
      final edition? =>
        arabic
            ? '${edition.arabicAttribution}\n\nالترخيص: ${edition.license}'
            : '${edition.englishAttribution}\n\nLicence: ${edition.license}',
      null => 'Quran data provided by Quran Foundation.',
    }),
    actions: [
      if (source.hosted == null)
        TextButton(
          onPressed: () => launchUrl(
            Uri.https('quran.foundation'),
            mode: LaunchMode.externalApplication,
          ),
          child: Text(arabic ? 'الموقع' : 'Website'),
        ),
      TextButton(
        onPressed: () => Navigator.of(dialogContext).pop(),
        child: Text(MaterialLocalizations.of(dialogContext).closeButtonLabel),
      ),
    ],
  ),
);
