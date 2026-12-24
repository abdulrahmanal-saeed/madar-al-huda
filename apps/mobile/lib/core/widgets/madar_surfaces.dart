/// Shared surfaces of the app-wide redesign: the night hero card, tinted
/// icon badges, section titles, "continue" cards and slim progress bars.
/// Colours come from the active theme, so every brand palette and the dark
/// theme apply.
library;

import 'package:material_ui/material_ui.dart';

import '../theme/app_look.dart';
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

/// The design's section tints: Quran indigo, remembrance amber, academy and
/// library violet, and the coral of "now".
enum MadarCategory { quran, adhkar, academy, library, now }

extension MadarCategoryColors on MadarCategory {
  /// The soft tile background and the ink on it, for light or night.
  ({Color background, Color foreground}) colors(Brightness brightness) {
    final dark = brightness == Brightness.dark;
    final (light, night) = switch (this) {
      MadarCategory.quran => (
        (0xFFECE9F8, 0xFF2B1F6B),
        (0xFF2C2554, 0xFFBBA9FF),
      ),
      MadarCategory.adhkar => (
        (0xFFFAEED7, 0xFF8F5405),
        (0xFF3A2A10, 0xFFF1BE6A),
      ),
      MadarCategory.academy => (
        (0xFFEEE9FC, 0xFF5537BD),
        (0xFF2A2350, 0xFFC3B2FF),
      ),
      MadarCategory.library => (
        (0xFFEEE9FC, 0xFF4A35A8),
        (0xFF2F2856, 0xFFC3B2FF),
      ),
      MadarCategory.now => ((0xFFFBE8E2, 0xFFC43F23), (0xFF3A1E18, 0xFFFF8A6A)),
    };
    final (background, foreground) = dark ? night : light;
    return (background: Color(background), foreground: Color(foreground));
  }
}

/// A small rounded label, such as «صحيح» or «رحلتك».
class MadarPill extends StatelessWidget {
  const MadarPill(this.label, {super.key, this.background, this.foreground});

  final String label;
  final Color? background;
  final Color? foreground;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return DecoratedBox(
      decoration: BoxDecoration(
        color: background ?? scheme.primaryContainer,
        borderRadius: BorderRadius.circular(999),
      ),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
        child: Text(
          label,
          maxLines: 1,
          style: TextStyle(
            color: foreground ?? scheme.primary,
            fontSize: 11.5,
            fontWeight: FontWeight.w600,
          ),
        ),
      ),
    );
  }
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
    this.padding = const EdgeInsets.all(18),
    this.radius = 24,
    this.color,
  });

  final Widget child;
  final VoidCallback? onTap;
  final EdgeInsetsGeometry padding;
  final double radius;

  /// A flat background in place of the palette's night gradient, such as
  /// the amber of the remembrance card or the blue of Ramadan.
  final Color? color;

  @override
  Widget build(BuildContext context) {
    final colors = madarHeroColors(context);
    final shape = context.corners(radius);
    return ClipRRect(
      borderRadius: shape,
      child: Material(
        type: MaterialType.transparency,
        child: Ink(
          decoration: BoxDecoration(
            color: color,
            gradient: color != null
                ? null
                : LinearGradient(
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
        color:
            background ??
            // At night the soft containers vanish into the page: lift them.
            (scheme.brightness == Brightness.dark
                ? Color.alphaBlend(
                    tone.accent(scheme).withValues(alpha: .18),
                    scheme.surfaceContainerHighest,
                  )
                : tone.container(scheme)),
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

/// The fill of an icon square that belongs to no section. At night the
/// container shades are the page's own, so it is lifted until it shows.
Color neutralBadge(ColorScheme scheme) => scheme.brightness == Brightness.dark
    ? Color.alphaBlend(
        scheme.onSurface.withValues(alpha: .12),
        scheme.surfaceContainerHighest,
      )
    : scheme.surfaceContainer;

/// The 40px tinted square that leads a settings-style row: neutral unless
/// the row belongs to a category.
class MadarRowIcon extends StatelessWidget {
  const MadarRowIcon(this.icon, {super.key, this.category});

  final IconData icon;
  final MadarCategory? category;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tint = category?.colors(theme.brightness);
    return MadarBadge(
      icon: icon,
      size: 40,
      background: tint?.background ?? neutralBadge(theme.colorScheme),
      foreground: tint?.foreground ?? theme.colorScheme.onSurfaceVariant,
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
    this.height = 6,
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
        backgroundColor: background ?? scheme.surfaceContainer,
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
                style: theme.textTheme.titleMedium?.copyWith(
                  fontSize: 16,
                  fontWeight: FontWeight.w600,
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
    this.padding = const EdgeInsets.all(AppSpacing.lg),
    this.color,
    this.radius = 18,
    this.borderColor,
    this.margin,
  });

  final Widget child;
  final VoidCallback? onTap;
  final EdgeInsetsGeometry padding;
  final Color? color;
  final double radius;
  final Color? borderColor;

  /// Space kept around the card, as [Card.margin] does; none by default.
  final EdgeInsetsGeometry? margin;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final shape = context.corners(radius);
    final themed = Theme.of(context).cardTheme;
    final card = Material(
      color: color ?? themed.color ?? scheme.surfaceContainerLow,
      elevation: themed.elevation ?? 0,
      shadowColor: themed.shadowColor,
      shape: RoundedRectangleBorder(
        borderRadius: shape,
        side: BorderSide(color: borderColor ?? scheme.outlineVariant),
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: Padding(padding: padding, child: child),
      ),
    );
    return margin == null ? card : Padding(padding: margin!, child: card);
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
    this.category,
  });

  final IconData icon;
  final String label;
  final VoidCallback onTap;
  final MadarTone tone;

  /// The design's section tint; without it the tile takes [tone].
  final MadarCategory? category;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tint = category?.colors(theme.brightness);
    return Semantics(
      button: true,
      label: label,
      onTap: onTap,
      excludeSemantics: true,
      child: InkWell(
        borderRadius: context.corners(AppRadii.lg),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              MadarBadge(
                icon: icon,
                tone: tone,
                size: 56,
                background: tint?.background,
                foreground: tint?.foreground,
              ),
              const SizedBox(height: AppSpacing.xs),
              Text(
                label,
                textAlign: TextAlign.center,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: theme.textTheme.labelMedium?.copyWith(
                  fontSize: 12,
                  fontWeight: FontWeight.w500,
                  color: theme.colorScheme.onSurface,
                ),
              ),
            ],
          ),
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
        borderRadius: context.corners(22),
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
                    borderRadius: context.corners(16),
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
