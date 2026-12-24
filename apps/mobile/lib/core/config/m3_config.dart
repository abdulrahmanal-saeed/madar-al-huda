import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:flutter/foundation.dart';
import 'package:material_ui/material_ui.dart' show Color;

import '../theme/brand_colors.dart';
import '../theme/design_contract.dart';
import 'm3_campaign.dart';
import 'm3_crypto.dart';
import 'm3_design.dart';
import 'm3_layout.dart';
import 'm3_parse.dart';
import 'm3_style.dart';
import 'season_look.dart';

/// The newest configuration this build reads. Schema 2 (M5) adds campaigns,
/// screens and tabs, schema 3 (M7) the launcher icon and widget look of a
/// campaign; the older ones stay readable, so a release without them serves
/// every build.
const m3SchemaVersion = 3;
const m3Renderer = 'flutter';

const m3SupportedCapabilities = {
  'config-v3',
  'season-looks-v1',
  'config-v2',
  'campaigns-v1',
  'layouts-v1',
  'navigation-v1',
  'style-v1',
  'words-v1',
  'config-v1',
  'theme-pair-v1',
  'home-layout-v1',
  'feature-flags-v1',
  'maintenance-v1',
  'update-policy-v1',
  'search-gates-v1',
  'rollout-v1',
  'preview-isolation-v1',
  'brand-artwork-v1',
  'renderer-flutter-v1',
  'preview-tab-order-v1',
};

const m3ReleaseChannels = {'play', 'dev', 'preview', 'web'};
const m3ReleasePlatforms = {'android', 'web'};

const m3FeatureKeys = {
  'home',
  'quran',
  'adhkar',
  'prayer',
  'qibla',
  'tasbih',
  'radio',
  'khatma',
  'memorize',
  'stats',
  'zakat',
  'ramadan',
  'hadith',
  'stories',
  'fiqh',
  'articles',
  'academy',
  'journeys',
  'library',
  'search',
  'downloads',
  'reminders',
  'widgets',
  'settings',
  'feedback',
  'names',
};

/// Route → feature. Direct routes, deep links, notifications, widgets and
/// back-stack targets all resolve through this registry.
const m3RouteFeatures = <String, String>{
  '/home': 'home',
  '/quran': 'quran',
  '/quran/read': 'quran',
  '/quran/recitations': 'quran',
  '/quran/tafsir': 'quran',
  '/quran/tafsir-journey': 'journeys',
  '/worship': 'prayer',
  '/worship/prayer-times': 'prayer',
  '/worship/prayer-times/month': 'prayer',
  '/worship/progress': 'stats',
  '/worship/travel': 'prayer',
  '/worship/fajr-alarm': 'prayer',
  '/tools': 'home',
  '/worship/qibla': 'qibla',
  '/worship/adhkar': 'adhkar',
  '/worship/adhkar/morning': 'adhkar',
  '/worship/adhkar/listen': 'adhkar',
  '/worship/adhkar/quran-duas': 'adhkar',
  // Legacy shared links stay guarded until the router redirects them.
  '/adhkar': 'adhkar',
  '/adhkar/morning': 'adhkar',
  '/adhkar/listen': 'adhkar',
  '/adhkar/quran-duas': 'adhkar',
  '/worship/daily-reading': 'adhkar',
  '/worship/ramadan': 'ramadan',
  '/worship/tasbih': 'tasbih',
  '/worship/cairo-radio': 'radio',
  '/academy': 'academy',
  '/academy/progress': 'academy',
  '/academy/review': 'academy',
  '/library': 'library',
  '/library/hadith': 'hadith',
  '/library/fiqh': 'fiqh',
  '/library/articles': 'articles',
  '/library/names': 'names',
  '/library/lessons': 'library',
  '/library/prophet-stories': 'stories',
  '/journeys': 'journeys',
  '/settings': 'settings',
  '/settings/account': 'settings',
  '/settings/reminders': 'reminders',
  '/settings/downloads': 'downloads',
  '/settings/feedback': 'feedback',
  '/search': 'search',
  '/memorize': 'memorize',
  '/stats': 'stats',
  '/zakat': 'zakat',
  '/widget-content': 'widgets',
};

String? m3FeatureForPath(String path) {
  final exact = m3RouteFeatures[path];
  if (exact != null) return exact;
  if (path.startsWith('/worship/adhkar/') || path.startsWith('/adhkar/')) {
    return 'adhkar';
  }
  if (path.startsWith('/academy/')) return 'academy';
  if (path.startsWith('/quran/')) return 'quran';
  if (path.startsWith('/library/')) return 'library';
  if (path.startsWith('/journeys/')) return 'journeys';
  if (path.startsWith('/settings/')) return 'settings';
  return null;
}

bool m3IsKnownRoute(String route) {
  if (route.contains('..') || route.contains('/./')) return false;
  if (m3RouteFeatures.containsKey(route)) return true;
  if (RegExp(r'^/academy/(level|quiz|exam)/[A-Za-z0-9._-]{1,64}$')
      .hasMatch(route)) {
    return true;
  }
  if (RegExp(r'^/academy/track/[A-Za-z0-9._-]{1,32}/[A-Za-z0-9._-]{1,64}$')
      .hasMatch(route)) {
    return true;
  }
  if (RegExp(r'^/academy/lesson/[A-Za-z0-9._-]{1,64}$').hasMatch(route)) {
    return true;
  }
  if (RegExp(r'^/worship/adhkar/group/[A-Za-z0-9._-]{1,64}$').hasMatch(route)) {
    return true;
  }
  if (RegExp(r'^/library/s/[A-Za-z0-9._-]{1,64}$').hasMatch(route)) {
    return true;
  }
  if (RegExp(
    r'^/journeys/[A-Za-z0-9._-]{1,64}(?:/(?:plan|session/[A-Za-z0-9._-]{1,64}))?$',
  ).hasMatch(route)) {
    return true;
  }
  return false;
}

/// Canonical destination for legacy shared addresses. Keeping this in one
/// place lets direct links, notifications and back-stack targets agree.
String? m3CanonicalLegacyRoute(String path) {
  if (path == '/adhkar') return '/worship/adhkar';
  for (final suffix in const [
    '/morning',
    '/listen',
    '/quran-duas',
    '/group/',
  ]) {
    if (path.startsWith('/adhkar$suffix')) {
      return '/worship/adhkar${path.substring('/adhkar'.length)}';
    }
  }
  return null;
}

