import 'dart:convert';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/theme/app_look.dart';
import 'package:madar_al_huda/core/theme/brand_colors.dart';
import 'package:material_ui/material_ui.dart';

/// Synthetic, test-only RSA key. It never belongs to production or Play.
const m3TestPublicN =
    '3gViVuxdQtYh8nEIbJUKLthXotJl5ASS3AaCO8s64ZgKJQQXeuthfNZt4u2tMB2qXY56UZyKquzpFm3KtWz7bbw9I_LgZOGFT38zrs0DEwx2KsJJ5SRXtgY8JP6EgtyxZjXUuBXlJ91K4aRXe_WZWOkaEsaFXlV-y5j5Blh_k-opH1HB5YZxMkbh_hRl6oGCKGv6CXRL199Nh_gkXMW856FYtprj1VbIGEuO16XswrRx96XJ6J3Cjo4YmewRagDuxn6USVyBkGazaQJ5tbMm4HEt111pHKrSjKzAxzBOunxLwECm44tOYo4vARpaRAyXBWjnlumjhzzAWN7QNlnuJw';
const m3TestPublicE = 'AQAB';
const m3TestPrivateD =
    'Z35ABH_iy1SQ93gMMr1YxVRwqYQFHgCpyqm4DJJkLKPYWr_pCBHv3CcCiy06tXqmnzzatO9RTnLoBl4Ah4i5PUJph7fgNPZRU6jaWSnUvIzrCmyN0KQbxMxsPdxsvamNgjUmpvcB3o7PqJYYd76ZEHJ8hnMG2V3mIJb6wiP_uF0pFDVnHK_CD74zx53EKCvdZLFBYl5YXRnqHXpPjqBvCyblfTBi6SEQlHbmWx9P824wWSYOxYftf3RuhsbsAzX5xTdHv5Hd_ECIt-oHsgxcy96Blz6ACr4DIzds5lHWQPGl5-kOgEssG9ULdvJCUhcs4MM-bxtWx8m75tS0ZKscFQ';
const m3TestKeyId = 'test-key-2026a';

const m3TestPublicJwk = <String, Object?>{
  'kty': 'RSA',
  'alg': 'RS256',
  'kid': m3TestKeyId,
  'n': m3TestPublicN,
  'e': m3TestPublicE,
};

M3KeyRegistry get m3TestRegistry =>
    M3KeyRegistry([M3PinnedKey.fromJwk(m3TestPublicJwk)]);

const m3TestClient = M3ClientContext(
  platform: 'android',
  channel: 'play',
  build: 3,
);

const m3TestTokens = <String, Object?>{
  'baseTextScale': 100,
  'typography': {
    'uiFont': 'IBMPlexSansArabic',
    'headingFont': 'IBMPlexSansArabic',
    'displayFont': 'ReemKufi',
    'quranFont': 'AmiriQuran',
    'readingFont': 'Amiri',
    'sizes': {'body': 100, 'title': 100, 'label': 100},
    'weights': {'body': 400, 'title': 600, 'label': 600},
    'lineHeights': {'body': 175, 'title': 140, 'label': 140},
  },
  'radii': {
    'card': 18,
    'button': 14,
    'input': 14,
    'sheet': 26,
    'dialog': 24,
    'chip': 999,
  },
  'spacing': {'scale': 100, 'density': 'standard'},
  'components': {
    'cardStyle': 'outlined',
    'buttonStyle': 'filled',
    'alignment': 'start',
    'iconSize': 24,
  },
  'highContrast': {'pairId': null},
};

