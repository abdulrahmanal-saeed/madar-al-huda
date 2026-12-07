/// A one-page PDF around a rendered image, written without any package.
///
/// Arabic needs real letter shaping, which the Flutter engine does and the
/// common PDF text libraries do not, so the page is drawn by Flutter and
/// embedded as pixels. RunLength compression keeps the flat colours small and
/// works on the web (no `dart:io`).
library;

import 'dart:convert';
import 'dart:typed_data';

/// PDF RunLengthDecode encoding of [data].
Uint8List runLengthEncode(Uint8List data) {
  final out = BytesBuilder(copy: false);
  var i = 0;
  while (i < data.length) {
    var run = 1;
    while (i + run < data.length && run < 128 && data[i + run] == data[i]) {
      run++;
    }
    if (run >= 2) {
      out
        ..addByte(257 - run)
        ..addByte(data[i]);
      i += run;
    } else {
      final start = i;
      var n = 0;
      while (i < data.length &&
          n < 128 &&
          !(i + 1 < data.length && data[i] == data[i + 1])) {
        i++;
        n++;
      }
      if (n == 0) {
        n = 1;
        i = start + 1;
      }
      out.addByte(n - 1);
      out.add(data.sublist(start, start + n));
    }
  }
  out.addByte(128); // end of data
  return out.takeBytes();
}

/// An A4-proportioned page holding [rgb] (width × height × 3 bytes).
/// [title] goes in the document info.
Uint8List buildImagePdf({
  required int width,
  required int height,
  required Uint8List rgb,
  required String title,
  double pageWidthPt = 842, // A4 landscape
  double pageHeightPt = 595,
}) {
  if (rgb.length != width * height * 3) {
    throw ArgumentError('Pixel data does not match the size');
  }
  final body = runLengthEncode(rgb);
  final out = BytesBuilder();
  final offsets = <int>[];
  void put(String s) => out.add(latin1.encode(s));
  void object(int n, String head, [Uint8List? stream]) {
    offsets.add(out.length);
    put('$n 0 obj\n$head\n');
    if (stream != null) {
      put('stream\n');
      out.add(stream);
      put('\nendstream\n');
    }
    put('endobj\n');
  }

  put('%PDF-1.4\n');
  object(1, '<< /Type /Catalog /Pages 2 0 R >>');
  object(2, '<< /Type /Pages /Kids [3 0 R] /Count 1 >>');
  object(
    3,
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pageWidthPt $pageHeightPt] '
    '/Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>',
  );
  object(
    4,
    '<< /Type /XObject /Subtype /Image /Width $width /Height $height '
    '/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /RunLengthDecode '
    '/Length ${body.length} >>',
    body,
  );
  final content = latin1.encode(
    'q $pageWidthPt 0 0 $pageHeightPt 0 0 cm /Im0 Do Q',
  );
  object(5, '<< /Length ${content.length} >>', Uint8List.fromList(content));
  // Document title as UTF-16BE hex so any script is safe.
  final hex = StringBuffer('FEFF');
  for (final unit in title.codeUnits) {
    hex.write(unit.toRadixString(16).padLeft(4, '0'));
  }
  object(6, '<< /Title <$hex> /Producer (Madar Al-Huda) >>');
  final xref = out.length;
  put('xref\n0 7\n0000000000 65535 f \n');
  for (final o in offsets) {
    put('${o.toString().padLeft(10, '0')} 00000 n \n');
  }
  put(
    'trailer\n<< /Size 7 /Root 1 0 R /Info 6 0 R >>\nstartxref\n$xref\n%%EOF\n',
  );
  return out.takeBytes();
}

/// Inverse of [runLengthEncode], for tests and validation.
Uint8List runLengthDecode(Uint8List data) {
  final out = BytesBuilder(copy: false);
  var i = 0;
  while (i < data.length) {
    final length = data[i++];
    if (length == 128) break;
    if (length < 128) {
      out.add(data.sublist(i, i + length + 1));
      i += length + 1;
    } else {
      out.add(List.filled(257 - length, data[i++]));
    }
  }
  return out.takeBytes();
}