const m3HomeComponents = {
  'header',
  'update_banner',
  'announcement',
  'prayer',
  'ramadan',
  'journeys',
  'quick_access',
  'web_banner',
  'library_promo',
  'dua_of_day',
  'featured_card',
  'hadith_day',
};

const m3DuplicatableComponents = {
  'quick_access',
  'library_promo',
  'featured_card',
  'hadith_day',
};

const m3ShortcutIcons = {
  'menu_book',
  'explore',
  'radio',
  'school',
  'balance',
  'people',
  'touch_app',
  'psychology',
  'wb_twilight',
  'format_quote',
  'auto_stories',
  'notifications',
  'search',
  'insights',
  'calculate',
  'nightlight',
  'book',
  'schedule',
  'headphones',
};

/// Runtime context from the installed binary; never read from a remote
/// response. Build scripts pass MADAR_CHANNEL / MADAR_BUILD at compile time.
class M3ClientContext {
  const M3ClientContext({
    required this.platform,
    required this.channel,
    required this.build,
    this.schemaVersion = m3SchemaVersion,
    this.renderer = m3Renderer,
    this.capabilities = m3SupportedCapabilities,
  });

  final String platform;
  final String channel;
  final int build;
  final int schemaVersion;
  final String renderer;
  final Set<String> capabilities;

  factory M3ClientContext.current() {
    final platform = kIsWeb
        ? 'web'
        : defaultTargetPlatform == TargetPlatform.android
        ? 'android'
        : 'other';
    const definedChannel = String.fromEnvironment('MADAR_CHANNEL');
    const fallbackChannel = kIsWeb
        ? 'web'
        : kDebugMode
        ? 'dev'
        : 'play';
    final channel = definedChannel.isEmpty ? fallbackChannel : definedChannel;
    const buildText = String.fromEnvironment('MADAR_BUILD', defaultValue: '1');
    final build = int.tryParse(buildText) ?? 1;
    return M3ClientContext(platform: platform, channel: channel, build: build);
  }
}

int m3CohortBucket(String installId, String campaign) {
  final digest = sha256.convert(utf8.encode('$installId:$campaign')).bytes;
  final first =
      (digest[0] << 24) | (digest[1] << 16) | (digest[2] << 8) | digest[3];
  return first % 100;
}

bool m3CohortEligible(String installId, String campaign, int percent) {
  if (percent >= 100) return true;
  if (percent <= 0) return false;
  return m3CohortBucket(installId, campaign) < percent;
}

class M3HomeSection {
  const M3HomeSection({
    required this.id,
    required this.component,
    required this.visible,
    required this.titleAr,
    required this.titleEn,
  });

  final String id;
  final String component;
  final bool visible;
  final String titleAr;
  final String titleEn;
}

class M3HomeShortcut {
  const M3HomeShortcut({
    required this.id,
    required this.labelAr,
    required this.labelEn,
    required this.icon,
    required this.route,
    required this.visible,
  });

  final String id;
  final String labelAr;
  final String labelEn;
  final String icon;
  final String route;
  final bool visible;
}

class M3HomeCard {
  const M3HomeCard({
    required this.id,
    required this.slot,
    required this.titleAr,
    required this.titleEn,
    required this.bodyAr,
    required this.bodyEn,
    required this.asset,
    required this.route,
    required this.visible,
    required this.expiresAt,
  });

  final String id;
  final String slot;
  final String titleAr;
  final String titleEn;
  final String bodyAr;
  final String bodyEn;
  final M3ArtworkRef asset;
  final String route;
  final bool visible;
  final DateTime? expiresAt;

  bool visibleAt(DateTime now) =>
      visible && (expiresAt == null || now.isBefore(expiresAt!));
}

const m3HomeTabOrder = ['home', 'quran', 'adhkar', 'academy', 'library'];

/// The ordered sections of Home in schema 1; a layout (M5-06) goes before them.
List<M3HomeSection> m3ParseHomeSections(Object? value) {
  final rawSections = m3Array(value, 'Home sections');
  if (rawSections.isEmpty || rawSections.length > 20) {
    throw const FormatException(
      'Home sections must be a bounded non-empty list',
    );
  }
  final seenIds = <String>{};
  final counts = <String, int>{};
  var visibleSections = 0;
  final sections = <M3HomeSection>[];
  for (final raw in rawSections) {
    final item = m3Object(raw, 'Home section');
    m3ExactKeys(item, const {
      'id',
      'component',
      'visible',
      'title',
    }, 'Home section');
    final id = m3String(item['id'], 'Home section id', maxBytes: 64);
    if (!RegExp(r'^[A-Za-z0-9._-]{1,64}$').hasMatch(id) || !seenIds.add(id)) {
      throw const FormatException('Home section id is invalid or duplicated');
    }
    final component = m3String(
      item['component'],
      'Home component',
      maxBytes: 64,
    );
    if (!m3HomeComponents.contains(component)) {
      throw const FormatException(
        'Home section uses an unregistered component',
      );
    }
    final count = (counts[component] ?? 0) + 1;
    counts[component] = count;
    if (count > (m3DuplicatableComponents.contains(component) ? 2 : 1)) {
      throw FormatException('Home component repeated too often: $component');
    }
    final visible = m3Bool(item['visible'], 'Home section visible');
    if (visible) visibleSections++;
    final title = m3Bilingual(
      item['title'],
      'Home section title',
      160,
      required: false,
    );
    sections.add(
      M3HomeSection(
        id: id,
        component: component,
        visible: visible,
        titleAr: title['ar']!,
        titleEn: title['en']!,
      ),
    );
  }
  if (visibleSections < 1) {
    throw const FormatException('Home must keep one visible section');
  }
  return List.unmodifiable(sections);
}

class M3HomeSpec {
  const M3HomeSpec({
    required this.enabled,
    required this.sections,
    required this.shortcuts,
    required this.cards,
    this.tabs = m3HomeTabOrder,
  });

  final bool enabled;
  final List<M3HomeSection> sections;
  final List<M3HomeShortcut> shortcuts;
  final List<M3HomeCard> cards;
  final List<String> tabs;

