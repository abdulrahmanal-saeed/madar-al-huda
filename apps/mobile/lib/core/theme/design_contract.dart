import 'package:material_ui/material_ui.dart';

import 'brand_colors.dart';
import 'brand_palette.dart';

/// Validated palette block from a paired M3 theme document.
/// Host validation already enforced contrast; mobile rechecks every role.
class DesignPaletteTheme {
  DesignPaletteTheme({
    required this.nameAr,
    required this.nameEn,
    required this.baseProfile,
    required this.profiles,
  });

  final String nameAr;
  final String nameEn;
  final String baseProfile;
  final Map<String, Map<String, Color>> profiles;

  BrandPalette paletteFor(String profile) {
    final colors = profiles[profile] ?? profiles['regular-light'];
    if (colors == null) return BrandColors.fallback('regular-light');
    return BrandColors.resolve(
      profile.endsWith('-dark') ? profile : profile,
      colors,
    );
  }
}

/// Bounded design tokens applied to supported Flutter surfaces.
class DesignTokens {
  const DesignTokens({
    this.baseTextScale = 1,
    this.uiFont = 'IBMPlexSansArabic',
    this.headingFont = 'IBMPlexSansArabic',
    this.displayFont = 'ReemKufi',
    this.quranFont = 'AmiriQuran',
    this.readingFont = 'Amiri',
    this.bodySize = 1,
    this.titleSize = 1,
    this.labelSize = 1,
    this.bodyWeight = FontWeight.w400,
    this.titleWeight = FontWeight.w600,
    this.labelWeight = FontWeight.w600,
    this.bodyHeight = 1.75,
    this.titleHeight = 1.4,
    this.labelHeight = 1.4,
    this.cardRadius = 18,
    this.buttonRadius = 14,
    this.inputRadius = 14,
    this.sheetRadius = 26,
    this.dialogRadius = 24,
    this.chipRadius = 999,
    this.spacingScale = 1,
    this.density = 'standard',
    this.cardStyle = 'outlined',
    this.buttonStyle = 'filled',
    this.alignment = 'start',
    this.iconSize = 24,
  });

  final double baseTextScale;
  final String uiFont;
  final String headingFont;
  final String displayFont;
  final String quranFont;
  final String readingFont;
  final double bodySize;
  final double titleSize;
  final double labelSize;
  final FontWeight bodyWeight;
  final FontWeight titleWeight;
  final FontWeight labelWeight;
  final double bodyHeight;
  final double titleHeight;
  final double labelHeight;
  final double cardRadius;
  final double buttonRadius;
  final double inputRadius;
  final double sheetRadius;
  final double dialogRadius;
  final double chipRadius;
  final double spacingScale;
  final String density;
  final String cardStyle;
  final String buttonStyle;
  final String alignment;
  final double iconSize;

  static const DesignTokens defaults = DesignTokens();

  double space(double value) => value * spacingScale;
}

/// Active M3 design projection (paired themes + typed tokens).
class DesignRuntimeConfig {
  DesignRuntimeConfig({
    required this.enabled,
    required this.light,
    required this.dark,
    required this.tokens,
    this.highContrastLight,
    this.highContrastDark,
    this.useBundledHighContrast = false,
  });

  final bool enabled;
  final DesignPaletteTheme light;
  final DesignPaletteTheme dark;
  final DesignPaletteTheme? highContrastLight;
  final DesignPaletteTheme? highContrastDark;
  final DesignTokens tokens;
  final bool useBundledHighContrast;

  BrandPalette paletteFor({
    required bool darkMode,
    required String profile,
    bool highContrast = false,
  }) {
    if (highContrast) {
      final hc =
          useBundledHighContrast ||
              (highContrastLight == null && highContrastDark == null)
          ? _bundledHighContrast(profile, darkMode)
          : (darkMode ? highContrastDark : highContrastLight)?.paletteFor(
              profile,
            );
      if (hc != null) return hc;
    }
    final theme = darkMode ? dark : light;
    return theme.paletteFor(profile);
  }
}

/// Bundled accessible variant, used when high contrast is requested and no
/// remotely published high-contrast pair passed the 7:1 validation.
BrandPalette _bundledHighContrast(String profile, bool darkMode) {
  final map = _bundledHighContrastProfiles(darkMode);
  final key = darkMode ? 'regular-dark' : 'regular-light';
  return BrandColors.resolve(profile.endsWith('-dark') ? profile : key, map);
}

BrandPalette bundledHighContrastPalette(String profile, {required bool dark}) {
  final key = dark ? 'regular-dark' : 'regular-light';
  return BrandColors.resolve(
    profile.endsWith('-dark') ? profile : key,
    _bundledHighContrastProfiles(dark),
  );
}

