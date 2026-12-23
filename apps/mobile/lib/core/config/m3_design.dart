import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../theme/brand_colors.dart';
import '../theme/design_contract.dart';
import 'm3_parse.dart';

const m3ThemeProfiles = [
  'regular-light',
  'regular-dark',
  'ramadan-light',
  'ramadan-dark',
  'eid-light',
  'eid-dark',
];

const m3BundledArtworkAllowList = {
  'assets/brand/logo-light.png',
  'assets/brand/logo-dark.png',
  'assets/brand/wordmark-light.png',
  'assets/brand/wordmark-dark.png',
  'assets/brand/splash-light.png',
  'assets/brand/splash-dark.png',
  'assets/brand/splash-ayah-light.png',
  'assets/brand/splash-ayah-dark.png',
  'assets/brand/loader-emblem.png',
  'assets/brand/loader-orbit.png',
  'assets/brand/ramadan-logo-light.png',
  'assets/brand/ramadan-logo-dark.png',
  'assets/brand/eid-logo-light.png',
  'assets/brand/eid-logo-dark.png',
  'assets/brand/ramadan-splash-light.png',
  'assets/brand/ramadan-splash-dark.png',
  'assets/brand/eid-splash-light.png',
  'assets/brand/eid-splash-dark.png',
  'assets/images/kaaba.webp',
  'assets/images/location_pin.webp',
};

const m3ArtworkSlots = [
  'logoLight',
  'logoDark',
  'wordmarkLight',
  'wordmarkDark',
  'splashLight',
  'splashDark',
  'ayahLight',
  'ayahDark',
  'emblem',
  'orbit',
];

const m3ArtworkFallbacks = {
  'logoLight': 'assets/brand/logo-light.png',
  'logoDark': 'assets/brand/logo-dark.png',
  'wordmarkLight': 'assets/brand/wordmark-light.png',
  'wordmarkDark': 'assets/brand/wordmark-dark.png',
  'splashLight': 'assets/brand/splash-light.png',
  'splashDark': 'assets/brand/splash-dark.png',
  'ayahLight': 'assets/brand/splash-ayah-light.png',
  'ayahDark': 'assets/brand/splash-ayah-dark.png',
  'emblem': 'assets/brand/loader-emblem.png',
  'orbit': 'assets/brand/loader-orbit.png',
};

const m3AllowedFonts = {
  'IBMPlexSansArabic',
  'NotoKufiArabic',
  'NotoNaskhArabic',
  'ReemKufi',
  'Amiri',
  'AmiriQuran',
  'NotoSansArabic',
};

const m3AllowedThemeFonts = {
  'IBM Plex Sans Arabic',
  'Reem Kufi',
  'Amiri Quran',
  'Amiri',
};

const _themeDocKeys = {
  'schemaVersion',
  'name',
  'tagline',
  'baseProfile',
  'radius',
  'textScale',
  'colors',
  'typography',
  'icon',
  'approvals',
  'palettes',
  'paletteContrastPairs',
  'readingPapers',
  'assets',
  'provenance',
  'rights',
};

class M3ArtworkRef {
  const M3ArtworkRef.bundled(this.asset)
    : kind = 'bundled',
      url = null,
      sha256 = null;

  const M3ArtworkRef.remote({required this.url, required this.sha256})
    : kind = 'https',
      asset = null;

  final String kind;
  final String? asset;
  final String? url;
  final String? sha256;

  bool get isRemote => kind == 'https';
}

class M3ArtworkSet {
  M3ArtworkSet(this.bySlot);

  factory M3ArtworkSet.fromJson(Object? value) {
    final map = m3Object(value, 'Artwork');
    m3ExactKeys(map, m3ArtworkSlots.toSet(), 'Artwork');
    return M3ArtworkSet({
      for (final slot in m3ArtworkSlots)
        slot: m3ParseArtworkRef(map[slot], 'Artwork $slot'),
    });
  }

  final Map<String, M3ArtworkRef> bySlot;

  M3ArtworkRef ref(String slot) =>
      bySlot[slot] ??
      M3ArtworkRef.bundled(
        m3ArtworkFallbacks[slot] ?? m3ArtworkFallbacks['logoLight']!,
      );