  static const defaults = M3HomeSpec(
    enabled: false,
    sections: [
      M3HomeSection(
        id: 'header',
        component: 'header',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'update_banner',
        component: 'update_banner',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'announcement',
        component: 'announcement',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'prayer',
        component: 'prayer',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'ramadan',
        component: 'ramadan',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'journeys',
        component: 'journeys',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'quick_access',
        component: 'quick_access',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'web_banner',
        component: 'web_banner',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'library_promo',
        component: 'library_promo',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'dua_of_day',
        component: 'dua_of_day',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'featured_card',
        component: 'featured_card',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
      M3HomeSection(
        id: 'hadith_day',
        component: 'hadith_day',
        visible: true,
        titleAr: '',
        titleEn: '',
      ),
    ],
    shortcuts: [
      M3HomeShortcut(
        id: 'reading',
        labelAr: 'وردك اليومي',
        labelEn: 'Daily reading',
        icon: 'menu_book',
        route: '/worship/daily-reading',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'qibla',
        labelAr: 'القبلة',
        labelEn: 'Qibla',
        icon: 'explore',
        route: '/worship/qibla',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'radio',
        labelAr: 'إذاعة القرآن',
        labelEn: 'Quran radio',
        icon: 'radio',
        route: '/worship/cairo-radio',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'academy',
        labelAr: 'الأكاديمية',
        labelEn: 'Academy',
        icon: 'school',
        route: '/academy',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'fiqh',
        labelAr: 'الفقه',
        labelEn: 'Fiqh',
        icon: 'balance',
        route: '/library/fiqh',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'tasbih',
        labelAr: 'المسبحة',
        labelEn: 'Tasbih',
        icon: 'touch_app',
        route: '/worship/tasbih',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'memorize',
        labelAr: 'الحفظ',
        labelEn: 'Memorize',
        icon: 'psychology',
        route: '/memorize',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'morning',
        labelAr: 'أذكار الصباح',
        labelEn: 'Morning adhkar',
        icon: 'wb_twilight',
        route: '/adhkar/morning',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'hadith',
        labelAr: 'الحديث',
        labelEn: 'Hadith',
        icon: 'format_quote',
        route: '/library/hadith',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'stories',
        labelAr: 'قصص الأنبياء',
        labelEn: 'Prophet stories',
        icon: 'auto_stories',
        route: '/library/prophet-stories',
        visible: true,
      ),
      M3HomeShortcut(
        id: 'reminders',
        labelAr: 'التذكيرات',
        labelEn: 'Reminders',
        icon: 'notifications',
        route: '/settings/reminders',
        visible: true,
      ),
    ],
    cards: [],
  );

  static M3HomeSpec parse(Object? value, {bool allowPreviewTabs = false}) {
    final map = m3Object(value, 'Home');
    m3ExactKeys(map, const {
      'enabled',
      'sections',
      'shortcuts',
      'cards',
      'tabs',
    }, 'Home');
    final enabled = m3Bool(map['enabled'], 'Home enabled');
    final rawTabs = m3Array(map['tabs'], 'Home tabs');
    final tabs = <String>[];
    for (final raw in rawTabs) {
      final tab = m3String(raw, 'Home tab', maxBytes: 20);
      if (!m3HomeTabOrder.contains(tab) || tabs.contains(tab)) {
        throw const FormatException(
          'Home tabs must be a permutation of the five destinations',
        );
      }
      tabs.add(tab);
    }
    if (tabs.length != m3HomeTabOrder.length) {
      throw const FormatException('Home tabs must list all five destinations');
    }
    if (!allowPreviewTabs &&
        (tabs.length != m3HomeTabOrder.length ||
            !List<bool>.generate(
              tabs.length,
              (i) => tabs[i] == m3HomeTabOrder[i],
            ).every((same) => same))) {
      throw const FormatException(
        'Custom tab order is preview-only in M3; restore the bundled tab order before publishing',
      );
    }
    final sections = m3ParseHomeSections(map['sections']);

    final rawShortcuts = m3Array(map['shortcuts'], 'Home shortcuts');
    if (rawShortcuts.length > 24) {
      throw const FormatException('Home shortcuts exceed quota');
    }
    final seenShortcuts = <String>{};
    final shortcuts = <M3HomeShortcut>[];
    for (final raw in rawShortcuts) {
      final item = m3Object(raw, 'Home shortcut');
      m3ExactKeys(item, const {
        'id',
        'label',
        'icon',
        'route',
        'visible',
      }, 'Home shortcut');
      final id = m3String(item['id'], 'Home shortcut id', maxBytes: 64);
      if (!RegExp(r'^[A-Za-z0-9._-]{1,64}$').hasMatch(id) ||
          !seenShortcuts.add(id)) {
        throw const FormatException(
          'Home shortcut id is invalid or duplicated',
        );
      }
      final label = m3Bilingual(item['label'], 'Home shortcut label', 80);
      final icon = m3String(item['icon'], 'Home shortcut icon', maxBytes: 40);
      if (!m3ShortcutIcons.contains(icon)) {
        throw const FormatException('Home shortcut icon is not registered');
      }
      final route = m3String(
        item['route'],
        'Home shortcut route',
        maxBytes: 200,
      );
      if (!m3IsKnownRoute(route)) {
        throw const FormatException(
          'Home shortcut targets an unavailable destination',
        );
      }
      shortcuts.add(
        M3HomeShortcut(
          id: id,
          labelAr: label['ar']!,
          labelEn: label['en']!,
          icon: icon,
          route: route,
          visible: m3Bool(item['visible'], 'Home shortcut visible'),
        ),
      );
    }

    final rawCards = m3Array(map['cards'], 'Home cards');
    if (rawCards.length > 16) {
      throw const FormatException('Home cards exceed quota');
    }
    final seenCards = <String>{};
    final cards = <M3HomeCard>[];
    for (final raw in rawCards) {
      final item = m3Object(raw, 'Home card');
      m3ExactKeys(item, const {
        'id',
        'slot',
        'title',
        'body',
        'asset',
        'route',
        'visible',
        'expiresAt',
      }, 'Home card');
      final id = m3String(item['id'], 'Home card id', maxBytes: 64);
      if (!RegExp(r'^[A-Za-z0-9._-]{1,64}$').hasMatch(id) ||
          !seenCards.add(id)) {
        throw const FormatException('Home card id is invalid or duplicated');
      }
      final slot = m3String(item['slot'], 'Home card slot', maxBytes: 20);
      if (slot != 'banner' && slot != 'featured') {
        throw const FormatException('Home card slot is not registered');
      }
      final title = m3Bilingual(item['title'], 'Home card title', 160);
      final body = m3Bilingual(
        item['body'],
        'Home card body',
        480,
        required: false,
      );
      final asset = m3ParseArtworkRef(item['asset'], 'Home card asset');
      final route = m3String(item['route'], 'Home card route', maxBytes: 200);
      if (!m3IsKnownRoute(route)) {
        throw const FormatException(
          'Home card targets an unavailable destination',
        );
      }
      final expires = m3OptionalInt(
        item['expiresAt'],
        1,
        4102444800,
        'Home card expiry',
      );
      cards.add(
        M3HomeCard(
          id: id,
          slot: slot,
          titleAr: title['ar']!,
          titleEn: title['en']!,
          bodyAr: body['ar']!,
          bodyEn: body['en']!,
          asset: asset,
          route: route,
          visible: m3Bool(item['visible'], 'Home card visible'),
          expiresAt: expires == null
              ? null
              : DateTime.fromMillisecondsSinceEpoch(
                  expires * 1000,
                  isUtc: true,
                ),
        ),
      );
    }
    return M3HomeSpec(
      enabled: enabled,
      sections: sections,
      shortcuts: List.unmodifiable(shortcuts),
      cards: List.unmodifiable(cards),
      tabs: List.unmodifiable(tabs),
    );
  }

  List<M3HomeShortcut> activeShortcuts({
    required bool Function(String route) routeAllowed,
    required bool Function(String route) routeEnabled,
  }) => [
    for (final shortcut in shortcuts)
      if (shortcut.visible &&
          routeAllowed(shortcut.route) &&
          routeEnabled(shortcut.route))
        shortcut,
  ];

  List<M3HomeCard> activeCards(String slot, DateTime now) => [
    for (final card in cards)
      if (card.slot == slot && card.visibleAt(now)) card,
  ];
}

class M3MaintenanceRule {
  const M3MaintenanceRule({
    required this.id,
    required this.scope,
    required this.target,
    required this.startAt,
    required this.endAt,
    required this.channels,
    required this.platforms,
    required this.minBuild,
    required this.maxBuild,
    required this.cohortPercent,
    required this.messageAr,
    required this.messageEn,
  });

