import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';
import 'package:qr/qr.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/brand_colors.dart';

/// The colours a shared picture can have, whatever the app's own theme is.
enum VerseLook {
  paper(
    ground: [BrandColors.sand, BrandColors.goldMist],
    panel: BrandColors.paper,
    ink: Color(0xFF1F1650),
    accent: BrandColors.mutedGold,
    dark: false,
  ),
  brand(
    ground: [Color(0xFF4A39AE), Color(0xFF2B1F6B)],
    panel: Color(0xFF2B1F6B),
    ink: Colors.white,
    accent: Color(0xFFFF8A6A),
    dark: true,
  ),
  night(
    ground: [Color(0xFF262236), Color(0xFF100E18)],
    panel: Color(0xFF171422),
    ink: Color(0xFFF2EFF9),
    accent: BrandColors.goldBright,
    dark: true,
  );

  const VerseLook({
    required this.ground,
    required this.panel,
    required this.ink,
    required this.accent,
    required this.dark,
  });

  final List<Color> ground;
  final Color panel;
  final Color ink;
  final Color accent;
  final bool dark;
}

const _width = 360.0;
const _storyHeight = 640.0;

/// One or more verses, or a dua or hadith, as a picture in the app's identity:
/// the arch of its logo around the text, and a code that opens it.
class VerseCard extends StatelessWidget {
  const VerseCard({
    required this.heading,
    required this.verses,
    required this.reference,
    required this.link,
    this.look = VerseLook.paper,
    this.basmala,
    this.story = false,
    this.fontFamily = AppTheme.quranFontFamily,
    this.translation,
    this.source,
    this.scanLabel,
    super.key,
  });

  /// Over the text: «سُورَةُ البقرة».
  final String heading;

  /// The letters of the text, when a verse brings none of its own.
  final String fontFamily;

  /// Said under the text, in English when the app is.
  final String? translation;

  /// Where the text is from, under it.
  final String? source;

  /// What the code opens, when it is not a verse.
  final String? scanLabel;

  /// The verses with their numbers, each in the font it is written with.
  final List<({String text, String? family})> verses;

  /// «البقرة ٢٠١».
  final String reference;
  final Uri link;
  final VerseLook look;

  /// Said before the first verse of a surah.
  final String? basmala;

  /// As tall as a phone's screen, for a story; otherwise as the text needs.
  final bool story;

  TextStyle _translationStyle(double size) => TextStyle(
    fontFamily: AppTheme.fontFamily,
    fontSize: (size * .55).clamp(8, 15),
    height: 1.6,
    color: look.ink,
  );

  TextStyle get _sourceStyle => TextStyle(
    fontFamily: AppTheme.fontFamily,
    fontSize: 12,
    height: 1.6,
    color: look.accent,
  );

