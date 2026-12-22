/// Draws a certificate with the Flutter text engine (so Arabic is shaped
/// correctly) and wraps it in a PDF.
library;

import 'dart:math' as math;
import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter/painting.dart';
import 'package:flutter/services.dart' show rootBundle;

import '../../../core/widgets/madar_loader.dart';
import '../domain/certificate_content.dart';
import 'pdf_image_page.dart';

const certificateWidth = 1403; // A4 landscape at about 120 dpi
const certificateHeight = 992;

const _ink = Color(0xFF241849);
const _accent = Color(0xFFB83F29);
const _gold = Color(0xFFB5824D);
const _muted = Color(0xFF5D5366);
const _paper = Color(0xFFFCFCFC);
const _soft = Color(0xFFF2E7D9);

TextPainter _text(
  String text, {
  required double size,
  required TextDirection direction,
  Color color = _ink,
  FontWeight weight = FontWeight.w400,
  double maxWidth = certificateWidth - 240,
  String font = 'NotoNaskhArabic',
  int? maxLines,
}) => TextPainter(
  text: TextSpan(
    text: text,
    style: TextStyle(
      fontFamily: font,
      fontSize: size,
      color: color,
      fontWeight: weight,
      height: 1.3,
    ),
  ),
  textDirection: direction,
  textAlign: TextAlign.center,
  maxLines: maxLines,
  ellipsis: maxLines == null ? null : '…',
)..layout(maxWidth: maxWidth);

Future<ui.Image> _loadArtwork(String asset) async {
  final data = await rootBundle.load(asset);
  final codec = await ui.instantiateImageCodec(
    data.buffer.asUint8List(data.offsetInBytes, data.lengthInBytes),
  );
  try {
    return (await codec.getNextFrame()).image;
  } finally {
    codec.dispose();
  }
}