  String fallbackAsset(String slot) =>
      m3ArtworkFallbacks[slot] ?? m3ArtworkFallbacks['logoLight']!;
}

M3ArtworkRef m3ParseArtworkRef(Object? value, String label) {
  final map = m3Object(value, label);
  final kind = map['kind'];
  if (kind == 'bundled') {
    m3ExactKeys(map, const {'kind', 'asset'}, label);
    final asset = m3String(map['asset'], '$label asset', maxBytes: 200);
    if (!m3BundledArtworkAllowList.contains(asset)) {
      throw FormatException('$label is not an approved bundled asset');
    }
    return M3ArtworkRef.bundled(asset);
  }
  if (kind == 'https') {
    m3ExactKeys(map, const {'kind', 'url', 'sha256'}, label);
    final raw = m3String(map['url'], '$label url', maxBytes: 512);
    final sha = m3String(map['sha256'], '$label sha256', maxBytes: 64);
    if (!RegExp(r'^[0-9a-f]{64}$').hasMatch(sha)) {
      throw FormatException('$label needs a lowercase SHA-256');
    }
    final uri = Uri.tryParse(raw);
    if (uri == null ||
        raw.contains(RegExp(r'[\x00-\x20\x7f]')) ||
        uri.scheme != 'https' ||
        uri.host.toLowerCase() != 'quran.abdulrahmanalsaeed.com' ||
        uri.userInfo.isNotEmpty ||
        uri.hasQuery ||
        uri.hasFragment) {
      throw FormatException('$label uses a non-approved host');
    }
    if (!RegExp(
          r'^/(madar-web|uploads/m3)/[A-Za-z0-9._/-]+\.(?:png|webp|jpe?g)$',
        ).hasMatch(uri.path) ||
        uri.path.contains('..')) {
      throw FormatException('$label path is not approved');
    }
    return M3ArtworkRef.remote(url: raw, sha256: sha);
  }
  throw FormatException('$label has an unsupported kind');
}

String _parseColorHex(Object? value, String role, String label) {
  if (value is! String) throw FormatException('$label.$role must be a colour');
  final allowAlpha = role == 'outlineVariant' || role == 'surfaceTint';
  final pattern = allowAlpha
      ? RegExp(r'^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$')
      : RegExp(r'^#[0-9A-Fa-f]{6}$');
  if (!pattern.hasMatch(value)) {
    throw FormatException('$label.$role has an invalid colour');
  }
  return value.toUpperCase();
}

double _contrast(Color a, Color b) {
  final first = a.computeLuminance();
  final second = b.computeLuminance();
  return (math.max(first, second) + 0.05) / (math.min(first, second) + 0.05);
}

(Map<String, Color>, Map<String, String>) _parsePalette(
  Object? value,
  String profile,
) {
  final expectedRoles = BrandColors.palettes['regular-light']!.keys.toSet();
  final palette = m3Object(value, 'Theme palette $profile');
  if (palette.keys.toSet().length != expectedRoles.length ||
      !palette.keys.toSet().containsAll(expectedRoles)) {
    throw FormatException('Theme palette $profile must keep 38 roles');
  }
  final colors = <String, Color>{};
  final hex = <String, String>{};
  for (final role in expectedRoles) {
    final normalized = _parseColorHex(palette[role], role, 'Theme $profile');
    hex[role] = normalized;
    final raw = int.parse(normalized.substring(1), radix: 16);
    colors[role] = Color(normalized.length == 9 ? raw : 0xFF000000 | raw);
  }
  for (final pair in BrandColors.contrastPairs) {
    if (_contrast(colors[pair.$1]!, colors[pair.$2]!) < 4.5) {
      throw FormatException(
        'Theme $profile fails contrast for ${pair.$1}/${pair.$2}',
      );
    }
  }
  return (colors, hex);
}

/// A complete, readable palette of a campaign.
Map<String, Color> m3ParsePalette(Object? value, String label) =>
    _parsePalette(value, label).$1;

class M3ThemeDocument {
  M3ThemeDocument({
    required this.nameAr,
    required this.nameEn,
    required this.baseProfile,
    required this.profiles,
    required this.colorHex,
  });