  final String id;
  final String scope;
  final String target;
  final int startAt;
  final int endAt;
  final Set<String> channels;
  final Set<String> platforms;
  final int minBuild;
  final int? maxBuild;
  final int cohortPercent;
  final String messageAr;
  final String messageEn;

  bool active({
    required String? feature,
    required String path,
    required M3ClientContext context,
    required DateTime now,
    required String installId,
  }) {
    final seconds = now.toUtc().millisecondsSinceEpoch ~/ 1000;
    if (seconds < startAt || seconds >= endAt) return false;
    if (!channels.contains(context.channel)) return false;
    if (!platforms.contains(context.platform)) return false;
    if (context.build < minBuild ||
        (maxBuild != null && context.build > maxBuild!)) {
      return false;
    }
    if (!m3CohortEligible(installId, 'maintenance:$id', cohortPercent)) {
      return false;
    }
    if (scope == 'feature') return feature == target;
    if (scope == 'route') {
      return path == target || path.startsWith('$target/');
    }
    return false;
  }
}

class M3FeatureSpec {
  const M3FeatureSpec({
    required this.flags,
    required this.emergencyDisabled,
    required this.maintenance,
  });

  final Map<String, bool> flags;
  final Set<String> emergencyDisabled;
  final List<M3MaintenanceRule> maintenance;

  static const defaults = M3FeatureSpec(
    flags: {},
    emergencyDisabled: {},
    maintenance: [],
  );

  static M3FeatureSpec parse(Object? value) {
    final map = m3Object(value, 'Features');
    m3ExactKeys(map, const {
      'flags',
      'emergencyDisabled',
      'maintenance',
    }, 'Features');
    final rawFlags = m3Object(map['flags'], 'Feature flags');
    final flags = <String, bool>{};
    for (final entry in rawFlags.entries) {
      if (!m3FeatureKeys.contains(entry.key)) {
        throw FormatException('Unknown feature flag: ${entry.key}');
      }
      flags[entry.key] = m3Bool(entry.value, 'Feature flag ${entry.key}');
    }
    final rawEmergency = m3Array(
      map['emergencyDisabled'],
      'Emergency disabled',
    );
    final emergency = <String>{};
    for (final raw in rawEmergency) {
      final key = m3String(raw, 'Emergency feature', maxBytes: 64);
      if (!m3FeatureKeys.contains(key) || !emergency.add(key)) {
        throw const FormatException('Unknown or repeated emergency feature');
      }
    }
    final rawMaintenance = m3Array(map['maintenance'], 'Maintenance rules');
    if (rawMaintenance.length > 32) {
      throw const FormatException('Maintenance rules exceed quota');
    }
    final seenIds = <String>{};
    final rules = <M3MaintenanceRule>[];
    for (final raw in rawMaintenance) {
      final rule = m3Object(raw, 'Maintenance rule');
      m3ExactKeys(rule, const {
        'id',
        'scope',
        'target',
        'startAt',
        'endAt',
        'channels',
        'platforms',
        'minBuild',
        'maxBuild',
        'cohortPercent',
        'message',
      }, 'Maintenance rule');
      final id = m3String(rule['id'], 'Maintenance id', maxBytes: 64);
      if (!RegExp(r'^[A-Za-z0-9._-]{1,64}$').hasMatch(id) || !seenIds.add(id)) {
        throw const FormatException('Maintenance id is invalid or duplicated');
      }
      final scope = m3String(rule['scope'], 'Maintenance scope', maxBytes: 20);
      final target = m3String(
        rule['target'],
        'Maintenance target',
        maxBytes: 200,
      );
      if (scope == 'feature') {
        if (!m3FeatureKeys.contains(target)) {
          throw const FormatException('Maintenance targets an unknown feature');
        }
      } else if (scope == 'route') {
        if (!m3IsKnownRoute(target)) {
          throw const FormatException(
            'Maintenance targets an unavailable route',
          );
        }
      } else {
        throw const FormatException('Unknown maintenance scope');
      }
      final start = m3IntRange(
        rule['startAt'],
        0,
        4102444800,
        'Maintenance start',
      );
      final end = m3IntRange(rule['endAt'], 1, 4102444800, 'Maintenance end');
      if (end <= start) {
        throw const FormatException('Maintenance window is empty');
      }
      final channels = m3Array(rule['channels'], 'Maintenance channels')
          .map((item) => m3String(item, 'Maintenance channel', maxBytes: 20))
          .toSet();
      final platforms = m3Array(rule['platforms'], 'Maintenance platforms')
          .map((item) => m3String(item, 'Maintenance platform', maxBytes: 20))
          .toSet();
      if (channels.isEmpty ||
          !m3ReleaseChannels.containsAll(channels) ||
          platforms.isEmpty ||
          !m3ReleasePlatforms.containsAll(platforms)) {
        throw const FormatException(
          'Maintenance targets invalid channels or platforms',
        );
      }
      final minBuild = m3IntRange(
        rule['minBuild'],
        0,
        2100000000,
        'Maintenance minBuild',
      );
      final maxBuild = m3OptionalInt(
        rule['maxBuild'],
        0,
        2100000000,
        'Maintenance maxBuild',
      );
      if (maxBuild != null && maxBuild < minBuild) {
        throw const FormatException('Maintenance build window is empty');
      }
      final message = m3Bilingual(rule['message'], 'Maintenance message', 600);
      rules.add(
        M3MaintenanceRule(
          id: id,
          scope: scope,
          target: target,
          startAt: start,
          endAt: end,
          channels: channels,
          platforms: platforms,
          minBuild: minBuild,
          maxBuild: maxBuild,
          cohortPercent: m3IntRange(
            rule['cohortPercent'],
            0,
            100,
            'Maintenance cohort',
          ),
          messageAr: message['ar']!,
          messageEn: message['en']!,
        ),
      );
    }
    return M3FeatureSpec(
      flags: Map.unmodifiable(flags),
      emergencyDisabled: Set.unmodifiable(emergency),
      maintenance: List.unmodifiable(rules),
    );
  }

