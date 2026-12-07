/// Draws a certificate with the Flutter text engine (so Arabic is shaped
/// correctly) and wraps it in a PDF.
library;

import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter/painting.dart';

import '../domain/certificate_content.dart';
import 'pdf_image_page.dart';

const certificateWidth = 1403; // A4 landscape at about 120 dpi
const certificateHeight = 992;

const _ink = Color(0xFF1F2A2E);
const _accent = Color(0xFF0F5C4D);
const _muted = Color(0xFF5B6770);

TextPainter _text(
  String text, {
  required double size,
  required TextDirection direction,
  Color color = _ink,
  FontWeight weight = FontWeight.w400,
  double maxWidth = certificateWidth - 240,
  String font = 'NotoNaskhArabic',
}) => TextPainter(
  text: TextSpan(
    text: text,
    style: TextStyle(
      fontFamily: font,
      fontSize: size,
      color: color,
      fontWeight: weight,
      height: 1.5,
    ),
  ),
  textDirection: direction,
  textAlign: TextAlign.center,
)..layout(maxWidth: maxWidth);

/// Draws [content] to an image.
Future<ui.Image> renderCertificateImage(CertificateContent content) async {
  final recorder = ui.PictureRecorder();
  final canvas = Canvas(recorder);
  const size = Size(certificateWidth * 1.0, certificateHeight * 1.0);
  canvas.drawRect(Offset.zero & size, Paint()..color = const Color(0xFFFFFFFF));
  final border = Paint()
    ..style = PaintingStyle.stroke
    ..color = _accent
    ..strokeWidth = 6;
  canvas.drawRect(
    const Rect.fromLTWH(36, 36, certificateWidth - 72, certificateHeight - 72),
    border,
  );
  canvas.drawRect(
    const Rect.fromLTWH(
      52,
      52,
      certificateWidth - 104,
      certificateHeight - 104,
    ),
    border..strokeWidth = 2,
  );

  var y = 84.0;
  void line(TextPainter p, {double gap = 10}) {
    p.paint(canvas, Offset((size.width - p.width) / 2, y));
    y += p.height + gap;
  }

  line(
    _text(
      'أكاديمية مدار الهدى للعلوم الشرعية',
      size: 40,
      direction: TextDirection.rtl,
      color: _accent,
      weight: FontWeight.w700,
    ),
    gap: 0,
  );
  line(
    _text(
      'Madar Al-Huda Islamic Academy',
      size: 26,
      direction: TextDirection.ltr,
      color: _accent,
      font: 'IBMPlexSansArabic',
    ),
    gap: 28,
  );
  line(
    _text(
      'شهادة إتمام دراسة ذاتية',
      size: 46,
      direction: TextDirection.rtl,
      weight: FontWeight.w700,
    ),
    gap: 0,
  );
  line(
    _text(
      'Self-study Completion Certificate',
      size: 28,
      direction: TextDirection.ltr,
      font: 'IBMPlexSansArabic',
    ),
    gap: 26,
  );
  if (content.learnerName != null && content.learnerName!.trim().isNotEmpty) {
    line(
      _text(
        content.learnerName!.trim(),
        size: 40,
        direction: TextDirection.rtl,
        weight: FontWeight.w700,
      ),
      gap: 18,
    );
  }
  line(
    _text(
      'تُسجَّل هذه الشهادة إتمام: ${content.scopeAr}',
      size: 30,
      direction: TextDirection.rtl,
    ),
    gap: 0,
  );
  line(
    _text(
      'This certificate records completion of: ${content.scopeEn}',
      size: 22,
      direction: TextDirection.ltr,
      font: 'IBMPlexSansArabic',
    ),
    gap: 18,
  );
  for (final score in content.scoreLines) {
    line(
      _text(
        score,
        size: 22,
        direction: TextDirection.ltr,
        color: _muted,
        font: 'IBMPlexSansArabic',
      ),
      gap: 2,
    );
  }
  y += 14;
  line(
    _text(
      '${content.dateText}  •  ${content.id}',
      size: 22,
      direction: TextDirection.ltr,
      color: _muted,
      font: 'IBMPlexSansArabic',
    ),
    gap: 22,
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
  y = certificateHeight - 76 - ar.height - en.height;
  line(ar, gap: 4);
  line(en, gap: 0);

  final picture = recorder.endRecording();
  final image = await picture.toImage(certificateWidth, certificateHeight);
  picture.dispose();
  return image;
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
