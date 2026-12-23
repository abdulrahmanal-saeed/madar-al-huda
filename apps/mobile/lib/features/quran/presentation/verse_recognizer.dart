import 'package:flutter/gestures.dart';

/// A verse answers both a tap and a long press. A text span takes a single
/// recognizer, so the tap one travels with the long press one.
class VerseRecognizer extends LongPressGestureRecognizer {
  final _tap = TapGestureRecognizer();

  /// Called with where the finger was, on the screen.
  set onTap(void Function(Offset position)? handler) => _tap.onTapUp =
      handler == null ? null : (details) => handler(details.globalPosition);

  /// Whether a tap now belongs to the verse; always when null.
  bool Function()? takesTap;

  @override
  void addPointer(PointerDownEvent event) {
    super.addPointer(event);
    if (_tap.onTapUp != null && (takesTap?.call() ?? true)) {
      _tap.addPointer(event);
    }
  }

  @override
  void dispose() {
    _tap.dispose();
    super.dispose();
  }
}
