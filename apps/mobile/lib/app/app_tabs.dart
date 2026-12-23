import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_icons.dart';
import '../core/config/m3_layout.dart';
import '../core/config/m3_runtime_scope.dart';
import '../core/localization/l10n_extension.dart';
import '../core/routing/app_routes.dart';
import '../core/theme/app_tokens.dart';
import '../core/widgets/madar_surfaces.dart';

/// The branches of the shell, in [AppRoutes.tabs] order. A tab is known by its
/// name here, never by its place in the bar, so another order keeps every
/// page, scroll and deep link where it was.
const appBranches = ['home', 'quran', 'adhkar', 'academy', 'library'];

/// The main tabs to show now: the published ones, else the app's own five.
M3Navigation appNavigation(BuildContext context) {
  final runtime = M3RuntimeScope.maybeOf(context)?.runtime;
  if (runtime?.navigation case final navigation?) return navigation;
  // The M3 beta order: only inside a private preview.
  if (runtime != null && runtime.preview && runtime.home.enabled) {
    return M3Navigation(
      tabs: [
        for (final id in runtime.home.tabs)
          M3Navigation.standard.tabs.firstWhere((tab) => tab.id == id),
      ],
    );
  }
  return M3Navigation.standard;
}

String appTabLabel(BuildContext context, M3Tab tab) {
  final own = Localizations.localeOf(context).languageCode == 'ar'
      ? tab.labelAr
      : tab.labelEn;
  if (own.isNotEmpty) return own;
  final l10n = context.l10n;
  return switch (tab.id) {
    'home' => l10n.navHome,
    'quran' => l10n.navQuran,
    'adhkar' => l10n.navAdhkar,
    'academy' => l10n.navAcademy,
    _ => l10n.navLibrary,
  };
}

/// The main pages the published bar leaves out, at the end of Home: taking a
/// tab away never leaves a page without a way in.
class PagesOutsideBar extends StatelessWidget {
  const PagesOutsideBar({super.key});

  static List<M3Tab> of(BuildContext context) {
    final shown = {for (final tab in appNavigation(context).tabs) tab.id};
    return [
      for (final tab in M3Navigation.standard.tabs)
        if (!shown.contains(tab.id)) tab,
    ];
  }

  @override
  Widget build(BuildContext context) {
    final pages = of(context);
    final scale = MediaQuery.textScalerOf(context).scale(12) / 12;
    return Wrap(
      key: const ValueKey('pages-outside-bar'),
      alignment: WrapAlignment.center,
      spacing: AppSpacing.sm,
      runSpacing: AppSpacing.sm,
      children: [
        for (final page in pages)
          SizedBox(
            width: (96 * scale).clamp(96, 220).toDouble(),
            child: MadarToolTile(
              key: ValueKey('page-outside-bar-${page.id}'),
              icon: m3Icons[page.icon]!.$1,
              label: appTabLabel(context, page),
              onTap: () =>
                  context.go(AppRoutes.tabs[appBranches.indexOf(page.id)]),
            ),
          ),
      ],
    );
  }
}
