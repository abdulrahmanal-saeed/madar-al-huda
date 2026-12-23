import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:crypto/crypto.dart';

/// Result of validating bytes before they may enter an artwork cache or be
/// shown by a generation.
class M3ArtworkCheck {
  const M3ArtworkCheck.ok({
    required this.type,
    required this.width,
    required this.height,
  }) : ok = true,
       reason = null;

  const M3ArtworkCheck.rejected(this.reason)
    : ok = false,
      type = null,
      width = 0,
      height = 0;

  final bool ok;
  final String? reason;
  final String? type;
  final int width;
  final int height;
}

const m3MaxArtworkBytes = 2 * 1024 * 1024;
const m3MaxArtworkPixels = 4 * 1024 * 1024;
const m3MaxArtworkDimension = 8192;
// Ten brand slots plus at most sixteen independently referenced Home cards.
const m3MaxCardSlots = 16;

/// Different pictures of all campaigns together (M5-05).
const m3MaxCampaignSlots = 24;

/// A campaign's picture is kept under its own digest: adding or reordering
/// campaigns never makes a device fetch a picture it already has.
String m3CampaignArtworkKey(String sha256) => 'campaign-$sha256';
const m3MaxArtworkSlots = 10 + m3MaxCardSlots + m3MaxCampaignSlots;

/// Content-addressed, per-generation key. Keeping the generation in the key
/// means a failed or superseded activation can never overwrite the artwork
/// bytes belonging to the last-known-good generation.
String m3ArtworkCacheKey(int generation, String slot) =>
    'art:g$generation:$slot';

/// Validates byte size, SHA-256, file signature, extension and decoded
/// dimensions from the header before decoding. SVG/HTML/GIF/executables and oversized
/// images are rejected even when their digest was signed.
M3ArtworkCheck m3ValidateArtworkBytes(
  Uint8List bytes, {
  required String sha256,
  Uri? uri,
}) {
  if (bytes.isEmpty) return const M3ArtworkCheck.rejected('empty');
  if (bytes.length > m3MaxArtworkBytes) {
    return const M3ArtworkCheck.rejected('too_large');
  }
  if (!RegExp(r'^[0-9a-f]{64}$').hasMatch(sha256) ||
      sha256 != sha256HexBytes(bytes)) {
    return const M3ArtworkCheck.rejected('hash');
  }
  int? width;
  int? height;
  String? type;
  if (_isPng(bytes)) {
    type = 'png';
    final dimensions = _pngDimensions(bytes);
    if (dimensions == null) return const M3ArtworkCheck.rejected('decode');
    width = dimensions.$1;
    height = dimensions.$2;
  } else if (_isJpeg(bytes)) {
    type = 'jpeg';
    final dimensions = _jpegDimensions(bytes);
    if (dimensions == null) return const M3ArtworkCheck.rejected('decode');
    width = dimensions.$1;
    height = dimensions.$2;
  } else if (_isWebp(bytes)) {
    type = 'webp';
    final dimensions = _webpDimensions(bytes);
    if (dimensions == null) return const M3ArtworkCheck.rejected('decode');
    width = dimensions.$1;
    height = dimensions.$2;
  } else {
    return const M3ArtworkCheck.rejected('type');
  }
  if (width <= 0 ||
      height <= 0 ||
      width > m3MaxArtworkDimension ||
      height > m3MaxArtworkDimension ||
      width * height > m3MaxArtworkPixels) {
    return const M3ArtworkCheck.rejected('dimensions');
  }
  if (uri != null) {
    final extension = uri.path.toLowerCase();
    final expected = switch (type) {
      'jpeg' => extension.endsWith('.jpg') || extension.endsWith('.jpeg'),
      'png' => extension.endsWith('.png'),
      'webp' => extension.endsWith('.webp'),
      _ => false,
    };
    if (!expected) return const M3ArtworkCheck.rejected('type_mismatch');
  }
  return M3ArtworkCheck.ok(type: type, width: width, height: height);
}

String sha256HexBytes(List<int> bytes) => sha256.convert(bytes).toString();