/// Draws [content] to an image.
Future<ui.Image> renderCertificateImage(CertificateContent content) async {
  final artwork = await Future.wait([
    _loadArtwork(MadarLoader.emblemAsset),
    _loadArtwork(MadarLoader.orbitAsset),
  ], cleanUp: (image) => image.dispose());
  final recorder = ui.PictureRecorder();
  final canvas = Canvas(recorder);
  const size = Size(certificateWidth * 1.0, certificateHeight * 1.0);
  final page = Offset.zero & size;
  canvas.drawRect(page, Paint()..color = _paper);
  final edge = Paint()..color = _ink;
  canvas.drawRect(Rect.fromLTWH(0, 0, size.width, 16), edge);
  canvas.drawRect(Rect.fromLTWH(0, size.height - 16, size.width, 16), edge);
  final border = Paint()
    ..style = PaintingStyle.stroke
    ..color = _gold
    ..strokeWidth = 2.5;
  canvas.drawRect(page.deflate(40), border);
  canvas.drawRect(page.deflate(50), border..strokeWidth = 1);
  for (final x in [66.0, size.width - 66]) {
    for (final y in [66.0, size.height - 66]) {
      final dx = x < size.width / 2 ? 42.0 : -42.0;
      final dy = y < size.height / 2 ? 42.0 : -42.0;
      final corner = Path()
        ..moveTo(x, y + dy)
        ..lineTo(x, y)
        ..lineTo(x + dx, y);
      canvas.drawPath(corner, border..strokeWidth = 3);
    }
  }
  final center = size.width / 2;
  canvas.drawCircle(Offset(center, 108), 48, Paint()..color = _soft);
  final logo = Rect.fromLTWH(center - 36, 75, 72, 64.8);
  for (final (index, image) in artwork.indexed) {
    final paint = Paint();
    if (index == 0) {
      paint.colorFilter = const ColorFilter.mode(_ink, BlendMode.srcIn);
    }
    canvas.drawImageRect(
      image,
      Rect.fromLTWH(0, 0, image.width.toDouble(), image.height.toDouble()),
      logo,
      paint,
    );
  }

  var y = 158.0;
  void line(TextPainter p, {double gap = 10}) {
    p.paint(canvas, Offset((size.width - p.width) / 2, y));
    y += p.height + gap;
    p.dispose();
  }

  line(
    _text(
      'أكاديمية مدار الهدى',
      size: 34,
      direction: TextDirection.rtl,
      color: _accent,
      weight: FontWeight.w700,
    ),
    gap: 0,
  );
  line(
    _text(
      'MADAR AL-HUDA ACADEMY',
      size: 18,
      direction: TextDirection.ltr,
      color: _accent,
      font: 'IBMPlexSansArabic',
    ),
    gap: 24,
  );
  canvas.drawLine(
    Offset(center - 72, y),
    Offset(center + 72, y),
    Paint()
      ..color = _gold
      ..strokeWidth = 2,
  );
  y += 15;
  line(
    _text(
      content.titleAr,
      size: 48,
      direction: TextDirection.rtl,
      weight: FontWeight.w700,
    ),
    gap: 0,
  );
  line(
    _text(
      content.titleEn,
      size: 27,
      direction: TextDirection.ltr,
      color: _accent,
      font: 'IBMPlexSansArabic',
    ),
    gap: 18,
  );
  if (content.learnerName != null && content.learnerName!.trim().isNotEmpty) {
    line(
      _text(
        content.learnerName!.trim(),
        size: 40,
        direction: TextDirection.rtl,
        weight: FontWeight.w700,
        maxLines: 2,
      ),
      gap: 9,
    );
  }
  if (content.lineAr.isNotEmpty) {
    line(
      _text(
        content.lineAr,
        size: 24,
        direction: TextDirection.rtl,
        maxLines: 2,
      ),
      gap: 0,
    );
    line(
      _text(
        content.lineEn,
        size: 19,
        direction: TextDirection.ltr,
        maxLines: 2,
        color: _muted,
        font: 'IBMPlexSansArabic',
      ),
      gap: 12,
    );
  }
  line(_text(content.scopeAr, size: 30, direction: TextDirection.rtl), gap: 0);
  line(
    _text(
      content.scopeEn,
      size: 22,
      direction: TextDirection.ltr,
      font: 'IBMPlexSansArabic',
    ),
    gap: 12,
  );
  for (final score in content.scoreLines) {
    final labels = [
      _text(
        score.labelEn,
        size: 19,
        direction: TextDirection.ltr,
        maxWidth: 350,
        maxLines: 2,
        color: _muted,
        font: 'IBMPlexSansArabic',
      ),
      _text(
        score.result,
        size: 20,
        direction: TextDirection.ltr,
        color: _ink,
        font: 'IBMPlexSansArabic',
      ),
      _text(
        score.labelAr,
        size: 22,
        direction: TextDirection.rtl,
        maxWidth: 350,
        maxLines: 2,
        color: _muted,
      ),
    ];
    final rowHeight = labels.map((label) => label.height).reduce(math.max);
    for (final (i, label) in labels.indexed) {
      final x = center + (i - 1) * 245;
      label.paint(
        canvas,
        Offset(x - label.width / 2, y + (rowHeight - label.height) / 2),
      );
      label.dispose();
    }
    y += rowHeight + 2;
  }
  y = math.max(750.0, y + 8);
  canvas.drawRRect(
    RRect.fromRectAndRadius(
      Rect.fromLTWH(260, y - 10, size.width - 520, 48),
      const Radius.circular(9),
    ),
    Paint()..color = _soft,
  );
  line(
    _text(
      '${content.dateText}  •  ${content.id}',
      size: 22,
      direction: TextDirection.ltr,
      color: _muted,
      font: 'IBMPlexSansArabic',
    ),
    gap: 0,
  );
  // The disclaimer is always printed, at the foot of the page.
  final ar = _text(
    certificateDisclaimerAr,
    size: 20,
    direction: TextDirection.rtl,
    color: _muted,
  );
  final en = _text(
    certificateDisclaimerEn,
    size: 16,
    direction: TextDirection.ltr,
    color: _muted,
    font: 'IBMPlexSansArabic',
  );
  y = certificateHeight - 82 - ar.height - en.height;
  line(ar, gap: 4);
  line(en, gap: 0);

  final picture = recorder.endRecording();
  try {
    return await picture.toImage(certificateWidth, certificateHeight);
  } finally {
    picture.dispose();
    for (final image in artwork) {
      image.dispose();
    }
  }
}

/// Renders [content] to raw RGB pixels.
Future<({int width, int height, Uint8List rgb})> renderCertificate(
  CertificateContent content,
) async {
  final image = await renderCertificateImage(content);
  final data = (await image.toByteData(format: ui.ImageByteFormat.rawRgba))!;
  final rgba = data.buffer.asUint8List();
  final rgb = Uint8List(certificateWidth * certificateHeight * 3);
  for (var i = 0, j = 0; i < rgba.length; i += 4) {
    rgb[j++] = rgba[i];
    rgb[j++] = rgba[i + 1];
    rgb[j++] = rgba[i + 2];
  }
  image.dispose();
  return (width: certificateWidth, height: certificateHeight, rgb: rgb);
}

/// The certificate as PDF bytes.
Future<Uint8List> certificatePdf(CertificateContent content) async {
  final page = await renderCertificate(content);
  return buildImagePdf(
    width: page.width,
    height: page.height,
    rgb: page.rgb,
    title: 'Madar Al-Huda — ${content.scopeEn} — ${content.id}',
  );
}
