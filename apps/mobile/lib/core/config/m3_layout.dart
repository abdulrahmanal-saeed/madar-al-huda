import 'package:material_ui/material_ui.dart' show Alignment;

import '../theme/brand_season.dart';
import 'm3_campaign.dart';
import 'm3_config.dart';
import 'm3_icons.dart';
import 'm3_parse.dart';

/// The arrangement of a screen and of the main tabs (M5-06, schema 2). It names
/// parts this build already has; it never carries code. The rules are the ones
/// of `hosting/admin/screens.php`, and both sides read
/// `test/core/config/screen_layout_cases.json`.
enum M3Screen { home, library, worship, academy }

const _maxSections = 20;
const _maxBlocks = 60;
const _maxDepth = 3;
const _maxItems = 12;

/// The parts of Home that were there before, and how often each may appear.
const _homeParts = {
  'header': 1,
  'update_banner': 1,
  'announcement': 1,
  'prayer': 1,
  'ramadan': 1,
  'journeys': 1,
  'quick_access': 2,
  'web_banner': 1,
  'library_promo': 2,
  'dua_of_day': 1,
  'featured_card': 2,
  'hadith_day': 1,
  'campaign': 1,
};

/// Blocks for every screen, with what may be placed inside them.
const _inside = <String, Set<String>>{
  'link': {},
  'banner': {},
  'journey': {},
  'khatma': {},
  'lesson': {},
  'grid': {'link'},
  'lessons': {'lesson'},
  'row': {'link', 'banner', 'journey', 'khatma', 'grid', 'lessons'},
};

const _opens = {'link', 'banner', 'journey', 'lesson'};

/// Types that take no title of their own, and the few that take a text.
const _untitled = {
  'update_banner',
  'announcement',
  'web_banner',
  'campaign',
  'main',
  'journey',
  'khatma',
  'journeys',
  'prayer',
};
const _texts = {'link', 'banner', 'grid', 'lessons', 'row'};
const _columned = {'grid', 'row', 'lessons'};

enum M3Surface { none, soft, accent }

/// A bounded condition of this device's own clock. A season here is the
/// calendar's, whatever the reader chose about decorations.
class M3When {
  const M3When({this.season, this.weekdays = const {}, this.from, this.to});

  final BrandSeason? season;

  /// 1 is Monday.
  final Set<int> weekdays;

  /// Minutes from midnight; the end is not included and may be the next day.
  final int? from;
  final int? to;

  /// Hours that pass midnight belong to the day they began on: Friday 22:00 to
  /// 02:00 ends on Saturday morning.
  bool isOpen(DateTime now) {
    if (season != null && season != BrandSeason.on(now)) return false;
    final at = now.hour * 60 + now.minute;
    final afterMidnight = from != null && from! > to! && at < to!;
    final day = afterMidnight ? (now.weekday + 5) % 7 + 1 : now.weekday;
    if (weekdays.isNotEmpty && !weekdays.contains(day)) return false;
    if (from == null) return true;
    return from! < to! ? at >= from! && at < to! : at >= from! || at < to!;
  }

  static M3When? parse(Object? value) {
    if (value == null) return null;
    final map = m3Object(value, 'Condition');
    m3ExactKeys(map, const {'season', 'weekdays', 'from', 'to'}, 'Condition');
    final season = switch (map['season']) {
      null => null,
      'ramadan' => BrandSeason.ramadan,
      'eid' => BrandSeason.eid,
      'ordinary' => BrandSeason.regular,
      _ => throw const FormatException('Condition season is unknown'),
    };
    final days = [
      for (final day in m3Array(map['weekdays'], 'Condition weekdays'))
        m3IntRange(day, 1, 7, 'Condition weekday'),
    ];
    if (days.toSet().length != days.length) {
      throw const FormatException('Condition weekday is repeated');
    }
    int? minutes(String key) {
      final text = map[key];
      if (text == null) return null;
      if (text is! String ||
          !RegExp(r'^(?:[01][0-9]|2[0-3]):[0-5][0-9]$').hasMatch(text)) {
        throw const FormatException('Condition time is invalid');
      }
      return int.parse(text.substring(0, 2)) * 60 +
          int.parse(text.substring(3));
    }

    final (from, to) = (minutes('from'), minutes('to'));
    if ((from == null) != (to == null) || (from != null && from == to)) {
      throw const FormatException('Condition time is incomplete');
    }
    if (season == null && days.isEmpty && from == null) {
      throw const FormatException('Condition says nothing');
    }
    return M3When(season: season, weekdays: days.toSet(), from: from, to: to);
  }
}

