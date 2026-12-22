import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:material_ui/material_ui.dart';

/// A bare screen around one fitted Mushaf page.
Widget fixedPageHost({
  required Widget child,
  bool dark = false,
  double textScale = 1,
}) => MaterialApp(
  locale: const Locale('ar'),
  supportedLocales: AppLocalizations.supportedLocales,
  localizationsDelegates: const [
    AppLocalizations.delegate,
    ...GlobalMaterialLocalizations.delegates,
  ],
  theme: dark ? ThemeData.dark() : ThemeData.light(),
  home: MediaQuery.withClampedTextScaling(
    minScaleFactor: textScale,
    maxScaleFactor: textScale,
    child: Scaffold(
      body: RepaintBoundary(key: const ValueKey('fixed-shot'), child: child),
    ),
  ),
);
