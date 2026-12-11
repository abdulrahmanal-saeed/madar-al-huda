import 'package:material_ui/material_ui.dart';

import 'app_tokens.dart';
import 'brand_colors.dart';
import 'brand_palette.dart';
import 'brand_season.dart';
import 'remote_theme.dart';

/// Builds the Madar Al-Huda light and dark themes.
abstract final class AppTheme {
  /// Bundled UI font (Arabic + Latin). See pubspec.yaml for licensing.
  static const String fontFamily = 'IBMPlexSansArabic';

  /// The design sets titles in the same face as the text, only heavier.
  static const String headingFontFamily = 'IBMPlexSansArabic';

  /// The Kufi face of the design's greetings and big display lines.
  static const String displayFontFamily = 'ReemKufi';
  static const String quranFontFamily = 'AmiriQuran';
  static const String readingFontFamily = 'Amiri';

  static TextStyle headingStyle(FontWeight weight) => TextStyle(
    fontFamily: headingFontFamily,
    fontFamilyFallback: const ['NotoSansArabic'],
    fontWeight: weight,
    fontVariations: [FontVariation.weight(weight.value.toDouble())],
  );

  static const lightScheme = BrandColors.lightScheme;
  static const darkScheme = BrandColors.darkScheme;

  static ThemeData light({
    bool reduceMotion = false,
    RemoteTheme? remote,
    BrandSeason season = BrandSeason.regular,
  }) => _forMode(false, reduceMotion, remote, season);

  static ThemeData dark({
    bool reduceMotion = false,
    RemoteTheme? remote,
    BrandSeason season = BrandSeason.regular,
  }) => _forMode(true, reduceMotion, remote, season);

  static ThemeData _forMode(
    bool dark,
    bool reduceMotion,
    RemoteTheme? remote,
    BrandSeason season,
  ) {
    final profile = season.profile(dark: dark);
    final palette = remote?.palettes[profile] ?? BrandColors.fallback(profile);
    final legacy =
        remote != null &&
        remote.palettes.isEmpty &&
        season == BrandSeason.regular;
    return _build(
      legacy
          ? (dark ? _remoteDark(remote) : _remoteLight(remote))
          : palette.scheme,
      reduceMotion: reduceMotion,
      radius: remote?.radius,
      chrome: palette.chrome,
    );
  }

  static bool _isBrand(RemoteTheme theme) =>
      theme.primary == BrandColors.primaryGreen &&
      theme.gold == BrandColors.mutedGold &&
      theme.background == BrandColors.ivory &&
      theme.ink == BrandColors.darkInk;

  /// Moves [color] toward [target] until it reaches [ratio] against [on].
  static Color _readableOn(Color color, Color on, Color target, double ratio) {
    var result = color;
    for (
      var step = 1;
      step <= 10 && contrastRatio(result, on) < ratio;
      step++
    ) {
      result = Color.lerp(color, target, step / 10)!;
    }
    return result;
  }

  /// The light scheme rebuilt around the dashboard's four colours; the
  /// hand-tuned brand scheme stays when the brand colours are published.
  static ColorScheme _remoteLight(RemoteTheme theme) {
    if (_isBrand(theme)) return lightScheme;
    final p = theme.primary;
    final bg = theme.background;
    final ink = theme.ink;
    final gold = theme.gold;
    Color mix(Color a, Color b, double t) => Color.lerp(a, b, t)!;
    final secondary = _readableOn(gold, bg, Colors.black, 4.5);
    return lightScheme.copyWith(
      primary: p,
      onPrimary: BrandColors.paper,
      primaryContainer: mix(p, bg, 0.86),
      onPrimaryContainer: _readableOn(p, mix(p, bg, 0.86), Colors.black, 4.5),
      secondary: secondary,
      secondaryContainer: mix(gold, bg, 0.78),
      onSecondaryContainer: _readableOn(
        mix(gold, Colors.black, 0.6),
        mix(gold, bg, 0.78),
        Colors.black,
        4.5,
      ),
      surface: bg,
      onSurface: ink,
      onSurfaceVariant: _readableOn(mix(ink, bg, 0.3), bg, ink, 4.5),
      surfaceDim: mix(bg, ink, 0.08),
      surfaceBright: mix(bg, Colors.white, 0.6),
      surfaceContainerLowest: Colors.white,
      surfaceContainerLow: mix(bg, Colors.white, 0.6),
      surfaceContainer: mix(bg, ink, 0.04),
      surfaceContainerHigh: mix(bg, ink, 0.07),
      surfaceContainerHighest: mix(bg, ink, 0.1),
      outline: _readableOn(mix(ink, bg, 0.45), bg, ink, 3),
      outlineVariant: mix(bg, ink, 0.12),
      inverseSurface: ink,
      onInverseSurface: bg,
    );
  }