  final String nameAr;
  final String nameEn;
  final String baseProfile;
  final Map<String, Map<String, Color>> profiles;
  final Map<String, Map<String, String>> colorHex;

  static M3ThemeDocument parse(
    Object? value, {
    required bool dark,
    required DateTime now,
  }) {
    final map = m3Object(value, 'Theme document');
    m3ExactKeys(map, _themeDocKeys, 'Theme document');
    if (map['schemaVersion'] != 1) {
      throw const FormatException('Unsupported theme document schema');
    }
    final name = m3Bilingual(map['name'], 'Theme name', 120);
    m3Bilingual(map['tagline'], 'Theme tagline', 300, required: false);
    final baseProfile = m3String(map['baseProfile'], 'Theme baseProfile');
    if (dark
        ? !baseProfile.endsWith('-dark')
        : !baseProfile.endsWith('-light')) {
      throw const FormatException(
        'Theme brightness does not match its side of the pair',
      );
    }
    m3IntRange(map['radius'], 4, 32, 'Theme radius');
    m3IntRange(map['textScale'], 90, 125, 'Theme textScale');
    final typography = m3Object(map['typography'], 'Theme typography');
    for (final key in const [
      'uiArabic',
      'uiEnglish',
      'wordmark',
      'headings',
      'quran',
      'hadith',
      'dedication',
    ]) {
      final font = m3String(typography[key], 'Theme font $key', maxBytes: 80);
      if (!m3AllowedThemeFonts.contains(font)) {
        throw FormatException('Theme font $key is not bundled');
      }
    }
    if (typography['license'] != 'OFL-1.1') {
      throw const FormatException('Theme font licence is invalid');
    }
    final rights = m3Object(map['rights'], 'Theme rights');
    m3ExactKeys(rights, const {'status', 'expiresAt', 'note'}, 'Theme rights');
    final status = rights['status'];
    if (status != 'internal_draft' &&
        status != 'cleared' &&
        status != 'pending') {
      throw const FormatException('Theme rights status is invalid');
    }
    final expires = m3OptionalInt(
      rights['expiresAt'],
      1,
      4102444800,
      'Theme rights expiry',
    );
    if (expires != null && expires <= now.millisecondsSinceEpoch ~/ 1000) {
      throw const FormatException('Theme rights have expired');
    }
    final palettes = m3Object(map['palettes'], 'Theme palettes');
    if (palettes.keys.toSet().length != m3ThemeProfiles.length ||
        !palettes.keys.toSet().containsAll(m3ThemeProfiles)) {
      throw const FormatException('Theme must keep six palette profiles');
    }
    final profiles = <String, Map<String, Color>>{};
    final hexProfiles = <String, Map<String, String>>{};
    for (final profile in m3ThemeProfiles) {
      final (colors, hex) = _parsePalette(palettes[profile], profile);
      profiles[profile] = colors;
      hexProfiles[profile] = hex;
    }
    return M3ThemeDocument(
      nameAr: name['ar']!,
      nameEn: name['en']!,
      baseProfile: baseProfile,
      profiles: Map.unmodifiable(profiles),
      colorHex: Map.unmodifiable(hexProfiles),
    );
  }
}

class M3SplashSpec {
  const M3SplashSpec({
    required this.durationMs,
    required this.skippable,
    required this.transition,
  });

  final int durationMs;
  final bool skippable;
  final String transition;

  Duration get duration => Duration(milliseconds: durationMs);
}

class M3LoaderSpec {
  const M3LoaderSpec({required this.enabled, required this.style});

  final bool enabled;
  final String style;
}

M3SplashSpec _parseSplash(Object? value) {
  final map = m3Object(value, 'Splash');
  m3ExactKeys(map, const {'durationMs', 'skippable', 'transition'}, 'Splash');
  final duration = m3IntRange(map['durationMs'], 0, 1800, 'Splash duration');
  if (m3Bool(map['skippable'], 'Splash skippable') != true) {
    throw const FormatException('Flutter splash must always be skippable');
  }
  final transition = m3String(map['transition'], 'Splash transition');
  if (transition != 'fade' && transition != 'none') {
    throw const FormatException('Unknown splash transition');
  }
  return M3SplashSpec(
    durationMs: duration,
    skippable: true,
    transition: transition,
  );
}

