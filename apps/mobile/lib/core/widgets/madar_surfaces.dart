/// Shared surfaces of the app-wide redesign: the night hero card, tinted
/// icon badges, section titles, "continue" cards and slim progress bars.
/// Colours come from the active theme, so every brand palette and the dark
/// theme apply.
library;

import 'package:material_ui/material_ui.dart';

import '../theme/app_theme.dart';
import '../theme/app_tokens.dart';
import '../theme/brand_palette.dart';
import 'madar_loader.dart';
import 'orbit_motif.dart';

/// Which accent a badge or card uses: [warm] is the theme's primary (the
/// call-to-action colour), [calm] its secondary.
enum MadarTone { warm, calm }

extension MadarToneColors on MadarTone {
  Color accent(ColorScheme scheme) =>
      this == MadarTone.warm ? scheme.secondary : scheme.primary;

  /// The soft background behind the accent: warm sits on the secondary
  /// container and calm on the primary one, which gives the peach and
  /// lavender tints of the brand palettes.
  Color container(ColorScheme scheme) => this == MadarTone.warm
      ? scheme.secondaryContainer
      : scheme.primaryContainer;

  Color onContainer(ColorScheme scheme) => this == MadarTone.warm
      ? scheme.onSecondaryContainer
      : scheme.onPrimaryContainer;
}

/// Colours of the night hero card.
({Color start, Color end, Color ink, Color glow}) madarHeroColors(
  BuildContext context,
) {
  final theme = Theme.of(context);
  final scheme = theme.colorScheme;
  final chrome = theme.extension<BrandChrome>();
  return (
    start: chrome?.heroStart ?? scheme.primary,
    end: chrome?.heroEnd ?? scheme.primaryContainer,
    ink: chrome?.heroInk ?? scheme.onPrimary,
    glow: Color.lerp(scheme.primary, Colors.white, .45)!,
  );
}

/// The night-sky card at the top of the main screens.
class MadarHero extends StatelessWidget {
  const MadarHero({
    required this.child,
    super.key,
    this.onTap,
    this.padding = const EdgeInsets.all(AppSpacing.lg),
    this.radius = 28,
  });

  final Widget child;
  final VoidCallback? onTap;
  final EdgeInsetsGeometry padding;
  final double radius;