// Small, complete RGBA fixtures. Oversized dimensions exercise the preflight alone.
Uint8List m3TestPng({int width = 1, int height = 1}) =>
    switch ((width, height)) {
      (1, 1) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4////fwAJ+wP9KobjigAAAABJRU5ErkJggg==',
      ),
      (2, 1) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAC0lEQVR4nGP4DwUAI+UH+Yo0eLMAAAAASUVORK5CYII=',
      ),
      (3, 1) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAMAAAABCAYAAAAb4BS0AAAAC0lEQVR4nGP4jwQATb8L9davaZUAAAAASUVORK5CYII=',
      ),
      (2, 2) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAADklEQVR4nGP4DwUMMAYAj4IP8TylVlEAAAAASUVORK5CYII=',
      ),
      (3, 2) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAYAAACddGYaAAAADklEQVR4nGP4jwQYkDkANvEX6SAXxcIAAAAASUVORK5CYII=',
      ),
      (3, 3) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAMAAAADCAYAAABWKLW/AAAADklEQVR4nGP4jwQYcHIAu4cj3ZP55DwAAAAASUVORK5CYII=',
      ),
      (4, 4) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAYAAACp8Z5+AAAAD0lEQVR4nGP4jwYYSBcAAHg8P8FY7imoAAAAAElFTkSuQmCC',
      ),
      (4, 3) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAQAAAADCAYAAAC09K7GAAAAD0lEQVR4nGP4jwYYCAoAAMOnL9EbOor0AAAAAElFTkSuQmCC',
      ),
      (5, 4) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAUAAAAECAYAAABGM/VAAAAAD0lEQVR4nGP4jwUwUCYIABP3T7HJDrVsAAAAAElFTkSuQmCC',
      ),
      (6, 5) => base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAYAAAAFCAYAAABmWJ3mAAAAD0lEQVR4nGP4jwMw0EECADDkd4nr2whgAAAAAElFTkSuQmCC',
      ),
      _ => m3TruncatedPng(width: width, height: height),
    };

/// Minimal valid-header PNG bytes for synthetic artwork tests (1x1 by default).
/// No real image content is needed; the validator checks signature/IHDR/size.
Uint8List m3TruncatedPng({int width = 1, int height = 1}) {
  int u32(int value) => (value >> 24) & 0xff;
  return Uint8List.fromList(<int>[
    0x89,
    0x50,
    0x4E,
    0x47,
    0x0D,
    0x0A,
    0x1A,
    0x0A,
    0x00,
    0x00,
    0x00,
    0x0D,
    0x49,
    0x48,
    0x44,
    0x52,
    u32(width),
    (width >> 16) & 0xff,
    (width >> 8) & 0xff,
    width & 0xff,
    u32(height),
    (height >> 16) & 0xff,
    (height >> 8) & 0xff,
    height & 0xff,
    0x08,
    0x06,
    0x00,
    0x00,
    0x00,
    0x00,
    0x00,
    0x00,
    0x00,
  ]);
}

const m3TestArtwork = <String, Object?>{
  'logoLight': {'kind': 'bundled', 'asset': 'assets/brand/logo-light.png'},
  'logoDark': {'kind': 'bundled', 'asset': 'assets/brand/logo-dark.png'},
  'wordmarkLight': {
    'kind': 'bundled',
    'asset': 'assets/brand/wordmark-light.png',
  },
  'wordmarkDark': {
    'kind': 'bundled',
    'asset': 'assets/brand/wordmark-dark.png',
  },
  'splashLight': {'kind': 'bundled', 'asset': 'assets/brand/splash-light.png'},
  'splashDark': {'kind': 'bundled', 'asset': 'assets/brand/splash-dark.png'},
  'ayahLight': {
    'kind': 'bundled',
    'asset': 'assets/brand/splash-ayah-light.png',
  },
  'ayahDark': {'kind': 'bundled', 'asset': 'assets/brand/splash-ayah-dark.png'},
  'emblem': {'kind': 'bundled', 'asset': 'assets/brand/loader-emblem.png'},
  'orbit': {'kind': 'bundled', 'asset': 'assets/brand/loader-orbit.png'},
};

Map<String, Object?> m3TestHome({
  bool enabled = false,
  List<Map<String, Object?>>? sections,
  List<Map<String, Object?>>? shortcuts,
  List<Map<String, Object?>>? cards,
  List<String>? tabs,
}) => {
  'enabled': enabled,
  'sections':
      sections ??
      [
        for (final component in const [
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
        ])
          {
            'id': component,
            'component': component,
            'visible': true,
            'title': {'ar': '', 'en': ''},
          },
      ],
  'shortcuts':
      shortcuts ??
      [
        short('reading', 'Daily reading', '/worship/daily-reading'),
        short('qibla', 'Qibla', '/worship/qibla'),
      ],
  'cards': cards ?? <Map<String, Object?>>[],
  'tabs': tabs ?? const ['home', 'quran', 'adhkar', 'academy', 'library'],
};

