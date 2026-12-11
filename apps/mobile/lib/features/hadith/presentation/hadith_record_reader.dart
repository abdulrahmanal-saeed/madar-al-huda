import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../feedback/feedback_screen.dart';
import '../../fiqh/data/fiqh_catalog.dart';
import '../../fiqh/presentation/fiqh_screen.dart';
import '../data/hadith_app_data.dart';
import '../data/hadith_entry_list.dart';
import '../data/hadith_favorites.dart';
import '../data/local/hadith_user_store.dart';
import '../domain/hadith_grade.dart';
import '../domain/hadith_records.dart';
import '../domain/hadith_review.dart';
import '../domain/hadith_share.dart';
import 'hadith_relationships.dart';

/// One hadith in a reading list, with its number in the book it is read from.
typedef HadithReaderItem = ({String stableId, String? number});

String _language(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

/// Reads installed hadiths one page at a time, with previous and next.
/// The hadiths a reader pages through: a fixed list, or a book's paged list
/// (any size), where the entry at an index is read when its page is shown.
abstract interface class HadithReaderSource {
  int get length;
  Future<HadithReaderItem?> itemAt(int index);
}

class _FixedSource implements HadithReaderSource {
  _FixedSource(this.items);
  final List<HadithReaderItem> items;

  @override
  int get length => items.length;

  @override
  Future<HadithReaderItem?> itemAt(int index) async =>
      index >= 0 && index < items.length ? items[index] : null;
}

/// A reader source over a [HadithEntryList].
class HadithEntryListSource implements HadithReaderSource {
  HadithEntryListSource(this.list);
  final HadithEntryList list;

  @override
  int get length => list.total;

  @override
  Future<HadithReaderItem?> itemAt(int index) async {
    final entry = await list.at(index);
    return entry == null
        ? null
        : (stableId: entry.hadithId, number: entry.number);
  }
}

class HadithRecordReaderScreen extends ConsumerStatefulWidget {
  HadithRecordReaderScreen({
    List<HadithReaderItem>? items,
    HadithReaderSource? source,
    this.initialIndex = 0,
    this.bookId,
    super.key,
  }) : assert((items == null) != (source == null), 'items or source'),
       source = source ?? _FixedSource(items!);

  final HadithReaderSource source;
  final int initialIndex;

  /// The book being read; its reading position follows the page.
  final String? bookId;

  @override
  ConsumerState<HadithRecordReaderScreen> createState() =>
      _HadithRecordReaderState();
}

class _HadithRecordReaderState extends ConsumerState<HadithRecordReaderScreen> {
  late final PageController _pages = PageController(
    initialPage: widget.initialIndex,
  );
  late int _index = widget.initialIndex;
  final _items = <int, Future<HadithReaderItem?>>{};
  String? _currentId;

  Future<HadithReaderItem?> _item(int index) =>
      _items[index] ??= widget.source.itemAt(index);

  @override
  void initState() {
    super.initState();
    _remember(_index);
  }

  @override
  void dispose() {
    _pages.dispose();
    super.dispose();
  }

  Future<void> _remember(int index) async {
    final item = await _item(index);
    if (item == null) return;
    if (mounted) setState(() => _currentId = item.stableId);
    final book = widget.bookId;
    if (book == null) return;
    try {
      final store = await ref.read(hadithProgressStoreProvider.future);
      await store?.setReadingPosition(
        book,
        item.stableId,
        entryId: item.number,
      );
      ref.read(hadithProgressVersionProvider.notifier).bump();
    } on Object {
      // Reading position is a convenience; reading continues without it.
    }
  }

  Future<void> _go(int index) => _pages.animateToPage(
    index,
    duration: const Duration(milliseconds: 250),
    curve: Curves.easeOut,
  );

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = _language(context);
    final digits = decimalFormat(language);
    final total = widget.source.length;
    return Scaffold(
      appBar: AppBar(
        title: Text(
          l10n.hadithPosition(digits.format(_index + 1), digits.format(total)),
        ),
        actions: [
          IconButton(
            tooltip: l10n.hadithTextSize,
            onPressed: () => showModalBottomSheet<void>(
              context: context,
              builder: (_) => const _TextSizeSheet(),
            ),
            icon: const Icon(Icons.text_fields),
          ),
          IconButton(
            tooltip: l10n.hadithReportError,
            onPressed: _currentId == null
                ? null
                : () => Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => FeedbackScreen(
                        initialMessage: l10n.hadithReportPrefill(_currentId!),
                      ),
                    ),
                  ),
            icon: const Icon(Icons.flag_outlined),
          ),
        ],
      ),
      body: Column(
        children: [
          Expanded(
            child: PageView.builder(
              controller: _pages,
              itemCount: total,
              onPageChanged: (index) {
                setState(() => _index = index);
                _remember(index);
              },
              itemBuilder: (_, index) => FutureBuilder<HadithReaderItem?>(
                key: ValueKey('hadith-page-$index'),
                future: _item(index),
                builder: (context, snapshot) {
                  final item = snapshot.data;
                  if (item == null) {
                    return Center(
                      child: snapshot.connectionState == ConnectionState.done
                          ? Text(l10n.hadithUnavailable)
                          : const MadarLoader(),
                    );
                  }
                  return HadithRecordView(
                    key: ValueKey(item.stableId),
                    stableId: item.stableId,
                    number: item.number,
                  );
                },
              ),
            ),
          ),
          SafeArea(
            top: false,
            child: Padding(
              padding: const EdgeInsets.symmetric(
                horizontal: AppSpacing.lg,
                vertical: AppSpacing.sm,
              ),
              child: Row(
                children: [
                  Expanded(
                    child: Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: TextButton.icon(
                        onPressed: _index > 0 ? () => _go(_index - 1) : null,
                        icon: const Icon(Icons.arrow_back),
                        label: Text(
                          l10n.hadithPrevious,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                    ),
                  ),
                  Expanded(
                    child: Align(
                      alignment: AlignmentDirectional.centerEnd,
                      child: TextButton.icon(
                        onPressed: _index < total - 1
                            ? () => _go(_index + 1)
                            : null,
                        icon: const Icon(Icons.arrow_forward),
                        label: Text(
                          l10n.hadithNext,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _TextSizeSheet extends ConsumerWidget {
  const _TextSizeSheet();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final scale = ref.watch(hadithTextScaleProvider);
    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              context.l10n.hadithTextSize,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            Row(
              children: [
                const Icon(Icons.text_decrease),
                Expanded(
                  child: Slider(
                    key: const Key('hadith-text-size'),
                    min: HadithTextScale.min,
                    max: HadithTextScale.max,
                    divisions: 10,
                    value: scale,
                    onChanged: (value) =>
                        ref.read(hadithTextScaleProvider.notifier).set(value),
                  ),
                ),
                const Icon(Icons.text_increase),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

/// One installed hadith: text, translation, every grading, references,
/// explanation, benefits, words, topics, related hadiths and the other books
/// it appears in. A field the record does not have is not shown.
class HadithRecordView extends ConsumerWidget {
  const HadithRecordView({required this.stableId, this.number, super.key});

  final String stableId;

  /// The hadith's number in the book being read.
  final String? number;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    return ref
        .watch(hadithRecordProvider(stableId))
        .when(
          loading: () => const Center(child: MadarLoader()),
          error: (_, _) => Center(child: Text(l10n.hadithRecordUnavailable)),
          data: (record) => record == null
              ? Center(
                  child: Padding(
                    padding: const EdgeInsets.all(AppSpacing.xl),
                    child: Text(
                      l10n.hadithRecordUnavailable,
                      textAlign: TextAlign.center,
                    ),
                  ),
                )
              : _RecordBody(record: record, number: number),
        );
  }
}

class _RecordBody extends ConsumerWidget {
  const _RecordBody({required this.record, this.number});

  final HadithRecord record;
  final String? number;

  Widget _section(
    BuildContext context,
    String title,
    IconData icon,
    Widget child,
  ) {
    final theme = Theme.of(context);
    return Card(
      margin: const EdgeInsets.only(top: AppSpacing.md),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(icon, size: 20, color: theme.colorScheme.primary),
                const SizedBox(width: AppSpacing.sm),
                Expanded(
                  child: Text(title, style: theme.textTheme.titleMedium),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.sm),
            child,
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = _language(context);
    final scale = ref.watch(hadithTextScaleProvider);
    String digits(String text) => localizedDigits(text, language);
    final translation = language == 'ar' ? '' : record.text.exactly(language);
    final title = record.title.pick(language);
    final narrator = record.narrator.pick(language);
    String sourceName(String id) {
      final source = record.sources.where((one) => one.id == id).firstOrNull;
      final name = source?.name.pick(language) ?? '';
      return name.isEmpty ? id : name;
    }

    Widget annotation(
      String title,
      String description,
      List<HadithEditorialReference> references, {
      String? sourceId,
    }) => Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(title, style: theme.textTheme.titleSmall),
          if (description.isNotEmpty) SelectableText(description),
          if (sourceId != null)
            Text(sourceName(sourceId), style: theme.textTheme.bodySmall),
          for (final r in references)
            Text(
              '${sourceName(r.sourceId)}${context.labelSeparator}${r.citation}',
              style: theme.textTheme.bodySmall,
            ),
        ],
      ),
    );

    final credits = hadithCreditLines(
      record,
      language,
      l10n.hadithSourceVersion,
    );
    final reading = theme.textTheme.bodyLarge?.copyWith(
      fontFamily: AppTheme.readingFontFamily,
      fontSize: 27 * scale,
      height: 1.9,
    );
    final bodyStyle = theme.textTheme.bodyLarge?.copyWith(
      fontSize: (theme.textTheme.bodyLarge?.fontSize ?? 16) * scale,
      height: 1.7,
    );
    final tones = {
      for (final g in record.gradings)
        readHadithGrade(g.grade.pick(language)).level,
    };
    final books = ref.watch(hadithBooksProvider).asData?.value ?? const [];
    final bookTitle = {for (final b in books) b.id: b.title.pick(language)};
    final currentBook = record.entries
        .where((e) => number != null && e.number == number)
        .map((e) => e.bookId)
        .firstOrNull;
    final otherBooks = [
      for (final e in record.entries)
        if (e.bookId != currentBook && bookTitle.containsKey(e.bookId)) e,
    ];
    final related = ref.watch(hadithRelatedProvider(record.stableId));
    final narratorId = record.narratorId;
    final narratorLink = narratorId == null
        ? null
        : ref.watch(hadithNarratorLinkProvider(narratorId));
    // Comparative-fiqh issues whose evidence names this hadith by its stable id.
    final fiqhIssues =
        ref.watch(fiqhCatalogProvider).asData?.value?.issues ??
        const <FiqhRecord>[];
    final citingFiqh = [
      for (final issue in fiqhIssues)
        if (fiqhRecords(issue['evidence']).any(
          (e) =>
              fiqhRecord(e['hadithLocator'])['hadithStableId'] ==
              record.stableId,
        ))
          issue,
    ];

    return HadithReadOnScroll(
      stableId: record.stableId,
      child: ListView(
        key: const Key('hadith-record-scroll'),
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(
          AppSpacing.lg,
          AppSpacing.sm,
          AppSpacing.lg,
          AppSpacing.xl,
        ),
        children: [
          Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(
                maxWidth: AppBreakpoints.maxContentWidth,
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (number != null)
                    Text(
                      l10n.hadithRecordNumber(digits(number!)),
                      style: theme.textTheme.labelLarge?.copyWith(
                        color: scheme.primary,
                      ),
                    ),
                  if (title.isNotEmpty)
                    Text(
                      title,
                      style: theme.textTheme.titleLarge?.copyWith(height: 1.5),
                    ),
                  if (narrator.isNotEmpty) ...[
                    const SizedBox(height: AppSpacing.xs),
                    Text(
                      l10n.hadithNarrator(narrator),
                      style: theme.textTheme.bodyMedium?.copyWith(
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
                    if (narratorLink != null)
                      Align(
                        alignment: AlignmentDirectional.centerStart,
                        child: TextButton(
                          key: const Key('hadith-narrator-link'),
                          onPressed: () => narratorLink.open(context),
                          child: Text(narratorLink.label),
                        ),
                      ),
                  ],
                  if (record.editorial.warnings.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithEditorialWarnings,
                      Icons.warning_amber_rounded,
                      Column(
                        key: const Key('hadith-editorial-warnings'),
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          for (final w in record.editorial.warnings)
                            annotation(
                              switch (w.type) {
                                'disputed_authenticity' =>
                                  l10n.hadithWarningDisputedAuthenticity,
                                'attribution_discrepancy' =>
                                  l10n.hadithWarningAttribution,
                                'translation_discrepancy' =>
                                  l10n.hadithWarningTranslation,
                                _ => l10n.hadithWarningQudsi,
                              },
                              w.note.pick(language),
                              w.references,
                            ),
                        ],
                      ),
                    ),
                  const SizedBox(height: AppSpacing.md),
                  DecoratedBox(
                    decoration: BoxDecoration(
                      color: scheme.surface,
                      borderRadius: AppRadii.xlAll,
                      border: Border.all(color: scheme.outlineVariant),
                    ),
                    child: Padding(
                      padding: const EdgeInsets.all(AppSpacing.lg),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          if (record.text.ar.isNotEmpty)
                            SelectableText(
                              record.text.ar,
                              key: const Key('hadith-arabic'),
                              textDirection: TextDirection.rtl,
                              style: reading,
                            ),
                          if (translation.isNotEmpty) ...[
                            const Divider(height: AppSpacing.xl),
                            Text(
                              l10n.hadithTranslation,
                              style: theme.textTheme.labelLarge?.copyWith(
                                color: scheme.primary,
                              ),
                            ),
                            const SizedBox(height: AppSpacing.xs),
                            SelectableText(
                              translation,
                              key: const Key('hadith-translation'),
                              style: bodyStyle,
                            ),
                          ],
                        ],
                      ),
                    ),
                  ),
                  _Actions(record: record, number: number, credits: credits),
                  if (record.editorial.narrators.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithEditorialNarrators,
                      Icons.groups_outlined,
                      Column(
                        key: const Key('hadith-editorial-narrators'),
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          for (final n in record.editorial.narrators)
                            annotation(
                              n.name.pick(language),
                              [
                                n.role == 'companion'
                                    ? l10n.hadithNarratorCompanion
                                    : l10n.hadithNarratorTransmitter,
                                if (n.variantId case final variant?)
                                  '${l10n.hadithNarrationVariant}${context.labelSeparator}$variant',
                              ].join(context.labelSeparator),
                              n.references,
                            ),
                        ],
                      ),
                    ),
                  if (record.editorial.glossary.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithEditorialGlossary,
                      Icons.translate_outlined,
                      Column(
                        key: const Key('hadith-editorial-glossary'),
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          for (final g in record.editorial.glossary)
                            annotation(
                              g.word,
                              g.meaning.pick(language),
                              g.references,
                              sourceId: g.sourceId,
                            ),
                        ],
                      ),
                    ),
                  if (record.editorial.enrichment.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithEditorialEnrichment,
                      Icons.menu_book_outlined,
                      Column(
                        key: const Key('hadith-editorial-enrichment'),
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          for (final item in record.editorial.enrichment)
                            annotation(
                              switch (item.type) {
                                HadithEnrichmentType.explanation =>
                                  l10n.hadithEditorialExplanation,
                                HadithEnrichmentType.benefit =>
                                  l10n.hadithEditorialBenefit,
                                HadithEnrichmentType.parallelNarration =>
                                  '${l10n.hadithEditorialParallel}${context.labelSeparator}${item.id}',
                                HadithEnrichmentType.takhrij =>
                                  l10n.hadithEditorialTakhrij,
                                HadithEnrichmentType.grading =>
                                  item.scope == 'collection_chain'
                                      ? l10n.hadithEditorialCollectionGrading
                                      : '${l10n.hadithEditorialParallelGrading}${context.labelSeparator}${item.parallelId}',
                                HadithEnrichmentType.translationClarification =>
                                  l10n.hadithEditorialTranslationClarification,
                              },
                              [
                                if (item.scholar case final scholar?)
                                  scholar.pick(language),
                                if (item.narrators.isNotEmpty)
                                  '${l10n.hadithEditorialParallelNarrators}${context.labelSeparator}${item.narrators.map((n) => n.pick(language)).join(' / ')}',
                                item.text.pick(language),
                              ].join('\n'),
                              item.references,
                            ),
                        ],
                      ),
                    ),
                  if (record.gradings.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithGradesTitle,
                      Icons.verified_outlined,
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          for (final grading in record.gradings)
                            _GradeRow(grading: grading, language: language),
                          if (tones.length > 1)
                            Padding(
                              padding: const EdgeInsets.only(
                                top: AppSpacing.xs,
                              ),
                              child: Text(
                                l10n.hadithGradesDiffer,
                                key: const Key('hadith-grades-differ'),
                                style: theme.textTheme.bodyMedium?.copyWith(
                                  color: scheme.onSurfaceVariant,
                                ),
                              ),
                            ),
                        ],
                      ),
                    ),
                  if (record.takhrij.pick(language).isNotEmpty ||
                      record.references.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithReferencesTitle,
                      Icons.library_books_outlined,
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          if (record.takhrij.pick(language).isNotEmpty)
                            SelectableText(
                              record.takhrij.pick(language),
                              style: bodyStyle,
                            ),
                          for (final ref in record.references)
                            if (_referenceLine(ref, language) case final line
                                when line.isNotEmpty)
                              Padding(
                                padding: const EdgeInsets.only(
                                  top: AppSpacing.xs,
                                ),
                                child: SelectableText(
                                  digits(line),
                                  style: theme.textTheme.bodyMedium,
                                ),
                              ),
                        ],
                      ),
                    ),
                  if (record.explanation.pick(language).isNotEmpty)
                    _section(
                      context,
                      l10n.hadithExplanationTitle,
                      Icons.lightbulb_outline,
                      SelectableText(
                        record.explanation.pick(language),
                        style: bodyStyle,
                      ),
                    ),
                  if (record.editorNote.pick(language).isNotEmpty)
                    _section(
                      context,
                      l10n.hadithEditorNote,
                      Icons.edit_note,
                      SelectableText(
                        record.editorNote.pick(language),
                        style: bodyStyle,
                      ),
                    ),
                  if (record.benefits.any(
                    (b) => b.text.pick(language).isNotEmpty,
                  ))
                    _section(
                      context,
                      l10n.hadithBenefits,
                      Icons.checklist,
                      Column(
                        children: [
                          for (final b in record.benefits)
                            if (b.text.pick(language).isNotEmpty)
                              Padding(
                                padding: const EdgeInsets.only(
                                  bottom: AppSpacing.sm,
                                ),
                                child: Row(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Padding(
                                      padding: const EdgeInsets.only(top: 9),
                                      child: Icon(
                                        Icons.circle,
                                        size: 7,
                                        color: scheme.primary,
                                      ),
                                    ),
                                    const SizedBox(width: AppSpacing.sm),
                                    Expanded(
                                      child: Text(
                                        b.text.pick(language),
                                        style: bodyStyle,
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                        ],
                      ),
                    ),
                  if (record.words.any(
                    (w) => w.meaning.pick(language).isNotEmpty,
                  ))
                    _section(
                      context,
                      l10n.hadithWords,
                      Icons.translate,
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          for (final w in record.words)
                            if (w.meaning.pick(language).isNotEmpty)
                              Padding(
                                padding: const EdgeInsets.only(
                                  bottom: AppSpacing.sm,
                                ),
                                child: Text.rich(
                                  TextSpan(
                                    children: [
                                      TextSpan(
                                        text: '${w.word}: ',
                                        style: TextStyle(
                                          fontWeight: FontWeight.w700,
                                          color: scheme.primary,
                                        ),
                                      ),
                                      TextSpan(text: w.meaning.pick(language)),
                                    ],
                                  ),
                                  style: bodyStyle,
                                ),
                              ),
                        ],
                      ),
                    ),
                  if (record.topics.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithTopicsTitle,
                      Icons.sell_outlined,
                      Wrap(
                        spacing: AppSpacing.sm,
                        runSpacing: AppSpacing.xs,
                        children: [
                          for (final topic in record.topics)
                            Chip(label: Text(topic.title.pick(language))),
                        ],
                      ),
                    ),
                  if (otherBooks.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithAlsoIn,
                      Icons.menu_book_outlined,
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          for (final e in otherBooks)
                            Text(
                              '${bookTitle[e.bookId]}${context.labelSeparator}${l10n.hadithRecordNumber(digits(e.number))}',
                              style: theme.textTheme.bodyLarge,
                            ),
                        ],
                      ),
                    ),
                  if (related.asData?.value case final items?
                      when items.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithRelatedTitle,
                      Icons.link,
                      Column(
                        children: [
                          for (final item in items)
                            ListTile(
                              contentPadding: EdgeInsets.zero,
                              title: Text(
                                item.title.pick(language).isNotEmpty
                                    ? item.title.pick(language)
                                    : item.stableId,
                              ),
                              trailing: const Icon(Icons.chevron_right),
                              onTap: () => Navigator.of(context).push(
                                MaterialPageRoute<void>(
                                  builder: (_) => HadithRecordReaderScreen(
                                    items: [
                                      (stableId: item.stableId, number: null),
                                    ],
                                  ),
                                ),
                              ),
                            ),
                        ],
                      ),
                    ),
                  if (record.relationships.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithRelatedContent,
                      Icons.hub_outlined,
                      HadithRelationshipsList(
                        relationships: record.relationships,
                      ),
                    ),
                  if (citingFiqh.isNotEmpty)
                    _section(
                      context,
                      l10n.hadithCitedInFiqh,
                      Icons.balance_outlined,
                      Column(
                        children: [
                          for (final issue in citingFiqh)
                            ListTile(
                              key: Key('hadith-fiqh-${issue['id']}'),
                              contentPadding: EdgeInsets.zero,
                              title: Text(
                                fiqhText(issue['title'], language == 'ar'),
                              ),
                              trailing: const Icon(Icons.chevron_right),
                              onTap: () => Navigator.of(context).push(
                                MaterialPageRoute<void>(
                                  builder: (_) => FiqhIssueScreen(issue: issue),
                                ),
                              ),
                            ),
                        ],
                      ),
                    ),
                  if (credits.isNotEmpty)
                    Padding(
                      padding: const EdgeInsetsDirectional.only(
                        top: AppSpacing.md,
                        start: AppSpacing.xs,
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          for (final line in credits)
                            Text(
                              digits(line),
                              key: const Key('hadith-publisher-credit'),
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: scheme.onSurfaceVariant,
                              ),
                            ),
                        ],
                      ),
                    ),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

String _referenceLine(HadithReference ref, String language) => [
  ref.book.pick(language),
  ref.number,
  if (ref.volume.isNotEmpty) ref.volume,
  if (ref.page.isNotEmpty) ref.page,
].where((part) => part.isNotEmpty).join(labelSeparator(language));

class _GradeRow extends StatelessWidget {
  const _GradeRow({required this.grading, required this.language});

  final HadithGrading grading;
  final String language;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = grading.grade.pick(language);
    final reading = readHadithGrade(text);
    final color = switch (reading.tone) {
      HadithGradeTone.authentic => scheme.primary,
      HadithGradeTone.good => scheme.tertiary,
      HadithGradeTone.weak => scheme.error,
      HadithGradeTone.neutral => scheme.onSurfaceVariant,
    };
    final scholar = grading.scholar.pick(language);
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.xs),
      child: Wrap(
        crossAxisAlignment: WrapCrossAlignment.center,
        spacing: AppSpacing.sm,
        children: [
          Chip(
            key: const Key('hadith-grade'),
            avatar: Icon(
              switch (reading.tone) {
                HadithGradeTone.authentic => Icons.verified,
                HadithGradeTone.weak => Icons.error_outline,
                _ => Icons.info_outline,
              },
              size: 18,
              color: color,
            ),
            label: Text(text),
          ),
          if (scholar.isNotEmpty)
            Text(
              context.l10n.hadithGradedBy(scholar),
              style: Theme.of(context).textTheme.bodyMedium,
            ),
        ],
      ),
    );
  }
}

class _Actions extends ConsumerWidget {
  const _Actions({
    required this.record,
    required this.number,
    required this.credits,
  });

  final HadithRecord record;
  final String? number;
  final List<String> credits;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = _language(context);
    final progress =
        ref.watch(hadithProgressProvider(record.stableId)).asData?.value ??
        HadithProgress(stableId: record.stableId);
    final legacy = record.legacyId;
    final favorite = legacy != null
        ? ref.watch(hadithFavoritesProvider).contains(legacy)
        : progress.favorite;
    final shareText = hadithShareText(
      record,
      language,
      credits: credits,
      number: number == null
          ? null
          : l10n.hadithRecordNumber(localizedDigits(number!, language)),
    );

    Future<void> change(
      Future<void> Function(HadithProgressStore store) work,
    ) async {
      final store = await ref.read(hadithProgressStoreProvider.future);
      if (store == null) return;
      await work(store);
      ref.read(hadithProgressVersionProvider.notifier).bump();
    }

    void snack(String text) =>
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(text)));

    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.sm),
      child: Wrap(
        spacing: AppSpacing.xs,
        crossAxisAlignment: WrapCrossAlignment.center,
        children: [
          IconButton.filledTonal(
            key: const Key('hadith-favorite'),
            tooltip: favorite
                ? l10n.hadithRemoveFavorite
                : l10n.hadithAddFavorite,
            isSelected: favorite,
            icon: const Icon(Icons.favorite_border),
            selectedIcon: const Icon(Icons.favorite),
            onPressed: () async {
              try {
                if (legacy != null) {
                  // Keeps `hadith.favorites.v1` (older builds) in step and
                  // mirrors the change into the device database.
                  await ref
                      .read(hadithFavoritesProvider.notifier)
                      .toggle(legacy);
                  ref.read(hadithProgressVersionProvider.notifier).bump();
                } else {
                  await change(
                    (store) => store.setFavorite(
                      record.stableId,
                      value: !progress.favorite,
                    ),
                  );
                }
              } on Object {
                if (context.mounted) snack(l10n.localSaveFailed);
              }
            },
          ),
          IconButton(
            key: const Key('hadith-bookmark'),
            tooltip: progress.bookmarked
                ? l10n.hadithRemoveBookmark
                : l10n.hadithBookmark,
            isSelected: progress.bookmarked,
            icon: const Icon(Icons.bookmark_border),
            selectedIcon: const Icon(Icons.bookmark),
            onPressed: () => change(
              (store) => store.setBookmarked(
                record.stableId,
                value: !progress.bookmarked,
              ),
            ),
          ),
          IconButton(
            tooltip: l10n.hadithCopy,
            icon: const Icon(Icons.copy_outlined),
            onPressed: () async {
              await Clipboard.setData(ClipboardData(text: shareText));
              if (context.mounted) snack(l10n.hadithCopied);
            },
          ),
          IconButton(
            tooltip: l10n.hadithShare,
            icon: const Icon(Icons.share_outlined),
            onPressed: () async {
              try {
                await const MethodChannel('madar/share')
                    .invokeMethod<void>('shareText', shareText);
              } on Exception {
                if (context.mounted) snack(l10n.readerShareFailed);
              }
            },
          ),
          if (progress.read == HadithReadStatus.read)
            Chip(
              key: const Key('hadith-read'),
              avatar: const Icon(Icons.check, size: 18),
              label: Text(l10n.hadithMarkedRead),
            ),
          PopupMenuButton<HadithMemorization>(
            key: const Key('hadith-memorization-menu'),
            tooltip: l10n.hadithMemorizeMenu,
            initialValue: progress.memorization,
            onSelected: (value) => change(
              (store) => store.setMemorization(record.stableId, value),
            ),
            itemBuilder: (_) => [
              for (final (state, label) in [
                (HadithMemorization.none, l10n.hadithMemoNone),
                (HadithMemorization.planned, l10n.hadithMemoPlanned),
                (HadithMemorization.learning, l10n.hadithMemoLearning),
                (HadithMemorization.memorized, l10n.hadithMemoMemorized),
              ])
                CheckedPopupMenuItem(
                  value: state,
                  checked: progress.memorization == state,
                  child: Text(label),
                ),
            ],
            child: Chip(
              avatar: const Icon(Icons.psychology_outlined, size: 18),
              label: Text(
                progress.memorization == HadithMemorization.none
                    ? l10n.hadithMemorizeMenu
                    : switch (progress.memorization) {
                        HadithMemorization.planned => l10n.hadithMemoPlanned,
                        HadithMemorization.learning => l10n.hadithMemoLearning,
                        _ => l10n.hadithMemorized,
                      },
              ),
            ),
          ),
          if (progress.reviewAt != null &&
              (progress.memorization == HadithMemorization.learning ||
                  progress.memorization == HadithMemorization.memorized))
            Text(
              l10n.hadithNextReview(
                MaterialLocalizations.of(context)
                    .formatMediumDate(hadithShownDay(progress.reviewAt!)),
              ),
              style: Theme.of(context).textTheme.bodySmall,
            ),
        ],
      ),
    );
  }
}

