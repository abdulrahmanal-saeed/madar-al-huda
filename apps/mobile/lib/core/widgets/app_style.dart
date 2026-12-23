import 'package:material_ui/material_ui.dart';

import '../config/m3_layout.dart' show M3Screen;
import '../config/m3_runtime_scope.dart';
import '../config/m3_style.dart';
import '../localization/l10n_extension.dart';
import '../theme/remote_theme.dart' show contrastRatio;

export '../config/m3_layout.dart' show M3Screen;
export '../config/m3_style.dart' show AppWord, M3Decoration;

extension AppWords on BuildContext {
  /// The owner's words for this place, or [own], the app's own text.
  String word(AppWord id, String own) =>
      M3RuntimeScope.runtimeOf(this)?.words[id]?[Localizations.localeOf(this)
          .languageCode] ??
      own;
}

/// The share of [page] that must lie over any picture so that every one of
/// [inks] stays readable on it, whatever the picture shows: checked against
/// the two extremes, pure black and pure white.
double readableVeil(Color page, Iterable<Color> inks, double asked) {
  bool readable(double veil) => [Colors.black, Colors.white].every((under) {
    final seen = Color.alphaBlend(page.withValues(alpha: veil), under);
    return inks.every((ink) => contrastRatio(ink, seen) >= 4.5);
  });
  var veil = asked;
  while (veil < 1 && !readable(veil)) {
    veil += .02;
  }
  return veil > 1 ? 1 : veil;
}

/// The page behind a main screen: the owner's picture under enough of the
/// page's own colour to keep every text readable, or nothing at all. A picture
/// that is missing or damaged leaves the plain page.
class ScreenBackground extends StatelessWidget {
  const ScreenBackground({
    required this.screen,
    required this.child,
    this.covered = false,
    super.key,
  });

  final M3Screen screen;
  final Widget child;

  /// True while something else, such as a campaign, has its own picture there.
  final bool covered;

  static const pictureKey = ValueKey('screen-background');

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scope = M3RuntimeScope.maybeOf(context);
    final pair = covered || MediaQuery.highContrastOf(context)
        ? null
        : scope?.runtime.style.backgrounds[screen];
    final picture = pair?.on(theme.brightness).image(scope!.artwork);
    final colors = theme.colorScheme;
    // Always the same tree, so a new look never moves the reader's place.
    return Stack(
      fit: StackFit.passthrough,
      children: [
        if (picture != null)
          Positioned.fill(
            key: pictureKey,
            child: ColoredBox(
              color: colors.surface,
              child: Image(
                image: picture,
                fit: BoxFit.cover,
                alignment: Alignment.topCenter,
                excludeFromSemantics: true,
                gaplessPlayback: true,
                color: colors.surface.withValues(
                  alpha: readableVeil(colors.surface, [
                    colors.onSurface,
                    colors.onSurfaceVariant,
                    colors.primary,
                  ], pair!.veil),
                ),
                colorBlendMode: BlendMode.srcATop,
                errorBuilder: (_, _, _) => const SizedBox.shrink(),
              ),
            ),
          ),
        KeyedSubtree(key: const ValueKey('screen-content'), child: child),
      ],
    );
  }
}

/// The owner's decoration for a place, or [own], what the app draws there.
class AppDecoration extends StatelessWidget {
  const AppDecoration(
    this.place, {
    required this.own,
    this.height = 120,
    super.key,
  });

  final M3Decoration place;
  final Widget own;
  final double height;

  @override
  Widget build(BuildContext context) {
    final scope = M3RuntimeScope.maybeOf(context);
    final picture = scope?.runtime.style.pictures[place]
        ?.on(Theme.of(context).brightness)
        .image(scope.artwork);
    return picture == null
        ? own
        : Image(
            key: ValueKey('decoration-${place.name}'),
            image: picture,
            height: height,
            fit: BoxFit.contain,
            excludeFromSemantics: true,
            gaplessPlayback: true,
            errorBuilder: (_, _, _) => own,
          );
  }
}

/// A place with nothing in it, or one that could not be loaded. [onRetry] is
/// always the screen's own way to try again; the look of the app cannot give
/// it another, and technical details never show here.
class AppStatePanel extends StatelessWidget {
  const AppStatePanel.empty(this.text, {this.icon, super.key})
    : onRetry = null,
      retryKey = null,
      _problem = false;

  const AppStatePanel.problem(
    this.text, {
    required this.onRetry,
    this.icon,
    this.retryKey,
    super.key,
  }) : _problem = true;

  /// The app's own text, unless the owner wrote another.
  final String text;
  final IconData? icon;
  final VoidCallback? onRetry;
  final Key? retryKey;
  final bool _problem;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Semantics(
      container: true,
      liveRegion: _problem,
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            AppDecoration(
              _problem ? M3Decoration.problem : M3Decoration.empty,
              own: icon == null
                  ? const SizedBox.shrink()
                  : Icon(icon, size: 44, color: scheme.outline),
            ),
            if (icon != null) const SizedBox(height: 12),
            Text(
              context.word(
                _problem ? AppWord.problemText : AppWord.emptyText,
                text,
              ),
              textAlign: TextAlign.center,
              style: theme.textTheme.bodyLarge?.copyWith(
                color: scheme.onSurfaceVariant,
              ),
            ),
            if (onRetry != null) ...[
              const SizedBox(height: 12),
              FilledButton.icon(
                key: retryKey,
                onPressed: onRetry,
                icon: const Icon(Icons.refresh),
                label: Text(
                  context.word(AppWord.retry, context.l10n.contentRetry),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
