import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/content/managed_library.dart';
import '../../core/localization/l10n_extension.dart';
import '../../core/localization/numbers.dart';
import '../../core/localization/search_text.dart';
import '../../core/routing/app_routes.dart';
import '../../core/theme/app_theme.dart';
import '../../core/theme/app_tokens.dart';
import '../../core/widgets/madar_loader.dart';
import '../../core/widgets/madar_panel.dart';
import '../../core/widgets/madar_surfaces.dart';
import '../../core/widgets/responsive_content.dart';
import '../../core/widgets/text_room.dart';
import '../quran/data/mushaf_edition.dart';

/// A text written on the dashboard in Arabic and, optionally, English.
typedef NameText = ({String ar, String en});

const NameText _noText = (ar: '', en: '');

/// One of the Names of Allah as written on the dashboard
/// («أسماء الله الحسنى»).
class DivineName {
  const DivineName({
    required this.id,
    required this.number,
    required this.name,
    required this.transliteration,
    required this.meaningAr,
    required this.meaningEn,
    this.vocalized = '',
    this.description = _noText,
    this.evidence = _noText,
    this.impact = _noText,
    this.dua = _noText,
    this.source,
  });

  final String id;
  final int number;

  /// The name without vowel marks, as typed and searched.
  final String name;

  /// The name with its vowel marks, shown when written.
  final String vocalized;
  final String transliteration;
  final String meaningAr;
  final String meaningEn;

  /// The detailed explanation.
  final NameText description;

  /// A verse or narration the name comes from.
  final NameText evidence;

  /// What believing in the name brings to a believer's life.
  final NameText impact;
  final NameText dua;
  final Uri? source;

  String get display => vocalized.isNotEmpty ? vocalized : name;

  String meaning(String language) =>
      language == 'en' && meaningEn.isNotEmpty ? meaningEn : meaningAr;
}

NameText _pair(Object? value) =>
    (ar: _text(value, 'ar'), en: _text(value, 'en'));

String _text(Object? value, String key) {
  if (value is! Map) return '';
  final text = value[key];
  return text is String ? text.trim() : '';
}

/// The names published in the library feed, in their dashboard order.
List<DivineName> divineNamesFrom(Map<String, Object?>? feed) {
  final library = feed?['library'];
  final rows = library is Map ? library['names'] : null;
  if (rows is! List) return const [];
  final names = <DivineName>[];
  for (final row in rows.whereType<Map<Object?, Object?>>()) {
    final name = _text(row['title'], 'ar');
    final meaning = _text(row['body'], 'ar');
    if (name.isEmpty || meaning.isEmpty) continue;
    final source = Uri.tryParse('${row['source'] ?? ''}');
    names.add(
      DivineName(
        id: '${row['id'] ?? names.length}',
        number: row['number'] is int ? row['number']! as int : names.length + 1,
        name: name,
        transliteration: _text(row['title'], 'en'),
        meaningAr: meaning,
        meaningEn: _text(row['body'], 'en'),
        vocalized: row['vocalized'] is String
            ? (row['vocalized']! as String).trim()
            : '',
        description: _pair(row['description']),
        evidence: _pair(row['evidence']),
        impact: _pair(row['impact']),
        dua: _pair(row['dua']),
        source: source != null && source.scheme == 'https' ? source : null,
      ),
    );
  }
  return names;
}

final divineNamesProvider = Provider<AsyncValue<List<DivineName>>>(
  (ref) => ref.watch(managedLibraryProvider).whenData(divineNamesFrom),
);

String _digits(int value, String language) {
  final text = '$value';
  if (language != 'ar') return text;
  const arabic = '٠١٢٣٤٥٦٧٨٩';
  return text.split('').map((d) => arabic[int.parse(d)]).join();
}

class NamesScreen extends ConsumerStatefulWidget {
  const NamesScreen({super.key});

  @override
  ConsumerState<NamesScreen> createState() => _NamesScreenState();
}

