import 'package:material_ui/material_ui.dart';

import 'app_locales.dart';
import 'numbers.dart' as numbers;

extension L10nContext on BuildContext {
  /// Shorthand for `AppLocalizations.of(context)`.
  AppLocalizations get l10n => AppLocalizations.of(this);

  /// The separator between short labels in the app's language: an Arabic
  /// comma in Arabic, where a middle dot next to digits reads as a zero.
  String get labelSeparator =>
      numbers.labelSeparator(Localizations.localeOf(this).languageCode);
}