  M3MaintenanceRule? activeMaintenance({
    required M3ClientContext context,
    required DateTime now,
    required String installId,
    String? feature,
    String path = '',
  }) {
    for (final rule in maintenance) {
      if (rule.active(
        feature: feature,
        path: path,
        context: context,
        now: now,
        installId: installId,
      )) {
        return rule;
      }
    }
    return null;
  }

  bool isFeatureEnabled(
    String feature, {
    required M3ClientContext context,
    required DateTime now,
    required String installId,
    String path = '',
  }) {
    if (!m3FeatureKeys.contains(feature)) return true;
    if (emergencyDisabled.contains(feature)) return false;
    if (flags[feature] == false) return false;
    if (activeMaintenance(
          context: context,
          now: now,
          installId: installId,
          feature: feature,
          path: path,
        ) !=
        null) {
      return false;
    }
    return true;
  }

  bool isRouteEnabled(
    String path, {
    required M3ClientContext context,
    required DateTime now,
    required String installId,
  }) {
    final feature = m3FeatureForPath(path);
    if (feature == null) return true;
    return isFeatureEnabled(
      feature,
      context: context,
      now: now,
      installId: installId,
      path: path,
    );
  }
}

class M3UpdateDecision {
  const M3UpdateDecision({
    required this.required,
    required this.optional,
    required this.blocking,
    required this.allowedLocal,
    required this.inGrace,
    required this.graceExpired,
    required this.policyExpired,
    required this.playOnly,
    this.reason,
  });

  final bool required;
  final bool optional;
  final bool blocking;
  final bool allowedLocal;
  final bool inGrace;
  final bool graceExpired;
  final bool policyExpired;
  final bool playOnly;
  final String? reason;
}

class M3UpdatePolicy {
  const M3UpdatePolicy({
    required this.playOnly,
    required this.minSupportedBuild,
    required this.recommendedBuild,
    required this.mandatoryFrom,
    required this.expiresAt,
    required this.offlineGraceHours,
  });

  bool get isConfigured =>
      !playOnly ||
      minSupportedBuild > 0 ||
      recommendedBuild > 0 ||
      mandatoryFrom != null ||
      expiresAt != null ||
      offlineGraceHours > 0;

  final bool playOnly;
  final int minSupportedBuild;
  final int recommendedBuild;
  final DateTime? mandatoryFrom;
  final DateTime? expiresAt;
  final int offlineGraceHours;

  static const defaults = M3UpdatePolicy(
    playOnly: true,
    minSupportedBuild: 0,
    recommendedBuild: 0,
    mandatoryFrom: null,
    expiresAt: null,
    offlineGraceHours: 0,
  );

  static M3UpdatePolicy parse(Object? value) {
    final map = m3Object(value, 'Update policy');
    m3ExactKeys(map, const {
      'playOnly',
      'minSupportedBuild',
      'recommendedBuild',
      'mandatoryFrom',
      'expiresAt',
      'offlineGraceHours',
    }, 'Update policy');
    if (m3Bool(map['playOnly'], 'Update playOnly') != true) {
      throw const FormatException('Updates must remain Play-only');
    }
    final min = m3IntRange(
      map['minSupportedBuild'],
      0,
      2100000000,
      'Minimum supported build',
    );
    final recommended = m3IntRange(
      map['recommendedBuild'],
      0,
      2100000000,
      'Recommended build',
    );
    if (recommended != 0 && recommended < min) {
      throw const FormatException(
        'Recommended build cannot be below the minimum',
      );
    }
    final mandatory = m3OptionalInt(
      map['mandatoryFrom'],
      1,
      4102444800,
      'Mandatory-from time',
    );
    final expires = m3OptionalInt(
      map['expiresAt'],
      1,
      4102444800,
      'Policy expiry',
    );
    if (mandatory != null && expires != null && expires <= mandatory) {
      throw const FormatException(
        'Update policy expires before it becomes mandatory',
      );
    }
    return M3UpdatePolicy(
      playOnly: true,
      minSupportedBuild: min,
      recommendedBuild: recommended,
      mandatoryFrom: mandatory == null
          ? null
          : DateTime.fromMillisecondsSinceEpoch(mandatory * 1000, isUtc: true),
      expiresAt: expires == null
          ? null
          : DateTime.fromMillisecondsSinceEpoch(expires * 1000, isUtc: true),
      offlineGraceHours: m3IntRange(
        map['offlineGraceHours'],
        0,
        168,
        'Offline grace hours',
      ),
    );
  }

