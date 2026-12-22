import 'package:flutter/gestures.dart';
import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/startup_splash.dart';

/// Turns the pages of the Mushaf with a mouse or a keyboard, for readers on a
/// computer: dragging with the mouse, the left and right arrows, and, where a
/// page does not scroll itself, the wheel and Page Up / Page Down.
class PageTurnInput extends StatefulWidget {
  const PageTurnInput({
    required this.onTurn,
    required this.wholePages,
    required this.child,
    super.key,
  });

  /// Called with 1 for the next page and -1 for the previous one. Null where
  /// the pages are one long list, which needs no turning.
  final ValueChanged<int>? onTurn;

  /// Nothing scrolls inside a page, so the wheel is free to turn it.
  final bool wholePages;
  final Widget child;

  @override
  State<PageTurnInput> createState() => _PageTurnInputState();
}

class _PageTurnInputState extends State<PageTurnInput> {
  final _focus = FocusNode(debugLabel: 'mushaf-pages');

  /// Whether the reader is the screen in view: it stays alive behind the
  /// other tabs, where its keys must do nothing.
  bool _inView = false;

  /// One flick of a wheel or a trackpad is many events, and one page.
  static const _flickEnds = Duration(milliseconds: 120);
  Duration? _lastWheel;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    // The opening screen takes the focus away until it is gone.
    final inView =
        TickerMode.valuesOf(context).enabled &&
        !StartupSplash.isVisibleOf(context);
    if (inView && !_inView) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted && _inView) _focus.requestFocus();
      });
    }
    _inView = inView;
  }

  @override
  void dispose() {
    _focus.dispose();
    super.dispose();
  }

  KeyEventResult _key(FocusNode node, KeyEvent event) {
    final turn = widget.onTurn;
    final keyboard = HardwareKeyboard.instance;
    if (turn == null ||
        !_inView ||
        event is! KeyDownEvent ||
        // Alt and the arrows move through the browser's history.
        keyboard.isAltPressed ||
        keyboard.isControlPressed ||
        keyboard.isMetaPressed ||
        keyboard.isShiftPressed) {
      return KeyEventResult.ignored;
    }
    // A right-to-left book: the next page is on the left.
    final by = switch (event.logicalKey) {
      LogicalKeyboardKey.arrowLeft => 1,
      LogicalKeyboardKey.arrowRight => -1,
      LogicalKeyboardKey.pageDown when widget.wholePages => 1,
      LogicalKeyboardKey.pageUp when widget.wholePages => -1,
      _ => 0,
    };
    if (by == 0) return KeyEventResult.ignored;
    turn(by);
    return KeyEventResult.handled;
  }

  void _signal(PointerSignalEvent event) {
    if (widget.onTurn == null ||
        !widget.wholePages ||
        event is! PointerScrollEvent ||
        event.scrollDelta.dy.abs() <= event.scrollDelta.dx.abs()) {
      return;
    }
    // Sideways scrolling belongs to the pages themselves, which ask first.
    GestureBinding.instance.pointerSignalResolver.register(event, (event) {
      final last = _lastWheel;
      _lastWheel = event.timeStamp;
      if (last != null && event.timeStamp - last < _flickEnds) return;
      widget.onTurn?.call(
        (event as PointerScrollEvent).scrollDelta.dy > 0 ? 1 : -1,
      );
    });
  }

  @override
  Widget build(BuildContext context) {
    final behavior = ScrollConfiguration.of(context);
    return Focus(
      focusNode: _focus,
      includeSemantics: false,
      onKeyEvent: _key,
      child: Listener(
        onPointerDown: (_) => _focus.requestFocus(),
        onPointerSignal: _signal,
        child: ScrollConfiguration(
          behavior: widget.onTurn == null
              ? behavior
              : behavior.copyWith(
                  dragDevices: {
                    ...behavior.dragDevices,
                    PointerDeviceKind.mouse,
                  },
                ),
          child: widget.child,
        ),
      ),
    );
  }
}