class M3Block {
  const M3Block({
    required this.id,
    required this.type,
    this.visible = true,
    this.titleAr = '',
    this.titleEn = '',
    this.bodyAr = '',
    this.bodyEn = '',
    this.icon,
    this.surface = M3Surface.none,
    this.columns = 1,
    this.when,
    this.target,
    this.picture,
    this.crop = Alignment.center,
    this.items = const [],
  });

  final String id;
  final String type;
  final bool visible;
  final String titleAr;
  final String titleEn;
  final String bodyAr;
  final String bodyEn;
  final String? icon;
  final M3Surface surface;
  final int columns;
  final M3When? when;
  final String? target;
  final M3CampaignPicture? picture;
  final Alignment crop;
  final List<M3Block> items;

  bool isOpen(DateTime now) => visible && (when?.isOpen(now) ?? true);

  String title({required bool arabic}) => arabic ? titleAr : titleEn;
  String body({required bool arabic}) => arabic ? bodyAr : bodyEn;

  /// This block and the ones inside it.
  Iterable<M3Block> get all => [this, for (final item in items) ...item.all];
}

/// The blocks of [screen], or null for the arrangement this build came with.
List<M3Block>? m3ParseLayout(
  M3Screen screen,
  Object? value,
  M3PictureReader pictures,
) {
  if (value == null) return null;
  final raw = m3Array(value, 'Layout');
  if (raw.isEmpty || raw.length > _maxSections) {
    throw const FormatException('Layout must hold 1 to 20 sections');
  }
  final seen = <String>{};
  final times = <String, int>{};
  final top = <String, int>{
    if (screen == M3Screen.home) ..._homeParts else 'main': 1,
    for (final type in _inside.keys)
      if (type != 'lesson') type: _maxSections,
  };
  final kept = screen == M3Screen.home ? 'header' : 'main';

  M3Block read(Object? value, Iterable<String> allowed, int depth) {
    final map = m3Object(value, 'Block');
    m3ExactKeys(map, const {
      'id',
      'type',
      'visible',
      'title',
      'body',
      'icon',
      'surface',
      'columns',
      'when',
      'target',
      'asset',
      'crop',
      'items',
    }, 'Block');
    if (depth > _maxDepth) throw const FormatException('Blocks nest too deep');
    final id = m3String(map['id'], 'Block id', maxBytes: 64);
    if (!RegExp(r'^[A-Za-z0-9._-]{1,64}$').hasMatch(id) || !seen.add(id)) {
      throw const FormatException('Block id is invalid or repeated');
    }
    if (seen.length > _maxBlocks) {
      throw const FormatException('Layout holds too many blocks');
    }
    final type = m3String(map['type'], 'Block type', maxBytes: 32);
    if (!allowed.contains(type)) {
      throw FormatException('Block is not supported here: $type');
    }
    if (depth == 1 && (times[type] = (times[type] ?? 0) + 1) > top[type]!) {
      throw FormatException('Block is repeated too often: $type');
    }
    final title = m3Bilingual(map['title'], 'Title', 160, required: false);
    final body = m3Bilingual(map['body'], 'Text', 480, required: false);
    for (final text in [title, body]) {
      if (text['ar']!.isEmpty != text['en']!.isEmpty) {
        throw const FormatException('Block text misses one language');
      }
    }
    if (title['ar']!.isEmpty && (type == 'link' || type == 'banner')) {
      throw const FormatException('Block title is required');
    }
    if ((title['ar']!.isNotEmpty && _untitled.contains(type)) ||
        (body['ar']!.isNotEmpty && !_texts.contains(type)) ||
        (map['asset'] != null && type != 'banner')) {
      throw FormatException('Block has a part it cannot show: $type');
    }
    final columns = m3IntRange(map['columns'], 1, 4, 'Block columns');
    if (columns != 1 && !_columned.contains(type)) {
      throw const FormatException('Block has no columns');
    }
    final icon = map['icon'];
    if (icon != null && (type != 'link' || !m3Icons.containsKey(icon))) {
      throw const FormatException('Block icon is not registered');
    }
    final surface = M3Surface.values.asNameMap()[map['surface']];
    final crop = m3CampaignCrops[map['crop']];
    if (surface == null || crop == null) {
      throw const FormatException('Block style is not registered');
    }
    final target = map['target'];
    if (_opens.contains(type)
        ? target is! String || !m3IsKnownRoute(target)
        : target != null) {
      throw const FormatException('Block targets no known screen');
    }
    if ((type == 'journey' &&
            !RegExp(r'^/journeys/[^/]+$').hasMatch(target! as String)) ||
        (type == 'lesson' &&
            !RegExp(r'^/academy/lesson/[^/]+$').hasMatch(target! as String))) {
      throw const FormatException('Block targets the wrong kind of screen');
    }
    final when = M3When.parse(map['when']);
    final visible = m3Bool(map['visible'], 'Block visible');
    if (depth == 1 && type == kept && (!visible || when != null)) {
      throw const FormatException('A screen may not hide what opens it');
    }
    final items = m3Array(map['items'], 'Block items');
    if (items.length > _maxItems) {
      throw const FormatException('Block holds too many items');
    }
    return M3Block(
      id: id,
      type: type,
      visible: visible,
      titleAr: title['ar']!,
      titleEn: title['en']!,
      bodyAr: body['ar']!,
      bodyEn: body['en']!,
      icon: icon as String?,
      surface: surface,
      columns: columns,
      when: when,
      target: target as String?,
      picture: map['asset'] == null
          ? null
          : pictures.read(map['asset'], 'Block picture'),
      crop: crop,
      items: [
        for (final item in items)
          read(item, _inside[type] ?? const <String>{}, depth + 1),
      ],
    );
  }

  final out = [for (final item in raw) read(item, top.keys, 1)];
  if (!times.containsKey(kept)) {
    throw const FormatException('A screen may not drop what opens it');
  }
  return List.unmodifiable(out);
}