bool _isPng(Uint8List b) =>
    b.length >= 33 &&
    b[0] == 0x89 &&
    b[1] == 0x50 &&
    b[2] == 0x4E &&
    b[3] == 0x47 &&
    b[4] == 0x0D &&
    b[5] == 0x0A &&
    b[6] == 0x1A &&
    b[7] == 0x0A &&
    _u32be(b, 8) == 13 &&
    String.fromCharCodes(b.sublist(12, 16)) == 'IHDR';

(int, int)? _pngDimensions(Uint8List b) {
  if (b.length < 33) return null;
  final width = _u32be(b, 16);
  final height = _u32be(b, 20);
  if (width == 0 || height == 0) return null;
  return (width, height);
}

bool _isJpeg(Uint8List b) =>
    b.length >= 4 && b[0] == 0xFF && b[1] == 0xD8 && b[2] == 0xFF;

(int, int)? _jpegDimensions(Uint8List b) {
  var i = 2;
  while (i + 3 < b.length) {
    if (b[i] != 0xFF) return null;
    while (i < b.length && b[i] == 0xFF) {
      i++;
    }
    if (i >= b.length) return null;
    final marker = b[i++];
    if (marker == 0xD8 ||
        marker == 0xD9 ||
        marker == 0x01 ||
        (marker >= 0xD0 && marker <= 0xD7)) {
      continue;
    }
    if (i + 1 >= b.length) return null;
    final length = (b[i] << 8) | b[i + 1];
    if (length < 2 || i + length > b.length) return null;
    final isSof =
        (marker >= 0xC0 && marker <= 0xC3) ||
        (marker >= 0xC5 && marker <= 0xC7) ||
        (marker >= 0xC9 && marker <= 0xCB) ||
        (marker >= 0xCD && marker <= 0xCF);
    if (isSof) {
      if (length < 7 || i + 7 > b.length) return null;
      final height = (b[i + 3] << 8) | b[i + 4];
      final width = (b[i + 5] << 8) | b[i + 6];
      if (width == 0 || height == 0) return null;
      return (width, height);
    }
    if (marker == 0xDA) return null;
    i += length;
  }
  return null;
}

bool _isWebp(Uint8List b) =>
    b.length >= 30 &&
    String.fromCharCodes(b.sublist(0, 4)) == 'RIFF' &&
    String.fromCharCodes(b.sublist(8, 12)) == 'WEBP';

(int, int)? _webpDimensions(Uint8List b) {
  if (b.length < 30) return null;
  final chunk = String.fromCharCodes(b.sublist(12, 16));
  if (chunk == 'VP8X') {
    final w = 1 + (b[24] | (b[25] << 8) | (b[26] << 16));
    final h = 1 + (b[27] | (b[28] << 8) | (b[29] << 16));
    return (w, h);
  }
  if (chunk == 'VP8 ' && b.length >= 30) {
    if (b[23] != 0x9D || b[24] != 0x01 || b[25] != 0x2A) return null;
    final w = (b[26] | (b[27] << 8)) & 0x3FFF;
    final h = (b[28] | (b[29] << 8)) & 0x3FFF;
    return (w, h);
  }
  if (chunk == 'VP8L' && b.length >= 25) {
    if (b[20] != 0x2F) return null;
    final bits = b[21] | (b[22] << 8) | (b[23] << 16) | ((b[24] & 0x03) << 24);
    return (1 + (bits & 0x3FFF), 1 + ((bits >> 14) & 0x3FFF));
  }
  return null;
}

int _u32be(Uint8List b, int offset) =>
    (b[offset] << 24) |
    (b[offset + 1] << 16) |
    (b[offset + 2] << 8) |
    b[offset + 3];

// Never rely on a header alone. Decode only after bounded preflight, and
// release native handles even when the decoder rejects truncated content.
Future<bool> m3DecodableArtwork(
  Uint8List bytes, {
  required String sha256,
  Uri? uri,
}) async {
  final check = m3ValidateArtworkBytes(bytes, sha256: sha256, uri: uri);
  if (!check.ok) return false;
  ui.Codec? codec;
  ui.Image? image;
  try {
    codec = await ui.instantiateImageCodec(bytes);
    if (codec.frameCount != 1) return false;
    image = (await codec.getNextFrame()).image;
    return image.width == check.width && image.height == check.height;
  } on Object {
    return false;
  } finally {
    image?.dispose();
    codec?.dispose();
  }
}

const m3MaxCacheFiles = 2 * m3MaxArtworkSlots;