Map<String, Object?> short(
  String id,
  String en,
  String route, {
  String icon = 'menu_book',
  bool visible = true,
}) => {
  'id': id,
  'label': {'ar': en, 'en': en},
  'icon': icon,
  'route': route,
  'visible': visible,
};

Map<String, Object?> m3TestFeatures({
  Map<String, bool> flags = const {},
  List<String> emergency = const [],
  List<Map<String, Object?>> maintenance = const [],
}) => {
  'flags': flags,
  'emergencyDisabled': emergency,
  'maintenance': maintenance,
};

Map<String, Object?> m3TestUpdatePolicy({
  int min = 0,
  int recommended = 0,
  int? mandatoryFrom,
  int? expiresAt,
  int graceHours = 0,
}) => {
  'playOnly': true,
  'minSupportedBuild': min,
  'recommendedBuild': recommended,
  'mandatoryFrom': mandatoryFrom,
  'expiresAt': expiresAt,
  'offlineGraceHours': graceHours,
};

Map<String, Object?> m3TestSearch({
  List<String> hidden = const [],
  List<String> withdrawn = const [],
}) => {'hiddenIds': hidden, 'withdrawnIds': withdrawn};

Map<String, Object?> m3TestRollout({
  String campaign = 'global',
  int percent = 100,
}) => {'campaign': campaign, 'percent': percent};

String _hex(Color color, String role) {
  final raw = color.toARGB32().toRadixString(16).padLeft(8, '0').toUpperCase();
  if (role == 'outlineVariant' || role == 'surfaceTint') return '#$raw';
  return '#${raw.substring(2)}';
}

Map<String, Map<String, String>> m3TestHexPalettes() => {
  for (final entry in BrandColors.palettes.entries)
    entry.key: {
      for (final color in entry.value.entries)
        color.key: _hex(color.value, color.key),
    },
};

Map<String, Object?> m3TestThemeDoc({
  required bool dark,
  Map<String, Map<String, String>>? palettes,
}) {
  final all = palettes ?? m3TestHexPalettes();
  return {
    'schemaVersion': 1,
    'name': {'ar': 'افتراضي', 'en': 'Default'},
    'tagline': {'ar': '', 'en': ''},
    'baseProfile': dark ? 'regular-dark' : 'regular-light',
    'radius': 18,
    'textScale': 100,
    'colors': {'primary': '#3B2C8F', 'gold': '#C43F23'},
    'typography': {
      'uiArabic': 'IBM Plex Sans Arabic',
      'uiEnglish': 'IBM Plex Sans Arabic',
      'license': 'OFL-1.1',
      'wordmark': 'Reem Kufi',
      'headings': 'Reem Kufi',
      'quran': 'Amiri Quran',
      'hadith': 'Amiri',
      'dedication': 'Amiri',
    },
    'icon': {
      'source': 'icon-master.svg',
      'androidAdaptiveArtboardDp': 108,
      'androidSafeZoneDiameterDp': 66,
    },
    'approvals': {
      'creative': 'review',
      'trademark': 'NOT CLEARED',
      'androidId': 'candidate',
    },
    'palettes': all,
    'paletteContrastPairs': <Object?>[],
    'readingPapers': {
      'light': {
        'paper': '#FAF7FD',
        'ink': '#1B1530',
        'border': '#E4DEF3',
        'banner': '#EEE9F8',
      },
    },
    'assets': {
      'icon-master.svg': {'role': 'primary-mark', 'mode': 'light'},
    },
    'provenance': {'tokensSha256': 'test', 'immutableLegacyImport': true},
    'rights': {'status': 'internal_draft', 'expiresAt': null, 'note': 'test'},
  };
}