Map<String, Color> _bundledHighContrastProfiles(bool dark) {
  if (dark) {
    return const {
      'primary': Color(0xFFFFFF00),
      'onPrimary': Color(0xFF000000),
      'primaryContainer': Color(0xFF000000),
      'onPrimaryContainer': Color(0xFFFFFF00),
      'secondary': Color(0xFF00FFFF),
      'onSecondary': Color(0xFF000000),
      'secondaryContainer': Color(0xFF000000),
      'onSecondaryContainer': Color(0xFF00FFFF),
      'tertiary': Color(0xFFFF80FF),
      'onTertiary': Color(0xFF000000),
      'tertiaryContainer': Color(0xFF000000),
      'onTertiaryContainer': Color(0xFFFF80FF),
      'error': Color(0xFFFF8080),
      'onError': Color(0xFF000000),
      'errorContainer': Color(0xFF000000),
      'onErrorContainer': Color(0xFFFF8080),
      'surface': Color(0xFF000000),
      'onSurface': Color(0xFFFFFFFF),
      'onSurfaceVariant': Color(0xFFFFFFFF),
      'surfaceDim': Color(0xFF000000),
      'surfaceBright': Color(0xFF000000),
      'surfaceContainerLowest': Color(0xFF000000),
      'surfaceContainerLow': Color(0xFF000000),
      'surfaceContainer': Color(0xFF000000),
      'surfaceContainerHigh': Color(0xFF000000),
      'surfaceContainerHighest': Color(0xFF000000),
      'outline': Color(0xFFFFFFFF),
      'outlineVariant': Color(0xFFFFFFFF),
      'shadow': Color(0xFF000000),
      'scrim': Color(0xFF000000),
      'inverseSurface': Color(0xFFFFFFFF),
      'onInverseSurface': Color(0xFF000000),
      'inversePrimary': Color(0xFF0000FF),
      'surfaceTint': Color(0x00000000),
      'heroStart': Color(0xFF000000),
      'heroEnd': Color(0xFF000000),
      'heroInk': Color(0xFFFFFFFF),
      'splash': Color(0xFF000000),
    };
  }
  return const {
    'primary': Color(0xFF000000),
    'onPrimary': Color(0xFFFFFF00),
    'primaryContainer': Color(0xFFFFFF00),
    'onPrimaryContainer': Color(0xFF000000),
    'secondary': Color(0xFF000000),
    'onSecondary': Color(0xFFFFFFFF),
    'secondaryContainer': Color(0xFFFFFFFF),
    'onSecondaryContainer': Color(0xFF000000),
    'tertiary': Color(0xFF000000),
    'onTertiary': Color(0xFFFFFFFF),
    'tertiaryContainer': Color(0xFFFFFFFF),
    'onTertiaryContainer': Color(0xFF000000),
    'error': Color(0xFF8B0000),
    'onError': Color(0xFFFFFFFF),
    'errorContainer': Color(0xFFFFFFFF),
    'onErrorContainer': Color(0xFF000000),
    'surface': Color(0xFFFFFFFF),
    'onSurface': Color(0xFF000000),
    'onSurfaceVariant': Color(0xFF000000),
    'surfaceDim': Color(0xFFFFFFFF),
    'surfaceBright': Color(0xFFFFFFFF),
    'surfaceContainerLowest': Color(0xFFFFFFFF),
    'surfaceContainerLow': Color(0xFFFFFFFF),
    'surfaceContainer': Color(0xFFFFFFFF),
    'surfaceContainerHigh': Color(0xFFFFFFFF),
    'surfaceContainerHighest': Color(0xFFFFFFFF),
    'outline': Color(0xFF000000),
    'outlineVariant': Color(0xFF000000),
    'shadow': Color(0xFF000000),
    'scrim': Color(0xFF000000),
    'inverseSurface': Color(0xFF000000),
    'onInverseSurface': Color(0xFFFFFFFF),
    'inversePrimary': Color(0xFFFFFF00),
    'surfaceTint': Color(0x00000000),
    'heroStart': Color(0xFF000000),
    'heroEnd': Color(0xFF000000),
    'heroInk': Color(0xFFFFFFFF),
    'splash': Color(0xFFFFFFFF),
  };
}

/// Exposes the validated design tokens to widgets (spacing/density).
class MadarDesignExtension extends ThemeExtension<MadarDesignExtension> {
  const MadarDesignExtension(this.tokens);

  final DesignTokens tokens;

  static DesignTokens tokensOf(BuildContext context) =>
      Theme.of(context).extension<MadarDesignExtension>()?.tokens ??
      DesignTokens.defaults;

  @override
  MadarDesignExtension copyWith({DesignTokens? tokens}) =>
      MadarDesignExtension(tokens ?? this.tokens);

  @override
  MadarDesignExtension lerp(covariant MadarDesignExtension? other, double t) =>
      t < .5 ? this : (other ?? this);
}