M3LoaderSpec _parseLoader(Object? value) {
  final map = m3Object(value, 'Loader');
  m3ExactKeys(map, const {'enabled', 'style'}, 'Loader');
  final style = m3String(map['style'], 'Loader style');
  if (style != 'orbit' && style != 'static') {
    throw const FormatException('Unknown loader style');
  }
  return M3LoaderSpec(
    enabled: m3Bool(map['enabled'], 'Loader enabled'),
    style: style,
  );
}

DesignTokens _parseTokens(Object? value) {
  final map = m3Object(value, 'Design tokens');
  m3ExactKeys(map, const {
    'baseTextScale',
    'typography',
    'radii',
    'spacing',
    'components',
    'highContrast',
  }, 'Design tokens');
  final base = m3IntRange(map['baseTextScale'], 90, 125, 'Base text scale');
  final typo = m3Object(map['typography'], 'Typography');
  m3ExactKeys(typo, const {
    'uiFont',
    'headingFont',
    'displayFont',
    'quranFont',
    'readingFont',
    'sizes',
    'weights',
    'lineHeights',
  }, 'Typography');
  String font(String key) {
    final name = m3String(typo[key], 'Typography $key', maxBytes: 64);
    if (!m3AllowedFonts.contains(name)) {
      throw FormatException('Typography $key is not a bundled font');
    }
    return name;
  }

  final sizes = m3Object(typo['sizes'], 'Typography sizes');
  m3ExactKeys(sizes, const {'body', 'title', 'label'}, 'Typography sizes');
  final weights = m3Object(typo['weights'], 'Typography weights');
  m3ExactKeys(weights, const {'body', 'title', 'label'}, 'Typography weights');
  final heights = m3Object(typo['lineHeights'], 'Typography lineHeights');
  m3ExactKeys(heights, const {
    'body',
    'title',
    'label',
  }, 'Typography lineHeights');
  FontWeight weight(String key) {
    const allowed = {400, 500, 600, 700};
    final raw = weights[key];
    if (raw is! int || !allowed.contains(raw)) {
      throw FormatException('Typography weight $key is not bundled');
    }
    return FontWeight.values[(raw ~/ 100) - 1];
  }

  final radii = m3Object(map['radii'], 'Radii');
  m3ExactKeys(radii, const {
    'card',
    'button',
    'input',
    'sheet',
    'dialog',
    'chip',
  }, 'Radii');
  final spacing = m3Object(map['spacing'], 'Spacing');
  m3ExactKeys(spacing, const {'scale', 'density'}, 'Spacing');
  final density = m3String(spacing['density'], 'Spacing density');
  if (density != 'compact' &&
      density != 'standard' &&
      density != 'comfortable') {
    throw const FormatException('Unknown spacing density');
  }
  final components = m3Object(map['components'], 'Components');
  m3ExactKeys(components, const {
    'cardStyle',
    'buttonStyle',
    'alignment',
    'iconSize',
  }, 'Components');
  final cardStyle = m3String(components['cardStyle'], 'Card style');
  final buttonStyle = m3String(components['buttonStyle'], 'Button style');
  final alignment = m3String(components['alignment'], 'Alignment');
  if (!const {'outlined', 'filled', 'elevated'}.contains(cardStyle) ||
      !const {'filled', 'tonal', 'outlined'}.contains(buttonStyle) ||
      !const {'start', 'center'}.contains(alignment)) {
    throw const FormatException('Unknown component token');
  }
  final high = m3Object(map['highContrast'], 'High contrast');
  m3ExactKeys(high, const {'pairId'}, 'High contrast');
  final pairId = high['pairId'];
  if (pairId != null &&
      (pairId is! String ||
          !RegExp(r'^[A-Za-z0-9._-]{3,64}$').hasMatch(pairId))) {
    throw const FormatException('Invalid high contrast pair id');
  }
  return DesignTokens(
    baseTextScale: base / 100,
    uiFont: font('uiFont'),
    headingFont: font('headingFont'),
    displayFont: font('displayFont'),
    quranFont: font('quranFont'),
    readingFont: font('readingFont'),
    bodySize: m3IntRange(sizes['body'], 85, 125, 'Body size') / 100,
    titleSize: m3IntRange(sizes['title'], 85, 125, 'Title size') / 100,
    labelSize: m3IntRange(sizes['label'], 85, 125, 'Label size') / 100,
    bodyWeight: weight('body'),
    titleWeight: weight('title'),
    labelWeight: weight('label'),
    bodyHeight: m3IntRange(heights['body'], 120, 200, 'Body line height') / 100,
    titleHeight:
        m3IntRange(heights['title'], 120, 200, 'Title line height') / 100,
    labelHeight:
        m3IntRange(heights['label'], 120, 200, 'Label line height') / 100,
    cardRadius: m3IntRange(radii['card'], 0, 32, 'Card radius').toDouble(),
    buttonRadius: m3IntRange(
      radii['button'],
      0,
      28,
      'Button radius',
    ).toDouble(),
    inputRadius: m3IntRange(radii['input'], 0, 28, 'Input radius').toDouble(),
    sheetRadius: m3IntRange(radii['sheet'], 0, 36, 'Sheet radius').toDouble(),
    dialogRadius: m3IntRange(
      radii['dialog'],
      0,
      36,
      'Dialog radius',
    ).toDouble(),
    chipRadius: m3IntRange(radii['chip'], 0, 999, 'Chip radius').toDouble(),
    spacingScale: m3IntRange(spacing['scale'], 85, 115, 'Spacing scale') / 100,
    density: density,
    cardStyle: cardStyle,
    buttonStyle: buttonStyle,
    alignment: alignment,
    iconSize: m3IntRange(
      components['iconSize'],
      20,
      28,
      'Icon size',
    ).toDouble(),
  );
}

