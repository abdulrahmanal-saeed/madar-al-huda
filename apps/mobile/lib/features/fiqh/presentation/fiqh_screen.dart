import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/feature_preview.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/app_style.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/reading_design.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../../hadith/presentation/hadith_screen.dart';
import '../../library/presentation/managed_content_screen.dart';
import '../data/fiqh_catalog.dart';
import '../data/fiqh_reading.dart';

class FiqhScreen extends ConsumerWidget {
  const FiqhScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (AppSection.fiqh.status.isGated && !managedReleaseEnabled) {
      return const SectionDetailScaffold(section: AppSection.fiqh);
    }
    final result = ref.watch(fiqhCatalogProvider);
    final catalog = result.asData?.value;
    if (catalog == null && result.isLoading) {
      return Scaffold(
        appBar: AppBar(title: Text(AppSection.fiqh.title(context.l10n))),
        body: const Center(child: MadarLoader()),
      );
    }
    if (catalog == null) {
      return const ManagedContentScreen(section: AppSection.fiqh);
    }
    return FiqhCatalogScreen(
      catalog: catalog,
      onRefresh: () async {
        ref.invalidate(fiqhCatalogProvider);
        await ref.read(fiqhCatalogProvider.future);
      },
    );
  }
}

bool _arabic(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'ar';

const _schoolNames = {
  'hanafi': ('الحنفي', 'Hanafi'),
  'maliki': ('المالكي', 'Maliki'),
  'shafii': ('الشافعي', 'Shafi‘i'),
  'hanbali': ('الحنبلي', 'Hanbali'),
};

/// One steady colour per school, so a reader can follow it from card to
/// card and in the comparison.
Color _schoolColor(String school, ColorScheme scheme) {
  final base = switch (school) {
    'hanafi' => const Color(0xFF1E7A6E),
    'maliki' => const Color(0xFF4C5BD4),
    'shafii' => const Color(0xFFB26B12),
    _ => const Color(0xFFB4475E),
  };
  return scheme.brightness == Brightness.dark
      ? Color.lerp(base, Colors.white, .35)!
      : base;
}

String _schoolName(String school, bool ar) =>
    ar ? _schoolNames[school]!.$1 : _schoolNames[school]!.$2;

class FiqhCatalogScreen extends ConsumerStatefulWidget {
  const FiqhCatalogScreen({
    required this.catalog,
    required this.onRefresh,
    super.key,
  });

  final FiqhCatalog catalog;
  final Future<void> Function() onRefresh;

  @override
  ConsumerState<FiqhCatalogScreen> createState() => _FiqhCatalogScreenState();
}

class _FiqhCatalogScreenState extends ConsumerState<FiqhCatalogScreen> {
  String _query = '';
  String? _category;
  String _view = 'all';

  void _open(FiqhRecord row) {
    _saveReading(
      context,
      ref.read(fiqhReadingProvider.notifier).recordReading(row['id'] as String),
    );
    Navigator.of(context).push<void>(
      MaterialPageRoute(builder: (_) => FiqhIssueScreen(issue: row)),
    );
  }

  @override
  Widget build(BuildContext context) {
    final ar = _arabic(context);
    final theme = Theme.of(context);
    final number = decimalFormat(ar ? 'ar' : 'en').format;
    final catalog = widget.catalog;
    final category = catalog.categories.any((row) => row['id'] == _category)
        ? _category
        : null;
    final reading = ref.watch(fiqhReadingProvider);
    final matches = catalog.search(_query, category: category);
    final ids = _view == 'favorites' ? reading.favorites : reading.history;
    final rows = _view == 'all'
        ? matches
        : [for (final id in ids) ...matches.where((row) => row['id'] == id)];
    final total = catalog.search('').length;
    // Only categories that have published issues are offered as filters.
    final categories = [
      for (final row in catalog.categories)
        if (catalog.search('', category: row['id'] as String).isNotEmpty) row,
    ];
    final titles = {
      for (final row in catalog.categories)
        row['id']: fiqhText(row['title'], ar),
    };
    return Scaffold(
      appBar: AppBar(title: Text(AppSection.fiqh.title(context.l10n))),
      body: RefreshIndicator(
        onRefresh: widget.onRefresh,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            ResponsiveContent(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const SizedBox(height: AppSpacing.md),
                  SectionHero(
                    icon: Icons.balance_outlined,
                    title: ar
                        ? 'أقوال المذاهب الأربعة'
                        : 'The four schools side by side',
                    subtitle: ar
                        ? 'كل مسألة بقول الحنفية والمالكية والشافعية والحنابلة، بأدلتها ومواضع الاتفاق والاختلاف.'
                        : 'Each issue with the Hanafi, Maliki, Shafi‘i and Hanbali positions, their evidence, and where they agree and differ.',
                    stat: ar
                        ? '${number(total)} مسألة'
                        : '${number(total)} issues',
                    footer: fiqhText(catalog.disclaimer, ar).isEmpty
                        ? null
                        : Padding(
                            padding: const EdgeInsets.only(top: AppSpacing.sm),
                            child: Theme(
                              data: theme.copyWith(
                                dividerColor: Colors.transparent,
                              ),
                              child: ExpansionTile(
                                key: const Key('fiqh-disclaimer'),
                                tilePadding: EdgeInsets.zero,
                                iconColor: madarHeroColors(context).ink,
                                collapsedIconColor: madarHeroColors(context)
                                    .ink,
                                leading: Icon(
                                  Icons.info_outline,
                                  color: madarHeroColors(context).ink,
                                ),
                                title: Text(
                                  ar ? 'تنبيه مهم' : 'Please note',
                                  style: theme.textTheme.labelLarge?.copyWith(
                                    color: madarHeroColors(context).ink,
                                  ),
                                ),
                                children: [
                                  Text(
                                    fiqhText(catalog.disclaimer, ar),
                                    style: theme.textTheme.bodySmall?.copyWith(
                                      color: madarHeroColors(context).ink,
                                      height: 1.6,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  SearchBar(
                    key: const Key('fiqh-search'),
                    leading: const Icon(Icons.search),
                    hintText: ar ? 'ابحث عن مسألة' : 'Search issues',
                    elevation: const WidgetStatePropertyAll(0),
                    onChanged: (value) => setState(() => _query = value),
                  ),
                  const SizedBox(height: AppSpacing.sm),
                  SegmentedButton<String>(
                    key: const Key('fiqh-view'),
                    showSelectedIcon: false,
                    segments: [
                      ButtonSegment(
                        value: 'all',
                        icon: const Icon(Icons.list_alt),
                        label: Text(ar ? 'الكل' : 'All'),
                      ),
                      ButtonSegment(
                        value: 'favorites',
                        icon: const Icon(Icons.bookmark_outline),
                        label: Text(ar ? 'المفضلة' : 'Saved'),
                      ),
                      ButtonSegment(
                        value: 'history',
                        icon: const Icon(Icons.history),
                        label: Text(ar ? 'قرأتها' : 'Read'),
                      ),
                    ],
                    selected: {_view},
                    onSelectionChanged: (value) =>
                        setState(() => _view = value.single),
                  ),
                  if (categories.length > 1)
                    ChipStrip<String?>(
                      key: const Key('fiqh-categories'),
                      options: [
                        (null, ar ? 'كل الأبواب' : 'All chapters'),
                        for (final row in categories)
                          (
                            row['id'] as String,
                            '${fiqhText(row['title'], ar)} (${number(catalog.search('', category: row['id'] as String).length)})',
                          ),
                      ],
                      selected: category,
                      onSelected: (value) => setState(() => _category = value),
                    ),
                  if (_view == 'history' && reading.history.isNotEmpty)
                    Align(
                      alignment: AlignmentDirectional.centerEnd,
                      child: TextButton.icon(
                        onPressed: () => _saveReading(
                          context,
                          ref.read(fiqhReadingProvider.notifier).clearHistory(),
                        ),
                        icon: const Icon(Icons.delete_sweep_outlined),
                        label: Text(ar ? 'مسح السجل' : 'Clear history'),
                      ),
                    ),
                  const SizedBox(height: AppSpacing.sm),
                  if (rows.isEmpty)
                    _EmptyState(
                      icon: _view == 'favorites'
                          ? Icons.bookmark_outline
                          : Icons.search_off,
                      text: _view == 'favorites'
                          ? (ar
                                ? 'احفظ المسائل التي تهمك لتجدها هنا.'
                                : 'Save the issues you care about to find them here.')
                          : (ar
                                ? 'لا توجد مسائل منشورة مطابقة.'
                                : 'No matching published issues.'),
                    ),
                  for (final row in rows)
                    _IssueCard(
                      issue: row,
                      category: titles[row['categoryId']] ?? '',
                      saved: reading.favorites.contains(row['id']),
                      onTap: () => _open(row),
                    ),
                  const SizedBox(height: AppSpacing.xl),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _EmptyState extends StatelessWidget {
  const _EmptyState({required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.xxl),
      child: Column(
        children: [
          AppDecoration(
            M3Decoration.empty,
            own: Icon(icon, size: 44, color: scheme.outline),
          ),
          const SizedBox(height: AppSpacing.md),
          Text(
            text,
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.bodyLarge
                ?.copyWith(color: scheme.onSurfaceVariant),
          ),
        ],
      ),
    );
  }
}

/// One issue in the list: its chapter, title, summary and which schools'
/// positions it covers.
class _IssueCard extends StatelessWidget {
  const _IssueCard({
    required this.issue,
    required this.category,
    required this.saved,
    required this.onTap,
  });

  final FiqhRecord issue;
  final String category;
  final bool saved;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final ar = _arabic(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final positions = fiqhRecord(issue['positions']);
    final summary = fiqhText(issue['summary'], ar);
    final schools = [
      for (final school in fiqhSchools)
        if (_hasFiqhContent(positions[school])) school,
    ];
    final tints = {
      for (final school in schools) school: _schoolColor(school, scheme),
    };
    final rulings = _rulingsIn(summary, ar);
    return Padding(
      key: ValueKey('fiqh-issue-${issue['id']}'),
      padding: const EdgeInsets.only(bottom: 10),
      child: MadarCard(
        onTap: onTap,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (category.isNotEmpty || saved)
              Row(
                children: [
                  Expanded(
                    child: Text(
                      category,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        fontSize: 12,
                        fontWeight: FontWeight.w600,
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
                  ),
                  if (saved)
                    Icon(Icons.bookmark, size: 18, color: scheme.primary),
                ],
              ),
            const SizedBox(height: 4),
            Text(
              fiqhText(issue['title'], ar),
              style: theme.textTheme.titleMedium?.copyWith(
                fontSize: 15,
                fontWeight: FontWeight.w600,
                height: 1.4,
              ),
            ),
            if (rulings != null) ...[
              const SizedBox(height: 8),
              _RulingGrid(rulings),
            ] else if (summary.isNotEmpty) ...[
              const SizedBox(height: 2),
              Text(
                summary,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: theme.textTheme.bodySmall?.copyWith(
                  fontSize: 12.5,
                  color: scheme.onSurfaceVariant,
                  height: 1.5,
                ),
              ),
            ],
            // Which schools an issue covers is worth saying only when it
            // is not all four.
            if (rulings == null &&
                schools.isNotEmpty &&
                schools.length < fiqhSchools.length) ...[
              const SizedBox(height: 10),
              Wrap(
                spacing: 6,
                runSpacing: 6,
                children: [
                  for (final school in schools)
                    MadarPill(
                      _schoolName(school, ar),
                      background: tints[school]!.withValues(alpha: .12),
                      foreground: tints[school],
                    ),
                ],
              ),
            ],
          ],
        ),
      ),
    );
  }
}

/// The rulings of a summary written as «school: ruling; …», by school, or
/// null when it is written any other way and so is shown as it is.
///
/// A ruling may hold semicolons of its own, so only one that is followed by a
/// school's name starts the next school.
List<(String school, String ruling)>? _rulingsIn(String summary, bool ar) {
  // What a school is called in a summary: its name, or its id.
  final names = {
    for (final id in fiqhSchools) ...{
      _schoolName(id, ar).toLowerCase(): id,
      id: id,
    },
  };
  final next = RegExp(
    '[؛;](?=\\s*(?:${names.keys.map(RegExp.escape).join('|')})\\s*:)',
    caseSensitive: false,
  );
  final found = <(String, String)>[];
  for (final part in summary.split(next)) {
    final colon = part.indexOf(':');
    if (colon < 0) return null;
    final name = part.substring(0, colon).trim().toLowerCase();
    final ruling = part.substring(colon + 1).trim();
    final school = names[name];
    if (school == null || ruling.isEmpty) return null;
    found.add((school, ruling));
  }
  return found.length < 2 ? null : found;
}

/// The schools' rulings two to a row, each under its school's name.
class _RulingGrid extends StatelessWidget {
  const _RulingGrid(this.rulings);

  final List<(String school, String ruling)> rulings;

  @override
  Widget build(BuildContext context) {
    final ar = _arabic(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    Widget cell((String, String) item) {
      final color = _schoolColor(item.$1, scheme);
      return Container(
        width: double.infinity,
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
        decoration: BoxDecoration(
          color: color.withValues(alpha: .10),
          borderRadius: context.corners(10),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              _schoolName(item.$1, ar),
              style: theme.textTheme.labelMedium?.copyWith(
                color: color,
                fontWeight: FontWeight.w700,
              ),
            ),
            Text(item.$2, style: theme.textTheme.bodySmall),
          ],
        ),
      );
    }

    return Column(
      spacing: 6,
      children: [
        for (var i = 0; i < rulings.length; i += 2)
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: 6,
              children: [
                Expanded(child: cell(rulings[i])),
                Expanded(
                  child: i + 1 < rulings.length
                      ? cell(rulings[i + 1])
                      : const SizedBox.shrink(),
                ),
              ],
            ),
          ),
      ],
    );
  }
}

Future<void> _saveReading(BuildContext context, Future<void> write) async {
  try {
    await write;
  } on Object {
    if (context.mounted) {
      final ar = _arabic(context);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(ar ? 'تعذّر الحفظ المحلي' : 'Local save failed'),
        ),
      );
    }
  }
}

Future<void> _shareIssue(BuildContext context, String text) async {
  final ar = _arabic(context);
  try {
    await const MethodChannel('madar/share')
        .invokeMethod<void>('shareText', text);
    return;
  } on MissingPluginException {
    // The native Android share channel is not available on every platform.
  } on PlatformException {
    // A failed native share can still offer a copy of the public link.
  }
  try {
    await Clipboard.setData(ClipboardData(text: text));
    if (context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(ar ? 'تم نسخ الرابط' : 'Link copied')),
      );
    }
  } on PlatformException {
    if (context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(ar ? 'تعذّرت المشاركة' : 'Sharing failed')),
      );
    }
  }
}

class FiqhIssueScreen extends ConsumerWidget {
  const FiqhIssueScreen({required this.issue, super.key});

  final FiqhRecord issue;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ar = _arabic(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final reading = ref.watch(fiqhReadingProvider);
    final scale = reading.fontScale;
    final id = issue['id'] as String;
    final favorite = reading.favorites.contains(id);
    final title = fiqhText(issue['title'], ar);
    final shareText = fiqhShareText(issue, ar);
    final positions = fiqhRecord(issue['positions']);
    final availableSchools = [
      for (final school in fiqhSchools)
        if (_hasFiqhContent(positions[school])) school,
    ];
    final sources = fiqhRecord(issue['sources']);
    final evidence = fiqhRecords(issue['evidence']);
    final issueNumber = '${issue['number'] ?? ''}';
    return Scaffold(
      appBar: AppBar(
        title: Text(ar ? 'المسألة' : 'Issue'),
        actions: [
          IconButton(
            tooltip: ar ? 'المفضلة' : 'Favorite',
            icon: Icon(favorite ? Icons.bookmark : Icons.bookmark_border),
            onPressed: () => _saveReading(
              context,
              ref.read(fiqhReadingProvider.notifier).toggleFavorite(id),
            ),
          ),
          TextSizeMenu(
            onSmaller: () => _saveReading(
              context,
              ref
                  .read(fiqhReadingProvider.notifier)
                  .setFontScale(reading.fontScale - 0.1),
            ),
            onLarger: () => _saveReading(
              context,
              ref
                  .read(fiqhReadingProvider.notifier)
                  .setFontScale(reading.fontScale + 0.1),
            ),
          ),
          PopupMenuButton<String>(
            tooltip: ar ? 'مشاركة' : 'Share',
            icon: const Icon(Icons.share_outlined),
            onSelected: (action) async {
              if (action == 'share' && shareText != null) {
                await _shareIssue(context, shareText);
                return;
              }
              await Clipboard.setData(
                ClipboardData(
                  text:
                      shareText ??
                      '$title${context.labelSeparator}$issueNumber',
                ),
              );
              if (context.mounted) {
                ScaffoldMessenger.of(context).showSnackBar(
                  SnackBar(content: Text(ar ? 'تم النسخ' : 'Copied')),
                );
              }
            },
            itemBuilder: (_) => [
              if (shareText != null)
                PopupMenuItem(
                  value: 'share',
                  child: ListTile(
                    contentPadding: EdgeInsets.zero,
                    leading: const Icon(Icons.share),
                    title: Text(
                      ar ? 'مشاركة رابط المسألة' : 'Share issue link',
                    ),
                  ),
                ),
              PopupMenuItem(
                value: 'copy',
                child: ListTile(
                  contentPadding: EdgeInsets.zero,
                  leading: const Icon(Icons.copy),
                  title: Text(
                    ar ? 'نسخ عنوان المسألة' : 'Copy issue reference',
                  ),
                ),
              ),
            ],
          ),
        ],
      ),
      body: ListView(
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                if (issueNumber.isNotEmpty)
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: MetaPill(label: issueNumber, icon: Icons.tag),
                  ),
                const SizedBox(height: AppSpacing.sm),
                Text(
                  title,
                  style: theme.textTheme.headlineSmall?.copyWith(
                    fontSize: 22,
                    fontWeight: FontWeight.w700,
                    height: 1.35,
                  ),
                ),
                const SizedBox(height: AppSpacing.lg),
                ReadingSection(
                  icon: Icons.summarize_outlined,
                  heading: ar ? 'الخلاصة' : 'In brief',
                  text: fiqhText(issue['summary'], ar),
                  scale: scale,
                  tinted: true,
                ),
                ReadingSection(
                  icon: Icons.menu_book_outlined,
                  heading: ar ? 'المقدمة' : 'Introduction',
                  text: fiqhText(issue['introduction'], ar),
                  scale: scale,
                ),
                ReadingSection(
                  icon: Icons.crop_free,
                  heading: ar ? 'نطاق المسألة' : 'Scope',
                  text: fiqhText(issue['scope'], ar),
                  scale: scale,
                ),
                if (availableSchools.isNotEmpty) ...[
                  MadarSectionTitle(
                    ar ? 'أقوال المذاهب' : 'The schools',
                    trailing: availableSchools.length > 1
                        ? FilledButton.tonalIcon(
                            key: const Key('fiqh-compare'),
                            onPressed: () => Navigator.of(context).push<void>(
                              MaterialPageRoute(
                                builder: (_) => _ComparisonScreen(issue: issue),
                              ),
                            ),
                            icon: const Icon(Icons.compare_arrows),
                            label: Text(ar ? 'قارن' : 'Compare'),
                          )
                        : null,
                  ),
                  for (final school in availableSchools)
                    _SchoolCard(
                      school: school,
                      position: fiqhRecord(positions[school]),
                      sources: sources,
                      scale: scale,
                    ),
                  const SizedBox(height: AppSpacing.md),
                ],
                if (evidence.isNotEmpty) ...[
                  MadarSectionTitle(ar ? 'الأدلة' : 'Evidence'),
                  for (final row in evidence)
                    _EvidenceCard(
                      evidence: row,
                      sources: sources,
                      scale: scale,
                    ),
                  const SizedBox(height: AppSpacing.md),
                ],
                for (final (key, icon, heading) in [
                  (
                    'agreements',
                    Icons.handshake_outlined,
                    ar ? 'مواضع الاتفاق' : 'Where they agree',
                  ),
                  (
                    'disagreements',
                    Icons.call_split,
                    ar ? 'مواضع الاختلاف' : 'Where they differ',
                  ),
                  (
                    'reasonsForDifferences',
                    Icons.lightbulb_outline,
                    ar ? 'أسباب الاختلاف' : 'Why they differ',
                  ),
                ])
                  ReadingSection(
                    icon: icon,
                    heading: heading,
                    text: _analysisText(issue[key], ar),
                    scale: scale,
                  ),
                ReadingSection(
                  icon: Icons.verified_outlined,
                  heading: ar ? 'الخلاصة العلمية' : 'Scholarly summary',
                  text: fiqhText(issue['scholarlySummary'], ar),
                  scale: scale,
                  tinted: true,
                ),
                Text(
                  ar
                      ? 'محتوى تعليمي، لا يغني عن سؤال أهل العلم في المسائل الشخصية.'
                      : 'Educational content; not a substitute for asking scholars about personal cases.',
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
                const SizedBox(height: AppSpacing.xl),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

bool _hasFiqhContent(Object? value) {
  if (value is String) return value.trim().isNotEmpty;
  if (value is Map) return value.values.any(_hasFiqhContent);
  if (value is List) return value.any(_hasFiqhContent);
  return false;
}

String _analysisText(Object? value, bool ar) {
  final block = fiqhRecord(value);
  if (block['applicable'] == false) {
    return fiqhText(block['justification'], ar);
  }
  return fiqhRecords(block['entries'])
      .map((entry) => fiqhText(entry, ar))
      .where((text) => text.isNotEmpty)
      .join('\n\n');
}

/// One school's position, in that school's colour: the ruling first, the
/// explanation and reasoning one tap away.
class _SchoolCard extends StatelessWidget {
  const _SchoolCard({
    required this.school,
    required this.position,
    required this.sources,
    required this.scale,
  });

  final String school;
  final FiqhRecord position;
  final FiqhRecord sources;
  final double scale;

  @override
  Widget build(BuildContext context) {
    final ar = _arabic(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final color = _schoolColor(school, scheme);
    final ruling = fiqhText(position['ruling'], ar);
    final explanation = fiqhText(position['explanation'], ar);
    final reasoning = fiqhText(position['reasoning'], ar);
    final references = [
      for (final ref in fiqhRecords(position['sourceReferences']))
        '${fiqhText(fiqhRecord(sources[ref['sourceId']])['title'], ar)}'
            ' — ${fiqhText(ref['locator'], ar)}',
    ];
    final body = readingBodyStyle(context, scale: scale);
    // Every school gets the same card, as on the board; its colour only
    // marks the name, so the rulings read side by side.
    return Padding(
      key: ValueKey('fiqh-school-$school'),
      padding: const EdgeInsets.only(bottom: 10),
      child: MadarCard(
        padding: const EdgeInsets.fromLTRB(16, 14, 16, 6),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: MadarPill(
                ar
                    ? 'المذهب ${_schoolName(school, ar)}'
                    : _schoolName(school, ar),
                background: color.withValues(alpha: .12),
                foreground: color,
              ),
            ),
            if (ruling.isNotEmpty) ...[
              const SizedBox(height: AppSpacing.sm),
              SelectableText(
                ruling,
                style: body.copyWith(fontWeight: FontWeight.w700),
              ),
            ],
            if (explanation.isNotEmpty ||
                reasoning.isNotEmpty ||
                references.isNotEmpty)
              Theme(
                data: theme.copyWith(dividerColor: Colors.transparent),
                child: ExpansionTile(
                  tilePadding: EdgeInsets.zero,
                  childrenPadding: const EdgeInsets.only(bottom: AppSpacing.sm),
                  expandedCrossAxisAlignment: CrossAxisAlignment.stretch,
                  iconColor: color,
                  title: Text(
                    ar ? 'الشرح والتعليل' : 'Explanation and reasoning',
                    style: theme.textTheme.labelLarge?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                  children: [
                    if (explanation.isNotEmpty)
                      SelectableText(explanation, style: body),
                    if (reasoning.isNotEmpty) ...[
                      const SizedBox(height: AppSpacing.sm),
                      Text(
                        ar ? 'التعليل' : 'Reasoning',
                        style: theme.textTheme.labelLarge,
                      ),
                      SelectableText(reasoning, style: body),
                    ],
                    for (final reference in references)
                      Padding(
                        padding: const EdgeInsets.only(top: AppSpacing.xs),
                        child: Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Icon(
                              Icons.bookmark_border,
                              size: 16,
                              color: scheme.onSurfaceVariant,
                            ),
                            const SizedBox(width: AppSpacing.xs),
                            Expanded(
                              child: SelectableText(
                                localizedDigits(reference, ar ? 'ar' : 'en'),
                                style: theme.textTheme.bodySmall,
                              ),
                            ),
                          ],
                        ),
                      ),
                  ],
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class _EvidenceCard extends StatelessWidget {
  const _EvidenceCard({
    required this.evidence,
    required this.sources,
    required this.scale,
  });

  final FiqhRecord evidence;
  final FiqhRecord sources;
  final double scale;

  @override
  Widget build(BuildContext context) {
    final ar = _arabic(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final type = '${evidence['type'] ?? ''}';
    final (category, label) = switch (type) {
      'quran' => (MadarCategory.quran, ar ? 'من القرآن' : 'Quran'),
      'hadith' => (MadarCategory.library, ar ? 'من السنة' : 'Hadith'),
      _ => (MadarCategory.now, ar ? 'دليل' : 'Evidence'),
    };
    final tint = category.colors(theme.brightness);
    final grading = fiqhText(evidence['grading'], ar);
    final explanation = fiqhText(evidence['explanation'], ar);
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: MadarCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: MadarPill(
                label,
                background: tint.background,
                foreground: tint.foreground,
              ),
            ),
            const SizedBox(height: AppSpacing.sm),
            SelectableText(
              fiqhText(evidence['text'], ar),
              style: readingBodyStyle(
                context,
                scale: scale,
              ).copyWith(fontWeight: FontWeight.w500),
            ),
            const SizedBox(height: AppSpacing.xs),
            DefaultTextStyle.merge(
              style: theme.textTheme.bodySmall!.copyWith(
                color: scheme.onSurfaceVariant,
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  SelectableText(
                    localizedDigits(
                      fiqhText(evidence['reference'], ar),
                      ar ? 'ar' : 'en',
                    ),
                  ),
                  ..._evidenceLocators(evidence, sources, ar),
                  if (grading.isNotEmpty)
                    Text(
                      '$grading — ${fiqhText(evidence['gradingAttribution'], ar)}',
                    ),
                ],
              ),
            ),
            if (explanation.isNotEmpty) ...[
              const SizedBox(height: AppSpacing.sm),
              SelectableText(
                explanation,
                style: readingBodyStyle(context, scale: scale * .92),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

/// The schools on one aspect at a time (position, explanation, reasoning),
/// as cards on phones and as a table on wide screens.
class _ComparisonScreen extends ConsumerStatefulWidget {
  const _ComparisonScreen({required this.issue});

  final FiqhRecord issue;

  @override
  ConsumerState<_ComparisonScreen> createState() => _ComparisonScreenState();
}

class _ComparisonScreenState extends ConsumerState<_ComparisonScreen> {
  String _aspect = 'ruling';

  @override
  Widget build(BuildContext context) {
    final ar = _arabic(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final issue = widget.issue;
    final positions = fiqhRecord(issue['positions']);
    final scale = ref.watch(fiqhReadingProvider).fontScale;
    final aspects = [
      ('ruling', ar ? 'القول' : 'Position'),
      ('explanation', ar ? 'الشرح' : 'Explanation'),
      ('reasoning', ar ? 'التعليل' : 'Reasoning'),
    ];
    final wide = MediaQuery.sizeOf(context).width >= AppBreakpoints.expanded;
    final body = readingBodyStyle(context, scale: scale);
    final colors = {
      for (final school in fiqhSchools) school: _schoolColor(school, scheme),
    };
    return Scaffold(
      appBar: AppBar(title: Text(ar ? 'مقارنة المذاهب' : 'Compare schools')),
      body: ListView(
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                Text(
                  fiqhText(issue['title'], ar),
                  style: theme.textTheme.titleLarge?.copyWith(
                    fontSize: 20,
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: AppSpacing.md),
                if (wide)
                  Table(
                    key: const Key('fiqh-comparison-table'),
                    border: TableBorder.all(
                      color: scheme.outlineVariant,
                      borderRadius: context.corners(AppRadii.md),
                    ),
                    columnWidths: const {0: IntrinsicColumnWidth()},
                    children: [
                      TableRow(
                        decoration: BoxDecoration(
                          color: scheme.surfaceContainerHigh,
                        ),
                        children: [
                          const SizedBox.shrink(),
                          for (final school in fiqhSchools)
                            Padding(
                              padding: const EdgeInsets.all(AppSpacing.sm),
                              child: Text(
                                _schoolName(school, ar),
                                style: theme.textTheme.titleSmall?.copyWith(
                                  color: _schoolColor(school, scheme),
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                            ),
                        ],
                      ),
                      for (final (key, label) in aspects)
                        TableRow(
                          children: [
                            Padding(
                              padding: const EdgeInsets.all(AppSpacing.sm),
                              child: Text(
                                label,
                                style: theme.textTheme.labelLarge,
                              ),
                            ),
                            for (final school in fiqhSchools)
                              Padding(
                                padding: const EdgeInsets.all(AppSpacing.sm),
                                child: SelectableText(
                                  fiqhText(
                                    fiqhRecord(positions[school])[key],
                                    ar,
                                  ),
                                  style: body.copyWith(
                                    fontSize: (body.fontSize ?? 18) * .85,
                                  ),
                                ),
                              ),
                          ],
                        ),
                    ],
                  )
                else ...[
                  SegmentedButton<String>(
                    key: const Key('fiqh-comparison-aspect'),
                    showSelectedIcon: false,
                    segments: [
                      for (final (key, label) in aspects)
                        ButtonSegment(value: key, label: Text(label)),
                    ],
                    selected: {_aspect},
                    onSelectionChanged: (value) =>
                        setState(() => _aspect = value.single),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  for (final school in fiqhSchools)
                    if (fiqhText(fiqhRecord(positions[school])[_aspect], ar)
                        case final text when text.isNotEmpty)
                      Padding(
                        key: ValueKey('fiqh-compare-$school'),
                        padding: const EdgeInsets.only(bottom: 10),
                        child: MadarCard(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.stretch,
                            children: [
                              Align(
                                alignment: AlignmentDirectional.centerStart,
                                child: MadarPill(
                                  _schoolName(school, ar),
                                  background: colors[school]!.withValues(
                                    alpha: .12,
                                  ),
                                  foreground: colors[school],
                                ),
                              ),
                              const SizedBox(height: AppSpacing.sm),
                              SelectableText(text, style: body),
                            ],
                          ),
                        ),
                      ),
                ],
                const SizedBox(height: AppSpacing.xl),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

List<Widget> _evidenceLocators(
  FiqhRecord evidence,
  FiqhRecord sources,
  bool ar,
) {
  final quran = fiqhRecord(evidence['quranLocator']);
  final hadith = fiqhRecord(evidence['hadithLocator']);
  return [
    if (quran.isNotEmpty)
      SelectableText(
        '${ar ? 'السورة والآيات' : 'Surah and verses'}: '
        '${localizedDigits('${quran['surah']}:${quran['firstAyah']}–${quran['lastAyah']}', ar ? 'ar' : 'en')}',
      ),
    if (hadith['hadithStableId'] case final String stableId
        when stableId.isNotEmpty)
      Consumer(
        builder: (context, ref, _) => Align(
          alignment: AlignmentDirectional.centerStart,
          child: TextButton.icon(
            key: Key('fiqh-open-hadith-$stableId'),
            onPressed: () => openHadithById(context, ref, stableId),
            icon: const Icon(Icons.menu_book_outlined),
            label: Text(context.l10n.hadithOpenFull),
          ),
        ),
      ),
    if (hadith.isNotEmpty) ...[
      Text(
        fiqhText(
          fiqhRecord(sources[hadith['collectionSourceId']])['title'],
          ar,
        ),
      ),
      for (final key in ['number', 'book', 'chapter', 'editionLocator'])
        if (fiqhText(hadith[key], ar).isNotEmpty)
          SelectableText(fiqhText(hadith[key], ar)),
    ],
  ];
}
