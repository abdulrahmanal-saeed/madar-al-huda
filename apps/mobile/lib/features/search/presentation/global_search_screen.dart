import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/config/m3_config.dart';
import '../../../core/config/m3_config_controller.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/localization/app_locales.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../adhkar/data/adhkar_catalog.dart';
import '../../hadith/data/hadeeth_enc.dart';
import '../../hadith/data/hadith_repository.dart';
import '../../hadith/presentation/hadith_screen.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../worship/application/cairo_radio_control.dart';
import '../domain/global_search.dart';

typedef _Place = ({
  String id,
  String route,
  bool push,
  IconData icon,
  String Function(AppLocalizations) label,
});

final List<_Place> _allPlaces = [
  (
    id: 'prayer',
    route: AppRoutes.prayerTimes,
    push: false,
    icon: Icons.schedule,
    label: (l) => l.sectionPrayerTimesTitle,
  ),
  (
    id: 'qibla',
    route: AppRoutes.qibla,
    push: false,
    icon: Icons.explore_outlined,
    label: (l) => l.sectionQiblaTitle,
  ),
  (
    id: 'wird',
    route: AppRoutes.dailyReading,
    push: true,
    icon: Icons.menu_book_outlined,
    label: (l) => l.dailyReadingTitle,
  ),
  (
    id: 'tasbih',
    route: AppRoutes.tasbih,
    push: true,
    icon: Icons.touch_app_outlined,
    label: (l) => l.tasbihTitle,
  ),
  (
    id: 'radio',
    route: AppRoutes.cairoRadio,
    push: true,
    icon: Icons.radio_outlined,
    label: (l) => l.radioTitle,
  ),
  (
    id: 'morning',
    route: AppRoutes.morningAdhkar,
    push: false,
    icon: Icons.wb_twilight,
    label: (l) => l.homeMorning,
  ),
  (
    id: 'hadith',
    route: AppRoutes.hadith,
    push: false,
    icon: Icons.format_quote_outlined,
    label: (l) => l.sectionHadithTitle,
  ),
  (
    id: 'stories',
    route: AppRoutes.stories,
    push: false,
    icon: Icons.auto_stories_outlined,
    label: (l) => l.sectionStoriesTitle,
  ),
  (
    id: 'duas',
    route: AppRoutes.quranDuas,
    push: false,
    icon: Icons.volunteer_activism_outlined,
    label: (l) => l.duaTitle,
  ),
  (
    id: 'memorize',
    route: AppRoutes.memorize,
    push: true,
    icon: Icons.psychology_outlined,
    label: (l) => l.memorizeTitle,
  ),
  (
    id: 'stats',
    route: AppRoutes.stats,
    push: true,
    icon: Icons.insights_outlined,
    label: (l) => l.statsTitle,
  ),
  (
    id: 'zakat',
    route: AppRoutes.zakat,
    push: true,
    icon: Icons.calculate_outlined,
    label: (l) => l.zakatTitle,
  ),
  (
    id: 'ramadan',
    route: AppRoutes.ramadan,
    push: true,
    icon: Icons.nightlight_outlined,
    label: (l) => l.ramadanTitle,
  ),
  (
    id: 'reminders',
    route: AppRoutes.reminders,
    push: true,
    icon: Icons.notifications_none,
    label: (l) => l.remindersTitle,
  ),
  (
    id: 'downloads',
    route: AppRoutes.downloads,
    push: true,
    icon: Icons.download_for_offline_outlined,
    label: (l) => l.downloadsTitle,
  ),
  (
    id: 'settings',
    route: AppRoutes.settings,
    push: true,
    icon: Icons.settings_outlined,
    label: (l) => l.settingsTitle,
  ),
];

/// The website leaves out the pages that need the phone app.
List<_Place> get _places => [
  for (final place in _allPlaces)
    if (phoneOnlyFeatures || !{'reminders', 'downloads'}.contains(place.id))
      place,
];

/// One search for the whole app: sections, surahs, verses, adhkar and
/// hadith topics.
class GlobalSearchScreen extends ConsumerStatefulWidget {
  const GlobalSearchScreen({super.key});

  @override
  ConsumerState<GlobalSearchScreen> createState() => _GlobalSearchScreenState();
}

