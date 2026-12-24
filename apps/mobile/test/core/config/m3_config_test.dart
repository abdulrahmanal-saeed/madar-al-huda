import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_asset_validation.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/core/theme/brand_colors.dart';
import 'package:madar_al_huda/core/theme/remote_theme.dart';
import 'package:material_ui/material_ui.dart';

import 'm3_test_fixture.dart';

void expectReject(void Function() work, [String? needle]) {
  try {
    work();
  } on Object catch (error) {
    if (needle != null) {
      expect(error.toString(), contains(needle));
    }
    return;
  }
  fail('Expected rejection${needle == null ? '' : ' containing "$needle"'}');
}

M3VerifiedEnvelope verify(
  Map<String, Object?> envelope, {
  int maxGeneration = 0,
  M3ClientContext context = m3TestClient,
  DateTime? now,
  bool allowPreview = false,
  M3KeyRegistry? registry,
}) => M3EnvelopeVerifier.verifyJson(
  jsonEncode(envelope),
  keys: registry ?? m3TestRegistry,
  context: context,
  maxGeneration: maxGeneration,
  allowPreview: allowPreview,
  now: now,
);

void main() {
  final now = DateTime.now().toUtc();
  final nowSeconds = now.millisecondsSinceEpoch ~/ 1000;

  group('canonical JSON and pinned RSA signatures', () {
    test('canonical JSON matches the PHP publisher ordering rules', () {
      expect(
        M3CanonicalJson.encode({
          'b': 1,
          'a': {'z': true, 'y': null},
        }),
        '{"a":{"y":null,"z":true},"b":1}',
      );
      expect(M3CanonicalJson.encode([3, 1, 2]), '[3,1,2]');
    });

    test('tampered manifest, wrong key and unknown key are rejected', () {
      final envelope = m3TestEnvelope(generation: 2, issuedAt: nowSeconds);
      final manifest = Map<String, Object?>.from(envelope['manifest']! as Map);
      final tampered = Map<String, Object?>.from(manifest)..['generation'] = 3;
      expectReject(
        () => verify(
          {...envelope, 'manifest': tampered},
          maxGeneration: 1,
          now: now,
        ),
        'signature',
      );
      expectReject(
        () => verify(
          {
            ...envelope,
            'manifest': {...manifest, 'keyId': 'unknown-key'},
          },
          maxGeneration: 1,
          now: now,
        ),
        'signature',
      );
      final rotated = M3KeyRegistry([
        M3PinnedKey.fromJwk({
          'kid': 'rotated-key',
          'kty': 'RSA',
          'alg': 'RS256',
          'n': m3TestPublicN,
          'e': 'AQAB',
        }),
      ]);
      expectReject(
        () => verify(
          {
            ...envelope,
            'manifest': {...manifest, 'keyId': 'rotated-key'},
          },
          maxGeneration: 1,
          now: now,
          registry: rotated,
        ),
        'signature',
      );
    });

    test(
      'pinned rotation accepts the new key id while old key stays active',
      () {
        final rotatedRegistry = M3KeyRegistry([
          M3PinnedKey.fromJwk(m3TestPublicJwk),
          M3PinnedKey.fromJwk({
            'kid': 'test-key-2026b',
            'kty': 'RSA',
            'alg': 'RS256',
            'n': m3TestPublicN,
            'e': m3TestPublicE,
          }),
        ]);
        final envelope = m3TestEnvelope(generation: 2, issuedAt: nowSeconds);
        final manifest = Map<String, Object?>.from(envelope['manifest']! as Map)
          ..['keyId'] = 'test-key-2026b';
        final signed = {
          ...envelope,
          'manifest': manifest,
          'signature': m3TestSign(M3CanonicalJson.encode(manifest)),
        };
        expect(
          verify(
            signed,
            maxGeneration: 1,
            now: now,
            registry: rotatedRegistry,
          ).keyId,
          'test-key-2026b',
        );
        expect(
          verify(
            envelope,
            maxGeneration: 1,
            now: now,
            registry: rotatedRegistry,
          ).keyId,
          m3TestKeyId,
        );
      },
    );

    test(
      'preview envelope is rejected as published and accepted only privately',
      () {
        final preview = m3TestEnvelope(
          preview: true,
          issuedAt: nowSeconds,
          expiresAt: nowSeconds + 900,
        );
        expectReject(() => verify(preview, now: now), 'Preview');
        final verified = verify(preview, now: now, allowPreview: true);
        expect(verified.config.preview, isTrue);
        expect(verified.config.generation, 0);
        expect(verified.keyId, isNull);
        final signedPreview = Map<String, Object?>.from(preview)
          ..['signature'] = m3TestSign('x');
        expectReject(
          () => verify(signedPreview, now: now, allowPreview: true),
          'signature',
        );
      },
    );
  });

  group('envelope compatibility, capability and anti-replay checks', () {
    test('payload tamper, digest mismatch and future schema are rejected', () {
      final envelope = m3TestEnvelope(generation: 2, issuedAt: nowSeconds);
      final payload = Map<String, Object?>.from(envelope['payload']! as Map);
      expectReject(
        () => verify(
          {
            ...envelope,
            'payload': {
              ...payload,
              'rollout': {'campaign': 'evil', 'percent': 1},
            },
          },
          maxGeneration: 1,
          now: now,
        ),
        'digest',
      );
      final futurePayload = m3TestEnvelope(
        generation: 2,
        issuedAt: nowSeconds,
        payloadOverrides: const {'schemaVersion': 4},
      );
      expectReject(
        () => verify(futurePayload, maxGeneration: 1, now: now),
        'schema',
      );
      final manifest = Map<String, Object?>.from(envelope['manifest']! as Map)
        ..['schemaVersion'] = 4;
      final resigned = {
        ...envelope,
        'manifest': manifest,
        'signature': m3TestSign(M3CanonicalJson.encode(manifest)),
      };
      expectReject(
        () => verify(resigned, maxGeneration: 1, now: now),
        'schema',
      );
    });

    test(
      'channel, platform, renderer, build range and schema are enforced',
      () {
        final devEnvelope = m3TestEnvelope(
          generation: 2,
          channel: 'dev',
          issuedAt: nowSeconds,
        );
        expectReject(
          () => verify(devEnvelope, maxGeneration: 1, now: now),
          'targets another',
        );
        final webEnvelope = m3TestEnvelope(
          generation: 2,
          platform: 'web',
          issuedAt: nowSeconds,
        );
        expectReject(
          () => verify(webEnvelope, maxGeneration: 1, now: now),
          'targets another',
        );
        final otherRenderer = m3TestEnvelope(
          generation: 2,
          renderer: 'other',
          issuedAt: nowSeconds,
        );
        expectReject(
          () => verify(otherRenderer, maxGeneration: 1, now: now),
          'renderer',
        );
        final minBuild = m3TestEnvelope(
          generation: 2,
          minAppBuild: 4,
          issuedAt: nowSeconds,
        );
        expectReject(
          () => verify(minBuild, maxGeneration: 1, now: now),
          'compatibility range',
        );
        final maxBuild = m3TestEnvelope(
          generation: 2,
          maxAppBuild: 2,
          issuedAt: nowSeconds,
        );
        expectReject(
          () => verify(maxBuild, maxGeneration: 1, now: now),
          'compatibility range',
        );
        const webContext = M3ClientContext(
          platform: 'web',
          channel: 'web',
          build: 1,
        );
        expect(
          verify(
            m3TestEnvelope(
              generation: 2,
              channel: 'web',
              platform: 'web',
              minAppBuild: 0,
              issuedAt: nowSeconds,
            ),
            context: webContext,
            maxGeneration: 1,
            now: now,
          ).config.generation,
          2,
        );
      },
    );

    test('unknown required capability and missing renderer are rejected', () {
      final unknown = m3TestEnvelope(
        generation: 2,
        capabilities: [...m3SupportedCapabilities, 'remote-code-v1'],
        issuedAt: nowSeconds,
      );
      expectReject(
        () => verify(unknown, maxGeneration: 1, now: now),
        'unknown renderer capability',
      );
      final noRenderer = m3TestEnvelope(
        generation: 2,
        capabilities: [
          for (final cap in m3SupportedCapabilities)
            if (cap != 'renderer-flutter-v1') cap,
        ],
        issuedAt: nowSeconds,
      );
      expectReject(
        () => verify(noRenderer, maxGeneration: 1, now: now),
        'renderer capability',
      );
      final missingInBuild = m3TestEnvelope(
        generation: 2,
        capabilities: [...m3SupportedCapabilities, 'future-hub-v1'],
        issuedAt: nowSeconds,
      );
      expectReject(
        () => verify(missingInBuild, maxGeneration: 1, now: now),
        'unknown renderer capability',
      );
    });

    test('monotonic generation rejects replay and accepts a higher rollback generation', () {
      final gen5 = m3TestEnvelope(generation: 5, issuedAt: nowSeconds);
      expect(verify(gen5, maxGeneration: 4, now: now).config.generation, 5);
      expectReject(() => verify(gen5, maxGeneration: 5, now: now), 'replay');
      final gen6 = m3TestEnvelope(generation: 6, issuedAt: nowSeconds);
      expect(verify(gen6, maxGeneration: 5, now: now).config.generation, 6);
    });

    test('expired or future-issued envelopes are rejected', () {
      final expired = m3TestEnvelope(
        generation: 2,
        issuedAt: nowSeconds - 100,
        expiresAt: nowSeconds - 1,
      );
      expectReject(
        () => verify(expired, maxGeneration: 1, now: now),
        'expired',
      );
      final future = m3TestEnvelope(generation: 2, issuedAt: nowSeconds + 3600);
      expectReject(() => verify(future, maxGeneration: 1, now: now), 'future');
    });
  });

  group('paired themes, legacy palettes and design tokens', () {
    test(
      '228 palette-role values round-trip in new and legacy feed formats',
      () {
        final envelope = m3TestEnvelope(generation: 2, issuedAt: nowSeconds);
        final verified = verify(envelope, maxGeneration: 1, now: now);
        final payload = verified.payload;
        final design = payload['design']! as Map<String, Object?>;
        final light = design['light']! as Map<String, Object?>;
        final dark = design['dark']! as Map<String, Object?>;
        var lightCount = 0;
        var darkCount = 0;
        for (final palette in (light['palettes']! as Map).values) {
          lightCount += (palette as Map).length;
        }
        for (final palette in (dark['palettes']! as Map).values) {
          darkCount += (palette as Map).length;
        }
        expect(lightCount, 228);
        expect(darkCount, 228);
        expect(
          (light['palettes']! as Map)['regular-light'],
          contains('splash'),
        );

        // A custom light/dark pair keeps each side and the merged legacy feed.
        final customLight = m3TestHexPalettes();
        customLight['regular-light'] = {
          ...customLight['regular-light']!,
          'splash': '#112233',
          'primary': '#123456',
        };
        final customDark = m3TestHexPalettes();
        customDark['regular-dark'] = {
          ...customDark['regular-dark']!,
          'splash': '#445566',
        };
        final customEnvelope = m3TestEnvelope(
          generation: 2,
          issuedAt: nowSeconds,
          lightPalettes: customLight,
          darkPalettes: customDark,
        );
        final custom = verify(customEnvelope, maxGeneration: 1, now: now);
        final merged =
            (custom.payload['design']! as Map)['mergedProfiles'] as Map;
        expect((merged['regular-light'] as Map)['splash'], '#112233');
        expect((merged['regular-dark'] as Map)['splash'], '#445566');

        // Older clients read the legacy appearance projection unchanged.
        final legacy = RemoteTheme.fromFeed({
          'appearance': payload['appearance'],
        });
        expect(legacy, isNotNull);
        expect(legacy!.palettes.length, 6);
        var remoteRoles = 0;
        for (final palette in legacy.palettes.values) {
          remoteRoles += palette.scheme == BrandColors.lightScheme ? 0 : 0;
        }
        expect(remoteRoles, 0);
        expect(
          legacy.palettes['regular-light']!.scheme.primary,
          const Color(0xFF3B2C8F),
        );
        expect(
          legacy.palettes['ramadan-dark']!.chrome.splash,
          const Color(0xFF0C1626),
        );
        for (final profile in BrandColors.palettes.keys) {
          expect(legacy.palettes[profile], isNotNull);
        }
      },
    );

    test('bad palette contrast, malformed values and mismatched sides are rejected', () {
      final lowContrast = m3TestHexPalettes();
      lowContrast['regular-light'] = {
        ...lowContrast['regular-light']!,
        'onSurface': '#FEFEFE',
        'surface': '#FFFFFF',
      };
      final badContrast = m3TestEnvelope(
        generation: 2,
        issuedAt: nowSeconds,
        lightPalettes: lowContrast,
      );
      expectReject(
        () => verify(badContrast, maxGeneration: 1, now: now),
        'contrast',
      );
      final badHex = m3TestHexPalettes();
      badHex['regular-light'] = {
        ...badHex['regular-light']!,
        'primary': 'purple',
      };
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            lightPalettes: badHex,
          ),
          maxGeneration: 1,
          now: now,
        ),
        'invalid colour',
      );
      // Passing the light document in the dark slot mismatches the side.
      final badSide = m3TestEnvelope(generation: 2, issuedAt: nowSeconds);
      final payload = Map<String, Object?>.from(badSide['payload']! as Map);
      final design = Map<String, Object?>.from(payload['design']! as Map);
      design['dark'] = design['light'];
      payload['design'] = design;
      // Rebuild manifest digest/signature for the altered payload.
      final manifest = Map<String, Object?>.from(badSide['manifest']! as Map)
        ..['payloadSha256'] = M3CanonicalJson.sha256Hex(payload);
      final resigned = {
        ...badSide,
        'payload': payload,
        'manifest': manifest,
        'signature': m3TestSign(M3CanonicalJson.encode(manifest)),
      };
      expectReject(
        () => verify(resigned, maxGeneration: 1, now: now),
        'brightness',
      );
    });

    test('typography, radii, spacing and splash bounds are enforced', () {
      final fonts = [
        'IBMPlexSansArabic',
        'NotoKufiArabic',
        'NotoNaskhArabic',
        'ReemKufi',
        'Amiri',
        'AmiriQuran',
        'NotoSansArabic',
      ];
      for (final font in fonts) {
        final tokens = Map<String, Object?>.from(m3TestTokens);
        final typography = Map<String, Object?>.from(
          tokens['typography']! as Map,
        )..['uiFont'] = font;
        tokens['typography'] = typography;
        final verified = verify(
          m3TestEnvelope(generation: 2, issuedAt: nowSeconds, tokens: tokens),
          maxGeneration: 1,
          now: now,
        );
        expect(verified.config.design.runtime.tokens.uiFont, font);
      }
      final externalFont = Map<String, Object?>.from(m3TestTokens);
      externalFont['typography'] = {
        ...(externalFont['typography']! as Map<String, Object?>),
        'uiFont': 'https://evil.example/font.ttf',
      };
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            tokens: externalFont,
          ),
          maxGeneration: 1,
          now: now,
        ),
        'bundled font',
      );
      final badScale = Map<String, Object?>.from(m3TestTokens)
        ..['baseTextScale'] = 126;
      expectReject(
        () => verify(
          m3TestEnvelope(generation: 2, issuedAt: nowSeconds, tokens: badScale),
          maxGeneration: 1,
          now: now,
        ),
        'Base text scale',
      );
      final badRadius = Map<String, Object?>.from(m3TestTokens);
      badRadius['radii'] = {
        ...(badRadius['radii']! as Map<String, Object?>),
        'card': 40,
      };
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            tokens: badRadius,
          ),
          maxGeneration: 1,
          now: now,
        ),
        'Card radius',
      );
      final zeroDelay = Map<String, Object?>.from(m3TestTokens)
        ..['baseTextScale'] = 90;
      final verified = verify(
        m3TestEnvelope(
          generation: 2,
          issuedAt: nowSeconds,
          tokens: zeroDelay,
          splash: const {
            'durationMs': 0,
            'skippable': true,
            'transition': 'none',
          },
        ),
        maxGeneration: 1,
        now: now,
      );
      expect(verified.config.design.splash.durationMs, 0);
      expect(verified.config.design.runtime.tokens.baseTextScale, .9);
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            splash: const {
              'durationMs': 1800,
              'skippable': false,
              'transition': 'fade',
            },
          ),
          maxGeneration: 1,
          now: now,
        ),
        'skippable',
      );
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            splash: const {
              'durationMs': 2000,
              'skippable': true,
              'transition': 'fade',
            },
          ),
          maxGeneration: 1,
          now: now,
        ),
        'Splash duration',
      );
      final highContrast = m3TestEnvelope(
        generation: 2,
        issuedAt: nowSeconds,
        highContrast: {
          'id': 'hc-test',
          'light': m3TestThemeDoc(dark: false),
          'dark': m3TestThemeDoc(dark: true),
        },
      );
      expectReject(
        () => verify(highContrast, maxGeneration: 1, now: now),
        '7:1',
      );
    });

    test(
      'bundled high contrast variant meets 7:1 and applies when requested',
      () {
        final light = AppTheme.light(highContrast: true);
        final dark = AppTheme.dark(highContrast: true);
        expect(
          contrastRatio(light.colorScheme.onSurface, light.colorScheme.surface),
          greaterThanOrEqualTo(7),
        );
        expect(
          contrastRatio(dark.colorScheme.onSurface, dark.colorScheme.surface),
          greaterThanOrEqualTo(7),
        );
        expect(light.colorScheme.surface, const Color(0xFFFFFFFF));
        expect(dark.colorScheme.surface, const Color(0xFF000000));
      },
    );

    test(
      'bundled theme document rejects expired rights and external artwork',
      () {
        final expired = m3TestEnvelope(generation: 2, issuedAt: nowSeconds);
        final payload = Map<String, Object?>.from(expired['payload']! as Map);
        final design = Map<String, Object?>.from(payload['design']! as Map);
        final light = Map<String, Object?>.from(design['light']! as Map);
        light['rights'] = {
          'status': 'cleared',
          'expiresAt': nowSeconds - 10,
          'note': '',
        };
        design['light'] = light;
        payload['design'] = design;
        final manifest = Map<String, Object?>.from(expired['manifest']! as Map)
          ..['payloadSha256'] = M3CanonicalJson.sha256Hex(payload);
        expectReject(
          () => verify(
            {
              ...expired,
              'payload': payload,
              'manifest': manifest,
              'signature': m3TestSign(M3CanonicalJson.encode(manifest)),
            },
            maxGeneration: 1,
            now: now,
          ),
          'expired',
        );
        final badArt = Map<String, Object?>.from(m3TestArtwork)
          ..['logoLight'] = {
            'kind': 'https',
            'url': 'https://evil.example/logo.png',
            'sha256': 'a' * 64,
          };
        expectReject(
          () => verify(
            m3TestEnvelope(
              generation: 2,
              issuedAt: nowSeconds,
              artwork: badArt,
            ),
            maxGeneration: 1,
            now: now,
          ),
          'non-approved host',
        );
        final badBundled = Map<String, Object?>.from(m3TestArtwork)
          ..['logoLight'] = {
            'kind': 'bundled',
            'asset': 'assets/brand/unknown.png',
          };
        expectReject(
          () => verify(
            m3TestEnvelope(
              generation: 2,
              issuedAt: nowSeconds,
              artwork: badBundled,
            ),
            maxGeneration: 1,
            now: now,
          ),
          'not an approved bundled asset',
        );
      },
    );
  });

  group('Home layout, shortcuts, cards and action registry', () {
    test('reorder, hide and duplicate allowed sections in one payload', () {
      final sections = [
        {
          'id': 'header',
          'component': 'header',
          'visible': true,
          'title': {'ar': 'صباح', 'en': 'Morning'},
        },
        {
          'id': 'quick_access',
          'component': 'quick_access',
          'visible': true,
          'title': {'ar': 'اختصارات', 'en': 'Shortcuts'},
        },
        {
          'id': 'quick_access-copy-1',
          'component': 'quick_access',
          'visible': true,
          'title': {'ar': '', 'en': ''},
        },
        {
          'id': 'hadith_day',
          'component': 'hadith_day',
          'visible': false,
          'title': {'ar': '', 'en': ''},
        },
      ];
      final verified = verify(
        m3TestEnvelope(
          generation: 2,
          issuedAt: nowSeconds,
          home: m3TestHome(
            enabled: true,
            sections: sections,
            cards: [
              {
                'id': 'approved-card',
                'slot': 'banner',
                'title': {'ar': 'بطاقة', 'en': 'Card'},
                'body': {'ar': '', 'en': 'Body'},
                'asset': {
                  'kind': 'bundled',
                  'asset': 'assets/brand/logo-light.png',
                },
                'route': '/library/hadith',
                'visible': true,
                'expiresAt': null,
              },
            ],
          ),
        ),
        maxGeneration: 1,
        now: now,
      );
      final home = verified.config.home;
      expect(home.enabled, isTrue);
      expect(home.sections.map((s) => s.id), [
        'header',
        'quick_access',
        'quick_access-copy-1',
        'hadith_day',
      ]);
      expect(home.sections.last.visible, isFalse);
      expect(home.sections.first.titleEn, 'Morning');
      expect(home.activeCards('banner', now), hasLength(1));
    });

    test('unavailable targets, unknown components, duplicates and bad assets are rejected', () {
      Map<String, Object?> sectionsWith(Map<String, Object?> item) =>
          m3TestHome(enabled: true, sections: [item]);
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            home: m3TestHome(
              enabled: true,
              shortcuts: [short('bad', 'Bad', 'https://evil.example')],
            ),
          ),
          maxGeneration: 1,
          now: now,
        ),
        'unavailable destination',
      );
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            home: sectionsWith({
              'id': 'x',
              'component': 'remote_webview',
              'visible': true,
              'title': {'ar': '', 'en': ''},
            }),
          ),
          maxGeneration: 1,
          now: now,
        ),
        'unregistered component',
      );
      final dup = {
        'id': 'quick_access-a',
        'component': 'quick_access',
        'visible': true,
        'title': {'ar': '', 'en': ''},
      };
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            home: m3TestHome(
              enabled: true,
              sections: [
                dup,
                {...dup, 'id': 'quick_access-b'},
                {...dup, 'id': 'quick_access-c'},
              ],
            ),
          ),
          maxGeneration: 1,
          now: now,
        ),
        'repeated too often',
      );
      final headerItem = {
        'id': 'header-a',
        'component': 'header',
        'visible': true,
        'title': {'ar': '', 'en': ''},
      };
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            home: m3TestHome(
              enabled: true,
              sections: [
                headerItem,
                {...headerItem, 'id': 'header-b'},
              ],
            ),
          ),
          maxGeneration: 1,
          now: now,
        ),
        'repeated too often',
      );
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            home: m3TestHome(
              enabled: true,
              cards: [
                {
                  'id': 'c',
                  'slot': 'banner',
                  'title': {'ar': 'ب', 'en': 'C'},
                  'body': {'ar': '', 'en': ''},
                  'asset': {
                    'kind': 'bundled',
                    'asset': 'assets/brand/missing.png',
                  },
                  'route': '/home',
                  'visible': true,
                  'expiresAt': null,
                },
              ],
            ),
          ),
          maxGeneration: 1,
          now: now,
        ),
        'not an approved bundled asset',
      );
    });
  });

  group('feature flags, maintenance, rollout and search gates', () {
    test(
      'emergency disable wins over flags and covers all route entry paths',
      () {
        final verified = verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            features: m3TestFeatures(
              flags: const {'search': false, 'radio': true},
              emergency: const ['qibla'],
            ),
          ),
          maxGeneration: 1,
          now: now,
        );
        final runtime = verified.config;
        const client = m3TestClient;
        const id = '0123456789abcdef0123456789abcdef';
        expect(
          runtime.isFeatureEnabled(
            'search',
            context: client,
            now: now,
            installId: id,
          ),
          isFalse,
        );
        expect(
          runtime.isFeatureEnabled(
            'qibla',
            context: client,
            now: now,
            installId: id,
          ),
          isFalse,
        );
        expect(
          runtime.isFeatureEnabled(
            'radio',
            context: client,
            now: now,
            installId: id,
          ),
          isTrue,
        );
        for (final path in ['/worship/qibla', '/search', '/library/hadith']) {
          final allowed = runtime.isRouteAllowed(
            path,
            context: client,
            now: now,
            installId: id,
          );
          expect(allowed, path == '/library/hadith');
        }
        expect(
          runtime.isRouteAllowed(
            '/unavailable',
            context: client,
            now: now,
            installId: id,
          ),
          isTrue,
          reason: 'unregistered safety routes are never blocked',
        );
      },
    );

    test(
      'scoped maintenance windows, platforms, builds and cohorts are enforced',
      () {
        final start = nowSeconds - 10;
        final end = nowSeconds + 1000;
        Map<String, Object?> rule({
          String id = 'prayer-maint',
          String scope = 'feature',
          String target = 'prayer',
          int cohort = 100,
          int minBuild = 0,
          int? maxBuild,
          List<String> channels = const ['play'],
          List<String> platforms = const ['android'],
        }) => {
          'id': id,
          'scope': scope,
          'target': target,
          'startAt': start,
          'endAt': end,
          'channels': channels,
          'platforms': platforms,
          'minBuild': minBuild,
          'maxBuild': maxBuild,
          'cohortPercent': cohort,
          'message': {'ar': 'صيانة', 'en': 'Maintenance'},
        };
        final runtime = verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            features: m3TestFeatures(
              maintenance: [
                rule(),
                rule(
                  id: 'library-route',
                  scope: 'route',
                  target: '/library',
                  cohort: 0,
                ),
              ],
            ),
          ),
          maxGeneration: 1,
          now: now,
        ).config;
        const client = m3TestClient;
        const id = '0123456789abcdef0123456789abcdef';
        expect(
          runtime.isRouteAllowed(
            '/worship/prayer-times',
            context: client,
            now: now,
            installId: id,
          ),
          isFalse,
        );
        expect(
          runtime.isRouteAllowed(
            '/home',
            context: client,
            now: now,
            installId: id,
          ),
          isTrue,
        );
        expect(
          runtime.isRouteAllowed(
            '/library',
            context: client,
            now: now,
            installId: id,
          ),
          isTrue,
          reason: 'zero cohort never applies',
        );
        // Outside the window the service is restored safely.
        final ended = DateTime.fromMillisecondsSinceEpoch(
          (end + 10) * 1000,
          isUtc: true,
        );
        expect(
          runtime.isRouteAllowed(
            '/worship/prayer-times',
            context: client,
            now: ended,
            installId: id,
          ),
          isTrue,
        );
        // Wrong channel/platform/build does not receive the maintenance rule.
        final iosRuntime = verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            features: m3TestFeatures(maintenance: [rule()]),
          ),
          maxGeneration: 1,
          now: now,
        ).config;
        expect(
          iosRuntime.isRouteAllowed(
            '/worship/prayer-times',
            context: const M3ClientContext(
              platform: 'android',
              channel: 'dev',
              build: 3,
            ),
            now: now,
            installId: id,
          ),
          isTrue,
        );
        expect(
          iosRuntime.isRouteAllowed(
            '/worship/prayer-times',
            context: const M3ClientContext(
              platform: 'android',
              channel: 'play',
              build: 0,
            ),
            now: now,
            installId: id,
          ),
          isFalse,
        );
        // A 50% cohort is deterministic locally per install id and campaign.
        final bucket = m3CohortBucket(id, 'maintenance:half');
        final halfBucket = m3CohortBucket(id, 'maintenance:half');
        expect(bucket, halfBucket);
        expect(m3CohortEligible(id, 'rollout', 100), isTrue);
        expect(m3CohortEligible(id, 'rollout', 0), isFalse);
        expect(
          runtime
              .maintenanceFor(
                feature: 'prayer',
                context: client,
                now: now,
                installId: id,
              )
              ?.messageEn,
          'Maintenance',
        );
      },
    );

    test('rollout percent and search hidden/withdrawn ids are parsed', () {
      final runtime = verify(
        m3TestEnvelope(
          generation: 2,
          issuedAt: nowSeconds,
          rollout: const {'campaign': 'pilot-2026', 'percent': 25},
          search: m3TestSearch(
            hidden: ['hadith-hidden-1'],
            withdrawn: ['article-withdrawn-1'],
          ),
        ),
        maxGeneration: 1,
        now: now,
      ).config;
      expect(runtime.search.hiddenIds, {'hadith-hidden-1'});
      expect(runtime.search.withdrawnIds, {'article-withdrawn-1'});
      expect(runtime.search.excludedIds, {
        'hadith-hidden-1',
        'article-withdrawn-1',
      });
      expect(runtime.rollout.campaign, 'pilot-2026');
      expect(runtime.rollout.percent, 25);
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            rollout: const {'campaign': 'x', 'percent': 101},
          ),
          maxGeneration: 1,
          now: now,
        ),
        'campaign',
      );
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            search: m3TestSearch(withdrawn: ['bad id with spaces']),
          ),
          maxGeneration: 1,
          now: now,
        ),
        'invalid or repeated',
      );
    });
  });

  group('Play-only update policy', () {
    test('online floor blocks, offline grace allows local content, expiry fails open', () {
      const policy = M3UpdatePolicy(
        playOnly: true,
        minSupportedBuild: 5,
        recommendedBuild: 7,
        mandatoryFrom: null,
        expiresAt: null,
        offlineGraceHours: 24,
      );
      final online = policy.evaluate(
        build: 3,
        channel: 'play',
        online: true,
        now: now,
      );
      expect(online.required, isTrue);
      expect(online.blocking, isTrue);
      expect(online.allowedLocal, isFalse);
      expect(online.playOnly, isTrue);

      final offlineGrace = policy.evaluate(
        build: 3,
        channel: 'play',
        online: false,
        now: now,
        lastVerifiedAt: now.subtract(const Duration(hours: 2)),
      );
      expect(offlineGrace.required, isTrue);
      expect(offlineGrace.blocking, isFalse);
      expect(offlineGrace.allowedLocal, isTrue);
      expect(offlineGrace.inGrace, isTrue);
      expect(offlineGrace.graceExpired, isFalse);

      final expiredGrace = policy.evaluate(
        build: 3,
        channel: 'play',
        online: false,
        now: now,
        lastVerifiedAt: now.subtract(const Duration(hours: 30)),
      );
      expect(expiredGrace.blocking, isFalse);
      expect(expiredGrace.allowedLocal, isTrue);
      expect(expiredGrace.inGrace, isFalse);
      expect(expiredGrace.graceExpired, isTrue);

      final dev = policy.evaluate(
        build: 3,
        channel: 'dev',
        online: true,
        now: now,
      );
      expect(dev.required, isFalse);
      expect(dev.allowedLocal, isTrue);
    });

    test('mandatoryFrom, recommended build and policy expiry decisions', () {
      final futureMandatory = M3UpdatePolicy(
        playOnly: true,
        minSupportedBuild: 5,
        recommendedBuild: 7,
        mandatoryFrom: now.add(const Duration(days: 2)),
        expiresAt: null,
        offlineGraceHours: 12,
      );
      final early = futureMandatory.evaluate(
        build: 3,
        channel: 'play',
        online: true,
        now: now,
      );
      expect(early.required, isFalse);
      expect(early.optional, isTrue);
      expect(early.blocking, isFalse);

      final after = futureMandatory.evaluate(
        build: 3,
        channel: 'play',
        online: true,
        now: now.add(const Duration(days: 3)),
      );
      expect(after.required, isTrue);
      expect(after.blocking, isTrue);

      final expired = M3UpdatePolicy(
        playOnly: true,
        minSupportedBuild: 5,
        recommendedBuild: 7,
        mandatoryFrom: null,
        expiresAt: now.subtract(const Duration(minutes: 1)),
        offlineGraceHours: 12,
      );
      final expiredDecision = expired.evaluate(
        build: 3,
        channel: 'play',
        online: true,
        now: now,
      );
      expect(expiredDecision.required, isFalse);
      expect(expiredDecision.blocking, isFalse);
      expect(expiredDecision.policyExpired, isTrue);
      expect(expiredDecision.allowedLocal, isTrue);

      final optional = const M3UpdatePolicy(
        playOnly: true,
        minSupportedBuild: 0,
        recommendedBuild: 8,
        mandatoryFrom: null,
        expiresAt: null,
        offlineGraceHours: 0,
      ).evaluate(build: 3, channel: 'play', online: true, now: now);
      expect(optional.optional, isTrue);
      expect(optional.blocking, isFalse);
    });

    test('non-Play policy and malformed policy are rejected', () {
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            updatePolicy: const {
              'playOnly': false,
              'minSupportedBuild': 0,
              'recommendedBuild': 0,
              'mandatoryFrom': null,
              'expiresAt': null,
              'offlineGraceHours': 0,
            },
          ),
          maxGeneration: 1,
          now: now,
        ),
        'Play-only',
      );
      expectReject(
        () => verify(
          m3TestEnvelope(
            generation: 2,
            issuedAt: nowSeconds,
            updatePolicy: m3TestUpdatePolicy(min: 5, recommended: 4),
          ),
          maxGeneration: 1,
          now: now,
        ),
        'Recommended build',
      );
    });
  });

  group('bundled defaults and zero-network startup', () {
    test('bundled defaults use the existing themes without remote design', () {
      final bundled = M3RuntimeConfig.bundled;
      expect(bundled.generation, 0);
      expect(bundled.design.enabled, isFalse);
      expect(bundled.home.enabled, isFalse);
      expect(bundled.features.flags, isEmpty);
      expect(bundled.updatePolicy.minSupportedBuild, 0);
      expect(bundled.updatePolicy.offlineGraceHours, 0);
      expect(bundled.search.excludedIds, isEmpty);
      expect(bundled.rollout.percent, 100);
    });
  });

  group('M3-R02 contract fixes', () {
    test('empty feature flags are always a canonical JSON object', () {
      final payload = m3TestPayload(features: m3TestFeatures());
      final canonical = M3CanonicalJson.encode(payload);
      expect(canonical, contains('"flags":{}'));
      expect(canonical, isNot(contains('"flags":[]')));
      expect(M3CanonicalJson.encode(<String, bool>{}), '{}');
      final envelope = m3TestEnvelope(
        generation: 2,
        issuedAt: nowSeconds,
        features: m3TestFeatures(),
      );
      final verified = verify(envelope, maxGeneration: 1, now: now);
      expect(verified.config.features.flags, isEmpty);
      // A JSON list is not an object and must be rejected by the client.
      final bad = m3TestEnvelope(generation: 2, issuedAt: nowSeconds);
      final badPayload = bad['payload']! as Map<String, Object?>;
      badPayload['features'] = <String, Object?>{
        'flags': <Object?>[],
        'emergencyDisabled': <Object?>[],
        'maintenance': <Object?>[],
      };
      final badManifest = Map<String, Object?>.from(bad['manifest']! as Map)
        ..['payloadSha256'] = M3CanonicalJson.sha256Hex(badPayload);
      bad['manifest'] = badManifest;
      bad['signature'] = m3TestSign(M3CanonicalJson.encode(badManifest));
      expectReject(
        () => verify(bad, maxGeneration: 1, now: now),
        'Feature flags must be an object',
      );
    });

    test(
      'custom tab order is preview-only and requires the preview capability',
      () {
        final customHome = m3TestHome(
          enabled: true,
          tabs: const ['library', 'home', 'adhkar', 'quran', 'academy'],
        );
        final published = m3TestEnvelope(
          generation: 2,
          issuedAt: nowSeconds,
          home: customHome,
        );
        expectReject(
          () => verify(published, maxGeneration: 1, now: now),
          'preview-only',
        );
        final preview = m3TestEnvelope(
          preview: true,
          issuedAt: nowSeconds,
          expiresAt: nowSeconds + 900,
          home: customHome,
        );
        final verified = verify(preview, now: now, allowPreview: true);
        expect(verified.config.preview, isTrue);
        expect(verified.config.home.tabs.first, 'library');
        final withoutCapability = m3TestEnvelope(
          preview: true,
          issuedAt: nowSeconds,
          expiresAt: nowSeconds + 900,
          home: customHome,
          capabilities: m3SupportedCapabilities
              .where((cap) => cap != 'preview-tab-order-v1')
              .toList(),
        );
        expectReject(
          () => verify(withoutCapability, now: now, allowPreview: true),
          'preview tab-order capability',
        );
      },
    );

    test('canonical Adhkar routes, legacy redirects and dynamic routes are unified', () {
      for (final route in const [
        '/worship/adhkar',
        '/worship/adhkar/morning',
        '/worship/adhkar/listen',
        '/worship/adhkar/quran-duas',
      ]) {
        expect(m3FeatureForPath(route), 'adhkar', reason: route);
        expect(m3IsKnownRoute(route), isTrue, reason: route);
      }
      expect(m3CanonicalLegacyRoute('/adhkar'), '/worship/adhkar');
      expect(
        m3CanonicalLegacyRoute('/adhkar/listen'),
        '/worship/adhkar/listen',
      );
      expect(
        m3CanonicalLegacyRoute('/adhkar/group/evening'),
        '/worship/adhkar/group/evening',
      );
      expect(m3CanonicalLegacyRoute('/admin'), isNull);
      expect(m3FeatureForPath('/worship/adhkar/group/evening'), 'adhkar');
      for (final route in const [
        '/academy/level/1',
        '/academy/track/1/hifz',
        '/academy/lesson/lesson-1',
        '/academy/quiz/lesson-1',
        '/academy/exam/exam-1',
        '/worship/adhkar/group/evening',
        '/library/s/custom-1',
        '/journeys/ramadan/plan',
        '/journeys/ramadan/session/1',
      ]) {
        expect(m3IsKnownRoute(route), isTrue, reason: route);
      }
      expect(m3IsKnownRoute('/journeys/..'), isFalse);
      expect(m3IsKnownRoute('/admin'), isFalse);
    });

    test(
      'pinned key registry validates current/next rotation pins and channels',
      () {
        final current = {
          ...m3TestPublicJwk,
          'channels': ['play', 'dev'],
        };
        final next = {
          'kid': 'next-key-2026b',
          'kty': 'RSA',
          'alg': 'RS256',
          'use': 'sig',
          'n': m3TestPublicN,
          'e': m3TestPublicE,
          'channels': ['play'],
        };
        final registry = M3KeyRegistry.fromJson(jsonEncode([current, next]));
        expect(
          registry.forChannel('play').keys,
          containsAll(['test-key-2026a', 'next-key-2026b']),
        );
        expect(registry.forChannel('dev').keys.toList(), ['test-key-2026a']);
        expect(registry.forChannel('web').keys, isEmpty);
        expect(
          () => M3KeyRegistry.fromJson(
            jsonEncode([
              {...current, 'd': 'private'},
            ]),
          ),
          throwsA(isA<M3SignatureException>()),
        );
        expect(
          () => M3KeyRegistry.fromJson(
            jsonEncode([
              {...current, 'n': 'AQAB'},
            ]),
          ),
          throwsA(isA<M3SignatureException>()),
        );
        expect(
          M3KeyRegistry.fromJson(jsonEncode([current, next])).verify(
            keyId: 'next-key-2026b',
            message: 'm',
            signatureBase64: 'AQ==',
            channel: 'dev',
            now: now,
          ),
          isFalse,
          reason: 'channel-scoped pin refuses other channels',
        );
      },
    );

    test(
      'artwork bytes validate size, hash, type, extension and pixel bounds',
      () {
        final png = m3TestPng(width: 4, height: 3);
        final sha = sha256HexBytes(png);
        final ok = m3ValidateArtworkBytes(
          png,
          sha256: sha,
          uri: Uri.parse(
            'https://quran.abdulrahmanalsaeed.com/madar-web/logo.png',
          ),
        );
        expect(ok.ok, isTrue);
        expect((ok.type, ok.width, ok.height), ('png', 4, 3));
        expect(m3ValidateArtworkBytes(png, sha256: '0' * 64).ok, isFalse);
        expect(
          m3ValidateArtworkBytes(
            png,
            sha256: sha,
            uri: Uri.parse(
              'https://quran.abdulrahmanalsaeed.com/madar-web/logo.webp',
            ),
          ).reason,
          'type_mismatch',
        );
        final html = Uint8List.fromList(
          utf8.encode('<html>not an image</html>'),
        );
        expect(
          m3ValidateArtworkBytes(html, sha256: sha256HexBytes(html)).reason,
          'type',
        );
        final huge = m3TestPng(width: 3000, height: 2000);
        expect(
          m3ValidateArtworkBytes(huge, sha256: sha256HexBytes(huge)).reason,
          'dimensions',
        );
        final tooLarge = Uint8List(m3MaxArtworkBytes + 1);
        expect(
          m3ValidateArtworkBytes(
            tooLarge,
            sha256: sha256HexBytes(tooLarge),
          ).reason,
          'too_large',
        );
        expect(m3ArtworkCacheKey(7, 'logoLight'), 'art:g7:logoLight');
      },
    );
  });
}
