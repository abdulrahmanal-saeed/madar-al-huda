import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/scheduler.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_config_controller.dart';
import '../core/routing/app_routes.dart';
import 'season_view.dart';

/// How the owner asked the private preview to look, beside the day and hour in
/// `season_view.dart`: a language (`m3_lang`), a side of the theme (`m3_mode`),
/// the reader's own text size (`m3_text`), pictures that never arrived
/// (`m3_pictures=off`), the screen to open (`m3_open`) and the block to frame
/// (`m3_focus`). Outside a private preview nothing of the address is read, so
/// the dashboard can never set these for a reader.
class PreviewAsks {
  const PreviewAsks._({
    this.language,
    this.mode,
    this.text,
    this.pictures = true,
    this.open,
    this.focus,
  });

  factory PreviewAsks.of(Uri address) {
    final asked = address.queryParameters;
    final text = double.tryParse(asked['m3_text'] ?? '');
    final focus = asked['m3_focus'] ?? '';
    return PreviewAsks._(
      language: switch (asked['m3_lang']) {
        'ar' => const Locale('ar'),
        'en' => const Locale('en'),
        _ => null,
      },
      mode: switch (asked['m3_mode']) {
        'dark' => ThemeMode.dark,
        'light' => ThemeMode.light,
        _ => null,
      },
      text: text != null && text >= 1 && text <= 2 ? text : null,
      pictures: asked['m3_pictures'] != 'off',
      open: switch (asked['m3_open']) {
        'gallery' => AppRoutes.lookGallery,
        'library' => AppRoutes.library,
        'worship' => AppRoutes.worship,
        'academy' => AppRoutes.academy,
        _ => null,
      },
      focus: RegExp(r'^[A-Za-z0-9._-]{1,64}$').hasMatch(focus) ? focus : null,
    );
  }

  static const none = PreviewAsks._();

  final Locale? language;
  final ThemeMode? mode;
  final double? text;
  final bool pictures;
  final String? open;
  final String? focus;
}

final previewAsksProvider = Provider<PreviewAsks>(
  (ref) =>
      ref.watch(m3ConfigControllerProvider.select((state) => state.isPreview))
      ? PreviewAsks.of(ref.watch(previewAddressProvider))
      : PreviewAsks.none,
);

/// Brings one block of the open screen into view and draws a frame around it.
/// A block that shows nothing now (its hour has not come, its content is not
/// here) is looked for down the whole screen, and then the screen goes back to
/// its top without a frame.
class PreviewFocus extends StatefulWidget {
  const PreviewFocus({required this.block, required this.child, super.key});

  final String? block;
  final Widget child;

  static const frameKey = ValueKey('preview-focus');

  @override
  State<PreviewFocus> createState() => _PreviewFocusState();
}

class _PreviewFocusState extends State<PreviewFocus> {
  static const _step = Duration(milliseconds: 250);

  Timer? _timer;
  Rect? _frame;
  Element? _found;
  int _looks = 0;

  @override
  void initState() {
    super.initState();
    _begin();
  }

  @override
  void didUpdateWidget(PreviewFocus old) {
    super.didUpdateWidget(old);
    if (old.block != widget.block) _begin();
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  void _begin() {
    _timer?.cancel();
    _found = null;
    _frame = null;
    _looks = 0;
    if (widget.block != null) _timer = Timer.periodic(_step, (_) => _look());
  }

  /// The first element on the open page that [test] takes. Pages behind other
  /// tabs are kept with their tickers stopped.
  Element? _search(bool Function(Element) test) {
    Element? found;
    void visit(Element element) {
      if (found != null) return;
      final widget = element.widget;
      if (widget is TickerMode && !widget.enabled) return;
      if (widget is Offstage && widget.offstage) return;
      if (test(element)) {
        found = element;
        return;
      }
      element.visitChildren(visit);
    }

    context.visitChildElements(visit);
    return found;
  }

  void _look() {
    final key = ValueKey('block-${widget.block}');
    final block = _search((e) => e.widget.key == key);
    if (block != null) {
      _timer?.cancel();
      _found = block;
      unawaited(Scrollable.ensureVisible(block, alignment: .3));
      SchedulerBinding.instance.addPostFrameCallback((_) => _draw());
      return;
    }
    final page = _search(
      (e) =>
          e is StatefulElement &&
          e.state is ScrollableState &&
          (e.state as ScrollableState).position.axis == Axis.vertical,
    );
    final position =
        ((page as StatefulElement?)?.state as ScrollableState?)?.position;
    // The page is still being built, or its content is still arriving.
    if (position == null || !position.hasContentDimensions || _looks++ < 4) {
      if (_looks > 120) _timer?.cancel();
      return;
    }
    if (position.pixels >= position.maxScrollExtent || _looks > 120) {
      _timer?.cancel();
      position.jumpTo(position.minScrollExtent);
      return;
    }
    position.jumpTo(
      math.min(
        position.pixels + position.viewportDimension * .8,
        position.maxScrollExtent,
      ),
    );
  }

  void _draw() {
    if (!mounted) return;
    final block = _found;
    final box = block != null && block.mounted
        ? block.findRenderObject()
        : null;
    final own = context.findRenderObject();
    Rect? frame;
    if (box is RenderBox && own is RenderBox && box.attached && box.hasSize) {
      frame = (box.localToGlobal(Offset.zero, ancestor: own) & box.size)
          .inflate(4);
    }
    if (frame != _frame) setState(() => _frame = frame);
  }

  @override
  Widget build(BuildContext context) {
    final frame = _frame;
    return NotificationListener<ScrollNotification>(
      onNotification: (_) {
        if (_found != null) {
          SchedulerBinding.instance.addPostFrameCallback((_) => _draw());
        }
        return false;
      },
      child: Stack(
        fit: StackFit.expand,
        children: [
          widget.child,
          if (frame != null)
            Positioned.fromRect(
              rect: frame,
              child: IgnorePointer(
                child: DecoratedBox(
                  key: PreviewFocus.frameKey,
                  decoration: BoxDecoration(
                    border: Border.all(
                      color: Theme.of(context).colorScheme.tertiary,
                      width: 3,
                    ),
                    borderRadius: BorderRadius.circular(16),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}
