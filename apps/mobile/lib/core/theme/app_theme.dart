import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import 'app_look.dart';
import 'app_tokens.dart';
import 'brand_colors.dart';
import 'brand_palette.dart';
import 'brand_season.dart';
import 'design_contract.dart';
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
    DesignRuntimeConfig? design,
    bool highContrast = false,
    Map<String, Color>? campaign,
    AppLook look = const AppLook(),
  }) => _forMode(
    false,
    reduceMotion,
    remote,
    season,
    design,
    highContrast,
    campaign,
    look,
  );

  static ThemeData dark({
    bool black = false,
    bool reduceMotion = false,
    RemoteTheme? remote,
    BrandSeason season = BrandSeason.regular,
    DesignRuntimeConfig? design,
    bool highContrast = false,
    Map<String, Color>? campaign,
    AppLook look = const AppLook(),
  }) => _forMode(
    true,
    reduceMotion,
    remote,
    season,
    design,
    highContrast,
    campaign,
    look,
    black: black,
  );

  static ThemeData _forMode(
    bool dark,
    bool reduceMotion,
    RemoteTheme? remote,
    BrandSeason season,
    DesignRuntimeConfig? design,
    bool highContrast,
    Map<String, Color>? campaign,
    AppLook look, {
    bool black = false,
  }) {
    final profile = season.profile(dark: dark);
    // High contrast is the reader's own need: it outranks every campaign.
    final own = highContrast ? null : campaign;
    final palette = own != null
        ? BrandColors.resolve(profile, own)
        : design != null
        ? design.paletteFor(
            darkMode: dark,
            profile: profile,
            highContrast: highContrast,
          )
        : highContrast
        ? bundledHighContrastPalette(profile, dark: dark)
        : remote?.palettes[profile] ?? BrandColors.fallback(profile);
    final legacy =
        own == null &&
        design == null &&
        !highContrast &&
        remote != null &&
        remote.palettes.isEmpty &&
        season == BrandSeason.regular;
    final tokens = design?.tokens;
    // The everyday look is violet first: the warm colour is for the main
    // action only, whichever role a published palette gave it.
    final everyday =
        season == BrandSeason.regular && !highContrast && own == null;
    var scheme = legacy
        ? (dark ? _remoteDark(remote) : _remoteLight(remote))
        : palette.scheme;
    if (everyday) scheme = _violetFirst(scheme);
    final ink = black && !highContrast;
    if (ink) {
      // Dominant orange in assets/brand/loader-orbit.png.
      const orbitOrange = Color(0xfff15c3b);
      scheme = scheme.copyWith(
        surface: const Color(0xff100e17),
        surfaceDim: const Color(0xff100e17),
        surfaceContainerLowest: const Color(0xff181421),
        surfaceContainerLow: const Color(0xff1b1726),
        surfaceContainer: const Color(0xff231e30),
        surfaceContainerHigh: const Color(0xff2c2639),
        surfaceContainerHighest: const Color(0xff393145),
        surfaceBright: const Color(0xff423a4d),
        onSurface: const Color(0xfff7f3ff),
        onSurfaceVariant: const Color(0xffd1cbdc),
        primary: orbitOrange,
        onPrimary: const Color(0xff100e17),
        primaryContainer: const Color(0xff50251f),
        onPrimaryContainer: const Color(0xffffdbd1),
        secondary: const Color(0xffd3bffa),
        onSecondary: const Color(0xff211637),
        secondaryContainer: const Color(0xff392f4e),
        onSecondaryContainer: const Color(0xffeee4ff),
        outline: const Color(0xffa597b0),
        outlineVariant: const Color(0xff50465b),
        surfaceTint: orbitOrange,
      );
    }
    return _build(
      scheme,
      warmAction: everyday && _isWarm(scheme.secondary),
      reduceMotion: reduceMotion,
      radius: tokens?.cardRadius ?? remote?.radius,
      chrome: ink
          ? const BrandChrome(
              heroStart: Color(0xff292237),
              heroEnd: Color(0xff181421),
              heroInk: Color(0xfffaf6ff),
              splash: Color(0xff100e17),
            )
          : palette.chrome,
      tokens: tokens,
      look: look,
    );
  }

  static bool _isWarm(Color color) {
    final hsv = HSVColor.fromColor(color);
    return hsv.saturation > .4 && (hsv.hue < 30 || hsv.hue > 345);
  }

  /// Gives the primary role back to the cool colour when a palette put the
  /// warm one there, so links, selection and switches are not red.
  static ColorScheme _violetFirst(ColorScheme scheme) {
    final secondary = HSVColor.fromColor(scheme.secondary);
    final violet = secondary.hue > 225 && secondary.hue < 290;
    if (!_isWarm(scheme.primary) || !violet) return scheme;
    return scheme.copyWith(
      primary: scheme.secondary,
      onPrimary: scheme.onSecondary,
      secondary: scheme.primary,
      onSecondary: scheme.onPrimary,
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
    DesignTokens? tokens,
    AppLook look = const AppLook(),
    bool warmAction = false,
  }) {
    final action = warmAction ? scheme.secondary : scheme.primary;
    final onAction = warmAction ? scheme.onSecondary : scheme.onPrimary;
    final base = ThemeData(
      useMaterial3: true,
      extensions: [
        chrome,
        look,
        if (tokens != null) MadarDesignExtension(tokens),
      ],
      colorScheme: scheme,
      fontFamily: tokens?.uiFont ?? fontFamily,
      // The colour is named because an icon theme without one draws every icon
      // that does not set its own in black, also on the dark background.
      iconTheme: IconThemeData(
        size: tokens?.iconSize ?? 24,
        color: scheme.onSurface,
      ),
      scaffoldBackgroundColor: scheme.surface,
      visualDensity: switch (tokens?.density) {
        'compact' => VisualDensity.compact,
        'comfortable' => VisualDensity.comfortable,
        _ => VisualDensity.standard,
      },
      materialTapTargetSize: MaterialTapTargetSize.padded,
    );
    // ThemeData().textTheme has colours but no sizes (geometry is applied
    // later by Theme.of), so start from the M3 geometry to give component
    // styles derived below (app bar, nav labels, chips) real font sizes.
    final text = _textTheme(
      Typography.englishLike2021.merge(base.textTheme),
      scheme,
      tokens,
    );
    final buttonRadius = tokens?.buttonRadius ?? 14.0;
    final inputRadius = tokens?.inputRadius ?? 14.0;
    final dark = scheme.brightness == Brightness.dark;
    final lift = math.max(
      look.lift,
      tokens?.cardStyle == 'elevated' ? 1.0 : 0.0,
    );
    // No shadow is seen at night, so a raised card is a shade lighter there.
    final cardColor = tokens?.cardStyle == 'filled'
        ? scheme.surfaceContainerHigh
        : dark && look.lift > 0
        ? _raised(scheme, look)
        : scheme.surfaceContainerLow;
    BorderSide edge(String window) => look[window] == 'outlined'
        ? BorderSide(color: scheme.outline)
        : BorderSide.none;
    final tint = look.pressTint;
    WidgetStateProperty<Color?>? overlay(Color ink) => tint == null
        ? null
        : WidgetStateProperty.resolveWith(
            (states) => states.contains(WidgetState.pressed)
                ? ink.withValues(alpha: tint)
                : states.contains(WidgetState.focused)
                ? ink.withValues(alpha: math.max(tint, .1))
                : states.contains(WidgetState.hovered)
                ? ink.withValues(alpha: tint / 2)
                : null,
          );
    // A button reached by keyboard or switch gets a ring of its own.
    ButtonStyle focusable(ButtonStyle style, Color ink) => style.copyWith(
      overlayColor: overlay(ink),
      side: look['focus'] != 'thick'
          ? null
          : WidgetStateProperty.resolveWith(
              (states) => states.contains(WidgetState.focused)
                  ? BorderSide(
                      color: scheme.onSurface,
                      width: look.focusWidth,
                      strokeAlign: BorderSide.strokeAlignOutside,
                    )
                  : style.side?.resolve(states),
            ),
    );
    InputBorder field(BorderSide side) => look['field'] == 'line'
        ? UnderlineInputBorder(
            borderRadius: BorderRadius.circular(inputRadius),
            borderSide: side,
          )
        : OutlineInputBorder(
            borderRadius: BorderRadius.circular(inputRadius),
            borderSide: side,
          );
    final fieldEdge = switch (look['field']) {
      'filled' => BorderSide.none,
      'line' => BorderSide(color: scheme.outline),
      _ => BorderSide(color: scheme.outlineVariant),
    };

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
          : _transitions(look) ?? base.pageTransitionsTheme,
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
        color: cardColor,
        surfaceTintColor: Colors.transparent,
        elevation: lift,
        shadowColor: lift > 0
            ? scheme.shadow.withValues(alpha: look.lift > 2 ? .34 : .22)
            : null,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(radius ?? 18),
          side: tokens?.cardStyle == 'outlined'
              ? BorderSide(color: scheme.outlineVariant)
              : tokens?.cardStyle == null
              ? BorderSide(color: scheme.outlineVariant)
              : BorderSide.none,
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
        shape: tokens == null
            ? const StadiumBorder()
            : RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(tokens.chipRadius),
              ),
        backgroundColor: scheme.surfaceContainerLow,
        selectedColor: scheme.primaryContainer,
        checkmarkColor: scheme.onPrimaryContainer,
        showCheckmark: false,
        labelStyle: text.labelMedium?.copyWith(
          fontSize: 13,
          fontWeight: FontWeight.w500,
          // Filter chips use this style when selected too, on [selectedColor].
          color: WidgetStateColor.resolveWith(
            (states) => states.contains(WidgetState.selected)
                ? scheme.onPrimaryContainer
                : scheme.onSurfaceVariant,
          ),
        ),
        secondaryLabelStyle: text.labelMedium?.copyWith(
          fontSize: 13,
          fontWeight: FontWeight.w600,
          color: scheme.onPrimaryContainer,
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
          shape: WidgetStatePropertyAll(
            RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(buttonRadius),
            ),
          ),
          backgroundColor: WidgetStateProperty.resolveWith(
            (states) => states.contains(WidgetState.selected)
                ? scheme.primaryContainer
                : scheme.surfaceContainerLow,
          ),
          foregroundColor: WidgetStateProperty.resolveWith(
            (states) => states.contains(WidgetState.selected)
                ? scheme.onPrimaryContainer
                : scheme.onSurfaceVariant,
          ),
        ),
      ),
      // Buttons: 48 high with 14 px corners, as in the design.
      filledButtonTheme: FilledButtonThemeData(
        style: focusable(
          FilledButton.styleFrom(
            minimumSize: const Size(64, 48),
            backgroundColor: switch (tokens?.buttonStyle) {
              'tonal' => scheme.secondaryContainer,
              'outlined' => scheme.surfaceContainerLow,
              _ => action,
            },
            foregroundColor: switch (tokens?.buttonStyle) {
              'tonal' => scheme.onSecondaryContainer,
              'outlined' => scheme.onSurface,
              _ => onAction,
            },
            side: tokens?.buttonStyle == 'outlined'
                ? BorderSide(color: scheme.outlineVariant)
                : null,
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(buttonRadius),
            ),
            textStyle: text.labelLarge?.copyWith(
              fontSize: 15,
              fontWeight: FontWeight.w600,
            ),
          ),
          switch (tokens?.buttonStyle) {
            'tonal' => scheme.onSecondaryContainer,
            'outlined' => scheme.onSurface,
            _ => onAction,
          },
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: focusable(
          OutlinedButton.styleFrom(
            minimumSize: const Size(64, 48),
            foregroundColor: scheme.onSurface,
            side: BorderSide(color: scheme.outlineVariant),
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(buttonRadius),
            ),
            textStyle: text.labelLarge?.copyWith(
              fontSize: 15,
              fontWeight: FontWeight.w600,
            ),
          ),
          scheme.onSurface,
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: focusable(
          TextButton.styleFrom(
            foregroundColor: scheme.primary,
            textStyle: text.labelLarge?.copyWith(fontWeight: FontWeight.w600),
          ),
          scheme.primary,
        ),
      ),
      switchTheme: SwitchThemeData(
        thumbColor: WidgetStateProperty.resolveWith((states) {
          final on = states.contains(WidgetState.selected);
          final color = on ? scheme.onPrimary : scheme.outline;
          return states.contains(WidgetState.disabled)
              ? color.withValues(alpha: .38)
              : color;
        }),
        trackColor: WidgetStateProperty.resolveWith((states) {
          final color = states.contains(WidgetState.selected)
              ? scheme.primary
              : scheme.surfaceContainerLow;
          return states.contains(WidgetState.disabled)
              ? color.withValues(alpha: .38)
              : color;
        }),
        trackOutlineColor: WidgetStateProperty.resolveWith((states) {
          if (states.contains(WidgetState.selected)) return Colors.transparent;
          return states.contains(WidgetState.disabled)
              ? scheme.outline.withValues(alpha: .38)
              : scheme.outline;
        }),
      ),
      progressIndicatorTheme: ProgressIndicatorThemeData(
        color: scheme.primary,
        linearTrackColor: scheme.surfaceContainer,
        linearMinHeight: look.barHeight,
        borderRadius: BorderRadius.circular(999),
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: look['field'] == 'filled'
            ? scheme.surfaceContainerHigh
            : scheme.surfaceContainerLow,
        hintStyle: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        border: field(fieldEdge),
        enabledBorder: field(fieldEdge),
        focusedBorder: field(
          BorderSide(color: scheme.primary, width: look.focusWidth),
        ),
        // A wrong value always has its own edge, whatever the look.
        errorBorder: field(BorderSide(color: scheme.error)),
        focusedErrorBorder: field(
          BorderSide(color: scheme.error, width: look.focusWidth),
        ),
      ),
      bottomSheetTheme: BottomSheetThemeData(
        backgroundColor: scheme.surfaceContainerLow,
        surfaceTintColor: Colors.transparent,
        dragHandleColor: scheme.outlineVariant,
        dragHandleSize: const Size(40, 4),
        modalBarrierColor: look.shade,
        elevation: look['sheet'] == 'raised' ? 12 : null,
        modalElevation: look['sheet'] == 'raised' ? 12 : null,
        shadowColor: look['sheet'] == 'raised' ? scheme.shadow : null,
        shape: RoundedRectangleBorder(
          side: edge('sheet'),
          borderRadius: BorderRadius.vertical(
            top: Radius.circular(tokens?.sheetRadius ?? 26),
          ),
        ),
      ),
      dialogTheme: DialogThemeData(
        backgroundColor: scheme.surfaceContainerLow,
        surfaceTintColor: Colors.transparent,
        barrierColor: look.shade,
        elevation: look['dialog'] == 'raised' ? 16 : null,
        shadowColor: look['dialog'] == 'raised' ? scheme.shadow : null,
        shape: RoundedRectangleBorder(
          side: edge('dialog'),
          borderRadius: BorderRadius.all(
            Radius.circular(tokens?.dialogRadius ?? 24),
          ),
        ),
      ),
      // Tabs, chips and segments mark the chosen one the same way.
      tabBarTheme: TabBarThemeData(
        labelColor: scheme.onPrimaryContainer,
        unselectedLabelColor: scheme.onSurfaceVariant,
        indicator: BoxDecoration(
          color: scheme.primaryContainer,
          borderRadius: BorderRadius.circular(99),
        ),
        indicatorSize: TabBarIndicatorSize.tab,
        indicatorColor: scheme.primary,
        dividerColor: Colors.transparent,
        labelStyle: text.labelLarge?.copyWith(fontWeight: FontWeight.w600),
        unselectedLabelStyle: text.labelLarge,
      ),
      // A search bar is the same box as every other field.
      searchBarTheme: SearchBarThemeData(
        elevation: const WidgetStatePropertyAll(0),
        backgroundColor: WidgetStatePropertyAll(scheme.surfaceContainerLow),
        surfaceTintColor: const WidgetStatePropertyAll(Colors.transparent),
        side: WidgetStatePropertyAll(fieldEdge),
        shape: WidgetStatePropertyAll(
          RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(inputRadius),
          ),
        ),
        constraints: const BoxConstraints(minHeight: 48),
        padding: const WidgetStatePropertyAll(
          EdgeInsets.symmetric(horizontal: 12),
        ),
        hintStyle: WidgetStatePropertyAll(
          text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        ),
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
  static TextTheme _textTheme(
    TextTheme base,
    ColorScheme scheme, [
    DesignTokens? tokens,
  ]) {
    final bodyFont = tokens?.uiFont ?? fontFamily;
    final headFont = tokens?.headingFont ?? headingFontFamily;
    final bodyWeight = tokens?.bodyWeight;
    TextStyle? tune(
      TextStyle? s, {
      double? height,
      FontWeight? weight,
      double size = 1,
      String? family,
    }) => s?.copyWith(
      height: height,
      fontSize: (s.fontSize ?? 14) * size,
      fontWeight: weight,
      color: scheme.onSurface,
      fontFamily: family ?? bodyFont,
    );
    TextStyle? heading(
      TextStyle? style,
      double height, [
      FontWeight weight = FontWeight.w600,
    ]) =>
        tune(
          style,
          height: tokens?.titleHeight ?? height,
          weight: tokens?.titleWeight ?? weight,
          size: tokens?.titleSize ?? 1,
          family: headFont,
        )?.copyWith(
          fontFamilyFallback: const ['NotoSansArabic'],
          fontVariations: [
            FontVariation.weight(
              (tokens?.titleWeight ?? weight).value.toDouble(),
            ),
          ],
        );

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
      bodyLarge: tune(
        base.bodyLarge,
        height: tokens?.bodyHeight ?? 1.6,
        weight: bodyWeight,
        size: tokens?.bodySize ?? 1,
      ),
      bodyMedium: tune(
        base.bodyMedium,
        height: tokens?.bodyHeight ?? 1.75,
        weight: bodyWeight,
        size: tokens?.bodySize ?? 1,
      ),
      bodySmall: tune(
        base.bodySmall,
        height: tokens?.bodyHeight ?? 1.55,
        weight: bodyWeight,
        size: tokens?.bodySize ?? 1,
      ),
      labelLarge: tune(
        base.labelLarge,
        height: tokens?.labelHeight ?? 1.4,
        weight: tokens?.labelWeight ?? FontWeight.w500,
        size: tokens?.labelSize ?? 1,
      ),
      labelMedium: tune(
        base.labelMedium,
        height: tokens?.labelHeight ?? 1.4,
        weight: tokens?.labelWeight,
        size: tokens?.labelSize ?? 1,
      ),
      labelSmall: tune(
        base.labelSmall,
        height: tokens?.labelHeight ?? 1.4,
        weight: tokens?.labelWeight,
        size: tokens?.labelSize ?? 1,
      ),
    );
  }
}