class _NamesScreenState extends ConsumerState<NamesScreen> {
  String _query = '';

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final value = ref.watch(divineNamesProvider);
    final names = value.asData?.value ?? const <DivineName>[];
    final needle = normalizeSearch(_query);
    final shown = needle.isEmpty
        ? names
        : names
              .where(
                (name) =>
                    normalizeSearch(name.name).contains(needle) ||
                    normalizeSearch(name.transliteration).contains(needle) ||
                    normalizeSearch(name.meaning(language)).contains(needle),
              )
              .toList();
    final width = MediaQuery.sizeOf(context).width;
    return Scaffold(
      appBar: AppBar(title: Text(l10n.namesTitle)),
      body: MadarBackdrop(
        child: CustomScrollView(
          slivers: [
            SliverToBoxAdapter(
              child: ResponsiveContent(
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(
                    0,
                    AppSpacing.md,
                    0,
                    AppSpacing.md,
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      if (names.isNotEmpty)
                        Text(
                          language == 'ar'
                              ? '${_digits(names.length, language)} اسمًا'
                              : '${_digits(names.length, language)} names',
                          style: Theme.of(context).textTheme.bodyMedium,
                        ),
                      if (names.isNotEmpty) ...[
                        const SizedBox(height: AppSpacing.lg),
                        TextField(
                          key: const Key('names-search'),
                          onChanged: (text) => setState(() => _query = text),
                          decoration: InputDecoration(
                            prefixIcon: const Icon(Icons.search),
                            hintText: l10n.namesSearch,
                            isDense: true,
                            border: const OutlineInputBorder(
                              borderRadius: BorderRadius.all(
                                Radius.circular(28),
                              ),
                            ),
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
              ),
            ),
            if (value.isLoading && names.isEmpty)
              const SliverFillRemaining(
                hasScrollBody: false,
                child: Center(child: MadarLoader()),
              )
            else if (names.isEmpty)
              SliverFillRemaining(
                hasScrollBody: false,
                child: Padding(
                  padding: const EdgeInsets.all(AppSpacing.xl),
                  child: Text(
                    l10n.namesComingSoon,
                    key: const Key('names-empty'),
                    textAlign: TextAlign.center,
                    style: Theme.of(context).textTheme.bodyLarge,
                  ),
                ),
              )
            else
              SliverPadding(
                padding: const EdgeInsets.fromLTRB(
                  AppSpacing.gutter,
                  0,
                  AppSpacing.gutter,
                  AppSpacing.xxl,
                ),
                sliver: SliverGrid.builder(
                  // Arabic cards have no second line of Latin letters, so
                  // three fit across a phone and more names show at once.
                  gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
                    crossAxisCount: width >= 840
                        ? 4
                        : width >= 560 || (language == 'ar' && width >= 340)
                        ? 3
                        : 2,
                    mainAxisSpacing: language == 'ar' ? 10 : AppSpacing.md,
                    crossAxisSpacing: language == 'ar' ? 10 : AppSpacing.md,
                    mainAxisExtent: textRoom(
                      context,
                      language == 'ar' ? 150 : 182,
                    ),
                  ),
                  itemCount: shown.length,
                  itemBuilder: (context, index) =>
                      _NameCard(name: shown[index], language: language),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class _NameCard extends StatelessWidget {
  const _NameCard({required this.name, required this.language});

  final DivineName name;
  final String language;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return MadarPanel(
      key: ValueKey('name-${name.id}'),
      radius: const BorderRadiusDirectional.only(
        topStart: Radius.circular(21),
        topEnd: Radius.circular(21),
        bottomStart: Radius.circular(21),
        bottomEnd: Radius.circular(6),
      ),
      onTap: () => Navigator.of(context).push<void>(
        MaterialPageRoute(builder: (_) => NameDetailScreen(name: name)),
      ),
      padding: const EdgeInsets.all(10),
      child: Column(
        children: [
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: Text(
              _digits(name.number, language),
              style: theme.textTheme.titleSmall?.copyWith(
                color: scheme.primary,
                fontWeight: FontWeight.w800,
              ),
            ),
          ),
          const Spacer(),
          FittedBox(
            fit: BoxFit.scaleDown,
            child: Text(
              name.display,
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: AppTheme.quranFontFamily,
                fontSize: language == 'ar' ? 30 : 39,
                height: 1.42,
                color: scheme.onSurface,
              ),
            ),
          ),
          if (language != 'ar' && name.transliteration.isNotEmpty) ...[
            const SizedBox(height: AppSpacing.sm),
            Text(
              name.transliteration,
              textDirection: TextDirection.ltr,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: theme.textTheme.labelMedium,
            ),
          ],
          const Spacer(),
          Text(
            name.meaning(language),
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            textAlign: TextAlign.center,
            style: theme.textTheme.bodySmall,
          ),
        ],
      ),
    );
  }
}

/// The verse a name's evidence cites, as in «… (الحشر: 23)», or null when it
/// cites no verse of the Mushaf (a narration names its book instead).
({int surah, int ayah, bool only})? citedVerse(
  String evidence,
  List<MushafSurah> surahs,
) {
  for (final match in RegExp(
    r'\(([^()]+?):\s*([0-9٠-٩]+)[^()]*\)',
  ).allMatches(evidence)) {
    final name = normalizeSearch(match[1]!);
    final surah = surahs
        .where((surah) => normalizeSearch(surah.arabicName) == name)
        .firstOrNull;
    final ayah = int.parse(
      match[2]!.replaceAllMapped(
        RegExp('[٠-٩]'),
        (digit) => '${'٠١٢٣٤٥٦٧٨٩'.indexOf(digit[0]!)}',
      ),
    );
    if (surah == null || ayah < 1 || ayah > surah.verses.length) continue;
    // Only the verse's words and where they are: nothing explains them.
    final after = evidence.substring(match.end).replaceAll('.', '').trim();
    final only =
        after.isEmpty && !evidence.substring(0, match.start).contains(':');
    return (surah: surah.id, ayah: ayah, only: only);
  }
  return null;
}

class NameDetailScreen extends ConsumerStatefulWidget {
  const NameDetailScreen({required this.name, super.key});

  final DivineName name;

  @override
  ConsumerState<NameDetailScreen> createState() => _NameDetailScreenState();
}

class _NameDetailScreenState extends ConsumerState<NameDetailScreen> {
  late DivineName _name = widget.name;
  final _scroll = ScrollController();

  @override
  void dispose() {
    _scroll.dispose();
    super.dispose();
  }

  void _show(DivineName name) {
    setState(() => _name = name);
    if (_scroll.hasClients) _scroll.jumpTo(0);
  }

  Future<void> _copy(String text) async {
    final copied = context.l10n.namesCopied;
    await Clipboard.setData(ClipboardData(text: text));
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(copied)));
  }

  Future<void> _share(String text) async {
    try {
      await const MethodChannel('madar/share')
          .invokeMethod<void>('shareText', text);
    } on Object {
      // No share sheet here: the text is copied instead.
      if (mounted) await _copy(text);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final isEnglish = language == 'en';
    final name = _name;
    final names =
        ref.watch(divineNamesProvider).asData?.value ?? const <DivineName>[];
    final index = names.indexWhere((other) => other.id == name.id);
    final surahs = ref.watch(mushafEditionProvider).asData?.value.surahs;

    /// The Arabic, the English or both, as the reader's language asks.
    List<({String text, TextDirection direction})> lines(
      NameText text, {
      bool keepArabic = false,
    }) => [
      if (text.ar.isNotEmpty && (!isEnglish || text.en.isEmpty || keepArabic))
        (text: text.ar, direction: TextDirection.rtl),
      if (text.en.isNotEmpty && (isEnglish || text.ar.isEmpty))
        (text: text.en, direction: TextDirection.ltr),
    ];
    Widget heading(String title) => Text(
      title,
      style: theme.textTheme.titleSmall?.copyWith(color: scheme.primary),
    );
    Widget line(
      ({String text, TextDirection direction}) line, {
      TextStyle? style,
      TextAlign align = TextAlign.start,
    }) => SelectableText(
      line.text,
      textAlign: align,
      textDirection: line.direction,
      style: style ?? theme.textTheme.bodyLarge?.copyWith(height: 1.8),
    );
    Widget card(List<Widget> children, {Color? color}) => MadarCard(
      color: color,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        spacing: AppSpacing.sm,
        children: children,
      ),
    );

    final hero = madarHeroColors(context);
    final meaning = lines((ar: name.meaningAr, en: name.meaningEn));
    final evidence = name.evidence.ar;
    final verse = surahs == null ? null : citedVerse(evidence, surahs);
    final explanation = lines(name.description);
    final impact = lines(name.impact);
    final dua = lines(name.dua, keepArabic: true);
    final duaText = [for (final item in dua) item.text].join('\n');

    return Scaffold(
      appBar: AppBar(title: Text(l10n.namesTitle)),
      body: ListView(
        controller: _scroll,
        padding: const EdgeInsets.all(AppSpacing.gutter),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: AppSpacing.md,
              children: [
                MadarHero(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    spacing: AppSpacing.xs,
                    children: [
                      if (index >= 0)
                        Text(
                          l10n.namesPosition(
                            _digits(name.number, language),
                            _digits(names.length, language),
                          ),
                          textAlign: TextAlign.center,
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: hero.ink.withValues(alpha: .8),
                          ),
                        ),
                      Text(
                        name.display,
                        key: const Key('name-detail-title'),
                        textAlign: TextAlign.center,
                        textDirection: TextDirection.rtl,
                        style: TextStyle(
                          fontFamily: AppTheme.quranFontFamily,
                          fontSize: 46,
                          height: 1.7,
                          color: hero.ink,
                        ),
                      ),
                      if (language != 'ar' && name.transliteration.isNotEmpty)
                        Text(
                          name.transliteration,
                          textDirection: TextDirection.ltr,
                          textAlign: TextAlign.center,
                          style: TextStyle(color: hero.ink, letterSpacing: 1),
                        ),
                      for (final item in meaning)
                        line(
                          item,
                          align: TextAlign.center,
                          style: theme.textTheme.bodyLarge?.copyWith(
                            color: hero.ink,
                            height: 1.7,
                          ),
                        ),
                    ],
                  ),
                ),
                if (evidence.isNotEmpty || name.evidence.en.isNotEmpty)
                  card([
                    heading(l10n.namesEvidence),
                    if (verse != null && verse.only) ...[
                      line(
                        (
                          text: evidence
                              .substring(0, evidence.lastIndexOf('('))
                              .trim(),
                          direction: TextDirection.rtl,
                        ),
                        style: TextStyle(
                          fontFamily: AppTheme.quranFontFamily,
                          fontSize: 24,
                          height: 2,
                          color: scheme.onSurface,
                        ),
                        align: TextAlign.center,
                      ),
                      Text(
                        localizedDigits(
                          '${surahs![verse.surah - 1].name(language)}: '
                          '${verse.ayah}',
                          language,
                        ),
                        textAlign: TextAlign.center,
                        style: theme.textTheme.bodySmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                    ] else if (evidence.isNotEmpty)
                      line((
                        text: localizedDigits(evidence, 'ar'),
                        direction: TextDirection.rtl,
                      )),
                    if (name.evidence.en.isNotEmpty &&
                        (isEnglish || evidence.isEmpty))
                      line((
                        text: name.evidence.en,
                        direction: TextDirection.ltr,
                      )),
                    if (verse != null)
                      Align(
                        child: FilledButton.tonalIcon(
                          key: const Key('name-open-verse'),
                          onPressed: () => context.push(
                            AppRoutes.verse(verse.surah, verse.ayah),
                          ),
                          icon: const Icon(Icons.menu_book_outlined, size: 18),
                          label: Text(l10n.duaOpenVerse),
                        ),
                      ),
                  ]),
                if (explanation.isNotEmpty || impact.isNotEmpty)
                  card([
                    if (explanation.isNotEmpty) ...[
                      heading(l10n.namesDescription),
                      for (final item in explanation) line(item),
                    ],
                    if (explanation.isNotEmpty && impact.isNotEmpty)
                      const Divider(height: AppSpacing.xl),
                    if (impact.isNotEmpty) ...[
                      heading(l10n.namesImpact),
                      for (final item in impact) line(item),
                    ],
                  ]),
                if (dua.isNotEmpty)
                  card(color: scheme.primaryContainer, [
                    Text(
                      l10n.namesDua,
                      textAlign: TextAlign.center,
                      style: theme.textTheme.titleSmall?.copyWith(
                        color: scheme.onPrimaryContainer,
                      ),
                    ),
                    for (final item in dua)
                      line(
                        item,
                        align: TextAlign.center,
                        style: theme.textTheme.titleMedium?.copyWith(
                          color: scheme.onPrimaryContainer,
                          height: 1.9,
                        ),
                      ),
                    Wrap(
                      alignment: WrapAlignment.center,
                      spacing: AppSpacing.sm,
                      children: [
                        TextButton.icon(
                          key: const Key('name-copy-dua'),
                          onPressed: () => _copy(duaText),
                          style: TextButton.styleFrom(
                            foregroundColor: scheme.onPrimaryContainer,
                          ),
                          icon: const Icon(Icons.copy, size: 18),
                          label: Text(l10n.hadithCopy),
                        ),
                        TextButton.icon(
                          onPressed: () => _share(duaText),
                          style: TextButton.styleFrom(
                            foregroundColor: scheme.onPrimaryContainer,
                          ),
                          icon: const Icon(Icons.share_outlined, size: 18),
                          label: Text(l10n.hadithShare),
                        ),
                      ],
                    ),
                  ]),
                if (name.source case final source?)
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: TextButton.icon(
                      onPressed: () =>
                          launchUrl(source, mode: LaunchMode.inAppBrowserView),
                      icon: const Icon(Icons.menu_book_outlined, size: 18),
                      label: Text(l10n.namesSource),
                    ),
                  ),
                if (index >= 0 && names.length > 1)
                  Row(
                    spacing: AppSpacing.sm,
                    children: [
                      for (final (key, label, other) in [
                        (
                          'name-previous',
                          l10n.adhkarPrevious,
                          index > 0 ? names[index - 1] : null,
                        ),
                        (
                          'name-next',
                          l10n.adhkarNext,
                          index < names.length - 1 ? names[index + 1] : null,
                        ),
                      ])
                        Expanded(
                          child: other == null
                              ? const SizedBox.shrink()
                              : OutlinedButton(
                                  key: Key(key),
                                  onPressed: () => _show(other),
                                  child: Text(
                                    '$label: ${isEnglish && other.transliteration.isNotEmpty ? other.transliteration : other.name}',
                                    textAlign: TextAlign.center,
                                    maxLines: 2,
                                  ),
                                ),
                        ),
                    ],
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
