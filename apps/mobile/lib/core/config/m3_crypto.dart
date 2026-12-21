import 'dart:convert';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';

/// Thrown when a signed configuration envelope cannot be trusted.
class M3SignatureException implements Exception {
  const M3SignatureException(this.message);

  final String message;

  @override
  String toString() => 'M3SignatureException: $message';
}

/// Canonical JSON shared with the PHP publisher: objects have sorted keys,
/// arrays keep order, no whitespace, UTF-8 and unescaped slashes/Unicode.
abstract final class M3CanonicalJson {
  static String encode(Object? value) {
    final buffer = StringBuffer();
    _write(buffer, value);
    return buffer.toString();
  }

  static void _write(StringBuffer out, Object? value) {
    if (value == null) {
      out.write('null');
    } else if (value is bool) {
      out.write(value ? 'true' : 'false');
    } else if (value is int) {
      out.write(value.toString());
    } else if (value is double) {
      if (!value.isFinite) {
        throw const FormatException('Non-finite number in canonical JSON');
      }
      if (value == value.roundToDouble() && value.abs() < 9.0e15) {
        out.write(value.toInt().toString());
      } else {
        out.write(jsonEncode(value));
      }
    } else if (value is String) {
      out.write(jsonEncode(value));
    } else if (value is List) {
      out.write('[');
      for (var i = 0; i < value.length; i++) {
        if (i > 0) out.write(',');
        _write(out, value[i]);
      }
      out.write(']');
    } else if (value is Map) {
      final keys = value.keys.map((key) {
        if (key is! String) {
          throw const FormatException('Object keys must be strings');
        }
        return key;
      }).toList()..sort();
      out.write('{');
      for (var i = 0; i < keys.length; i++) {
        final key = keys[i];
        if (i > 0) out.write(',');
        out.write(jsonEncode(key));
        out.write(':');
        _write(out, value[key]);
      }
      out.write('}');
    } else {
      throw FormatException('Unsupported canonical JSON value: $value');
    }
  }

  static String sha256Hex(Object? value) =>
      sha256.convert(utf8.encode(encode(value))).toString();
}

/// A validating RSA public key (JWK n/e). Pins ship inside the binary or are
/// supplied by isolated tests; a response can never add or replace a pin.
class M3PinnedKey {
  const M3PinnedKey({
    required this.keyId,
    required this.modulus,
    required this.exponent,
    this.algorithm = 'RS256',
    this.channels,
    this.notAfter,
  });

  final String keyId;
  final String modulus;
  final String exponent;
  final String algorithm;
  final Set<String>? channels;
  final DateTime? notAfter;

  static final RegExp _base64Url = RegExp(r'^[A-Za-z0-9_-]+$');

  factory M3PinnedKey.fromJwk(Object? value) {
    if (value is! Map) {
      throw const M3SignatureException('Invalid pinned key JWK');
    }
    final jwk = Map<String, Object?>.from(value);
    const allowed = {
      'kid',
      'kty',
      'n',
      'e',
      'alg',
      'use',
      'channels',
      'notAfter',
    };
    if (!jwk.keys.every(allowed.contains)) {
      throw const M3SignatureException('Unknown field in pinned key JWK');
    }
    final kid = jwk['kid'];
    final n = jwk['n'];
    final e = jwk['e'];
    final alg = jwk['alg'] ?? 'RS256';
    if (kid is! String ||
        !RegExp(r'^[A-Za-z0-9._-]{3,64}$').hasMatch(kid) ||
        jwk['kty'] != 'RSA' ||
        jwk['use'] != null && jwk['use'] != 'sig' ||
        n is! String ||
        e is! String ||
        alg != 'RS256' ||
        !_base64Url.hasMatch(n) ||
        !_base64Url.hasMatch(e)) {
      throw const M3SignatureException('Invalid pinned key JWK');
    }
    final modulusBytes = base64Url.decode(base64Url.normalize(n));
    final exponentBytes = base64Url.decode(base64Url.normalize(e));
    if (modulusBytes.length < 256 ||
        modulusBytes.length > 512 ||
        modulusBytes.first == 0 ||
        exponentBytes.isEmpty ||
        exponentBytes.length > 8 ||
        exponentBytes.first == 0 ||
        exponentBytes.last.isEven) {
      throw const M3SignatureException('Pinned RSA key size is invalid');
    }
    final channelsRaw = jwk['channels'];
    Set<String>? channels;
    if (channelsRaw != null) {
      if (channelsRaw is! List ||
          channelsRaw.isEmpty ||
          channelsRaw.any(
            (item) => item is! String || item.isEmpty || item.length > 20,
          )) {
        throw const M3SignatureException('Invalid pinned key channels');
      }
      channels = Set.unmodifiable(channelsRaw.cast<String>());
    }
    final notAfterRaw = jwk['notAfter'];
    if (notAfterRaw != null && notAfterRaw is! int) {
      throw const M3SignatureException('Invalid pinned key expiry');
    }
    return M3PinnedKey(
      keyId: kid,
      modulus: n,
      exponent: e,
      channels: channels,
      notAfter: notAfterRaw is int
          ? DateTime.fromMillisecondsSinceEpoch(notAfterRaw * 1000, isUtc: true)
          : null,
    );
  }

