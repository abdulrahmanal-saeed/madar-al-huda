import 'dart:typed_data';

import 'package:material_ui/material_ui.dart'
    show Alignment, AssetImage, Color, ImageProvider, MemoryImage;

import '../theme/brand_season.dart';
import 'campaign_schedule.dart';
import 'm3_asset_validation.dart';
import 'm3_config.dart';
import 'm3_design.dart';
import 'm3_parse.dart';

/// Campaigns of the signed configuration (M5-05, schema 2). They arrive before
/// their season; this device opens and closes them at its own midnight and
/// needs no connection for either. `hosting/admin/campaigns.php` writes them.
const m3CampaignSlots = [
  'logoLight',
  'logoDark',
  'splashLight',
  'splashDark',
  'garlandLight',
  'garlandDark',
  'backgroundLight',
  'backgroundDark',
];

const m3CampaignBundledArtwork = {
  'assets/brand/ramadan-top-garland-light.png',
  'assets/brand/ramadan-top-garland-dark.png',
  'assets/brand/ramadan-screen-background-light.png',
  'assets/brand/ramadan-screen-background-dark.png',
  'assets/brand/eid-top-garland-light.png',
  'assets/brand/eid-top-garland-dark.png',
  'assets/brand/eid-screen-background-light.png',
  'assets/brand/eid-screen-background-dark.png',
};

const _crops = {
  'center': Alignment.center,
  'top': Alignment.topCenter,
  'bottom': Alignment.bottomCenter,
  'left': Alignment.centerLeft,
  'right': Alignment.centerRight,
};

/// A picture and, when it is a remote one, the name its bytes are kept under.
class M3CampaignPicture {
  const M3CampaignPicture(this.ref, this.key);

  final M3ArtworkRef ref;
  final String? key;

  /// Null while the bytes are missing or damaged: the caller then shows what it
  /// would show without this picture.
  ImageProvider? image(Map<String, Uint8List> artwork) {
    if (key == null) return AssetImage(ref.asset!);
    final bytes = artwork[key];
    return bytes != null &&
            m3ValidateArtworkBytes(bytes, sha256: ref.sha256!).ok
        ? MemoryImage(bytes)
        : null;
  }
}

class M3CampaignBanner {
  const M3CampaignBanner({
    required this.id,
    required this.titleAr,
    required this.titleEn,
    required this.bodyAr,
    required this.bodyEn,
    required this.picture,
    required this.crop,
    required this.route,
  });

  final String id;
  final String titleAr;
  final String titleEn;
  final String bodyAr;
  final String bodyEn;
  final M3CampaignPicture? picture;
  final Alignment crop;
  final String route;
}

class M3Campaign {
  const M3Campaign({
    required this.id,
    required this.season,
    required this.priority,
    required this.window,
    required this.lightColors,
    required this.darkColors,
    required this.artwork,
    required this.greetingAr,
    required this.greetingEn,
    required this.banners,
    required this.sections,
  });

  final String id;

  /// The built-in look this campaign starts from.
  final BrandSeason season;
  final int priority;
  final CampaignWindow window;
  final Map<String, Color>? lightColors;
  final Map<String, Color>? darkColors;
  final Map<String, M3CampaignPicture> artwork;
  final String greetingAr;
  final String greetingEn;
  final List<M3CampaignBanner> banners;
  final List<M3HomeSection>? sections;

  Iterable<M3CampaignPicture> get pictures => [
    ...artwork.values,
    for (final banner in banners) ?banner.picture,
  ];

  static List<M3Campaign> parseAll(Object? value) {
    final raw = m3Array(value, 'Campaigns');
    if (raw.length > 8) throw const FormatException('Too many campaigns');
    final remote = <String>{};
    M3CampaignPicture picture(Object? value, String label) {
      final map = m3Object(value, label);
      if (map['kind'] == 'bundled' &&
          m3CampaignBundledArtwork.contains(map['asset'])) {
        m3ExactKeys(map, const {'kind', 'asset'}, label);
        return M3CampaignPicture(
          M3ArtworkRef.bundled(map['asset']! as String),
          null,
        );
      }
      final ref = m3ParseArtworkRef(value, label);
      if (!ref.isRemote) return M3CampaignPicture(ref, null);
      final key = m3CampaignArtworkKey(ref.sha256!);
      remote.add(key);
      return M3CampaignPicture(ref, key);
    }

    final out = [for (final item in raw) _parse(item, picture)];
    if (remote.length > m3MaxCampaignSlots) {
      throw const FormatException('Campaign pictures exceed quota');
    }
    if ({for (final campaign in out) campaign.id}.length != out.length) {
      throw const FormatException('Campaign id is repeated');
    }
    return List.unmodifiable(out);
  }

