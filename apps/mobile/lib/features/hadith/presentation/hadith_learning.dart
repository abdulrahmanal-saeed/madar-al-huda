import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/deep_links.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/reading_design.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../quran/presentation/text_share.dart';
import '../data/hadith_app_data.dart';
import '../data/local/hadith_user_store.dart';
import '../domain/hadith_preview.dart';
import '../domain/hadith_records.dart';
import '../domain/hadith_review.dart';
import '../domain/hadith_share.dart';
import 'hadith_record_reader.dart';
import 'hadith_ui.dart';

String _language(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

void _push(BuildContext context, Widget screen) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));

/// «Hadith of the day» and the way into learning and review.
class HadithDayCard extends ConsumerWidget {
  const HadithDayCard({
    this.showDay = true,
    this.showLearning = true,
    super.key,
  });

  final bool showDay;
  final bool showLearning;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = _language(context);
    final id = showDay ? ref.watch(hadithOfTheDayProvider).asData?.value : null;
    final due = showLearning
        ? ref.watch(hadithDueCountProvider).asData?.value ?? 0
        : 0;
    final hasInstalledBooks =
        showLearning &&
        (ref.watch(hadithBooksProvider).asData?.value.isNotEmpty ?? false);
    final record = id == null
        ? null
        : ref.watch(hadithRecordProvider(id)).asData?.value;
    final arabic = record?.text.ar ?? '';
    final topics = {
      for (final topic in record?.topics ?? const <HadithTopicInfo>[])
        if (topic.title.pick(language).trim() case final label
            when label.isNotEmpty)
          label,
    };
    final subject = topics.isEmpty
        ? record?.title.pick(language).trim() ?? ''
        : topics.join(language == 'ar' ? '، ' : ', ');
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (showDay && record != null)
          Card(
            key: const Key('hadith-day'),
            margin: const EdgeInsets.only(top: AppSpacing.md),
            elevation: 0,
            color: theme.colorScheme.primaryContainer,
            shape: const RoundedRectangleBorder(borderRadius: AppRadii.xlAll),
            child: InkWell(
              onTap: () => _push(
                context,
                HadithRecordReaderScreen(
                  items: [(stableId: record.stableId, number: null)],
                ),
              ),
              borderRadius: context.corners(AppRadii.xl),
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.lg),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Icon(
                          Icons.auto_awesome,
                          size: 16,
                          color: theme.colorScheme.secondary,
                        ),
                        const SizedBox(width: AppSpacing.xs),
                        Expanded(
                          child: Text(
                            l10n.hadithOfTheDay,
                            style: theme.textTheme.labelLarge?.copyWith(
                              color: theme.colorScheme.secondary,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: AppSpacing.md),
                    Text(
                      arabic.isNotEmpty
                          ? hadithMatnPreview(arabic)
                          : record.text.pick(language),
                      key: const Key('hadith-day-text'),
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      textDirection: arabic.isNotEmpty
                          ? TextDirection.rtl
                          : null,
                      style: arabic.isEmpty
                          ? theme.textTheme.bodyLarge
                          : theme.textTheme.bodyLarge?.copyWith(
                              fontFamily: AppTheme.readingFontFamily,
                              fontSize: 22,
                              height: 1.6,
                            ),
                    ),
                    if (subject.isNotEmpty) ...[
                      const SizedBox(height: AppSpacing.sm),
                      Text(
                        l10n.hadithDayAbout(subject),
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: theme.textTheme.bodyMedium,
                      ),
                    ],
                    if (record.references.firstOrNull case final source?)
                      if (source.book.pick(language).isNotEmpty)
                        Padding(
                          padding: const EdgeInsets.only(top: AppSpacing.xs),
                          child: Text(
                            [
                              source.book.pick(language),
                              if (source.number.isNotEmpty)
                                localizedDigits(source.number, language),
                            ].join(context.labelSeparator),
                            style: theme.textTheme.bodySmall,
                          ),
                        ),
                    const Divider(height: AppSpacing.xl),
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            l10n.hadithOpenFull,
                            style: theme.textTheme.labelLarge?.copyWith(
                              color: theme.colorScheme.primary,
                            ),
                          ),
                        ),
                        Icon(
                          Icons.chevron_right,
                          color: theme.colorScheme.primary,
                        ),
                      ],
                    ),
                    _DayActions(record: record),
                  ],
                ),
              ),
            ),
          ),
        if (showLearning && (hasInstalledBooks || due > 0))
          Card(
            margin: EdgeInsets.zero,
            child: ListTile(
              key: const Key('hadith-open-learning'),
              contentPadding: const EdgeInsets.symmetric(
                horizontal: AppSpacing.md,
                vertical: AppSpacing.xs,
              ),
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
class _DayActions extends ConsumerWidget {
  const _DayActions({required this.record});

  final HadithRecord record;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = _language(context);
    final progress = ref
        .watch(hadithProgressProvider(record.stableId))
        .asData
        ?.value;
    String shareText() => hadithShareText(
      record,
      language,
      credits: hadithCreditLines(record, language, l10n.hadithSourceVersion),
    );
    final marked = progress?.bookmarked == true;
    return CardActions(
      children: [
        CardAction(
          key: const Key('hadith-day-copy'),
          icon: Icons.copy_outlined,
          label: l10n.hadithCopy,
          onPressed: () async {
            await Clipboard.setData(ClipboardData(text: shareText()));
            if (context.mounted) {
              ScaffoldMessenger.of(context)
                  .showSnackBar(SnackBar(content: Text(l10n.hadithCopied)));
            }
          },
        ),
        CardAction(
          key: const Key('hadith-day-share'),
          icon: Icons.share_outlined,
          label: l10n.hadithShare,
          onPressed: () {
            final translation = language == 'ar'
                ? ''
                : record.text.exactly(language);
            final source = [
              record.takhrij.pick(language),
              for (final grading in record.gradings)
                [
                  grading.grade.pick(language),
                  grading.scholar.pick(language),
                ].where((part) => part.isNotEmpty).join(' — '),
              if (translation.isNotEmpty)
                ...hadithCreditLines(
                  record,
                  language,
                  l10n.hadithSourceVersion,
                ),
            ].where((line) => line.isNotEmpty).join('\n');
            showTextShare(
              context,
              heading: l10n.hadithOfTheDay,
              body: record.text.ar.isEmpty
                  ? record.text.pick(language)
                  : record.text.ar,
              translation: translation.isEmpty ? null : translation,
              source: source.isEmpty ? null : source,
              reference: l10n.hadithOfTheDay,
              link: appLinkFor(AppRoutes.hadith),
              text: shareText(),
              fileName: 'hadith-of-the-day.png',
            );
          },
        ),
        CardAction(
          key: const Key('hadith-day-bookmark'),
          icon: marked ? Icons.bookmark : Icons.bookmark_border,
          label: marked ? l10n.hadithRemoveBookmark : l10n.hadithBookmark,
          selected: marked,
          onPressed: progress == null
              ? null
              : () async {
                  final version = ref.read(
                    hadithProgressVersionProvider.notifier,
                  );
                  try {
                    final store = await ref.read(
                      hadithProgressStoreProvider.future,
                    );
                    if (store == null) return;
                    await store.setBookmarked(
                      record.stableId,
                      value: !progress.bookmarked,
                    );
                    version.bump();
                  } on Object {
                    if (context.mounted) {
                      ScaffoldMessenger.of(context).showSnackBar(
                        SnackBar(content: Text(l10n.localSaveFailed)),
                      );
                    }
                  }
                },
        ),
      ],
    );
  }
}

class HadithLearningScreen extends ConsumerWidget {
  const HadithLearningScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = _language(context);
    final tint = MadarCategory.library.colors(theme.brightness);
    final data = ref.watch(hadithLearningProvider);
    return Scaffold(
      appBar: AppBar(title: Text(l10n.hadithLearningTitle)),
      body: data.when(
        loading: () => const Center(child: MadarLoader()),
        error: (_, _) => Center(child: Text(l10n.hadithUnavailable)),
        data: (learning) {
          return ResponsiveContent(
            child: ListView(
              padding: const EdgeInsets.all(AppSpacing.lg),
              children: [
                const _DailyGoalCard(),
                const SizedBox(height: AppSpacing.md),
                HadithMetricPanel(
                  key: const Key('hadith-learning-summary'),
                  metrics: [
                    (
                      icon: Icons.menu_book_outlined,
                      value: decimalFormat(language)
                          .format(learning.read.length),
                      label: language == 'ar'
                          ? 'آخر الأحاديث المقروءة'
                          : 'Recent reads',
                    ),
                    (
                      icon: Icons.psychology_outlined,
                      value: decimalFormat(language)
                          .format(learning.learning.length),
                      label: language == 'ar' ? 'أحفظ الآن' : 'In progress',
                    ),
                    (
                      icon: Icons.verified_outlined,
                      value: decimalFormat(language)
                          .format(learning.memorized.length),
                      label: language == 'ar' ? 'تم حفظها' : 'Learned',
                    ),
                  ],
                ),
                const SizedBox(height: AppSpacing.md),
                if (learning.isEmpty)
                  Padding(
                    padding: const EdgeInsets.all(AppSpacing.md),
                    child: Text(
                      l10n.hadithLearningEmpty,
                      key: const Key('hadith-learning-empty'),
                      textAlign: TextAlign.center,
                    ),
                  ),
                if (learning.due.isEmpty)
                  MadarCard(
                    padding: EdgeInsets.zero,
                    child: ListTile(
                      leading: const MadarRowIcon(
                        Icons.check_circle_outline,
                        category: MadarCategory.library,
                      ),
                      title: Text(l10n.hadithRecallDone),
                    ),
                  ),
                if (learning.due.isNotEmpty)
                  MadarCard(
                    color: tint.background,
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Text(
                          l10n.hadithDueToday(
                            decimalFormat(language).format(learning.due.length),
                            learning.due.length,
                          ),
                          key: const Key('hadith-due-count'),
                          style: const TextStyle(
                            fontSize: 15,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                        const SizedBox(height: AppSpacing.sm),
                        FilledButton.icon(
                          key: const Key('hadith-review-start'),
                          onPressed: () => _push(
                            context,
                            HadithRecallScreen(
                              queue: [for (final p in learning.due) p.stableId],
                            ),
                          ),
                          icon: const Icon(Icons.play_arrow),
                          label: Text(l10n.hadithReviewStart),
                        ),
                      ],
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

class _DailyGoalCard extends ConsumerWidget {
  const _DailyGoalCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final language = _language(context);
    final goal = ref.watch(hadithGoalProvider);
    final count = ref.watch(hadithDailyGoalCountProvider);
    final tint = MadarCategory.library.colors(theme.brightness);
    final digits = decimalFormat(language);
    final label = language == 'ar'
        ? 'هدف القراءة اليومي'
        : 'Daily reading goal';
    final edit = language == 'ar' ? 'تعديل الهدف' : 'Edit goal';
    return MadarCard(
      key: const Key('hadith-daily-goal'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              const MadarRowIcon(
                Icons.flag_outlined,
                category: MadarCategory.library,
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Text(
                  label,
                  style: const TextStyle(
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
              PopupMenuButton<int>(
                key: const Key('hadith-goal-edit'),
                tooltip: edit,
                initialValue: goal,
                onSelected: (value) async {
                  try {
                    await ref.read(hadithGoalProvider.notifier).set(value);
                  } on Object {
                    if (context.mounted) {
                      ScaffoldMessenger.of(context).showSnackBar(
                        SnackBar(content: Text(context.l10n.localSaveFailed)),
                      );
                    }
                  }
                },
                itemBuilder: (_) => [
                  for (final value in HadithGoalPreference.options)
                    PopupMenuItem(
                      value: value,
                      child: Text(digits.format(value)),
                    ),
                ],
                icon: const Icon(Icons.edit_outlined),
              ),
            ],
          ),
          if (count.asData case final data?) ...[
            Text(
              '${digits.format(data.value)} / ${digits.format(goal)}',
              key: const Key('hadith-goal-progress'),
              style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: AppSpacing.sm),
            MadarBar(
              value: (data.value / goal).clamp(0, 1).toDouble(),
              color: tint.foreground,
            ),
            if (data.value >= goal)
              Text(language == 'ar' ? 'اكتمل الهدف' : 'Goal completed'),
          ] else if (count.hasError)
            Text(context.l10n.hadithUnavailable)
          else
            const LinearProgressIndicator(),
        ],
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
    final language = _language(context);
    final l10n = context.l10n;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.only(
            top: AppSpacing.lg,
            bottom: AppSpacing.sm,
          ),
          child: Text(
            title,
            style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
          ),
        ),
        for (final (index, item) in items.indexed)
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.sm),
            child: MadarCard(
              padding: EdgeInsets.zero,
              child: ListTile(
                key: Key('hadith-learning-${item.stableId}'),
                leading: const MadarRowIcon(
                  Icons.format_quote_rounded,
                  category: MadarCategory.library,
                ),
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
                              .formatMediumDate(hadithShownDay(item.reviewAt!)),
                        ),
                      )
                    : null,
                trailing: const Icon(Icons.chevron_right),
                onTap: () => _push(
                  context,
                  HadithRecordReaderScreen(
                    items: [
                      for (final p in items)
                        (stableId: p.stableId, number: null),
                    ],
                    initialIndex: index,
                  ),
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

  /// A result is being saved. While true, the answer buttons do nothing, so a
  /// double tap cannot record one review twice.
  bool _saving = false;
  bool _saveFailed = false;

  /// Moves to the next hadith with a clean state: nothing is revealed and no
  /// earlier message is left over.
  void _advance() {
    _index++;
    _shown = false;
    _saving = false;
    _saveFailed = false;
  }

  Future<void> _answer(String id, {required bool remembered}) async {
    if (_saving) return;
    setState(() {
      _saving = true;
      _saveFailed = false;
    });
    // Taken before the first await: the screen may be closed while saving.
    final progress = ref.read(hadithProgressVersionProvider.notifier);
    final storeFuture = ref.read(hadithProgressStoreProvider.future);
    try {
      final store = await storeFuture;
      if (store == null) throw StateError('no progress store');
      await store.recordReview(id, remembered: remembered);
    } on Object {
      // Not saved, so the same hadith stays and the answer can be repeated.
      if (mounted) {
        setState(() {
          _saving = false;
          _saveFailed = true;
        });
      }
      return;
    }
    try {
      progress.bump();
    } on StateError {
      // The app is closing; the answer is already saved.
    }
    if (!mounted) return;
    setState(_advance);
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
          : KeyedSubtree(
              key: ValueKey(widget.queue[_index]),
              child: _body(context, widget.queue[_index], language),
            ),
    );
  }

  Widget _body(BuildContext context, String id, String language) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final async = ref.watch(hadithRecordProvider(id));
    if (async.isLoading && !async.hasValue) {
      return const Center(
        child: MadarLoader(key: Key('hadith-recall-loading')),
      );
    }
    final record = async.asData?.value;
    if (record == null) {
      // Either the hadith could not be read, or it is no longer installed
      // (its book was removed). Neither can be tested; it can be skipped.
      final failed = async.hasError;
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.xl),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                failed ? l10n.hadithRecallLoadFailed : l10n.hadithNotAvailable,
                key: Key(
                  failed ? 'hadith-recall-error' : 'hadith-recall-unavailable',
                ),
                textAlign: TextAlign.center,
              ),
              if (failed)
                TextButton(
                  key: const Key('hadith-recall-retry'),
                  onPressed: () => ref.invalidate(hadithRecordProvider(id)),
                  child: Text(l10n.hadithRecallRetry),
                ),
              TextButton(
                key: const Key('hadith-recall-skip'),
                onPressed: () => setState(_advance),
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
          if (title.isNotEmpty || record.text.ar.isNotEmpty)
            MadarCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (title.isNotEmpty)
                    Text(
                      title,
                      style: const TextStyle(
                        fontSize: 18,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  if (record.text.ar.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: AppSpacing.sm),
                      child: Text(
                        l10n.hadithRecallHint(hadithFirstWords(record.text.ar)),
                        key: const Key('hadith-recall-hint'),
                        textDirection: TextDirection.rtl,
                        style: theme.textTheme.bodyLarge?.copyWith(
                          fontFamily: AppTheme.readingFontFamily,
                          height: 1.9,
                        ),
                      ),
                    ),
                ],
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
            MadarCard(
              child: SelectableText(
                record.text.ar,
                key: const Key('hadith-recall-text'),
                textDirection: TextDirection.rtl,
                style: theme.textTheme.bodyLarge?.copyWith(
                  fontFamily: AppTheme.readingFontFamily,
                  fontSize: 27 * scale,
                  height: 1.9,
                ),
              ),
            ),
            const SizedBox(height: AppSpacing.lg),
            if (_saveFailed)
              Padding(
                padding: const EdgeInsets.only(bottom: AppSpacing.sm),
                child: Text(
                  l10n.hadithRecallSaveFailed,
                  key: const Key('hadith-recall-save-failed'),
                  style: theme.textTheme.bodyMedium?.copyWith(
                    color: theme.colorScheme.error,
                  ),
                ),
              ),
            Row(
              children: [
                Expanded(
                  child: OutlinedButton(
                    key: const Key('hadith-recall-forgot'),
                    onPressed: _saving
                        ? null
                        : () => _answer(id, remembered: false),
                    child: Text(l10n.hadithRecallForgot),
                  ),
                ),
                const SizedBox(width: AppSpacing.sm),
                Expanded(
                  child: FilledButton(
                    key: const Key('hadith-recall-remembered'),
                    onPressed: _saving
                        ? null
                        : () => _answer(id, remembered: true),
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
