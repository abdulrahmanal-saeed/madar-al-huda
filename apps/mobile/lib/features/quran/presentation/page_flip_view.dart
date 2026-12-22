import 'dart:async';
import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

/// Moves a [PageFlipView] to a page from outside, like a PageController.
class PageFlipController extends ChangeNotifier {
  PageFlipController({int initialPage = 0}) : _page = initialPage;

  int _page;
  int get page => _page;

  void jumpToPage(int page) {
    if (page == _page) return;
    _page = page;
    notifyListeners();
  }

  ValueChanged<int>? _turner;

  /// Turns one page like paper: 1 to the next page, -1 to the previous one.
  void turn(int by) => _turner?.call(by);
}

/// Pages of a right-to-left book that turn like paper.
///
/// The spine is on the right. Dragging the page toward the spine (left to
/// right) lifts the current page around the spine and shows the next one
/// beneath it, with a shadow that deepens as the page rises; dragging the
/// other way lays the previous page back down over the current one. A
/// quick tap near the left or right edge turns one page. With animations
/// turned off (accessibility), pages change without the turn.
class PageFlipView extends StatefulWidget {
  const PageFlipView({
    required this.controller,
    required this.itemCount,
    required this.itemBuilder,
    this.onPageChanged,
    super.key,
  });

  final PageFlipController controller;
  final int itemCount;
  final IndexedWidgetBuilder itemBuilder;
  final ValueChanged<int>? onPageChanged;

  @override
  State<PageFlipView> createState() => _PageFlipViewState();
}

class _PageFlipViewState extends State<PageFlipView>
    with SingleTickerProviderStateMixin {
  late final _turn = AnimationController(vsync: this)
    ..addListener(() => setState(() {}));

  /// −1 … 1 while turning: positive turns forward (next page), negative back.
  double _progress = 0;
  bool _settling = false;

  int get _page => widget.controller.page;

  @override
  void initState() {
    super.initState();
    widget.controller
      ..addListener(_external)
      .._turner = _turnBy;
  }

  @override
  void didUpdateWidget(PageFlipView old) {
    super.didUpdateWidget(old);
    if (old.controller != widget.controller) {
      old.controller
        ..removeListener(_external)
        .._turner = null;
      widget.controller
        ..addListener(_external)
        .._turner = _turnBy;
    }
  }

  @override
  void dispose() {
    widget.controller
      ..removeListener(_external)
      .._turner = null;
    _turn.dispose();
    super.dispose();
  }

  void _external() {
    _turn.stop();
    setState(() {
      _progress = 0;
      _settling = false;
    });
  }

  bool get _canForward => _page < widget.itemCount - 1;
  bool get _canBack => _page > 0;

  void _drag(DragUpdateDetails details, double width) {
    if (_settling) return;
    // Right-to-left book: moving the finger right turns forward.
    final next = (_progress + details.delta.dx / width).clamp(-1.0, 1.0);
    setState(() {
      _progress = switch (next) {
        > 0 when !_canForward => 0,
        < 0 when !_canBack => 0,
        _ => next,
      };
    });
  }

  Future<void> _release(double velocity, double width) async {
    if (_progress == 0) return;
    final forward = _progress > 0;
    final fling = velocity.abs() > 600 && (velocity > 0) == forward;
    final complete = fling || _progress.abs() > .35;
    await _settle(forward ? (complete ? 1 : 0) : (complete ? -1 : 0));
  }

  Future<void> _settle(double target) async {
    final reduce = MediaQuery.of(context).disableAnimations;
    _settling = true;
    if (!reduce) {
      final start = _progress;
      final distance = (target - start).abs();
      _turn
        ..duration = Duration(milliseconds: (420 * distance).round() + 60)
        ..value = 0;
      final curve = CurvedAnimation(parent: _turn, curve: Curves.easeOutCubic);
      void follow() => _progress = start + (target - start) * curve.value;
      _turn.addListener(follow);
      await _turn.forward().orCancel.catchError((Object _) {});
      _turn.removeListener(follow);
      curve.dispose();
    }
    if (!mounted) return;
    final moved = target.round();
    setState(() {
      _progress = 0;
      _settling = false;
    });
    if (moved != 0) {
      widget.controller._page = (_page + moved).clamp(0, widget.itemCount - 1);
      widget.onPageChanged?.call(_page);
      setState(() {});
    }
  }

  void _turnBy(int by) {
    if (_settling || _progress != 0) return;
    if (by > 0 ? _canForward : _canBack) unawaited(_settle(by.toDouble()));
  }

  void _tap(TapUpDetails details, double width) {
    if (_settling || _progress != 0) return;
    final x = details.localPosition.dx;
    if (x < width * .18 && _canForward) _settle(1);
    if (x > width * .82 && _canBack) _settle(-1);
  }

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(
      builder: (context, constraints) {
        final width = constraints.maxWidth;
        final forward = _progress > 0;
        final amount = _progress.abs();
        // Forward: the current page lifts away over the next one.
        // Back: the previous page comes down over the current one.
        final under = forward
            ? (_canForward ? _page + 1 : null)
            : _progress < 0
            ? _page
            : null;
        final moving = forward ? _page : (_progress < 0 ? _page - 1 : null);
        // 0 = flat, 1 = standing on the spine (edge-on, invisible).
        final lift = forward ? amount : 1 - amount;
        Widget page(int index) => KeyedSubtree(
          key: ValueKey('flip-page-$index'),
          child: widget.itemBuilder(context, index),
        );
        return GestureDetector(
          behavior: HitTestBehavior.translucent,
          onHorizontalDragUpdate: (details) => _drag(details, width),
          onHorizontalDragEnd: (details) =>
              _release(details.primaryVelocity ?? 0, width),
          onHorizontalDragCancel: () => _release(0, width),
          onTapUp: (details) => _tap(details, width),
          child: Stack(
            fit: StackFit.expand,
            children: [
              if (moving == null || under == null)
                page(_page)
              else ...[
                page(under),
                // The shadow cast on the page beneath by the rising page.
                IgnorePointer(
                  child: DecoratedBox(
                    decoration: BoxDecoration(
                      gradient: LinearGradient(
                        begin: Alignment.centerRight,
                        end: Alignment.centerLeft,
                        colors: [
                          Colors.black.withValues(alpha: .28 * (1 - lift)),
                          Colors.black.withValues(alpha: 0),
                        ],
                      ),
                    ),
                  ),
                ),
                if (lift < .999)
                  Transform(
                    alignment: Alignment.centerRight,
                    transform: Matrix4.identity()
                      ..setEntry(3, 2, .0012)
                      ..rotateY(-lift * math.pi / 2),
                    child: Stack(
                      fit: StackFit.expand,
                      children: [
                        page(moving),
                        // The page darkens as it turns away from the light.
                        IgnorePointer(
                          child: DecoratedBox(
                            decoration: BoxDecoration(
                              gradient: LinearGradient(
                                begin: Alignment.centerLeft,
                                end: Alignment.centerRight,
                                colors: [
                                  Colors.black.withValues(alpha: .35 * lift),
                                  Colors.black.withValues(alpha: .08 * lift),
                                ],
                              ),
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),
              ],
            ],
          ),
        );
      },
    );
  }
}