/// Records completion only when a deliberate vertical scroll reaches the end.
/// The same stable id is shared by all reading entry points.
class HadithReadOnScroll extends ConsumerStatefulWidget {
  const HadithReadOnScroll({
    required this.stableId,
    required this.child,
    super.key,
  });

  final String stableId;
  final Widget child;

  @override
  ConsumerState<HadithReadOnScroll> createState() => _HadithReadOnScrollState();
}

class _HadithReadOnScrollState extends ConsumerState<HadithReadOnScroll> {
  bool _saving = false;
  bool _saved = false;
  bool _userScrolled = false;

  @override
  void didUpdateWidget(covariant HadithReadOnScroll oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.stableId != widget.stableId) {
      _saving = false;
      _saved = false;
      _userScrolled = false;
    }
  }

  Future<void> _markRead() async {
    if (_saving || _saved || !mounted) return;
    _saving = true;
    final id = widget.stableId;
    final storeFuture = ref.read(hadithProgressStoreProvider.future);
    final version = ref.read(hadithProgressVersionProvider.notifier);
    try {
      final store = await storeFuture;
      if (store == null) return;
      final progress = await store.progress(id);
      if (progress.read != HadithReadStatus.read) {
        await store.setRead(id, HadithReadStatus.read);
        version.bump();
      }
      if (mounted && widget.stableId == id) _saved = true;
    } on Object {
      // Reading still works if storage is unavailable; another scroll retries.
    } finally {
      if (mounted && widget.stableId == id) _saving = false;
    }
  }

  @override
  Widget build(BuildContext context) {
    return NotificationListener<ScrollNotification>(
      onNotification: (notification) {
        if (notification.depth != 0 ||
            notification.metrics.axis != Axis.vertical ||
            ModalRoute.of(context)?.isCurrent == false) {
          return false;
        }
        if (notification is ScrollStartNotification &&
            notification.dragDetails != null) {
          _userScrolled = true;
        }
        if (notification is ScrollEndNotification) {
          if (_userScrolled && notification.metrics.extentAfter <= 1) {
            _markRead();
          }
          _userScrolled = false;
        }
        return false;
      },
      child: widget.child,
    );
  }
}