  @override
  Widget build(BuildContext context) {
    final colors = madarHeroColors(context);
    final shape = BorderRadius.circular(radius);
    return ClipRRect(
      borderRadius: shape,
      child: Material(
        type: MaterialType.transparency,
        child: Ink(
          decoration: BoxDecoration(
            gradient: LinearGradient(
              colors: [colors.start, colors.end],
              begin: AlignmentDirectional.topStart,
              end: AlignmentDirectional.bottomEnd,
            ),
          ),
          child: InkWell(
            onTap: onTap,
            child: Stack(
              children: [
                Positioned.fill(
                  child: OrbitMotif(color: colors.ink.withValues(alpha: .1)),
                ),
                Padding(
                  padding: padding,
                  child: DefaultTextStyle.merge(
                    style: TextStyle(color: colors.ink),
                    child: IconTheme.merge(
                      data: IconThemeData(color: colors.ink),
                      child: child,
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// A rounded, tinted square holding an icon.
class MadarBadge extends StatelessWidget {
  const MadarBadge({
    required this.icon,
    super.key,
    this.tone = MadarTone.calm,
    this.size = 44,
    this.background,
    this.foreground,
  });

  final IconData icon;
  final MadarTone tone;
  final double size;
  final Color? background;
  final Color? foreground;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        color: background ?? tone.container(scheme),
        borderRadius: BorderRadius.circular(size * .3),
      ),
      alignment: Alignment.center,
      child: Icon(
        icon,
        size: size * .5,
        color: foreground ?? tone.accent(scheme),
      ),
    );
  }
}

/// A slim rounded progress bar.
class MadarBar extends StatelessWidget {
  const MadarBar({
    required this.value,
    super.key,
    this.color,
    this.background,
    this.height = 5,
  });

  final double value;
  final Color? color;
  final Color? background;
  final double height;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return ClipRRect(
      borderRadius: BorderRadius.circular(99),
      child: LinearProgressIndicator(
        value: value.clamp(0.0, 1.0),
        minHeight: height,
        color: color ?? scheme.primary,
        backgroundColor: background ?? scheme.surfaceContainerHighest,
      ),
    );
  }
}

/// A section heading with an optional trailing action.
class MadarSectionTitle extends StatelessWidget {
  const MadarSectionTitle(this.text, {super.key, this.trailing});

  final String text;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.lg, bottom: AppSpacing.sm),
      child: Row(
        children: [
          Expanded(
            child: Semantics(
              header: true,
              child: Text(
                text,
                style: theme.textTheme.titleMedium?.merge(
                  AppTheme.headingStyle(FontWeight.w700),
                ),
              ),
            ),
          ),
          ?trailing,
        ],
      ),
    );
  }
}

/// A white card with a soft outline, the base of most tiles.
class MadarCard extends StatelessWidget {
  const MadarCard({
    required this.child,
    super.key,
    this.onTap,
    this.padding = const EdgeInsets.all(AppSpacing.md),
    this.color,
    this.radius = 22,
    this.borderColor,
  });

  final Widget child;
  final VoidCallback? onTap;
  final EdgeInsetsGeometry padding;
  final Color? color;
  final double radius;
  final Color? borderColor;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final shape = BorderRadius.circular(radius);
    return Material(
      color: color ?? scheme.surfaceContainerLowest,
      shape: RoundedRectangleBorder(
        borderRadius: shape,
        side: BorderSide(
          color: borderColor ?? scheme.outlineVariant.withValues(alpha: .16),
        ),
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: Padding(padding: padding, child: child),
      ),
    );
  }
}

/// A card in the "continue where you left off" row: badge, kicker, title,
/// subtitle and an optional progress bar.
class MadarContinueCard extends StatelessWidget {
  const MadarContinueCard({
    required this.icon,
    required this.kicker,
    required this.title,
    required this.onTap,
    super.key,
    this.subtitle,
    this.progress,
    this.tone = MadarTone.calm,
    this.width = 196,
  });

  final IconData icon;
  final String kicker;
  final String title;
  final String? subtitle;
  final double? progress;
  final MadarTone tone;
  final VoidCallback onTap;
  final double width;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return SizedBox(
      width: width,
      child: MadarCard(
        onTap: onTap,
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            MadarBadge(icon: icon, tone: tone, size: 40),
            const SizedBox(height: AppSpacing.sm),
            Text(
              kicker,
              style: theme.textTheme.bodySmall?.copyWith(
                color: scheme.onSurfaceVariant,
              ),
            ),
            Text(
              title,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: theme.textTheme.titleSmall?.copyWith(
                fontWeight: FontWeight.w700,
              ),
            ),
            if (subtitle != null)
              Text(
                subtitle!,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: theme.textTheme.bodySmall?.copyWith(
                  color: scheme.onSurfaceVariant,
                ),
              ),
            if (progress != null) ...[
              const SizedBox(height: AppSpacing.sm),
              MadarBar(value: progress!, color: tone.accent(scheme)),
            ],
          ],
        ),
      ),
    );
  }
}

/// An icon tile of a tools grid: tinted badge over a label.
class MadarToolTile extends StatelessWidget {
  const MadarToolTile({
    required this.icon,
    required this.label,
    required this.onTap,
    super.key,
    this.tone = MadarTone.calm,
    this.image,
    this.artwork = false,
  });

  final IconData icon;
  final String label;
  final VoidCallback onTap;
  final MadarTone tone;

  /// A bundled picture shown in place of the icon badge.
  final String? image;