/// The lighter card of the night look, as long as its texts stay readable.
Color _raised(ColorScheme scheme, AppLook look) {
  final color = look['depth'] == 'raised'
      ? scheme.surfaceContainerHigh
      : scheme.surfaceContainer;
  return [
        scheme.onSurface,
        scheme.onSurfaceVariant,
        scheme.primary,
      ].every((ink) => contrastRatio(ink, color) >= 4.5)
      ? color
      : scheme.surfaceContainerLow;
}

/// The chosen movement between screens; null for the platform's own. The
/// reader's "Reduce motion" never reaches this.
PageTransitionsTheme? _transitions(AppLook look) {
  final builder = switch (look['screens']) {
    'none' => const _NoTransitionsBuilder(),
    'fade' || 'rise' => _LookTransitionsBuilder(
      rise: look['screens'] == 'rise',
      length: look.time(const Duration(milliseconds: 260)),
    ),
    _ => null,
  };
  return builder == null
      ? null
      : PageTransitionsTheme(
          builders: {for (final p in TargetPlatform.values) p: builder},
        );
}

class _LookTransitionsBuilder extends PageTransitionsBuilder {
  const _LookTransitionsBuilder({required this.rise, required this.length});

  final bool rise;
  final Duration length;

  @override
  Duration get transitionDuration => length;

  @override
  Widget buildTransitions<T>(
    PageRoute<T> route,
    BuildContext context,
    Animation<double> animation,
    Animation<double> secondaryAnimation,
    Widget child,
  ) {
    final seen = CurvedAnimation(
      parent: animation,
      curve: Curves.easeOutCubic,
      reverseCurve: Curves.easeInCubic,
    );
    final faded = FadeTransition(opacity: seen, child: child);
    return rise
        ? SlideTransition(
            position: Tween(
              begin: const Offset(0, .04),
              end: Offset.zero,
            ).animate(seen),
            child: faded,
          )
        : faded;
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