  M3UpdateDecision evaluate({
    required int build,
    required String channel,
    required bool online,
    required DateTime now,
    DateTime? lastVerifiedAt,
  }) {
    if (!playOnly || channel != 'play') {
      return const M3UpdateDecision(
        required: false,
        optional: false,
        blocking: false,
        allowedLocal: true,
        inGrace: false,
        graceExpired: false,
        policyExpired: false,
        playOnly: true,
      );
    }
    final utc = now.toUtc();
    if (expiresAt != null && utc.isAfter(expiresAt!)) {
      return const M3UpdateDecision(
        required: false,
        optional: false,
        blocking: false,
        allowedLocal: true,
        inGrace: false,
        graceExpired: false,
        policyExpired: true,
        playOnly: true,
        reason: 'policy_expired',
      );
    }
    final belowFloor = build < minSupportedBuild;
    final belowRecommended = recommendedBuild > 0 && build < recommendedBuild;
    final mandatoryDue = mandatoryFrom == null || !utc.isBefore(mandatoryFrom!);
    final required = belowFloor && mandatoryDue;
    final optional =
        !required && (belowRecommended || (belowFloor && !mandatoryDue));
    final grace = Duration(hours: offlineGraceHours);
    final inGrace =
        required &&
        !online &&
        lastVerifiedAt != null &&
        utc.difference(lastVerifiedAt.toUtc()).abs() <= grace &&
        grace > Duration.zero;
    final graceExpired = required && !online && !inGrace;
    // Play-only updates: online/available builds block through the Play flow.
    // Offline always preserves local content; grace expiry only widens the
    // non-blocking offline notice and never deletes local data.
    final blocking = required && online;
    return M3UpdateDecision(
      required: required,
      optional: optional,
      blocking: blocking,
      allowedLocal: !blocking,
      inGrace: inGrace,
      graceExpired: graceExpired,
      policyExpired: false,
      playOnly: true,
      reason: required
          ? (online
                ? 'mandatory_update'
                : (inGrace ? 'offline_grace' : 'offline_grace_expired'))
          : (optional ? 'optional_update' : null),
    );
  }
}

class M3SearchSpec {
  const M3SearchSpec({required this.hiddenIds, required this.withdrawnIds});

  final Set<String> hiddenIds;
  final Set<String> withdrawnIds;

  static const defaults = M3SearchSpec(hiddenIds: {}, withdrawnIds: {});

  Set<String> get excludedIds => {...hiddenIds, ...withdrawnIds};

  static M3SearchSpec parse(Object? value) {
    final map = m3Object(value, 'Search gates');
    m3ExactKeys(map, const {'hiddenIds', 'withdrawnIds'}, 'Search gates');
    Set<String> parseList(String key) {
      final list = m3Array(map[key], 'Search $key');
      if (list.length > 500) {
        throw const FormatException('Search gate list exceeds quota');
      }
      final out = <String>{};
      for (final raw in list) {
        final id = m3String(raw, 'Search gate id', maxBytes: 120);
        if (!RegExp(r'^[A-Za-z0-9._:-]{1,120}$').hasMatch(id) || !out.add(id)) {
          throw const FormatException('Search gate id is invalid or repeated');
        }
      }
      return Set.unmodifiable(out);
    }

    return M3SearchSpec(
      hiddenIds: parseList('hiddenIds'),
      withdrawnIds: parseList('withdrawnIds'),
    );
  }
}

class M3RolloutSpec {
  const M3RolloutSpec({required this.campaign, required this.percent});

  final String campaign;
  final int percent;

  static const defaults = M3RolloutSpec(campaign: 'global', percent: 100);

  static M3RolloutSpec parse(Object? value) {
    final map = m3Object(value, 'Rollout');
    m3ExactKeys(map, const {'campaign', 'percent'}, 'Rollout');
    final campaign = m3String(
      map['campaign'],
      'Rollout campaign',
      maxBytes: 64,
    );
    if (!RegExp(r'^[A-Za-z0-9._-]{3,64}$').hasMatch(campaign)) {
      throw const FormatException('Rollout campaign id is invalid');
    }
    return M3RolloutSpec(
      campaign: campaign,
      percent: m3IntRange(map['percent'], 0, 100, 'Rollout percent'),
    );
  }

  bool eligible(String installId) =>
      m3CohortEligible(installId, campaign, percent);
}

class M3RuntimeConfig {
  M3RuntimeConfig({
    required this.generation,
    required this.preview,
    required this.design,
    required this.home,
    required this.features,
    required this.updatePolicy,
    required this.search,
    required this.rollout,
    this.campaigns = const [],
    this.layouts = const {},
    this.navigation,
    this.style = const M3Style(),
    this.words = const {},
    this.looks = const {},
  });

  final int generation;
  final bool preview;
  final M3DesignSpec design;
  final M3HomeSpec home;
  final M3FeatureSpec features;
  final M3UpdatePolicy updatePolicy;
  final M3SearchSpec search;
  final M3RolloutSpec rollout;
  final List<M3Campaign> campaigns;

  /// Screens with an arrangement of their own (M5-06).
  final Map<M3Screen, List<M3Block>> layouts;

  /// Null for the tabs this build came with.
  final M3Navigation? navigation;

  /// How the app draws its shared parts, and the owner's words (M5-07).
  final M3Style style;
  final Map<AppWord, Map<String, String>> words;

  /// The launcher icon and widget look of a campaign, by its id (M7-07).
  final Map<String, SeasonLook> looks;

  /// This configuration with an open campaign laid over it: its pictures in the
  /// ordinary slots and its own order of Home, if it has one.
  M3RuntimeConfig withCampaign({
    required Map<String, M3ArtworkRef> artwork,
    required List<M3Block>? layout,
  }) => M3RuntimeConfig(
    generation: generation,
    preview: preview,
    design: artwork.isEmpty ? design : design.withArtwork(artwork),
    home: home,
    features: features,
    updatePolicy: updatePolicy,
    search: search,
    rollout: rollout,
    campaigns: campaigns,
    layouts: layout == null ? layouts : {...layouts, M3Screen.home: layout},
    navigation: navigation,
    style: style,
    words: words,
    looks: looks,
  );

  static M3RuntimeConfig? _bundled;

  static M3RuntimeConfig get bundled => _bundled ??= _buildBundled();