  static M3Campaign _parse(
    Object? value,
    M3CampaignPicture Function(Object?, String) picture,
  ) {
    final map = m3Object(value, 'Campaign');
    m3ExactKeys(map, const {
      'id',
      'name',
      'template',
      'look',
      'priority',
      'window',
      'colors',
      'artwork',
      'greeting',
      'banners',
      'sections',
    }, 'Campaign');
    final id = m3String(map['id'], 'Campaign id', maxBytes: 48);
    if (!RegExp(r'^[a-z0-9][a-z0-9-]{2,47}$').hasMatch(id)) {
      throw const FormatException('Campaign id is invalid');
    }
    m3Bilingual(map['name'], 'Campaign name', 120);
    m3String(map['template'], 'Campaign template', maxBytes: 20);
    final season = BrandSeason.values.asNameMap()[map['look']];
    if (season == null) throw const FormatException('Campaign look is unknown');
    final window = CampaignWindow.parse(map['window']);
    if (window == null) {
      throw const FormatException('Campaign window is unknown');
    }
    final artwork = m3Object(map['artwork'], 'Campaign artwork');
    m3ExactKeys(artwork, m3CampaignSlots.toSet(), 'Campaign artwork');
    final greeting = m3Bilingual(
      map['greeting'],
      'Campaign greeting',
      120,
      required: false,
    );
    final banners = m3Array(map['banners'], 'Campaign banners');
    if (banners.length > 5) {
      throw const FormatException('Campaign banners exceed quota');
    }
    Map<String, Color>? light;
    Map<String, Color>? dark;
    if (map['colors'] != null) {
      final colors = m3Object(map['colors'], 'Campaign colours');
      m3ExactKeys(colors, const {'light', 'dark'}, 'Campaign colours');
      light = m3ParsePalette(colors['light'], 'Campaign light palette');
      dark = m3ParsePalette(colors['dark'], 'Campaign dark palette');
    }
    return M3Campaign(
      id: id,
      season: season,
      priority: m3IntRange(map['priority'], 1, 99, 'Campaign priority'),
      window: window,
      lightColors: light,
      darkColors: dark,
      artwork: {
        for (final slot in m3CampaignSlots)
          if (artwork[slot] != null)
            slot: picture(artwork[slot], 'Campaign $slot'),
      },
      greetingAr: greeting['ar']!,
      greetingEn: greeting['en']!,
      banners: [for (final item in banners) _banner(item, picture)],
      sections: map['sections'] == null
          ? null
          : m3ParseHomeSections(map['sections']),
    );
  }

  static M3CampaignBanner _banner(
    Object? value,
    M3CampaignPicture Function(Object?, String) picture,
  ) {
    final map = m3Object(value, 'Campaign banner');
    m3ExactKeys(map, const {
      'id',
      'title',
      'body',
      'asset',
      'crop',
      'route',
    }, 'Campaign banner');
    final title = m3Bilingual(map['title'], 'Campaign banner title', 160);
    final body = m3Bilingual(
      map['body'],
      'Campaign banner body',
      480,
      required: false,
    );
    final crop = _crops[map['crop']];
    if (crop == null) throw const FormatException('Campaign crop is unknown');
    final route = m3String(map['route'], 'Campaign route', maxBytes: 200);
    if (!m3IsKnownRoute(route)) {
      throw const FormatException('Campaign banner targets no known screen');
    }
    return M3CampaignBanner(
      id: m3String(map['id'], 'Campaign banner id', maxBytes: 32),
      titleAr: title['ar']!,
      titleEn: title['en']!,
      bodyAr: body['ar']!,
      bodyEn: body['en']!,
      picture: map['asset'] == null
          ? null
          : picture(map['asset'], 'Campaign banner'),
      crop: crop,
      route: route,
    );
  }
}