class _GlobalSearchScreenState extends ConsumerState<GlobalSearchScreen> {
  final _input = TextEditingController();
  Timer? _delay;
  String _query = '';
  bool _allVerses = false;
  _Filter _filter = _Filter.all;
  GlobalSearchIndex? _index;
  Object? _indexKey;

  @override
  void dispose() {
    _delay?.cancel();
    _input.dispose();
    super.dispose();
  }

  void _changed(String value) {
    _delay?.cancel();
    _delay = Timer(const Duration(milliseconds: 250), () {
      if (mounted) {
        setState(() {
          _query = value;
          _allVerses = false;
          _filter = _Filter.all;
        });
      }
    });
  }

  GlobalSearchIndex? _indexFor(
    MushafEdition? edition,
    AdhkarCatalog? adhkar,
    HadithCatalog? hadith,
    AppSettings settings,
    M3RuntimeConfig runtime,
    M3ClientContext client,
    String installId,
    DateTime now,
  ) {
    if (edition == null) return null;
    final key = (
      edition,
      adhkar,
      hadith,
      settings.hidden.join(),
      runtime.generation,
      runtime.search.excludedIds.join(','),
    );
    if (key != _indexKey) {
      final names = [
        lookupAppLocalizations(const Locale('ar')),
        lookupAppLocalizations(const Locale('en')),
      ];
      bool routeAllowed(String route) => runtime.isRouteAllowed(
        route,
        context: client,
        now: now,
        installId: installId,
      );
      bool placeAllowed(_Place place) {
        final feature = _featureOf(place.id);
        return (feature == null || settings.shows(feature)) &&
            routeAllowed(place.route);
      }

      _index = GlobalSearchIndex(
        edition: edition,
        adhkar: adhkar,
        hadith: hadith,
        excludedIds: runtime.search.excludedIds,
        shortcuts: [
          for (final place in _places)
            if (placeAllowed(place))
              (id: place.id, names: [for (final l in names) place.label(l)]),
        ],
      );
      _indexKey = key;
    }
    return _index;
  }

  void _open(String route, {bool push = false}) =>
      push ? context.push(route) : context.go(route);

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final numbers = decimalFormat(language);
    final settings = ref.watch(appSettingsProvider);
    final runtime = ref.watch(m3RuntimeConfigProvider);
    final client = ref.watch(m3ClientContextProvider);
    final installId = ref.watch(
      m3ConfigControllerProvider.select((state) => state.installId),
    );
    final edition = ref.watch(mushafEditionProvider).asData?.value;
    final adhkar = ref.watch(adhkarCatalogProvider).asData?.value;
    final hadith = ref.watch(hadithTopicsProvider)
        ? ref.watch(hadithCatalogProvider(language)).asData?.value
        : null;
    final index = _indexFor(
      edition,
      adhkar,
      settings.shows(AppFeature.hadith) ? hadith : null,
      settings,
      runtime,
      client,
      installId,
      DateTime.now(),
    );
    final results = index?.search(_query, verseLimit: _allVerses ? 300 : 20);

    final children = <Widget>[];
    bool shows(_Filter group) => _filter == _Filter.all || _filter == group;