  static M3RuntimeConfig _buildBundled() {
    final profiles = <String, Map<String, Color>>{
      for (final entry in BrandColors.palettes.entries)
        entry.key: Map.unmodifiable(entry.value),
    };
    final paletteTheme = DesignPaletteTheme(
      nameAr: 'الافتراضي',
      nameEn: 'Default',
      baseProfile: 'regular-light',
      profiles: profiles,
    );
    final darkPaletteTheme = DesignPaletteTheme(
      nameAr: 'الافتراضي',
      nameEn: 'Default',
      baseProfile: 'regular-dark',
      profiles: profiles,
    );
    final artwork = M3ArtworkSet({
      for (final slot in m3ArtworkSlots)
        slot: M3ArtworkRef.bundled(m3ArtworkFallbacks[slot]!),
    });
    return M3RuntimeConfig(
      generation: 0,
      preview: false,
      design: M3DesignSpec(
        enabled: false,
        pairId: 'compiled-default',
        nameAr: 'الافتراضي',
        nameEn: 'Default',
        runtime: DesignRuntimeConfig(
          enabled: false,
          light: paletteTheme,
          dark: darkPaletteTheme,
          tokens: DesignTokens.defaults,
          useBundledHighContrast: true,
        ),
        artwork: artwork,
        splash: const M3SplashSpec(
          durationMs: 1800,
          skippable: true,
          transition: 'fade',
        ),
        loader: const M3LoaderSpec(enabled: false, style: 'orbit'),
      ),
      home: M3HomeSpec.defaults,
      features: M3FeatureSpec.defaults,
      updatePolicy: M3UpdatePolicy.defaults,
      search: M3SearchSpec.defaults,
      rollout: M3RolloutSpec.defaults,
    );
  }

  static M3RuntimeConfig fromPayload(
    Map<String, Object?> payload, {
    required DateTime now,
  }) {
    final schema = payload['schemaVersion'];
    if (schema is! int ||
        schema < 1 ||
        schema > m3SchemaVersion ||
        payload['kind'] != 'madar-config') {
      throw const FormatException('Unsupported configuration payload schema');
    }
    m3ExactKeys(payload, {
      'schemaVersion',
      'kind',
      'generation',
      'preview',
      'design',
      'appearance',
      'home',
      'features',
      'updatePolicy',
      'search',
      'rollout',
      if (schema >= 2) ...[
        'campaigns',
        'layouts',
        'navigation',
        'style',
        'words',
      ],
      if (schema >= 3) 'looks',
    }, 'Payload');
    final generation = m3IntRange(
      payload['generation'],
      0,
      2100000000,
      'Payload generation',
    );
    final preview = m3Bool(payload['preview'], 'Payload preview');
    final design = M3DesignSpec.parse(payload, now: now);
    final home = M3HomeSpec.parse(payload['home'], allowPreviewTabs: preview);
    final features = M3FeatureSpec.parse(payload['features']);
    final updatePolicy = M3UpdatePolicy.parse(payload['updatePolicy']);
    final search = M3SearchSpec.parse(payload['search']);
    final rollout = M3RolloutSpec.parse(payload['rollout']);
    final pictures = M3PictureReader();
    return M3RuntimeConfig(
      generation: generation,
      preview: preview,
      design: design,
      home: home,
      features: features,
      updatePolicy: updatePolicy,
      search: search,
      rollout: rollout,
      campaigns: schema >= 2
          ? M3Campaign.parseAll(payload['campaigns'], pictures)
          : const [],
      layouts: schema >= 2
          ? m3ParseLayouts(payload['layouts'], pictures)
          : const {},
      navigation: schema >= 2
          ? M3Navigation.parse(payload['navigation'])
          : null,
      style: schema >= 2
          ? M3Style.parse(payload['style'], pictures)
          : const M3Style(),
      words: schema >= 2 ? m3ParseWords(payload['words']) : const {},
      looks: schema >= 3 ? m3ParseLooks(payload['looks']) : const {},
    );
  }

  bool isFeatureEnabled(
    String feature, {
    required M3ClientContext context,
    required DateTime now,
    required String installId,
    String path = '',
  }) => features.isFeatureEnabled(
    feature,
    context: context,
    now: now,
    installId: installId,
    path: path,
  );

  bool isRouteAllowed(
    String path, {
    required M3ClientContext context,
    required DateTime now,
    required String installId,
  }) => features.isRouteEnabled(
    path,
    context: context,
    now: now,
    installId: installId,
  );

  M3MaintenanceRule? maintenanceFor({
    String? feature,
    String path = '',
    required M3ClientContext context,
    required DateTime now,
    required String installId,
  }) => features.activeMaintenance(
    context: context,
    now: now,
    installId: installId,
    feature: feature,
    path: path,
  );
}

class M3VerifiedEnvelope {
  const M3VerifiedEnvelope({
    required this.manifest,
    required this.payload,
    required this.config,
    required this.rawJson,
    required this.keyId,
  });

  final Map<String, Object?> manifest;
  final Map<String, Object?> payload;
  final M3RuntimeConfig config;
  final String rawJson;
  final String? keyId;
}

/// Independent signed manifest resolver. It verifies the envelope before any
/// payload field is trusted and never consumes remote keys or code.
abstract final class M3EnvelopeVerifier {
  static M3VerifiedEnvelope verifyJson(
    String rawJson, {
    required M3KeyRegistry keys,
    required M3ClientContext context,
    required int maxGeneration,
    bool allowPreview = false,
    DateTime? now,
  }) {
    if (rawJson.isEmpty || rawJson.length > 600000) {
      throw const FormatException(
        'Configuration envelope is empty or too large',
      );
    }
    final decoded = jsonDecode(rawJson);
    return verifyMap(
      m3Object(decoded, 'Envelope'),
      rawJson: rawJson,
      keys: keys,
      context: context,
      maxGeneration: maxGeneration,
      allowPreview: allowPreview,
      now: now,
    );
  }

