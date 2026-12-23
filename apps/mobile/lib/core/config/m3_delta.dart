import 'dart:convert';

import 'package:crypto/crypto.dart';

import 'm3_config.dart';
import 'm3_crypto.dart';
import 'm3_parse.dart';

/// Signed differences between two signed configuration releases (REQ-142).
///
/// A difference only saves bytes. [rebuild] turns it into the complete signed
/// envelope of the target, which then passes the ordinary verifier and the
/// ordinary atomic activation. Anything unexpected throws, and the caller
/// asks for the complete release instead.
abstract final class M3ConfigDelta {
  static const _maxOps = 2000;
  static const _maxDepth = 24;

  static bool isDelta(Object? decoded) =>
      decoded is Map && decoded['kind'] == 'madar-config-delta';

  /// The digest by which the feed knows the release a device already holds.
  static String? baseOf(String? envelopeJson) {
    if (envelopeJson == null) return null;
    try {
      final envelope = m3Object(jsonDecode(envelopeJson), 'Envelope');
      return M3CanonicalJson.sha256Hex(
        m3Object(envelope['manifest'], 'Manifest'),
      );
    } on Object {
      return null;
    }
  }

  static String rebuild(
    Map<String, Object?> delta, {
    required String baseEnvelope,
    required int baseGeneration,
    required M3KeyRegistry keys,
    required M3ClientContext context,
    DateTime? now,
  }) {
    m3ExactKeys(delta, const {
      'version',
      'kind',
      'delta',
      'signature',
      'ops',
      'target',
    }, 'Difference');
    if (delta['version'] != 1) {
      throw const FormatException('Unsupported difference version');
    }
    final about = m3Object(delta['delta'], 'Difference manifest');
    m3ExactKeys(about, const {
      'schemaVersion',
      'kind',
      'capability',
      'channel',
      'platform',
      'renderer',
      'baseGeneration',
      'baseManifestSha256',
      'basePayloadSha256',
      'targetGeneration',
      'targetManifestSha256',
      'targetPayloadSha256',
      'opsSha256',
      'issuedAt',
      'keyId',
      'algorithm',
    }, 'Difference manifest');
    if (about['kind'] != 'madar-config-delta-manifest' ||
        about['capability'] != 'config-delta-v1' ||
        about['algorithm'] != 'RS256') {
      throw const FormatException('Unknown kind of difference');
    }
    final at = (now ?? DateTime.now()).toUtc();
    final issued = m3IntRange(
      about['issuedAt'],
      1,
      4102444800,
      'Difference time',
    );
    if (issued > at.millisecondsSinceEpoch ~/ 1000 + 300) {
      throw const FormatException('Difference is from the future');
    }
    if (about['channel'] != context.channel ||
        about['platform'] != context.platform ||
        about['renderer'] != context.renderer) {
      throw const FormatException('Difference targets another reader');
    }
    if (!keys.verify(
      keyId: m3String(about['keyId'], 'Key id', maxBytes: 64),
      message: M3CanonicalJson.encode(about),
      signatureBase64: m3String(delta['signature'], 'Signature'),
      channel: context.channel,
      now: at,
    )) {
      throw const M3SignatureException('Difference signature is not valid');
    }

    final base = m3Object(jsonDecode(baseEnvelope), 'Base');
    if (about['baseGeneration'] != baseGeneration ||
        about['baseManifestSha256'] !=
            M3CanonicalJson.sha256Hex(base['manifest']) ||
        about['basePayloadSha256'] !=
            M3CanonicalJson.sha256Hex(base['payload'])) {
      throw const FormatException('Difference belongs to another base');
    }
    if (m3IntRange(
          about['targetGeneration'],
          1,
          2100000000,
          'Target generation',
        ) <=
        baseGeneration) {
      throw const FormatException('Difference does not move forward');
    }

    final target = m3Object(delta['target'], 'Target');
    m3ExactKeys(target, const {'manifest', 'signature'}, 'Target');
    final manifest = m3Object(target['manifest'], 'Target manifest');
    if (about['targetManifestSha256'] != M3CanonicalJson.sha256Hex(manifest) ||
        manifest['payloadSha256'] != about['targetPayloadSha256'] ||
        manifest['generation'] != about['targetGeneration']) {
      throw const FormatException('Difference names another target');
    }
    final ops = m3Array(delta['ops'], 'Steps');
    if (ops.length > _maxOps ||
        about['opsSha256'] != M3CanonicalJson.sha256Hex(ops)) {
      throw const FormatException('Steps are not the signed ones');
    }
    // Decoded above from its own copy of the text, so nothing on screen or on
    // disk sees a half-applied document.
    final payload = base['payload'];
    for (final op in ops) {
      _apply(payload, m3Array(op, 'Step'));
    }
    if (M3CanonicalJson.sha256Hex(payload) != about['targetPayloadSha256']) {
      throw const FormatException('The rebuilt target differs');
    }
    return jsonEncode({
      'version': 1,
      'manifest': manifest,
      'payload': payload,
      'signature': target['signature'],
    });
  }

  static void _apply(Object? document, List<Object?> op) {
    if (op.length < 2) throw const FormatException('Unknown step');
    final set = op[0] == 's' && op.length == 3;
    if (!set && !(op[0] == 'd' && op.length == 2)) {
      throw const FormatException('Unknown step');
    }
    final path = m3Array(op[1], 'Step path');
    if (path.isEmpty || path.length > _maxDepth) {
      throw const FormatException('Step path is not usable');
    }
    var at = document;
    for (final key in path.take(path.length - 1)) {
      if (at is Map && key is String && at.containsKey(key)) {
        at = at[key];
      } else if (at is List && key is int && key >= 0 && key < at.length) {
        at = at[key];
      } else {
        throw const FormatException('Step names a place that is not there');
      }
    }
    final last = path.last;
    if (at is Map && last is String) {
      if (set) {
        at[last] = op[2];
      } else if (at.containsKey(last)) {
        at.remove(last);
      } else {
        throw const FormatException('Step removes what is not there');
      }
    } else if (at is List &&
        last is int &&
        last >= 0 &&
        last < at.length &&
        set) {
      at[last] = op[2];
    } else {
      throw const FormatException('Step does not fit the document');
    }
  }

  /// Is this complete release the one already held, only written differently?
  /// A release rebuilt from a difference may order its members another way.
  static bool sameRelease(String body, String? held) {
    if (held == null) return false;
    if (body == held) return true;
    try {
      return sha256.convert(
            utf8.encode(M3CanonicalJson.encode(jsonDecode(body))),
          ) ==
          sha256.convert(utf8.encode(M3CanonicalJson.encode(jsonDecode(held))));
    } on Object {
      return false;
    }
  }
}