    /// One group of results: a heading, its rows in a card, and [after].
    void section(String title, List<Widget> rows, {int? count, Widget? after}) {
      if (rows.isEmpty) return;
      children
        ..add(
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
            child: MadarSectionTitle(
              title,
              trailing: count == null
                  ? null
                  : Text(
                      numbers.format(count),
                      style: theme.textTheme.labelLarge?.copyWith(
                        color: scheme.primary,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
            ),
          ),
        )
        ..add(
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: AppSpacing.md),
            child: MadarCard(
              padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
              child: Column(children: rows),
            ),
          ),
        );
      if (after != null) children.add(after);
    }

    Widget badge(IconData icon, {MadarTone tone = MadarTone.calm}) =>
        MadarBadge(icon: icon, size: 40, tone: tone);

    final available = <_Filter>{};
    if (results != null && !results.isEmpty) {
      if (results.shortcuts.isNotEmpty) available.add(_Filter.sections);
      if (results.surahs.isNotEmpty || results.versesTotal > 0) {
        available.add(_Filter.quran);
      }
      if (results.adhkar.isNotEmpty) available.add(_Filter.adhkar);
      if (results.hadithTopics.isNotEmpty) available.add(_Filter.hadith);
      if (available.length > 1) {
        children.add(
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            padding: const EdgeInsets.fromLTRB(
              AppSpacing.lg,
              AppSpacing.sm,
              AppSpacing.lg,
              0,
            ),
            child: Row(
              spacing: AppSpacing.sm,
              children: [
                for (final filter in [
                  _Filter.all,
                  ..._Filter.values.where(available.contains),
                ])
                  ChoiceChip(
                    key: ValueKey('search-filter-${filter.name}'),
                    label: Text(switch (filter) {
                      _Filter.all => l10n.searchFilterAll,
                      _Filter.sections => l10n.searchSections,
                      _Filter.quran => l10n.searchFilterQuran,
                      _Filter.adhkar => l10n.sectionAdhkarTitle,
                      _Filter.hadith => l10n.sectionHadithTitle,
                    }),
                    selected: _filter == filter,
                    onSelected: (_) => setState(() => _filter = filter),
                  ),
              ],
            ),
          ),
        );
      }
      if (results.shortcuts.isNotEmpty && shows(_Filter.sections)) {
        children
          ..add(
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
              child: MadarSectionTitle(l10n.searchSections),
            ),
          )
          ..add(
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
              child: Wrap(
                spacing: AppSpacing.sm,
                runSpacing: AppSpacing.sm,
                children: [
                  for (final hit in results.shortcuts)
                    for (final place in _places.where((p) => p.id == hit.id))
                      ActionChip(
                        avatar: Icon(place.icon, size: 18),
                        label: Text(place.label(l10n)),
                        // The radio plays in place; the rest open a page.
                        onPressed: () => place.id == 'radio'
                            ? toggleCairoRadio(context, ref)
                            : _open(place.route, push: place.push),
                      ),
                ],
              ),
            ),
          );
      }
      if (shows(_Filter.quran)) {
        section(l10n.searchSurahs, [
          for (final surah in results.surahs)
            ListTile(
              key: ValueKey('search-surah-${surah.id}'),
              leading: CircleAvatar(
                backgroundColor: scheme.primaryContainer,
                foregroundColor: scheme.secondary,
                child: Text(numbers.format(surah.id)),
              ),
              title: Text(surah.name(language)),
              subtitle: Text(
                l10n.searchVerseCount(numbers.format(surah.verses.length)),
              ),
              onTap: () => _open(AppRoutes.verse(surah.id, 1)),
            ),
        ]);
        if (edition != null) {
          section(
            l10n.searchVerses,
            [
              for (final verse in results.verses)
                ListTile(
                  key: ValueKey(
                    'search-verse-${verse.ref.surah}-${verse.ref.ayah}',
                  ),
                  leading: badge(Icons.menu_book_outlined),
                  title: Text(
                    verse.text,
                    maxLines: 3,
                    overflow: TextOverflow.ellipsis,
                    textDirection: TextDirection.rtl,
                    style: const TextStyle(
                      fontFamily: AppTheme.quranFontFamily,
                      fontSize: 19,
                      height: 1.8,
                    ),
                  ),
                  subtitle: Text(
                    '${edition.surahs[verse.ref.surah - 1].name(language)} '
                    '${numbers.format(verse.ref.ayah)}',
                  ),
                  onTap: () =>
                      _open(AppRoutes.verse(verse.ref.surah, verse.ref.ayah)),
                ),
            ],
            count: results.versesTotal,
            after: results.versesTotal > results.verses.length && !_allVerses
                ? Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: Padding(
                      padding: const EdgeInsets.symmetric(
                        horizontal: AppSpacing.md,
                      ),
                      child: TextButton(
                        onPressed: () => setState(() => _allVerses = true),
                        child: Text(
                          l10n.searchShowAll(
                            numbers.format(results.versesTotal),
                          ),
                        ),
                      ),
                    ),
                  )
                : null,
          );
        }
      }
      if (shows(_Filter.adhkar)) {
        section(l10n.sectionAdhkarTitle, [
          for (final hit in results.adhkar)
            ListTile(
              leading: badge(Icons.wb_twilight),
              title: Text(hit.entry.title.inLanguage(language)),
              subtitle: Text(hit.group.title.inLanguage(language)),
              onTap: () => _open(AppRoutes.adhkarGroup(hit.group.id)),
            ),
        ]);
      }
      if (shows(_Filter.hadith)) {
        section(l10n.searchHadithTopics, [
          for (final topic in results.hadithTopics)
            ListTile(
              leading: badge(Icons.format_quote_outlined, tone: MadarTone.warm),
              title: Text(topic.title),
              subtitle: Text(
                l10n.hadithCount(numbers.format(topic.count), topic.count),
              ),
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) => HadithListScreen(category: topic),
                ),
              ),
            ),
        ]);
      }
    }

    return Scaffold(
      appBar: AppBar(
        titleSpacing: 0,
        toolbarHeight: 68,
        title: Padding(
          padding: EdgeInsetsDirectional.only(
            start: Navigator.of(context).canPop() ? 0 : AppSpacing.md,
            end: AppSpacing.md,
          ),
          child: TextField(
            key: const Key('global-search'),
            controller: _input,
            autofocus: true,
            onChanged: _changed,
            textInputAction: TextInputAction.search,
            decoration: InputDecoration(
              hintText: l10n.searchHint,
              isDense: true,
              filled: true,
              fillColor: scheme.surfaceContainerLowest,
              prefixIcon: Icon(Icons.search, color: scheme.secondary),
              contentPadding: const EdgeInsets.symmetric(
                horizontal: AppSpacing.md,
                vertical: 12,
              ),
              border: OutlineInputBorder(
                borderRadius: BorderRadius.circular(99),
                borderSide: BorderSide(color: scheme.outlineVariant),
              ),
              enabledBorder: OutlineInputBorder(
                borderRadius: BorderRadius.circular(99),
                borderSide: BorderSide(
                  color: scheme.outlineVariant.withValues(alpha: .5),
                ),
              ),
              focusedBorder: OutlineInputBorder(
                borderRadius: BorderRadius.circular(99),
                borderSide: BorderSide(color: scheme.secondary, width: 1.5),
              ),
            ),
          ),
        ),
        actions: [
          if (_input.text.isNotEmpty)
            IconButton(
              tooltip: MaterialLocalizations.of(context).deleteButtonTooltip,
              onPressed: () {
                _input.clear();
                _changed('');
              },
              icon: const Icon(Icons.close),
            ),
        ],
      ),
      body: index == null
          ? const Center(child: MadarLoader())
          : _query.trim().isEmpty
          ? _Suggestions(
              onPick: (text) {
                _input.text = text;
                setState(() => _query = text);
              },
            )
          : results == null || results.isEmpty
          ? Center(
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.xl),
                child: Text(l10n.searchNoResults, textAlign: TextAlign.center),
              ),
            )
          : ListView(
              padding: const EdgeInsets.only(bottom: AppSpacing.xl),
              children: children,
            ),
    );
  }
}

