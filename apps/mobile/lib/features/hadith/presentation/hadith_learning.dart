import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/hadith_app_data.dart';
import '../data/local/hadith_user_store.dart';
import '../domain/hadith_records.dart';
import 'hadith_record_reader.dart';

String _language(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

void _push(BuildContext context, Widget screen) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));

/// «Hadith of the day» and the way into learning and review. It shows only
/// what the installed books hold, so it works with no connection and is
/// hidden when no book is installed.
class HadithDayCard extends ConsumerWidget {
  const HadithDayCard({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = _language(context);
    final id = ref.watch(hadithOfTheDayProvider).asData?.value;
    final due = ref.watch(hadithDueCountProvider).asData?.value ?? 0;
    final record = id == null
        ? null
        : ref.watch(hadithRecordProvider(id)).asData?.value;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (record != null)
          Card(
            key: const Key('hadith-day'),
            color: theme.colorScheme.primaryContainer,
            child: InkWell(
              onTap: () => _push(
                context,
                HadithRecordReaderScreen(
                  items: [(stableId: record.stableId, number: null)],
                ),
              ),
              borderRadius: BorderRadius.circular(12),
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.lg),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      l10n.hadithOfTheDay,
                      style: theme.textTheme.labelLarge?.copyWith(
                        color: theme.colorScheme.onPrimaryContainer,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.xs),
                    if (record.title.pick(language).isNotEmpty)
                      Text(
                        record.title.pick(language),
                        style: theme.textTheme.titleMedium,
                      ),
                    if (record.text.ar.isNotEmpty)
                      Padding(
                        padding: const EdgeInsets.only(top: AppSpacing.xs),
                        child: Text(
                          record.text.ar,
                          maxLines: 3,
                          overflow: TextOverflow.ellipsis,
                          textDirection: TextDirection.rtl,
                          style: theme.textTheme.bodyLarge?.copyWith(
                            fontFamily: AppTheme.readingFontFamily,
                            height: 1.8,
                          ),
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ),
        if (record != null || due > 0)
          Card(
            child: ListTile(
              key: const Key('hadith-open-learning'),
              leading: Badge(
                isLabelVisible: due > 0,
                label: Text(decimalFormat(language).format(due)),
                child: const Icon(Icons.school_outlined),
              ),
              title: Text(l10n.hadithLearningTitle),
              subtitle: due > 0
                  ? Text(
                      l10n.hadithDueToday(
                        decimalFormat(language).format(due),
                        due,
                      ),
                    )
                  : null,
              trailing: const Icon(Icons.chevron_right),
              onTap: () => _push(context, const HadithLearningScreen()),
            ),
          ),
      ],
    );
  }
}

/// Reading and memorization: what is due, what is planned, being learned and
/// memorized, and what was read lately.
class HadithLearningScreen extends ConsumerWidget {
  const HadithLearningScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = _language(context);
    final data = ref.watch(hadithLearningProvider);
    return Scaffold(
      appBar: AppBar(title: Text(l10n.hadithLearningTitle)),
      body: data.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, _) => Center(child: Text(l10n.hadithUnavailable)),
        data: (learning) {
          if (learning.isEmpty) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.xl),
                child: Text(
                  l10n.hadithLearningEmpty,
                  key: const Key('hadith-learning-empty'),
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }
          return ResponsiveContent(
            child: ListView(
              padding: const EdgeInsets.all(AppSpacing.lg),
              children: [
                if (learning.due.isNotEmpty)
                  Card(
                    color: theme.colorScheme.primaryContainer,
                    child: Padding(
                      padding: const EdgeInsets.all(AppSpacing.lg),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          Text(
                            l10n.hadithDueToday(
                              decimalFormat(language)
                                  .format(learning.due.length),
                              learning.due.length,
                            ),
                            key: const Key('hadith-due-count'),
                            style: theme.textTheme.titleMedium,
                          ),
                          const SizedBox(height: AppSpacing.sm),
                          FilledButton.icon(
                            key: const Key('hadith-review-start'),
                            onPressed: () => _push(
                              context,
                              HadithRecallScreen(
                                queue: [
                                  for (final p in learning.due) p.stableId,
                                ],
                              ),
                            ),
                            icon: const Icon(Icons.play_arrow),
                            label: Text(l10n.hadithReviewStart),
                          ),
                        ],
                      ),
                    ),
                  ),
                _Section(
                  title: l10n.hadithSectionToMemorize,
                  items: learning.planned,
                ),
                _Section(
                  title: l10n.hadithSectionLearning,
                  items: learning.learning,
                  showReview: true,
                ),
                _Section(
                  title: l10n.hadithSectionMemorized,
                  items: learning.memorized,
                  showReview: true,
                ),
                _Section(title: l10n.hadithSectionRead, items: learning.read),
              ],
            ),
          );
        },
      ),
    );
  }
}

class _Section extends ConsumerWidget {
  const _Section({
    required this.title,
    required this.items,
    this.showReview = false,
  });

