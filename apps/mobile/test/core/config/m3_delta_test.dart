import 'dart:convert';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/config/m3_delta.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';

import 'm3_test_fixture.dart';

/// REQ-142 on the device: a signed difference gives exactly the complete
/// release, and anything else falls back to the complete release at once.
void main() {
  final now = DateTime.now().toUtc();
  final seconds = now.millisecondsSinceEpoch ~/ 1000;
  final later = now.add(const Duration(seconds: 1));

  Map<String, Object?> release(
    int generation, {
    int button = 14,
    Map<String, bool> flags = const {'search': true},
    Map<String, Object?>? artwork,
  }) {
    final tokens = jsonDecode(jsonEncode(m3TestTokens)) as Map<String, Object?>;
    (tokens['radii']! as Map)['button'] = button;
    return jsonDecode(
      jsonEncode(
        m3TestEnvelope(
          generation: generation,
          issuedAt: seconds,
          tokens: tokens,
          features: m3TestFeatures(flags: flags),
          artwork: artwork,
        ),
      ),
    ) as Map<String, Object?>;
  }

  /// The three kinds of step this test needs, signed like the publisher does.
  Map<String, Object?> difference(
    Map<String, Object?> base,
    Map<String, Object?> target,
    List<Object?> ops, {
    void Function(Map<String, Object?> about)? change,
  }) {
    final from = base['manifest']! as Map;
    final to = target['manifest']! as Map;
    final about = <String, Object?>{
      'schemaVersion': 1,
      'kind': 'madar-config-delta-manifest',
      'capability': 'config-delta-v1',
      'channel': 'play',
      'platform': 'android',
      'renderer': 'flutter',
      'baseGeneration': from['generation'],
      'baseManifestSha256': M3CanonicalJson.sha256Hex(from),
      'basePayloadSha256': from['payloadSha256'],
      'targetGeneration': to['generation'],
      'targetManifestSha256': M3CanonicalJson.sha256Hex(to),
      'targetPayloadSha256': to['payloadSha256'],
      'opsSha256': M3CanonicalJson.sha256Hex(ops),
      'issuedAt': seconds,
      'keyId': m3TestKeyId,
      'algorithm': 'RS256',
    };
    change?.call(about);
    return {
      'version': 1,
      'kind': 'madar-config-delta',
      'delta': about,
      'signature': m3TestSign(M3CanonicalJson.encode(about)),
      'ops': ops,
      'target': {'manifest': to, 'signature': target['signature']},
    };
  }

  final one = release(1);
  final two = release(2, button: 22, flags: const {});
  const steps = <Object?>[
    [
      's',
      ['generation'],
      2,
    ],
    [
      's',
      ['design', 'tokens', 'radii', 'button'],
      22,
    ],
    [
      'd',
      ['features', 'flags', 'search'],
    ],
  ];

  late List<(Uri, String?)> asked;
  late List<M3FetchResponse> answers;
  late InMemoryKeyValueStore store;
  late MemoryM3ConfigCache cache;
  late int pictures;

  ProviderContainer device({Uint8List? picture}) {
    final container = ProviderContainer(
      overrides: [
        keyValueStoreProvider.overrideWithValue(store),
        m3ConfigCacheProvider.overrideWithValue(cache),
        m3PinnedKeysProvider.overrideWithValue(m3TestRegistry),
        m3ClientContextProvider.overrideWithValue(m3TestClient),
        m3ConfigFetcherProvider.overrideWithValue((uri, etag) async {
          asked.add((uri, etag));
          return answers.removeAt(0);
        }),
        m3ArtworkFetcherProvider.overrideWithValue((uri) async {
          pictures++;
          return picture;
        }),
      ],
    );
    addTearDown(container.dispose);
    return container;
  }

  M3FetchResponse ok(Object body, [String tag = '"t"']) =>
      M3FetchResponse(status: 200, body: jsonEncode(body), etag: tag);

  Future<ProviderContainer> holding(Map<String, Object?> envelope) async {
    final container = device();
    answers = [ok(envelope, '"held"')];
    await container.read(m3ConfigControllerProvider.notifier).refresh(now: now);
    expect(container.read(m3ConfigControllerProvider).generation, 1);
    asked.clear();
    return container;
  }

  Future<void> until(bool Function() done) async {
    for (var i = 0; i < 400 && !done(); i++) {
      await Future<void>.delayed(const Duration(milliseconds: 5));
    }
  }

  setUp(() {
    asked = [];
    answers = [];
    pictures = 0;
    store = InMemoryKeyValueStore();
    cache = MemoryM3ConfigCache();
  });

  test('one request brings the difference, and the result is the complete '
      'release, also after an offline restart', () async {
    final first = device();
    answers = [ok(one, '"held"')];
    final controller = first.read(m3ConfigControllerProvider.notifier);
    await controller.refresh(now: now);
    expect(asked.single.$1.queryParameters.containsKey('delta'), isFalse);
    asked.clear();

    answers = [ok(difference(one, two, steps), '"new"')];
    await controller.refresh(now: later);
    expect(asked, hasLength(1));
    expect(asked.single.$2, '"held"');
    expect(asked.single.$1.queryParameters['delta'], '1');
    expect(
      asked.single.$1.queryParameters['base'],
      M3CanonicalJson.sha256Hex(one['manifest']),
    );
    final state = first.read(m3ConfigControllerProvider);
    expect(state.generation, 2);
    expect(state.rejectedReason, isNull);
    expect(state.runtime.design.runtime.tokens.buttonRadius, 22);
    expect(state.runtime.features.flags, isEmpty);
    expect(
      M3CanonicalJson.encode(jsonDecode(state.envelopeJson!)),
      M3CanonicalJson.encode(two),
    );
    expect(store.getString(m3ConfigCacheKeys.previous), jsonEncode(one));

    // The next check sends the new tag, and a 304 confirms the rebuilt text.
    answers = [const M3FetchResponse(status: 304, etag: '"new"')];
    await controller.refresh(now: later);
    expect(asked.last.$2, '"new"');
    expect(first.read(m3ConfigControllerProvider).rejectedReason, isNull);

    // No network at the next start: the complete release is on the device.
    first.dispose();
    final second = device();
    expect(second.read(m3ConfigControllerProvider).generation, 2);
    expect(
      second
          .read(m3ConfigControllerProvider)
          .runtime
          .design
          .runtime
          .tokens
          .buttonRadius,
      22,
    );
  });

  group('falls back to the complete release', () {
    final wrongTarget = jsonDecode(jsonEncode(two)) as Map<String, Object?>
      ..['signature'] = one['signature'];
    final lying = [
      steps[0],
      [
        's',
        ['design', 'tokens', 'radii', 'button'],
        23,
      ],
      steps[2],
    ];
    Map<String, Object?> after(void Function(Map<String, Object?>) work) {
      final d = jsonDecode(
        jsonEncode(difference(one, two, steps)),
      ) as Map<String, Object?>;
      work(d);
      return d;
    }

    final cases = <String, (String, Map<String, Object?>)>{
      'another base': (
        'another base',
        difference(release(1, button: 9), two, steps),
      ),
      'another base generation': (
        'another base',
        difference(one, two, steps, change: (a) => a['baseGeneration'] = 7),
      ),
      'another channel': (
        'another reader',
        difference(one, two, steps, change: (a) => a['channel'] = 'dev'),
      ),
      'going backwards': (
        'forward',
        difference(one, one, steps, change: (a) => a['targetGeneration'] = 1),
      ),
      'from the future': (
        'future',
        difference(
          one,
          two,
          steps,
          change: (a) => a['issuedAt'] = seconds + 90000,
        ),
      ),
      'a changed step': (
        'not the signed ones',
        after((d) => ((d['ops']! as List)[1] as List)[2] = 60),
      ),
      'a broken signature': (
        'signature',
        after((d) => d['signature'] = two['signature']),
      ),
      'steps that give something else': (
        'rebuilt target',
        difference(one, two, lying),
      ),
      'a step to nowhere': (
        'not there',
        difference(one, two, const [
          [
            's',
            ['design', 'nothing', 'x'],
            1,
          ],
        ]),
      ),
      'a target that is not signed': ('', difference(one, wrongTarget, steps)),
      'an unknown field': ('unknown fields', after((d) => d['more'] = true)),
      'an unknown version': ('version', after((d) => d['version'] = 2)),
    };
    for (final entry in cases.entries) {
      test(entry.key, () async {
        final (why, delta) = entry.value;
        // Each check stands on its own; only the target's signature is left
        // to the ordinary verifier behind it.
        String rebuild() => M3ConfigDelta.rebuild(
          delta,
          baseEnvelope: jsonEncode(one),
          baseGeneration: 1,
          keys: m3TestRegistry,
          context: m3TestClient,
          now: later,
        );
        if (why.isEmpty) {
          expect(rebuild(), isNotEmpty);
        } else {
          expect(
            rebuild,
            throwsA(isA<Exception>().having((e) => '$e', 'why', contains(why))),
          );
        }
        final container = await holding(one);
        answers = [ok(delta), ok(two, '"full"')];
        await container
            .read(m3ConfigControllerProvider.notifier)
            .refresh(now: later);
        expect(asked, hasLength(2));
        expect(asked.last.$1.queryParameters.containsKey('delta'), isFalse);
        expect(asked.last.$2, isNull);
        final state = container.read(m3ConfigControllerProvider);
        expect(state.generation, 2);
        expect(state.envelopeJson, jsonEncode(two));
        expect(state.rejectedReason, isNull);
      });
    }
  });

  test('a cut connection keeps the release in use', () async {
    final container = await holding(one);
    final controller = container.read(m3ConfigControllerProvider.notifier);
    answers = [
      const M3FetchResponse(
        status: 200,
        body: '{"kind":"madar-config-delta","version":1,"ops":[[',
      ),
      const M3FetchResponse(status: 0),
    ];
    await controller.refresh(now: later);
    expect(container.read(m3ConfigControllerProvider).generation, 1);
    // The server is not asked twice for a difference that could not be used.
    asked.clear();
    answers = [const M3FetchResponse(status: 0)];
    await controller.refresh(now: later);
    expect(asked.single.$1.queryParameters.containsKey('delta'), isFalse);
  });

  test('a full disk keeps the release in use', () async {
    final container = await holding(one);
    final controller = container.read(m3ConfigControllerProvider.notifier);
    cache.failNextWrite = true;
    answers = [ok(difference(one, two, steps))];
    await controller.refresh(now: later);
    expect(container.read(m3ConfigControllerProvider).generation, 1);
    expect(await cache.readActiveEnvelope(), jsonEncode(one));
    expect(store.getString(m3ConfigCacheKeys.active), jsonEncode(one));

    answers = [ok(difference(one, two, steps))];
    await controller.refresh(now: later);
    expect(container.read(m3ConfigControllerProvider).generation, 2);
  });

  test('a server without differences answers as before', () async {
    final container = await holding(one);
    answers = [ok(two)];
    await container
        .read(m3ConfigControllerProvider.notifier)
        .refresh(now: later);
    expect(asked, hasLength(1));
    expect(container.read(m3ConfigControllerProvider).generation, 2);
  });

  test('the same release written another way is not a replay', () async {
    final container = await holding(one);
    final controller = container.read(m3ConfigControllerProvider.notifier);
    answers = [ok(difference(one, two, steps))];
    await controller.refresh(now: later);
    final reordered = Map<String, Object?>.fromEntries(
      two.entries.toList().reversed,
    );
    answers = [ok(reordered)];
    await controller.refresh(now: later);
    final state = container.read(m3ConfigControllerProvider);
    expect(state.generation, 2);
    expect(state.rejectedReason, isNull);
    expect(M3ConfigDelta.sameRelease(jsonEncode(one), jsonEncode(two)), false);
  });

  test('a picture that did not change is not fetched again', () async {
    final picture = m3TestPng();
    Map<String, Object?> art(String name) => {
      ...m3TestArtwork,
      'logoLight': {
        'kind': 'https',
        'url': 'https://quran.abdulrahmanalsaeed.com/uploads/m3/$name.png',
        'sha256': sha256.convert(picture).toString(),
      },
    };
    final a = release(1, artwork: art('logo'));
    final b = release(2, button: 22, flags: const {}, artwork: art('logo'));
    final first = device(picture: picture);
    answers = [ok(a, '"held"')];
    await first.read(m3ConfigControllerProvider.notifier).refresh(now: now);
    await until(() => cache.artwork.isNotEmpty);
    expect(pictures, 1);
    first.dispose();

    // A fresh start, and the new release arrives before anything else is read.
    final second = device(picture: picture);
    answers = [ok(difference(a, b, steps))];
    await second.read(m3ConfigControllerProvider.notifier).refresh(now: later);
    await until(
      () => second
          .read(m3ConfigControllerProvider)
          .artwork
          .containsKey('logoLight'),
    );
    final state = second.read(m3ConfigControllerProvider);
    expect(state.generation, 2);
    expect(state.artwork['logoLight'], picture);
    expect(pictures, 1);
  });
}