  /// Dark mode keeps its night palette and takes only the accent colours.
  static ColorScheme _remoteDark(RemoteTheme theme) {
    if (_isBrand(theme)) return darkScheme;
    final surface = darkScheme.surface;
    return darkScheme.copyWith(
      primary: _readableOn(theme.primary, surface, Colors.white, 4.5),
      secondary: _readableOn(theme.gold, surface, Colors.white, 4.5),
    );
  }

  static ThemeData _build(
    ColorScheme scheme, {
    required bool reduceMotion,
    double? radius,
    required BrandChrome chrome,
  }) {
    final base = ThemeData(
      useMaterial3: true,
      extensions: [chrome],
      colorScheme: scheme,
      fontFamily: fontFamily,
      scaffoldBackgroundColor: scheme.surface,
      visualDensity: VisualDensity.standard,
      materialTapTargetSize: MaterialTapTargetSize.padded,
    );
    // ThemeData().textTheme has colours but no sizes (geometry is applied
    // later by Theme.of), so start from the M3 geometry to give component
    // styles derived below (app bar, nav labels, chips) real font sizes.
    final text = _textTheme(
      Typography.englishLike2021.merge(base.textTheme),
      scheme,
    );

    return base.copyWith(
      textTheme: text,
      pageTransitionsTheme: reduceMotion
          ? const PageTransitionsTheme(
              builders: {
                TargetPlatform.android: _NoTransitionsBuilder(),
                TargetPlatform.iOS: _NoTransitionsBuilder(),
                TargetPlatform.linux: _NoTransitionsBuilder(),
                TargetPlatform.macOS: _NoTransitionsBuilder(),
                TargetPlatform.windows: _NoTransitionsBuilder(),
                TargetPlatform.fuchsia: _NoTransitionsBuilder(),
              },
            )
          : base.pageTransitionsTheme,
      appBarTheme: AppBarTheme(
        backgroundColor: scheme.surface,
        foregroundColor: scheme.onSurface,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        scrolledUnderElevation: 0.5,
        centerTitle: false,
        titleTextStyle: text.titleLarge?.copyWith(
          fontSize: 20,
          fontWeight: FontWeight.w600,
        ),
      ),
      cardTheme: CardThemeData(
        color: scheme.surfaceContainerLow,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(radius ?? 18),
          side: BorderSide(color: scheme.outlineVariant),
        ),
        clipBehavior: Clip.antiAlias,
      ),
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: scheme.surfaceContainerLow,
        surfaceTintColor: Colors.transparent,
        indicatorColor: scheme.primaryContainer,
        elevation: 0,
        height: 72,
        labelTextStyle: WidgetStateProperty.resolveWith(
          (states) => text.labelMedium?.copyWith(
            fontWeight: states.contains(WidgetState.selected)
                ? FontWeight.w700
                : FontWeight.w500,
            color: states.contains(WidgetState.selected)
                ? scheme.primary
                : scheme.onSurfaceVariant,
          ),
        ),
        iconTheme: WidgetStateProperty.resolveWith(
          (states) => IconThemeData(
            color: states.contains(WidgetState.selected)
                ? scheme.primary
                : scheme.onSurfaceVariant,
          ),
        ),
      ),
      navigationRailTheme: NavigationRailThemeData(
        backgroundColor: scheme.surfaceContainerLow,
        indicatorColor: scheme.primaryContainer,
        selectedIconTheme: IconThemeData(color: scheme.onPrimaryContainer),
        unselectedIconTheme: IconThemeData(color: scheme.onSurfaceVariant),
        selectedLabelTextStyle: text.labelMedium?.copyWith(
          fontWeight: FontWeight.w600,
          color: scheme.onSurface,
        ),
        unselectedLabelTextStyle: text.labelMedium?.copyWith(
          color: scheme.onSurfaceVariant,
        ),
      ),
      listTileTheme: ListTileThemeData(
        contentPadding: const EdgeInsetsDirectional.symmetric(
          horizontal: AppSpacing.lg,
        ),
        iconColor: scheme.onSurfaceVariant,
        titleTextStyle: text.bodyLarge?.copyWith(
          fontSize: 15,
          fontWeight: FontWeight.w600,
          color: scheme.onSurface,
        ),
        subtitleTextStyle: text.bodySmall?.copyWith(
          fontSize: 12.5,
          color: scheme.onSurfaceVariant,
        ),
      ),
      dividerTheme: DividerThemeData(
        color: scheme.outlineVariant,
        thickness: 1,
        space: 1,
      ),
      // The design's chips: white pills under a hairline; the chosen one is
      // filled with the ink colour.
      chipTheme: ChipThemeData(
        side: BorderSide(color: scheme.outlineVariant),
        shape: const StadiumBorder(),
        backgroundColor: scheme.surfaceContainerLow,
        selectedColor: scheme.onSurface,
        checkmarkColor: scheme.surface,
        showCheckmark: false,
        labelStyle: text.labelMedium?.copyWith(
          fontSize: 13,
          fontWeight: FontWeight.w500,
          color: scheme.onSurfaceVariant,
        ),
        secondaryLabelStyle: text.labelMedium?.copyWith(
          fontSize: 13,
          fontWeight: FontWeight.w600,
          color: scheme.surface,
        ),
        padding: const EdgeInsets.symmetric(horizontal: AppSpacing.sm),
      ),
      segmentedButtonTheme: SegmentedButtonThemeData(
        style: ButtonStyle(
          textStyle: WidgetStatePropertyAll(text.labelLarge),
          visualDensity: VisualDensity.standard,
          side: WidgetStatePropertyAll(
            BorderSide(color: scheme.outlineVariant),
          ),
          shape: const WidgetStatePropertyAll(
            RoundedRectangleBorder(borderRadius: AppRadii.mdAll),
          ),
          backgroundColor: WidgetStateProperty.resolveWith(
            (states) => states.contains(WidgetState.selected)
                ? scheme.surfaceContainerLow
                : scheme.surfaceContainer,
          ),
          foregroundColor: WidgetStateProperty.resolveWith(
            (states) => states.contains(WidgetState.selected)
                ? scheme.onSurface
                : scheme.onSurfaceVariant,
          ),
        ),
      ),
      // Buttons: 48 high with 14 px corners, as in the design.
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          minimumSize: const Size(64, 48),
          shape: const RoundedRectangleBorder(
            borderRadius: BorderRadius.all(Radius.circular(14)),
          ),
          textStyle: text.labelLarge?.copyWith(
            fontSize: 15,
            fontWeight: FontWeight.w600,
          ),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          minimumSize: const Size(64, 48),
          foregroundColor: scheme.onSurface,
          side: BorderSide(color: scheme.outlineVariant),
          shape: const RoundedRectangleBorder(
            borderRadius: BorderRadius.all(Radius.circular(14)),
          ),
          textStyle: text.labelLarge?.copyWith(
            fontSize: 15,
            fontWeight: FontWeight.w600,
          ),
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(
          foregroundColor: scheme.primary,
          textStyle: text.labelLarge?.copyWith(fontWeight: FontWeight.w600),
        ),
      ),
      switchTheme: SwitchThemeData(
        thumbColor: WidgetStateProperty.resolveWith(
          (states) => states.contains(WidgetState.selected)
              ? scheme.onPrimary
              : scheme.surfaceContainerLow,
        ),
        trackColor: WidgetStateProperty.resolveWith(
          (states) => states.contains(WidgetState.selected)
              ? scheme.primary
              : scheme.outlineVariant,
        ),
        trackOutlineColor: const WidgetStatePropertyAll(Colors.transparent),
      ),
      progressIndicatorTheme: ProgressIndicatorThemeData(
        color: scheme.primary,
        linearTrackColor: scheme.surfaceContainer,
        linearMinHeight: 6,
        borderRadius: BorderRadius.circular(999),
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: scheme.surfaceContainerLow,
        hintStyle: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        border: OutlineInputBorder(
          borderRadius: const BorderRadius.all(Radius.circular(14)),
          borderSide: BorderSide(color: scheme.outlineVariant),
        ),
        enabledBorder: OutlineInputBorder(
          borderRadius: const BorderRadius.all(Radius.circular(14)),
          borderSide: BorderSide(color: scheme.outlineVariant),
        ),
        focusedBorder: OutlineInputBorder(
          borderRadius: const BorderRadius.all(Radius.circular(14)),
          borderSide: BorderSide(color: scheme.primary, width: 1.5),
        ),
      ),
      bottomSheetTheme: BottomSheetThemeData(
        backgroundColor: scheme.surfaceContainerLow,
        surfaceTintColor: Colors.transparent,
        dragHandleColor: scheme.outlineVariant,
        dragHandleSize: const Size(40, 4),
        shape: const RoundedRectangleBorder(
          borderRadius: BorderRadius.vertical(top: Radius.circular(26)),
        ),
      ),
      dialogTheme: DialogThemeData(
        backgroundColor: scheme.surfaceContainerLow,
        surfaceTintColor: Colors.transparent,
        shape: const RoundedRectangleBorder(
          borderRadius: BorderRadius.all(Radius.circular(24)),
        ),
      ),
      tabBarTheme: TabBarThemeData(
        labelColor: scheme.primary,
        unselectedLabelColor: scheme.onSurfaceVariant,
        indicatorColor: scheme.primary,
        dividerColor: scheme.outlineVariant,
        labelStyle: text.labelLarge?.copyWith(fontWeight: FontWeight.w600),
        unselectedLabelStyle: text.labelLarge,
      ),
      snackBarTheme: SnackBarThemeData(
        behavior: SnackBarBehavior.floating,
        backgroundColor: scheme.inverseSurface,
        contentTextStyle: text.bodyMedium?.copyWith(
          color: scheme.onInverseSurface,
        ),
        shape: const RoundedRectangleBorder(borderRadius: AppRadii.mdAll),
      ),
    );
  }

  /// Slightly more generous line heights than the Material defaults: Arabic
  /// script with diacritics needs vertical room, and it reads calmer in Latin.
  static TextTheme _textTheme(TextTheme base, ColorScheme scheme) {
    TextStyle? tune(TextStyle? s, {double? height, FontWeight? weight}) =>
        s?.copyWith(
          height: height,
          fontWeight: weight,
          color: scheme.onSurface,
          fontFamily: fontFamily,
        );
    TextStyle? heading(
      TextStyle? style,
      double height, [
      FontWeight weight = FontWeight.w600,
    ]) => tune(style, height: height)?.merge(headingStyle(weight));

    return base.copyWith(
      displayLarge: heading(base.displayLarge, 1.25),
      displayMedium: heading(base.displayMedium, 1.25),
      displaySmall: heading(base.displaySmall, 1.3),
      headlineLarge: heading(base.headlineLarge, 1.3),
      headlineMedium: heading(base.headlineMedium, 1.35),
      headlineSmall: heading(base.headlineSmall, 1.4),
      titleLarge: heading(base.titleLarge, 1.4),
      titleMedium: heading(base.titleMedium, 1.45),
      titleSmall: heading(base.titleSmall, 1.45, FontWeight.w500),
      bodyLarge: tune(base.bodyLarge, height: 1.6),
      bodyMedium: tune(base.bodyMedium, height: 1.75),
      bodySmall: tune(base.bodySmall, height: 1.55),
      labelLarge: tune(base.labelLarge, height: 1.4, weight: FontWeight.w500),
      labelMedium: tune(base.labelMedium, height: 1.4),
      labelSmall: tune(base.labelSmall, height: 1.4),
    );
  }
}

/// Used when the user enables "Reduce motion".
class _NoTransitionsBuilder extends PageTransitionsBuilder {
  const _NoTransitionsBuilder();

  @override
  Widget buildTransitions<T>(
    PageRoute<T> route,
    BuildContext context,
    Animation<double> animation,
    Animation<double> secondaryAnimation,
    Widget child,
  ) => child;
}