bool _highContrastValid(M3ThemeDocument document) {
  const pairs = [
    ('onSurface', 'surface'),
    ('onSurfaceVariant', 'surface'),
    ('primary', 'surface'),
    ('secondary', 'surface'),
    ('onPrimary', 'primary'),
    ('onSecondary', 'secondary'),
    ('onTertiary', 'tertiary'),
    ('onPrimaryContainer', 'primaryContainer'),
    ('onSecondaryContainer', 'secondaryContainer'),
    ('onTertiaryContainer', 'tertiaryContainer'),
    ('onError', 'error'),
    ('onErrorContainer', 'errorContainer'),
    ('inversePrimary', 'inverseSurface'),
    ('heroInk', 'heroStart'),
    ('heroInk', 'heroEnd'),
  ];
  for (final profile in document.profiles.values) {
    for (final pair in pairs) {
      if (_contrast(profile[pair.$1]!, profile[pair.$2]!) < 7.0) return false;
    }
  }
  return true;
}

class M3DesignSpec {
  M3DesignSpec({
    required this.enabled,
    required this.pairId,
    required this.nameAr,
    required this.nameEn,
    required this.runtime,
    required this.artwork,
    required this.splash,
    required this.loader,
  });

  final bool enabled;
  final String pairId;
  final String nameAr;
  final String nameEn;
  final DesignRuntimeConfig runtime;
  final M3ArtworkSet artwork;
  final M3SplashSpec splash;
  final M3LoaderSpec loader;

  /// The same design with a campaign's pictures in the ordinary slots.
  M3DesignSpec withArtwork(Map<String, M3ArtworkRef> slots) => M3DesignSpec(
    enabled: enabled,
    pairId: pairId,
    nameAr: nameAr,
    nameEn: nameEn,
    runtime: runtime,
    artwork: M3ArtworkSet({...artwork.bySlot, ...slots}),
    splash: splash,
    loader: loader,
  );