/// Every screen that has an arrangement of its own.
Map<M3Screen, List<M3Block>> m3ParseLayouts(
  Object? value,
  M3PictureReader pictures,
) {
  final map = m3Object(value, 'Layouts');
  m3ExactKeys(map, {for (final s in M3Screen.values) s.name}, 'Layouts');
  return {
    for (final screen in M3Screen.values)
      screen: ?m3ParseLayout(screen, map[screen.name], pictures),
  };
}

class M3Tab {
  const M3Tab(this.id, this.icon, {this.labelAr = '', this.labelEn = ''});

  /// Names the branch. It never depends on the place in the bar.
  final String id;
  final String icon;

  /// Empty for the app's own word.
  final String labelAr;
  final String labelEn;
}

/// The main tabs: which, in what order, with what words and symbols.
class M3Navigation {
  const M3Navigation({
    required this.tabs,
    this.railWhenWide = true,
    this.filledCurrent = true,
  });

  final List<M3Tab> tabs;
  final bool railWhenWide;
  final bool filledCurrent;

  static const standard = M3Navigation(
    tabs: [
      M3Tab('home', 'home'),
      M3Tab('quran', 'menu_book'),
      M3Tab('adhkar', 'wb_twilight'),
      M3Tab('academy', 'school'),
      M3Tab('library', 'local_library'),
    ],
  );

  static M3Navigation? parse(Object? value) {
    if (value == null) return null;
    final map = m3Object(value, 'Navigation');
    m3ExactKeys(map, const {'tabs', 'wide', 'current'}, 'Navigation');
    final (wide, current) = (map['wide'], map['current']);
    if (!const {'rail', 'bar'}.contains(wide) ||
        !const {'filled', 'outlined'}.contains(current)) {
      throw const FormatException('Navigation style is not registered');
    }
    final raw = m3Array(map['tabs'], 'Tabs');
    if (raw.length < 3 || raw.length > 5) {
      throw const FormatException('The bar holds 3 to 5 tabs');
    }
    final tabs = <M3Tab>[];
    for (final item in raw) {
      final tab = m3Object(item, 'Tab');
      m3ExactKeys(tab, const {'id', 'label', 'icon'}, 'Tab');
      final id = m3String(tab['id'], 'Tab id', maxBytes: 16);
      if (!m3HomeTabOrder.contains(id) || tabs.any((t) => t.id == id)) {
        throw const FormatException('Tab is unknown or repeated');
      }
      if (!m3Icons.containsKey(tab['icon'])) {
        throw const FormatException('Tab icon is not registered');
      }
      final label = m3Bilingual(tab['label'], 'Tab label', 40, required: false);
      if (label['ar']!.isEmpty != label['en']!.isEmpty) {
        throw const FormatException('Tab label misses one language');
      }
      tabs.add(
        M3Tab(
          id,
          tab['icon']! as String,
          labelAr: label['ar']!,
          labelEn: label['en']!,
        ),
      );
    }
    if (!tabs.any((t) => t.id == 'home')) {
      throw const FormatException('The Home tab stays');
    }
    return M3Navigation(
      tabs: List.unmodifiable(tabs),
      railWhenWide: wide == 'rail',
      filledCurrent: current == 'filled',
    );
  }
}