  /// Draws the icon on a raised gradient tile, matching the pictures.
  final bool artwork;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final Widget art;
    if (image != null) {
      art = Image.asset(
        image!,
        width: 60,
        height: 60,
        excludeFromSemantics: true,
        gaplessPlayback: true,
      );
    } else if (artwork) {
      art = MadarArtTile(icon: icon, tone: tone);
    } else {
      art = MadarBadge(icon: icon, tone: tone, size: 54);
    }
    return Semantics(
      button: true,
      child: InkWell(
        borderRadius: AppRadii.lgAll,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
          child: Column(
            children: [
              art,
              const SizedBox(height: AppSpacing.xs),
              Flexible(
                child: Text(
                  label,
                  textAlign: TextAlign.center,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.labelMedium?.copyWith(
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// A raised, rounded tile with a soft gradient and a white icon, drawn in
/// the style of the quick access pictures.
class MadarArtTile extends StatelessWidget {
  const MadarArtTile({
    required this.icon,
    super.key,
    this.tone = MadarTone.calm,
    this.size = 54,
  });

  final IconData icon;
  final MadarTone tone;
  final double size;

  @override
  Widget build(BuildContext context) {
    final warm = tone == MadarTone.warm;
    final colors = warm
        ? const [Color(0xFFFF9A78), Color(0xFFE0542F)]
        : const [Color(0xFFA996FF), Color(0xFF5B3FD0)];
    return Padding(
      padding: EdgeInsets.all(size * .06),
      child: DecoratedBox(
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(size * .3),
          gradient: LinearGradient(
            begin: Alignment.topCenter,
            end: Alignment.bottomCenter,
            colors: colors,
          ),
          boxShadow: [
            BoxShadow(
              color: colors.last.withValues(alpha: .35),
              blurRadius: 10,
              offset: const Offset(0, 5),
            ),
          ],
        ),
        child: SizedBox.square(
          dimension: size * .88,
          child: Icon(icon, color: Colors.white, size: size * .42),
        ),
      ),
    );
  }
}

/// A prominent call to action: a filled, rounded card with an icon badge,
/// a title, an optional subtitle and a forward arrow. With [done] it turns
/// into a calm "finished" card (check badge, no arrow) that may still be
/// tapped when [onTap] is given.
class MadarActionCard extends StatelessWidget {
  const MadarActionCard({
    required this.icon,
    required this.title,
    super.key,
    this.subtitle,
    this.onTap,
    this.done = false,
    this.busy = false,
  });

  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback? onTap;
  final bool done;
  final bool busy;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final enabled = onTap != null && !busy;
    final background = done
        ? scheme.secondaryContainer
        : enabled
        ? scheme.primary
        : scheme.onSurface.withValues(alpha: .12);
    final ink = done
        ? scheme.onSecondaryContainer
        : enabled
        ? scheme.onPrimary
        : scheme.onSurface.withValues(alpha: .5);
    return Semantics(
      button: onTap != null,
      enabled: enabled,
      child: Material(
        color: background,
        borderRadius: BorderRadius.circular(22),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: enabled ? onTap : null,
          child: Padding(
            padding: const EdgeInsets.symmetric(
              horizontal: AppSpacing.md,
              vertical: AppSpacing.md,
            ),
            child: Row(
              children: [
                Container(
                  width: 48,
                  height: 48,
                  decoration: BoxDecoration(
                    color: ink.withValues(alpha: .16),
                    borderRadius: BorderRadius.circular(16),
                  ),
                  alignment: Alignment.center,
                  child: busy
                      ? SizedBox.square(
                          dimension: 22,
                          child: MadarLoader(color: ink),
                        )
                      : Icon(
                          done ? Icons.check_rounded : icon,
                          color: ink,
                          size: 26,
                        ),
                ),
                const SizedBox(width: AppSpacing.md),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        title,
                        style: theme.textTheme.titleMedium?.copyWith(
                          color: ink,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      if (subtitle != null) ...[
                        const SizedBox(height: 2),
                        Text(
                          subtitle!,
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: ink.withValues(alpha: .85),
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
                if (!done && onTap != null) ...[
                  const SizedBox(width: AppSpacing.sm),
                  Icon(Icons.arrow_forward_rounded, color: ink),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }
}