Map<String, Object?> m3TestPayload({
  int generation = 1,
  bool preview = false,
  bool designEnabled = true,
  Map<String, Object?>? tokens,
  Map<String, Object?>? artwork,
  Map<String, Object?>? splash,
  Map<String, Object?>? loader,
  Map<String, Object?>? home,
  Map<String, Object?>? features,
  Map<String, Object?>? updatePolicy,
  Map<String, Object?>? search,
  Map<String, Object?>? rollout,
  Map<String, Map<String, String>>? lightPalettes,
  Map<String, Map<String, String>>? darkPalettes,
  Map<String, Object?>? highContrast,
}) {
  final lightHex = lightPalettes ?? m3TestHexPalettes();
  final darkHex = darkPalettes ?? m3TestHexPalettes();
  final merged = <String, Map<String, String>>{
    for (final profile in const [
      'regular-light',
      'regular-dark',
      'ramadan-light',
      'ramadan-dark',
      'eid-light',
      'eid-dark',
    ])
      profile: profile.endsWith('-dark')
          ? darkHex[profile]!
          : lightHex[profile]!,
  };
  final lightDoc = m3TestThemeDoc(dark: false, palettes: lightHex);
  final darkDoc = m3TestThemeDoc(dark: true, palettes: darkHex);
  final legacy = {
    'theme': {
      'primary': merged['regular-light']!['primary'],
      'gold': merged['regular-light']!['secondary'],
      'background': merged['regular-light']!['surface'],
      'ink': merged['regular-light']!['onSurface'],
      'radius': 18,
      'textScale': 100,
    },
    'palettes': {'version': 1, 'profiles': merged},
  };
  return {
    'schemaVersion': 1,
    'kind': 'madar-config',
    'generation': generation,
    'preview': preview,
    'design': {
      'enabled': designEnabled,
      'pairId': 'test-pair',
      'name': {'ar': 'زوج', 'en': 'Pair'},
      'light': lightDoc,
      'dark': darkDoc,
      'mergedProfiles': merged,
      'highContrast': highContrast,
      'legacyAppearance': legacy,
      'tokens': tokens ?? m3TestTokens,
      'artwork': artwork ?? m3TestArtwork,
      'splash':
          splash ??
          {'durationMs': 1800, 'skippable': true, 'transition': 'fade'},
      'loader': loader ?? {'enabled': false, 'style': 'orbit'},
    },
    'appearance': legacy,
    'home': home ?? m3TestHome(),
    'features': features ?? m3TestFeatures(),
    'updatePolicy': updatePolicy ?? m3TestUpdatePolicy(),
    'search': search ?? m3TestSearch(),
    'rollout': rollout ?? m3TestRollout(),
  };
}

BigInt _fromBytes(List<int> bytes) {
  var value = BigInt.zero;
  for (final byte in bytes) {
    value = (value << 8) | BigInt.from(byte & 0xff);
  }
  return value;
}

List<int> _toBytes(BigInt value, int length) {
  var hex = value.toRadixString(16);
  hex = hex.padLeft(length * 2, '0');
  final out = <int>[];
  for (var i = 0; i < hex.length; i += 2) {
    out.add(int.parse(hex.substring(i, i + 2), radix: 16));
  }
  return out;
}

/// Signs a manifest with the synthetic test private exponent only.
String m3TestSign(String message) {
  final n = _fromBytes(base64Url.decode(base64Url.normalize(m3TestPublicN)));
  final d = _fromBytes(base64Url.decode(base64Url.normalize(m3TestPrivateD)));
  const k = 256;
  final digest = sha256.convert(utf8.encode(message)).bytes;
  const prefix = <int>[
    0x30,
    0x31,
    0x30,
    0x0d,
    0x06,
    0x09,
    0x60,
    0x86,
    0x48,
    0x01,
    0x65,
    0x03,
    0x04,
    0x02,
    0x01,
    0x05,
    0x00,
    0x04,
    0x20,
  ];
  final t = [...prefix, ...digest];
  final psLength = k - t.length - 3;
  final block = Uint8List.fromList([
    0x00,
    0x01,
    ...List<int>.filled(psLength, 0xff),
    0x00,
    ...t,
  ]);
  final signature = _fromBytes(block).modPow(d, n);
  return base64Encode(_toBytes(signature, k));
}

/// One block of a screen, as the dashboard writes it.
Map<String, Object?> m3TestBlock(
  String type, {
  String? id,
  String ar = '',
  String en = '',
  String bodyAr = '',
  String bodyEn = '',
  String? icon,
  String surface = 'none',
  int columns = 1,
  Map<String, Object?>? when,
  String? target,
  Map<String, Object?>? asset,
  List<Object?> items = const [],
}) => {
  'id': id ?? type,
  'type': type,
  'visible': true,
  'title': {'ar': ar, 'en': en},
  'body': {'ar': bodyAr, 'en': bodyEn},
  'icon': icon,
  'surface': surface,
  'columns': columns,
  'when': when,
  'target': target,
  'asset': asset,
  'crop': 'center',
  'items': items,
};