  @override
  Widget build(BuildContext context) {
    final length = verses.fold(0, (sum, verse) => sum + verse.text.length);
    // Glyph pages use one sign for a whole word, so few signs is much text.
    final printed = verses.any((verse) => verse.family != null);
    final long = length > (printed ? 90 : 420);
    TextStyle style(double size) => TextStyle(
      fontFamily: fontFamily,
      fontSize: size,
      height: 1.95,
      color: look.ink,
    );
    TextSpan written(double size) => TextSpan(
      style: style(size),
      children: [
        for (final (index, verse) in verses.indexed) ...[
          if (index > 0) const TextSpan(text: ' '),
          TextSpan(
            text: verse.text,
            style: verse.family == null
                ? null
                : TextStyle(fontFamily: verse.family),
          ),
        ],
      ],
    );
    Widget lines(double size) => Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        if (basmala != null)
          Padding(
            padding: const EdgeInsets.only(bottom: 6),
            child: Text(
              basmala!,
              textAlign: TextAlign.center,
              textDirection: TextDirection.rtl,
              style: style(size * .8),
            ),
          ),
        Text.rich(
          written(size),
          textAlign: TextAlign.center,
          textDirection: TextDirection.rtl,
        ),
        if (translation != null)
          Padding(
            padding: const EdgeInsets.only(top: 10),
            child: Text(
              translation!,
              textAlign: TextAlign.center,
              textDirection: TextDirection.ltr,
              style: _translationStyle(size),
            ),
          ),
        if (source != null)
          Padding(
            padding: const EdgeInsets.only(top: 12),
            child: Text(
              source!,
              textAlign: TextAlign.center,
              style: _sourceStyle,
            ),
          ),
      ],
    );
    final body = story
        ? LayoutBuilder(
            builder: (context, box) {
              // The largest letters that fit the room there is.
              final painter = TextPainter(
                textAlign: TextAlign.center,
                textDirection: TextDirection.rtl,
              );
              var size = 34.0;
              double heightOf(InlineSpan span) {
                painter
                  ..text = span
                  ..layout(maxWidth: box.maxWidth);
                return painter.height;
              }

              for (; size > 8; size -= 1) {
                var height = heightOf(written(size));
                if (basmala != null) height += size * .8 * 1.95 + 6;
                if (translation case final words?) {
                  height +=
                      10 +
                      heightOf(
                        TextSpan(text: words, style: _translationStyle(size)),
                      );
                }
                if (source case final words?) {
                  height +=
                      12 + heightOf(TextSpan(text: words, style: _sourceStyle));
                }
                if (height <= box.maxHeight) break;
              }
              painter.dispose();
              return Center(
                child: FittedBox(
                  fit: BoxFit.scaleDown,
                  child: SizedBox(width: box.maxWidth, child: lines(size)),
                ),
              );
            },
          )
        : lines(long ? 21 : 26);
    final panel = CustomPaint(
      painter: _ArchPainter(look),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(20, 50, 20, 22),
        child: Column(
          mainAxisSize: story ? MainAxisSize.max : MainAxisSize.min,
          children: [
            Text(
              heading,
              textAlign: TextAlign.center,
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: AppTheme.quranFontFamily,
                fontSize: 21,
                height: 1.6,
                color: look.accent,
              ),
            ),
            const SizedBox(height: 4),
            CustomPaint(
              size: const Size(150, 12),
              painter: _DividerPainter(look.accent),
            ),
            const SizedBox(height: 12),
            if (story) Expanded(child: body) else body,
          ],
        ),
      ),
    );
    return MediaQuery.withNoTextScaling(
      child: Container(
        width: _width,
        height: story ? _storyHeight : null,
        decoration: BoxDecoration(
          gradient: LinearGradient(
            begin: Alignment.topRight,
            end: Alignment.bottomLeft,
            colors: look.ground,
          ),
        ),
        child: CustomPaint(
          painter: _PatternPainter(look.accent),
          child: Padding(
            padding: const EdgeInsets.fromLTRB(18, 20, 18, 16),
            child: Column(
              mainAxisSize: story ? MainAxisSize.max : MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (story) Expanded(child: panel) else panel,
                const SizedBox(height: 14),
                VerseCardFooter(
                  look: look,
                  reference: reference,
                  link: link,
                  scanLabel: scanLabel,
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// The app's name, what the picture shows, and the code that opens it.
class VerseCardFooter extends StatelessWidget {
  const VerseCardFooter({
    required this.look,
    required this.reference,
    required this.link,
    this.scanLabel,
    super.key,
  });

  final String? scanLabel;
  final VerseLook look;
  final String reference;
  final Uri link;

  @override
  Widget build(BuildContext context) => Row(
    textDirection: TextDirection.rtl,
    children: [
      Image.asset(
        'assets/brand/wordmark-${look.dark ? 'dark' : 'light'}.png',
        height: 34,
        semanticLabel: 'مدار الهدى',
      ),
      const SizedBox(width: 12),
      Expanded(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              reference,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              textAlign: TextAlign.left,
              style: TextStyle(
                fontFamily: AppTheme.fontFamily,
                fontSize: 13,
                fontWeight: FontWeight.w600,
                color: look.ink,
              ),
            ),
            Text(
              scanLabel ?? context.l10n.verseShareScan,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              textAlign: TextAlign.left,
              style: TextStyle(
                fontFamily: AppTheme.fontFamily,
                fontSize: 10,
                color: look.ink.withValues(alpha: .75),
              ),
            ),
          ],
        ),
      ),
      const SizedBox(width: 10),
      Container(
        padding: const EdgeInsets.all(4),
        decoration: BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.circular(6),
        ),
        child: CustomPaint(
          size: const Size.square(52),
          painter: _CodePainter('$link'),
        ),
      ),
    ],
  );
}

class _CodePainter extends CustomPainter {
  _CodePainter(this.data)
    : _image = QrImage(
        QrCode.fromData(data: data, errorCorrectLevel: QrErrorCorrectLevel.L),
      );

  final String data;
  final QrImage _image;

  @override
  void paint(Canvas canvas, Size size) {
    final side = size.width / _image.moduleCount;
    final path = Path();
    for (var row = 0; row < _image.moduleCount; row++) {
      for (var column = 0; column < _image.moduleCount; column++) {
        if (_image.isDark(row, column)) {
          path.addRect(Rect.fromLTWH(column * side, row * side, side, side));
        }
      }
    }
    canvas.drawPath(
      path,
      Paint()
        ..color = Colors.black
        ..isAntiAlias = false,
    );
  }

  @override
  bool shouldRepaint(_CodePainter old) => old.data != data;
}

/// The panel behind the verse, with the pointed arch of the app's logo.
class _ArchPainter extends CustomPainter {
  const _ArchPainter(this.look);

  final VerseLook look;

  static Path _arch(Rect box) {
    const shoulder = 44.0;
    const corner = 12.0;
    final middle = box.center.dx;
    return Path()
      ..moveTo(box.left, box.bottom - corner)
      ..lineTo(box.left, box.top + shoulder)
      ..cubicTo(
        box.left,
        box.top + shoulder * .35,
        middle - box.width * .2,
        box.top + shoulder * .42,
        middle,
        box.top,
      )
      ..cubicTo(
        middle + box.width * .2,
        box.top + shoulder * .42,
        box.right,
        box.top + shoulder * .35,
        box.right,
        box.top + shoulder,
      )
      ..lineTo(box.right, box.bottom - corner)
      ..quadraticBezierTo(box.right, box.bottom, box.right - corner, box.bottom)
      ..lineTo(box.left + corner, box.bottom)
      ..quadraticBezierTo(box.left, box.bottom, box.left, box.bottom - corner)
      ..close();
  }

  @override
  void paint(Canvas canvas, Size size) {
    final box = Offset.zero & size;
    final outer = _arch(box);
    canvas
      ..drawShadow(outer, Colors.black, 4, false)
      ..drawPath(outer, Paint()..color = look.panel)
      ..drawPath(
        outer,
        Paint()
          ..color = look.accent
          ..style = PaintingStyle.stroke
          ..strokeWidth = 1.6,
      )
      ..drawPath(
        _arch(box.deflate(6)),
        Paint()
          ..color = look.accent.withValues(alpha: .5)
          ..style = PaintingStyle.stroke
          ..strokeWidth = .8,
      );
  }

  @override
  bool shouldRepaint(_ArchPainter old) => old.look != look;
}

/// An eight-pointed star of two squares.
Path _star(Offset center, double radius) {
  final path = Path();
  for (var i = 0; i < 16; i++) {
    final angle = i * math.pi / 8;
    final reach = i.isEven ? radius : radius * .765;
    final point = center + Offset(math.cos(angle), math.sin(angle)) * reach;
    i == 0 ? path.moveTo(point.dx, point.dy) : path.lineTo(point.dx, point.dy);
  }
  return path..close();
}

class _DividerPainter extends CustomPainter {
  const _DividerPainter(this.color);

  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    final middle = size.center(Offset.zero);
    final line = Paint()
      ..color = color.withValues(alpha: .7)
      ..strokeWidth = 1;
    canvas
      ..drawPath(_star(middle, 5), Paint()..color = color)
      ..drawLine(Offset(0, middle.dy), middle - const Offset(11, 0), line)
      ..drawLine(
        middle + const Offset(11, 0),
        Offset(size.width, middle.dy),
        line,
      );
  }

  @override
  bool shouldRepaint(_DividerPainter old) => old.color != color;
}

/// A quiet lattice of stars over the ground.
class _PatternPainter extends CustomPainter {
  const _PatternPainter(this.color);

  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    final line = Paint()
      ..color = color.withValues(alpha: .16)
      ..style = PaintingStyle.stroke
      ..strokeWidth = .8;
    const step = 36.0;
    canvas.clipRect(Offset.zero & size);
    for (var y = 0.0; y <= size.height + step; y += step) {
      for (var x = 0.0; x <= size.width + step; x += step) {
        canvas.drawPath(_star(Offset(x, y), step * .5), line);
      }
    }
  }

  @override
  bool shouldRepaint(_PatternPainter old) => old.color != color;
}