  static M3DesignSpec parse(
    Map<String, Object?> payload, {
    required DateTime now,
  }) {
    final design = m3Object(payload['design'], 'Payload design');
    m3ExactKeys(design, const {
      'enabled',
      'pairId',
      'name',
      'light',
      'dark',
      'mergedProfiles',
      'highContrast',
      'legacyAppearance',
      'tokens',
      'artwork',
      'splash',
      'loader',
    }, 'Payload design');
    final enabled = m3Bool(design['enabled'], 'Design enabled');
    final pairId = m3String(design['pairId'], 'Design pairId', maxBytes: 64);
    final name = m3Bilingual(design['name'], 'Design pair name', 160);
    final light = M3ThemeDocument.parse(design['light'], dark: false, now: now);
    final dark = M3ThemeDocument.parse(design['dark'], dark: true, now: now);
    final expectedMerged = <String, Map<String, String>>{
      for (final profile in m3ThemeProfiles)
        profile: profile.endsWith('-dark')
            ? dark.colorHex[profile]!
            : light.colorHex[profile]!,
    };
    final mergedRaw = m3Object(
      design['mergedProfiles'],
      'Merged palette profiles',
    );
    if (mergedRaw.keys.toSet().length != m3ThemeProfiles.length ||
        !mergedRaw.keys.toSet().containsAll(m3ThemeProfiles)) {
      throw const FormatException('Merged palette projection is incomplete');
    }
    for (final profile in m3ThemeProfiles) {
      final incoming = m3Object(mergedRaw[profile], 'Merged palette $profile');
      for (final role in expectedMerged[profile]!.keys) {
        final value = incoming[role];
        if (value is! String ||
            value.toUpperCase() != expectedMerged[profile]![role]!) {
          throw FormatException(
            'Merged palette $profile does not match paired themes',
          );
        }
      }
      if (incoming.length != expectedMerged[profile]!.length) {
        throw FormatException('Merged palette $profile has extra roles');
      }
    }
    final topAppearance = m3Object(payload['appearance'], 'Payload appearance');
    m3ExactKeys(topAppearance, const {
      'theme',
      'palettes',
    }, 'Payload appearance');
    final legacy = m3Object(design['legacyAppearance'], 'Legacy appearance');
    m3ExactKeys(legacy, const {'theme', 'palettes'}, 'Legacy appearance');
    if (!m3DeepEquals(topAppearance, legacy)) {
      throw const FormatException(
        'Legacy appearance projection does not match design',
      );
    }
    final legacyPalettes = m3Object(legacy['palettes'], 'Legacy palettes');
    m3ExactKeys(legacyPalettes, const {
      'version',
      'profiles',
    }, 'Legacy palettes');
    if (legacyPalettes['version'] != 1 ||
        !m3DeepEquals(legacyPalettes['profiles'], expectedMerged)) {
      throw const FormatException(
        'Legacy palette projection does not match paired themes',
      );
    }

    M3ThemeDocument? hcLight;
    M3ThemeDocument? hcDark;
    final hcRaw = design['highContrast'];
    if (hcRaw != null) {
      final hc = m3Object(hcRaw, 'High contrast pair');
      m3ExactKeys(hc, const {'id', 'light', 'dark'}, 'High contrast pair');
      m3String(hc['id'], 'High contrast id', maxBytes: 64);
      hcLight = M3ThemeDocument.parse(hc['light'], dark: false, now: now);
      hcDark = M3ThemeDocument.parse(hc['dark'], dark: true, now: now);
      if (!_highContrastValid(hcLight) || !_highContrastValid(hcDark)) {
        throw const FormatException(
          'High contrast pair must meet 7:1 contrast',
        );
      }
    }
    final tokens = _parseTokens(design['tokens']);
    final artwork = M3ArtworkSet.fromJson(design['artwork']);
    final splash = _parseSplash(design['splash']);
    final loader = _parseLoader(design['loader']);

    DesignPaletteTheme paletteTheme(M3ThemeDocument document) =>
        DesignPaletteTheme(
          nameAr: document.nameAr,
          nameEn: document.nameEn,
          baseProfile: document.baseProfile,
          profiles: Map.unmodifiable(document.profiles),
        );

    final runtime = DesignRuntimeConfig(
      enabled: enabled,
      light: paletteTheme(light),
      dark: paletteTheme(dark),
      tokens: tokens,
      highContrastLight: hcLight == null ? null : paletteTheme(hcLight),
      highContrastDark: hcDark == null ? null : paletteTheme(hcDark),
      useBundledHighContrast: hcRaw == null,
    );
    return M3DesignSpec(
      enabled: enabled,
      pairId: pairId,
      nameAr: name['ar']!,
      nameEn: name['en']!,
      runtime: runtime,
      artwork: artwork,
      splash: splash,
      loader: loader,
    );
  }
}