  static M3VerifiedEnvelope verifyMap(
    Map<String, Object?> envelope, {
    required String rawJson,
    required M3KeyRegistry keys,
    required M3ClientContext context,
    required int maxGeneration,
    bool allowPreview = false,
    DateTime? now,
  }) {
    final at = (now ?? DateTime.now()).toUtc();
    final preview = envelope['preview'] == true;
    m3ExactKeys(
      envelope,
      envelope.containsKey('preview')
          ? const {'version', 'preview', 'manifest', 'payload', 'signature'}
          : const {'version', 'manifest', 'payload', 'signature'},
      'Envelope',
    );
    if (envelope['version'] != 1) {
      throw const FormatException('Unsupported envelope version');
    }
    if (preview && !allowPreview) {
      throw const FormatException(
        'Preview envelopes are not accepted as published configuration',
      );
    }
    final manifest = m3Object(envelope['manifest'], 'Manifest');
    final payload = m3Object(envelope['payload'], 'Payload');
    final previewManifest = manifest['preview'] == true;
    if (previewManifest != preview) {
      throw const FormatException(
        'Preview flags disagree between envelope and manifest',
      );
    }
    final manifestKeys = preview
        ? const {
            'schemaVersion',
            'kind',
            'preview',
            'generation',
            'renderer',
            'requiredCapabilities',
            'payloadSha256',
            'issuedAt',
            'expiresAt',
            'draftRevision',
          }
        : const {
            'schemaVersion',
            'kind',
            'preview',
            'generation',
            'channel',
            'platform',
            'renderer',
            'minAppBuild',
            'maxAppBuild',
            'requiredCapabilities',
            'payloadSha256',
            'issuedAt',
            'expiresAt',
            'keyId',
            'algorithm',
          };
    m3ExactKeys(manifest, manifestKeys, 'Manifest');
    // The payload below says which schemas this build reads.
    if (manifest['schemaVersion'] != payload['schemaVersion'] ||
        manifest['kind'] != 'madar-config-manifest') {
      throw const FormatException('Unsupported manifest schema');
    }
    final generation = m3IntRange(
      manifest['generation'],
      0,
      2100000000,
      'Manifest generation',
    );
    if (!preview) {
      if (generation < 1 || generation <= maxGeneration) {
        throw FormatException(
          'Configuration replay or lower generation rejected ($generation <= $maxGeneration)',
        );
      }
    } else if (generation != 0) {
      throw const FormatException('Preview generation must be zero');
    }
    if (manifest['renderer'] != context.renderer) {
      throw const FormatException('Configuration targets another renderer');
    }
    if (!preview) {
      if (manifest['algorithm'] != 'RS256') {
        throw const FormatException('Unsupported signing algorithm');
      }
      if (manifest['platform'] != context.platform ||
          manifest['channel'] != context.channel) {
        throw const FormatException(
          'Configuration targets another platform or channel',
        );
      }
      if (!m3ReleaseChannels.contains(manifest['channel']) ||
          !m3ReleasePlatforms.contains(manifest['platform'])) {
        throw const FormatException('Manifest channel or platform is unknown');
      }
      final minBuild = m3IntRange(
        manifest['minAppBuild'],
        0,
        2100000000,
        'Minimum app build',
      );
      final maxBuild = m3OptionalInt(
        manifest['maxAppBuild'],
        0,
        2100000000,
        'Maximum app build',
      );
      if (context.build < minBuild ||
          (maxBuild != null && context.build > maxBuild)) {
        throw const FormatException(
          'Installed build is outside the manifest compatibility range',
        );
      }
    }
    final requiredCapabilities = m3Array(
      manifest['requiredCapabilities'],
      'Required capabilities',
    ).map((item) => m3String(item, 'Capability', maxBytes: 80)).toSet();
    if (!m3SupportedCapabilities.containsAll(requiredCapabilities)) {
      throw const FormatException(
        'Configuration requires an unknown renderer capability',
      );
    }
    if (!context.capabilities.containsAll(requiredCapabilities)) {
      throw const FormatException(
        'Installed build lacks a required capability',
      );
    }
    if (!requiredCapabilities.contains('renderer-flutter-v1')) {
      throw const FormatException(
        'Manifest does not declare a renderer capability',
      );
    }
    if (preview && !requiredCapabilities.contains('preview-tab-order-v1')) {
      throw const FormatException(
        'Preview manifest must declare the preview tab-order capability',
      );
    }
    final payloadHash = m3String(
      manifest['payloadSha256'],
      'Payload digest',
      maxBytes: 64,
    );
    if (!RegExp(r'^[0-9a-f]{64}$').hasMatch(payloadHash)) {
      throw const FormatException('Payload digest is invalid');
    }
    final issuedAt = m3IntRange(
      manifest['issuedAt'],
      1,
      4102444800,
      'Manifest issuedAt',
    );
    final expiresAt = m3OptionalInt(
      manifest['expiresAt'],
      1,
      4102444800,
      'Manifest expiresAt',
    );
    if (expiresAt != null && at.millisecondsSinceEpoch ~/ 1000 > expiresAt) {
      throw const FormatException('Configuration has expired');
    }
    if (at.millisecondsSinceEpoch ~/ 1000 + 300 < issuedAt) {
      throw const FormatException('Configuration is issued in the future');
    }
    String? keyId;
    final signature = envelope['signature'];
    if (preview) {
      if (signature != null) {
        throw const FormatException(
          'Preview must not carry a release signature',
        );
      }
      final draftRevision = m3IntRange(
        manifest['draftRevision'],
        1,
        2100000000,
        'Preview draft revision',
      );
      if (draftRevision < 1) {
        throw const FormatException('Invalid preview revision');
      }
    } else {
      keyId = m3String(manifest['keyId'], 'Manifest keyId', maxBytes: 64);
      final sig = m3String(signature, 'Signature', maxBytes: 4096);
      final canonicalManifest = M3CanonicalJson.encode(manifest);
      if (!keys.verify(
        keyId: keyId,
        message: canonicalManifest,
        signatureBase64: sig,
        channel: context.channel,
        now: at,
      )) {
        throw const M3SignatureException(
          'Manifest signature is not valid for a pinned key',
        );
      }
    }
    final computedPayloadHash = M3CanonicalJson.sha256Hex(payload);
    if (computedPayloadHash != payloadHash) {
      throw const FormatException(
        'Payload digest does not match the signed manifest',
      );
    }
    final config = M3RuntimeConfig.fromPayload(payload, now: at);
    if (config.generation != generation || config.preview != preview) {
      throw const FormatException(
        'Payload generation or preview flag does not match the manifest',
      );
    }
    return M3VerifiedEnvelope(
      manifest: manifest,
      payload: payload,
      config: config,
      rawJson: rawJson,
      keyId: keyId,
    );
  }
}
