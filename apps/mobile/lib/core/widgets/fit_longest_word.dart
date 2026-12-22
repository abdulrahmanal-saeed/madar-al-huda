import 'package:flutter/rendering.dart';
import 'package:material_ui/material_ui.dart';

/// Draws its text smaller, only when one of its words is wider than the place
/// it has, so a large heading never breaks in the middle of a word. The words
/// still wrap over as many lines as they need.
class FitLongestWord extends SingleChildRenderObjectWidget {
  const FitLongestWord({required Widget super.child, super.key});

  @override
  RenderBox createRenderObject(BuildContext context) => _RenderFit();
}

class _RenderFit extends RenderProxyBox {
  double _scale = 1;

  double _scaleFor(double room) {
    final longest = child!.getMinIntrinsicWidth(double.infinity);
    return room.isFinite && longest > room && room > 0 ? room / longest : 1;
  }

  // A word may be drawn as small as its place needs, so it asks for no width.
  @override
  double computeMinIntrinsicWidth(double height) => 0;

  @override
  double computeMinIntrinsicHeight(double width) =>
      child!.getMinIntrinsicHeight(width / _scaleFor(width)) * _scaleFor(width);

  @override
  double computeMaxIntrinsicHeight(double width) =>
      child!.getMaxIntrinsicHeight(width / _scaleFor(width)) * _scaleFor(width);

  BoxConstraints _inner(double scale) => scale == 1
      ? constraints
      : BoxConstraints(
          minWidth: constraints.minWidth / scale,
          // The rounding of a line of text must not cost the word its end.
          maxWidth: constraints.maxWidth / scale + .01,
        );

  @override
  Size computeDryLayout(BoxConstraints constraints) {
    final scale = _scaleFor(constraints.maxWidth);
    if (scale == 1) return child!.getDryLayout(constraints);
    final size = child!.getDryLayout(
      BoxConstraints(
        minWidth: constraints.minWidth / scale,
        maxWidth: constraints.maxWidth / scale + .01,
      ),
    );
    return constraints.constrain(size * scale);
  }

  @override
  double? computeDryBaseline(
    BoxConstraints constraints,
    TextBaseline baseline,
  ) => null;

  @override
  void performLayout() {
    _scale = _scaleFor(constraints.maxWidth);
    child!.layout(_inner(_scale), parentUsesSize: true);
    size = constraints.constrain(child!.size * _scale);
  }

  @override
  double? computeDistanceToActualBaseline(TextBaseline baseline) {
    final distance = child!.getDistanceToActualBaseline(baseline);
    return distance == null ? null : distance * _scale;
  }

  Matrix4 get _transform => Matrix4.diagonal3Values(_scale, _scale, 1);

  @override
  void paint(PaintingContext context, Offset offset) {
    if (_scale == 1) {
      layer = null;
      super.paint(context, offset);
      return;
    }
    layer = context.pushTransform(
      needsCompositing,
      offset,
      _transform,
      super.paint,
      oldLayer: layer is TransformLayer ? layer! as TransformLayer : null,
    );
  }

  @override
  void applyPaintTransform(RenderObject child, Matrix4 transform) =>
      transform.multiply(_transform);

  @override
  bool hitTestChildren(BoxHitTestResult result, {required Offset position}) =>
      result.addWithPaintTransform(
        transform: _transform,
        position: position,
        hitTest: (result, position) =>
            super.hitTestChildren(result, position: position),
      );
}
