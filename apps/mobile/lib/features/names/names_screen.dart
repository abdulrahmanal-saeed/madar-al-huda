import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/content/managed_library.dart';
import '../../core/localization/l10n_extension.dart';
import '../../core/localization/search_text.dart';
import '../../core/theme/app_theme.dart';
import '../../core/theme/app_tokens.dart';
import '../../core/widgets/madar_loader.dart';
import '../../core/widgets/madar_media.dart';
import '../../core/widgets/madar_panel.dart';
import '../../core/widgets/responsive_content.dart';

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
                  gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
                    crossAxisCount: width >= 840
                        ? 4
                        : width >= 560
                        ? 3
                        : 2,
                    mainAxisSpacing: AppSpacing.md,
                    crossAxisSpacing: AppSpacing.md,
                    mainAxisExtent: MediaQuery.textScalerOf(context).scale(182),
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
      padding: const EdgeInsets.all(AppSpacing.md),
      child: Stack(
        children: [
          Positioned.fill(
            child: Center(
              child: Opacity(
                opacity: theme.brightness == Brightness.dark ? .22 : .14,
                child: Image.asset(
                  MadarImages.nameMedallion(name.number),
                  width: 118,
                  height: 118,
                  excludeFromSemantics: true,
                  gaplessPlayback: true,
                ),
              ),
            ),
          ),
          Column(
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
                    fontSize: 39,
                    height: 1.42,
                    color: scheme.onSurface,
                  ),
                ),
              ),
              if (name.transliteration.isNotEmpty) ...[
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
        ],
      ),
    );
  }
}

class NameDetailScreen extends StatelessWidget {
  const NameDetailScreen({required this.name, super.key});

  final DivineName name;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    Widget block(
      String title,
      List<({String text, TextDirection direction})> body,
    ) => Card(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          spacing: AppSpacing.sm,
          children: [
            Text(
              title,
              style: theme.textTheme.titleSmall?.copyWith(
                color: scheme.primary,
              ),
            ),
            for (final line in body)
              SelectableText(
                line.text,
                textAlign: TextAlign.start,
                textDirection: line.direction,
                style: theme.textTheme.bodyLarge?.copyWith(height: 1.8),
              ),
          ],
        ),
      ),
    );
    final isEnglish = language == 'en';
    return Scaffold(
      appBar: AppBar(title: Text(l10n.namesTitle)),
      body: ListView(
        padding: const EdgeInsets.all(AppSpacing.gutter),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: AppSpacing.lg,
              children: [
                ClipRRect(
                  borderRadius: AppRadii.xlAll,
                  child: ColoredBox(
                    color: const Color(0xFF1E1747),
                    child: Stack(
                      children: [
                        const Positioned.fill(
                          child: Image(
                            image: AssetImage(MadarImages.namePageBackground),
                            fit: BoxFit.cover,
                            excludeFromSemantics: true,
                          ),
                        ),
                        Container(
                          width: double.infinity,
                          padding: const EdgeInsets.symmetric(
                            vertical: 40,
                            horizontal: AppSpacing.lg,
                          ),
                          child: Column(
                            children: [
                              Text(
                                _digits(name.number, language),
                                style: const TextStyle(
                                  color: Color(0xFFF2C27B),
                                ),
                              ),
                              Text(
                                name.display,
                                key: const Key('name-detail-title'),
                                textAlign: TextAlign.center,
                                textDirection: TextDirection.rtl,
                                style: const TextStyle(
                                  fontFamily: AppTheme.quranFontFamily,
                                  fontSize: 52,
                                  height: 1.5,
                                  color: Colors.white,
                                ),
                              ),
                              if (name.transliteration.isNotEmpty) ...[
                                const SizedBox(height: AppSpacing.md),
                                Text(
                                  name.transliteration,
                                  textDirection: TextDirection.ltr,
                                  style: const TextStyle(
                                    color: Color(0xFFE4DEF8),
                                    letterSpacing: 1,
                                  ),
                                ),
                              ],
                            ],
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
                block(l10n.namesMeaning, [
                  if (isEnglish && name.meaningEn.isNotEmpty)
                    (text: name.meaningEn, direction: TextDirection.ltr),
                  if (name.meaningAr.isNotEmpty)
                    (text: name.meaningAr, direction: TextDirection.rtl)
                  else if (!isEnglish && name.meaningEn.isNotEmpty)
                    (text: name.meaningEn, direction: TextDirection.ltr),
                ]),
                for (final (title, text, keepArabic) in [
                  (l10n.namesDescription, name.description, false),
                  (l10n.namesEvidence, name.evidence, true),
                  (l10n.namesImpact, name.impact, false),
                  (l10n.namesDua, name.dua, true),
                ])
                  if (text.ar.isNotEmpty || text.en.isNotEmpty)
                    block(title, [
                      if (text.ar.isNotEmpty &&
                          (!isEnglish || text.en.isEmpty || keepArabic))
                        (text: text.ar, direction: TextDirection.rtl),
                      if (text.en.isNotEmpty && (isEnglish || text.ar.isEmpty))
                        (text: text.en, direction: TextDirection.ltr),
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
              ],
            ),
          ),
        ],
      ),
    );
  }
}