  BigInt get _n => _decodeBigInt(modulus);
  BigInt get _e => _decodeBigInt(exponent);

  bool verify(String message, String signatureBase64) {
    try {
      final signature = base64Decode(signatureBase64);
      final modulusBytes = _unsignedBytes(_n);
      final k = modulusBytes.length;
      if (k < 256 || signature.isEmpty || signature.length > k) return false;
      final s = _fromUnsignedBytes(
        Uint8List.fromList([
          ...List<int>.filled(k - signature.length, 0),
          ...signature,
        ]),
      );
      if (s >= _n) return false;
      final m = s.modPow(_e, _n);
      final encoded = _unsignedBytes(m);
      if (encoded.length > k) return false;
      final em = Uint8List(k)
        ..fillRange(0, k, 0)
        ..setRange(k - encoded.length, k, encoded);
      final digest = Uint8List.fromList(
        sha256.convert(utf8.encode(message)).bytes,
      );
      // DigestInfo prefix for SHA-256 (RFC 8017 §9.2).
      const prefix = <int>[
        0x30, 0x31, 0x30, 0x0d, 0x06, 0x09, 0x60, 0x86, 0x48, 0x01, 0x65, //
        0x03, 0x04, 0x02, 0x01, 0x05, 0x00, 0x04, 0x20,
      ];
      final t = Uint8List.fromList([...prefix, ...digest]);
      if (em.length < t.length + 11) return false;
      if (em[0] != 0x00 || em[1] != 0x01) return false;
      var index = 2;
      while (index < em.length && em[index] == 0xff) {
        index++;
      }
      if (index - 2 < 8 || index >= em.length || em[index] != 0x00) {
        return false;
      }
      index++;
      if (em.length - index != t.length) return false;
      var diff = 0;
      for (var i = 0; i < t.length; i++) {
        diff |= em[index + i] ^ t[i];
      }
      return diff == 0;
    } on Object {
      return false;
    }
  }

  static BigInt _decodeBigInt(String value) {
    final normalized = base64Url.normalize(value);
    return _fromUnsignedBytes(base64Url.decode(normalized));
  }

  static BigInt _fromUnsignedBytes(List<int> bytes) {
    var result = BigInt.zero;
    for (final byte in bytes) {
      result = (result << 8) | BigInt.from(byte & 0xff);
    }
    return result;
  }

  static List<int> _unsignedBytes(BigInt value) {
    if (value == BigInt.zero) return const [0];
    var hex = value.toRadixString(16);
    if (hex.length.isOdd) hex = '0$hex';
    final bytes = <int>[];
    for (var i = 0; i < hex.length; i += 2) {
      bytes.add(int.parse(hex.substring(i, i + 2), radix: 16));
    }
    return bytes;
  }
}

/// Active pinned verification keys. Rotation is supported by publishing the
/// new key id in the signed manifest while both pins remain compiled in.
class M3KeyRegistry {
  M3KeyRegistry(Iterable<M3PinnedKey> keys)
    : keys = Map.unmodifiable({
        for (final key in keys) key.keyId: key,
      });

  const M3KeyRegistry.empty() : keys = const {};

  final Map<String, M3PinnedKey> keys;

  static const envPins = String.fromEnvironment('MADAR_CONFIG_KEYS');

  /// Formats accepted by both the build validator and this registry: an
  /// array of public RSA JWKs. Private fields or malformed pins fail closed.
  factory M3KeyRegistry.fromJson(String raw) {
    if (raw.trim().isEmpty) return const M3KeyRegistry.empty();
    final decoded = jsonDecode(raw);
    if (decoded is! List || decoded.length > 16) {
      throw const M3SignatureException('Pinned key set must be a bounded list');
    }
    final keys = <M3PinnedKey>[];
    final seen = <String>{};
    for (final item in decoded) {
      final key = M3PinnedKey.fromJwk(item);
      if (!seen.add(key.keyId)) {
        throw const M3SignatureException('Repeated pinned key id');
      }
      keys.add(key);
    }
    return M3KeyRegistry(keys);
  }

  factory M3KeyRegistry.fromEnvironment() {
    try {
      return M3KeyRegistry.fromJson(envPins);
    } on Object {
      return const M3KeyRegistry.empty();
    }
  }

  M3PinnedKey? find(String keyId) => keys[keyId];

  /// Keys usable for a channel at a moment, including current and next
  /// rotation pins when both declare the channel.
  Map<String, M3PinnedKey> forChannel(String channel, {DateTime? now}) {
    final at = (now ?? DateTime.now()).toUtc();
    return Map.unmodifiable({
      for (final entry in keys.entries)
        if ((entry.value.channels == null ||
                entry.value.channels!.contains(channel)) &&
            (entry.value.notAfter == null ||
                !at.isAfter(entry.value.notAfter!)))
          entry.key: entry.value,
    });
  }

  bool verify({
    required String keyId,
    required String message,
    required String signatureBase64,
    required String channel,
    DateTime? now,
  }) {
    final key = keys[keyId];
    if (key == null || key.algorithm != 'RS256') return false;
    if (key.channels != null && !key.channels!.contains(channel)) return false;
    if (key.notAfter != null) {
      final at = now ?? DateTime.now().toUtc();
      if (at.isAfter(key.notAfter!)) return false;
    }
    return key.verify(message, signatureBase64);
  }
}