  final String title;
  final List<HadithProgress> items;
  final bool showReview;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (items.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final language = _language(context);
    final l10n = context.l10n;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.only(
            top: AppSpacing.md,
            bottom: AppSpacing.xs,
          ),
          child: Text(title, style: theme.textTheme.titleMedium),
        ),
        for (final (index, item) in items.indexed)
          Card(
            margin: const EdgeInsets.only(bottom: AppSpacing.xs),
            child: ListTile(
              key: Key('hadith-learning-${item.stableId}'),
              title: Text(
                _label(
                      ref
                          .watch(hadithRecordProvider(item.stableId))
                          .asData
                          ?.value,
                      language,
                    ) ??
                    '…',
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
              ),
              subtitle: showReview && item.reviewAt != null
                  ? Text(
                      l10n.hadithNextReview(
                        MaterialLocalizations.of(context)
                            .formatMediumDate(item.reviewAt!.toLocal()),
                      ),
                    )
                  : null,
              trailing: const Icon(Icons.chevron_right),
              onTap: () => _push(
                context,
                HadithRecordReaderScreen(
                  items: [
                    for (final p in items) (stableId: p.stableId, number: null),
                  ],
                  initialIndex: index,
                ),
              ),
            ),
          ),
      ],
    );
  }
}

String? _label(HadithRecord? record, String language) {
  if (record == null) return null;
  final title = record.title.pick(language);
  return title.isNotEmpty ? title : record.text.pick(language);
}

/// The first [count] words of [text], for a hint that does not give the rest.
String hadithFirstWords(String text, {int count = 3}) =>
    text.trim().split(RegExp(r'\s+')).take(count).join(' ');

/// Recall test: the text is hidden; the reader says it from memory, reveals
/// it, and says whether they remembered. Remembering spaces the next review
/// further out; forgetting brings it back tomorrow.
class HadithRecallScreen extends ConsumerStatefulWidget {
  const HadithRecallScreen({required this.queue, super.key});

  final List<String> queue;

  @override
  ConsumerState<HadithRecallScreen> createState() => _HadithRecallState();
}

class _HadithRecallState extends ConsumerState<HadithRecallScreen> {
  int _index = 0;
  bool _shown = false;

  Future<void> _answer(String id, {required bool remembered}) async {
    final store = await ref.read(hadithProgressStoreProvider.future);
    await store?.recordReview(id, remembered: remembered);
    ref.read(hadithProgressVersionProvider.notifier).bump();
    if (!mounted) return;
    setState(() {
      _index++;
      _shown = false;
    });
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = _language(context);
    final digits = decimalFormat(language);
    final done = _index >= widget.queue.length;
    return Scaffold(
      appBar: AppBar(
        title: Text(
          done || widget.queue.isEmpty
              ? l10n.hadithRecallTitle
              : l10n.hadithPosition(
                  digits.format(_index + 1),
                  digits.format(widget.queue.length),
                ),
        ),
      ),
      body: done
          ? Center(
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.xl),
                child: Text(
                  widget.queue.isEmpty
                      ? l10n.hadithRecallNone
                      : l10n.hadithRecallDone,
                  key: const Key('hadith-recall-done'),
                  textAlign: TextAlign.center,
                  style: theme.textTheme.titleMedium,
                ),
              ),
            )
          : _body(context, widget.queue[_index], language),
    );
  }

  Widget _body(BuildContext context, String id, String language) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final record = ref.watch(hadithRecordProvider(id)).asData?.value;
    if (record == null) {
      // A hadith that is no longer installed cannot be tested; skip it.
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.xl),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(l10n.hadithNotAvailable, textAlign: TextAlign.center),
              TextButton(
                onPressed: () => setState(() => _index++),
                child: Text(l10n.hadithNext),
              ),
            ],
          ),
        ),
      );
    }
    final title = record.title.pick(language);
    final scale = ref.watch(hadithTextScaleProvider);
    return ResponsiveContent(
      child: ListView(
        padding: const EdgeInsets.all(AppSpacing.lg),
        children: [
          Text(l10n.hadithRecallPrompt, style: theme.textTheme.bodyMedium),
          const SizedBox(height: AppSpacing.md),
          if (title.isNotEmpty) Text(title, style: theme.textTheme.titleLarge),
          if (record.text.ar.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(top: AppSpacing.sm),
              child: Text(
                l10n.hadithRecallHint(hadithFirstWords(record.text.ar)),
                key: const Key('hadith-recall-hint'),
                textDirection: TextDirection.rtl,
                style: theme.textTheme.bodyLarge?.copyWith(
                  fontFamily: AppTheme.readingFontFamily,
                ),
              ),
            ),
          const SizedBox(height: AppSpacing.lg),
          if (!_shown)
            FilledButton.tonal(
              key: const Key('hadith-recall-show'),
              onPressed: () => setState(() => _shown = true),
              child: Text(l10n.hadithRecallShow),
            )
          else ...[
            SelectableText(
              record.text.ar,
              key: const Key('hadith-recall-text'),
              textDirection: TextDirection.rtl,
              style: theme.textTheme.bodyLarge?.copyWith(
                fontFamily: AppTheme.readingFontFamily,
                fontSize: 27 * scale,
                height: 1.9,
              ),
            ),
            const SizedBox(height: AppSpacing.lg),
            Row(
              children: [
                Expanded(
                  child: OutlinedButton(
                    key: const Key('hadith-recall-forgot'),
                    onPressed: () => _answer(id, remembered: false),
                    child: Text(l10n.hadithRecallForgot),
                  ),
                ),
                const SizedBox(width: AppSpacing.sm),
                Expanded(
                  child: FilledButton(
                    key: const Key('hadith-recall-remembered'),
                    onPressed: () => _answer(id, remembered: true),
                    child: Text(l10n.hadithRecallRemembered),
                  ),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }
}