class _Suggestions extends StatelessWidget {
  const _Suggestions({required this.onPick});

  final ValueChanged<String> onPick;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final ideas = ar
        ? const [
            'الكهف',
            'الصبر',
            'الرحمن',
            '2:255',
            'الاستغفار',
            'الصلاة',
            'القبلة',
          ]
        : const [
            'Al-Kahf',
            'patience',
            'mercy',
            '2:255',
            'forgiveness',
            'prayer',
            'Qibla',
          ];
    return ListView(
      padding: const EdgeInsets.all(AppSpacing.lg),
      children: [
        Text(
          l10n.searchIntro,
          style: theme.textTheme.bodyMedium?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
        MadarSectionTitle(l10n.searchTry),
        Wrap(
          spacing: AppSpacing.sm,
          runSpacing: AppSpacing.sm,
          children: [
            for (final idea in ideas)
              ActionChip(label: Text(idea), onPressed: () => onPick(idea)),
          ],
        ),
      ],
    );
  }
}

/// Which group of results is shown.
enum _Filter { all, sections, quran, adhkar, hadith }

/// The dashboard switch that hides a search shortcut, if any.
AppFeature? _featureOf(String place) => switch (place) {
  'qibla' => AppFeature.qibla,
  'wird' => AppFeature.khatma,
  'tasbih' => AppFeature.tasbih,
  'radio' => AppFeature.radio,
  'hadith' => AppFeature.hadith,
  'stories' => AppFeature.stories,
  'ramadan' => AppFeature.ramadan,
  'memorize' => AppFeature.memorize,
  'stats' => AppFeature.stats,
  'zakat' => AppFeature.zakat,
  _ => null,
};
