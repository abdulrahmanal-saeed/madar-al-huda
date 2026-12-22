import 'dart:convert';

import 'package:flutter/rendering.dart';
import 'package:flutter/scheduler.dart';
import 'package:material_ui/material_ui.dart';

/// What the private screen preview (M4-13) reads from the app's own render
/// tree after it has drawn: the size, text scale, language and theme it
/// really used, the pictures it really painted and anything cut off. It only
/// reads; the server compares it with what was asked for and what it sent.
class ScreenProbe {
  ScreenProbe(this._send);

  final void Function(String json) _send;
  final _pictures = <String>{};
  final _broken = <String>{};
  final _cut = <String>{};
  String _last = '';
  bool _waiting = false;

  /// Looks again after the frames settle. Called for every frame drawn.
  void schedule(Duration _) {
    if (_waiting) return;
    _waiting = true;
    Future<void>.delayed(const Duration(milliseconds: 500), () {
      _waiting = false;
      final root = WidgetsBinding.instance.rootElement;
      if (root == null) return;
      final json = jsonEncode(read(root));
      if (json == _last) return;
      _last = json;
      _send(json);
    });
  }

  /// Measures the tree under [root] now, adding to what was seen before.
  Map<String, Object?> read(Element root) {
    MediaQueryData? media;
    Locale? locale;
    TextDirection? direction;
    Brightness? theme;
    void visit(Element element) {
      final widget = element.widget;
      // Kept alive below the current screen, but not drawn.
      if (widget is Offstage && widget.offstage) return;
      if (widget is TickerMode && !widget.enabled) return;
      if (widget is Navigator) {
        media = MediaQuery.maybeOf(element) ?? media;
        locale = Localizations.maybeLocaleOf(element) ?? locale;
        direction = Directionality.maybeOf(element) ?? direction;
        theme = Theme.of(element).brightness;
      }
      if (widget is RawImage) _picture(element, widget);
      final box = element is RenderObjectElement ? element.renderObject : null;
      if (box is RenderParagraph) _text(box);
      if (box is RenderFlex) _flex(box);
      element.visitChildren(visit);
    }

    visit(root);
    return {
      'width': media?.size.width ?? 0,
      'height': media?.size.height ?? 0,
      'scale': _round(
        (media?.textScaler ?? TextScaler.noScaling).scale(16) / 16,
      ),
      'language': locale?.languageCode ?? '',
      'direction': direction == TextDirection.ltr ? 'ltr' : 'rtl',
      'theme': theme == null ? '' : theme!.name,
      'images': _pictures.toList()..sort(),
      'broken': _broken.toList()..sort(),
      'overflow': _cut.toList()..sort(),
      'routes': const <String>[],
    };
  }

  /// A picture counts when its pixels are there and its place is on the
  /// screen, not when it was only asked for.
  void _picture(Element element, RawImage raw) {
    String? url;
    element.visitAncestorElements((parent) {
      final widget = parent.widget;
      if (widget is! Image) return true;
      ImageProvider<Object> provider = widget.image;
      if (provider is ResizeImage) provider = provider.imageProvider;
      if (provider is NetworkImage) url = provider.url;
      return false;
    });
    if (url == null || raw.image == null) return;
    final box = element.renderObject;
    if (box is RenderBox && onScreen(box)) _pictures.add(url!);
  }

  /// Text that does not fit: words cut by their box, or lines dropped where
  /// the design did not mean to shorten them with an ellipsis.
  void _text(RenderParagraph text) {
    if (!text.hasSize || text.size.isEmpty || !onScreen(text)) return;
    final words = text.text.toPlainText(includePlaceholders: false).trim();
    if (words.isEmpty) return;
    final shortened = text.overflow == TextOverflow.ellipsis;
    if (text.didExceedMaxLines && !shortened) {
      _cut.add('Text: ${_start(words)}');
    }
    // One long word wider than its line is drawn past the edge.
    if (!shortened &&
        text.softWrap &&
        text.getMinIntrinsicWidth(double.infinity) > text.size.width + 1 &&
        text.size.width > 0) {
      _cut.add('Word: ${_start(words)}');
    }
  }

  void _flex(RenderFlex flex) {
    if (!flex.hasSize || !onScreen(flex)) return;
    // The amount a row or column spills over is only printed in debug
    // builds; the children say it in every build.
    final horizontal = flex.direction == Axis.horizontal;
    var used = 0.0;
    var count = 0;
    var child = flex.firstChild;
    while (child != null) {
      used += horizontal ? child.size.width : child.size.height;
      count++;
      child = (child.parentData! as FlexParentData).nextSibling;
    }
    if (count > 1) used += flex.spacing * (count - 1);
    final room = horizontal ? flex.size.width : flex.size.height;
    if (used > room + 1) {
      _cut.add('${horizontal ? 'Row' : 'Column'}: ${_wordsIn(flex)}');
    }
  }

  static double _round(double value) => (value * 1000).roundToDouble() / 1000;

  static String _start(String words) =>
      words.length <= 60 ? words : '${words.substring(0, 60)}…';

  static String _wordsIn(RenderObject from) {
    final found = <String>[];
    void visit(RenderObject node) {
      if (found.length > 2) return;
      if (node is RenderParagraph) {
        final words = node.text.toPlainText(includePlaceholders: false).trim();
        if (words.isNotEmpty) found.add(words);
      }
      node.visitChildren(visit);
    }

    visit(from);
    return _start(found.join(' · '));
  }

  /// Whether any part of [box] is inside the window.
  static bool onScreen(RenderBox box) {
    if (!box.attached || !box.hasSize || box.size.isEmpty) return false;
    final view = RendererBinding.instance.renderViews.firstOrNull;
    if (view == null || !view.hasConfiguration) return false;
    final Rect place;
    try {
      place = MatrixUtils.transformRect(
        box.getTransformTo(null),
        Offset.zero & box.size,
      );
    } on Object {
      return false;
    }
    final ratio = view.flutterView.devicePixelRatio;
    final window =
        Offset.zero &
        (view.flutterView.physicalSize / (ratio == 0 ? 1 : ratio));
    final shown = place.intersect(window);
    return shown.width > 1 && shown.height > 1;
  }

  void start() =>
      SchedulerBinding.instance.addPersistentFrameCallback(schedule);
}