/// Today's look spelled out, with what [changes] names in place of its own.
Map<String, Object?> m3TestStyle([Map<String, Object?> changes = const {}]) => {
  for (final MapEntry(:key, :value) in appLookChoices.entries) key: value.first,
  'backgrounds': {
    for (final screen in ['home', 'library', 'worship', 'academy'])
      screen: null,
  },
  'pictures': {
    for (final place in ['welcome', 'empty', 'problem']) place: null,
  },
  ...changes,
};

Map<String, Object?> m3TestEnvelope({
  int generation = 1,
  bool preview = false,
  bool designEnabled = true,
  String channel = 'play',
  String platform = 'android',
  String renderer = 'flutter',
  int minAppBuild = 0,
  int? maxAppBuild,
  List<String>? capabilities,
  String keyId = m3TestKeyId,
  String signature = '',
  int? issuedAt,
  int? expiresAt,
  Map<String, Object?>? payloadOverrides,
  Map<String, Object?>? tokens,
  Map<String, Object?>? artwork,
  Map<String, Object?>? splash,
  Map<String, Object?>? loader,
  Map<String, Object?>? home,
  Map<String, Object?>? features,
  Map<String, Object?>? updatePolicy,
  Map<String, Object?>? search,
  Map<String, Object?>? rollout,
  Map<String, Map<String, String>>? lightPalettes,
  Map<String, Map<String, String>>? darkPalettes,
  Map<String, Object?>? highContrast,
  int draftRevision = 7,
  List<Object?>? campaigns,
  Map<String, Object?>? layouts,
  Map<String, Object?>? navigation,
  Map<String, Object?>? style,
  Map<String, Object?>? words,
  List<Object?>? looks,
}) {
  final newer =
      looks != null ||
      campaigns != null ||
      layouts != null ||
      navigation != null ||
      style != null ||
      words != null;
  final payload = m3TestPayload(
    generation: preview ? 0 : generation,
    preview: preview,
    designEnabled: designEnabled,
    tokens: tokens,
    artwork: artwork,
    splash: splash,
    loader: loader,
    home: home,
    features: features,
    updatePolicy: updatePolicy,
    search: search,
    rollout: rollout,
    lightPalettes: lightPalettes,
    darkPalettes: darkPalettes,
    highContrast: highContrast,
  );
  if (newer) {
    payload.addAll({
      'schemaVersion': looks == null ? 2 : 3,
      'campaigns': campaigns ?? const <Object?>[],
      'layouts': {
        'home': null,
        'library': null,
        'worship': null,
        'academy': null,
        ...?layouts,
      },
      'navigation': navigation,
      'style': style,
      'words': words,
      'looks': ?looks,
    });
  }
  if (payloadOverrides != null) payload.addAll(payloadOverrides);
  final now = issuedAt ?? DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;
  final manifest = <String, Object?>{
    'schemaVersion': payload['schemaVersion'],
    'kind': 'madar-config-manifest',
    'preview': preview,
    'generation': preview ? 0 : generation,
    if (preview) ...{
      'renderer': renderer,
      'requiredCapabilities': capabilities ?? m3SupportedCapabilities.toList(),
      'payloadSha256': M3CanonicalJson.sha256Hex(payload),
      'issuedAt': now,
      'expiresAt': expiresAt ?? now + 900,
      'draftRevision': draftRevision,
    } else ...{
      'channel': channel,
      'platform': platform,
      'renderer': renderer,
      'minAppBuild': minAppBuild,
      'maxAppBuild': maxAppBuild,
      'requiredCapabilities': capabilities ?? m3SupportedCapabilities.toList(),
      'payloadSha256': M3CanonicalJson.sha256Hex(payload),
      'issuedAt': now,
      'expiresAt': expiresAt,
      'keyId': keyId,
      'algorithm': 'RS256',
    },
  };
  final sig = preview
      ? null
      : (signature.isNotEmpty
            ? signature
            : m3TestSign(M3CanonicalJson.encode(manifest)));
  return {
    'version': 1,
    if (preview) 'preview': true,
    'manifest': manifest,
    'payload': payload,
    'signature': sig,
  };
}
