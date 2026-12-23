import 'package:material_ui/material_ui.dart';

import 'design_contract.dart';

/// How the app draws its shared parts (M5-07): one name for each choice, the
/// first being what the app does by itself. The names are the ones of
/// `hosting/admin/design-style.php`.
const appLookChoices = <String, List<String>>{
  'depth': ['flat', 'soft', 'raised'],
  'dialog': ['plain', 'outlined', 'raised'],
  'sheet': ['plain', 'outlined', 'raised'],
  'veil': ['normal', 'light', 'strong'],
  'field': ['outlined', 'filled', 'line'],
  'focus': ['thin', 'thick'],
  'press': ['normal', 'soft', 'strong'],
  'loader': ['orbit', 'pulse', 'still'],
  'bar': ['normal', 'thin', 'thick'],
  'screens': ['platform', 'fade', 'rise', 'none'],
  'pace': ['normal', 'calm', 'quick'],
};

class AppLook extends ThemeExtension<AppLook> {
  const AppLook([this._chosen = const {}]);

  final Map<String, String> _chosen;

  static AppLook of(BuildContext context) =>
      Theme.of(context).extension<AppLook>() ?? const AppLook();

  String operator [](String choice) =>
      _chosen[choice] ?? appLookChoices[choice]!.first;

  /// A movement of [own] length at the chosen pace.
  Duration time(Duration own) => switch (this['pace']) {
    'calm' => own * 1.35,
    'quick' => own * .65,
    _ => own,
  };

  /// The shadow under a card.
  double get lift => switch (this['depth']) {
    'soft' => 2,
    'raised' => 6,
    _ => 0,
  };

  double get barHeight => switch (this['bar']) {
    'thin' => 3,
    'thick' => 10,
    _ => 6,
  };

  double get focusWidth => this['focus'] == 'thick' ? 3 : 1.5;

  /// How strongly a pressed control is tinted; null for the platform's own.
  double? get pressTint => switch (this['press']) {
    'soft' => .06,
    'strong' => .2,
    _ => null,
  };

  /// The shade behind a dialog or a sheet; null for the platform's own.
  Color? get shade => switch (this['veil']) {
    'light' => const Color(0x59000000),
    'strong' => const Color(0xBF000000),
    _ => null,
  };

  @override
  AppLook copyWith() => this;

  @override
  AppLook lerp(covariant AppLook? other, double t) =>
      t < .5 ? this : (other ?? this);
}

/// Corners drawn by hand follow the released design as the themed ones do: a
/// corner that was twice the card's stays twice the card's.
extension AppCorners on BuildContext {
  BorderRadius corners(double own) => BorderRadius.circular(
    own * MadarDesignExtension.tokensOf(this).cardRadius / 18,
  );
}
