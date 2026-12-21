import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/audio/audio_mini_player.dart';
import '../core/config/m3_runtime_scope.dart';
import '../core/connectivity/offline_banner.dart';
import '../core/localization/l10n_extension.dart';
import '../core/routing/app_routes.dart';
import '../core/theme/app_tokens.dart';
import '../features/quran/application/reading_preferences.dart';

/// Tab destination metadata, in [AppRoutes.tabs] order.
class _Destination {
  const _Destination(this.icon, this.selectedIcon, this.label);

  final IconData icon;
  final IconData selectedIcon;
  final String Function(BuildContext) label;
}

const _defaultTabOrder = ['home', 'quran', 'adhkar', 'academy', 'library'];

final Map<String, _Destination> _destinationsById = {
  'home': _Destination(Icons.home_outlined, Icons.home, (c) => c.l10n.navHome),
  'quran': _Destination(
    Icons.menu_book_outlined,
    Icons.menu_book,
    (c) => c.l10n.navQuran,
  ),
  'adhkar': _Destination(
    Icons.wb_twilight_outlined,
    Icons.wb_twilight,
    (c) => c.l10n.navAdhkar,
  ),
  'academy': _Destination(
    Icons.school_outlined,
    Icons.school,
    (c) => c.l10n.navAcademy,
  ),
  'library': _Destination(
    Icons.local_library_outlined,
    Icons.local_library,
    (c) => c.l10n.navLibrary,
  ),
};

/// Five-tab shell. Each tab keeps its own navigation stack and scroll state
/// (StatefulShellRoute.indexedStack). Uses a bottom bar on phones and a
/// navigation rail on wider screens.
class AppShell extends ConsumerWidget {
  const AppShell({required this.navigationShell, super.key});

  final StatefulNavigationShell navigationShell;

  static const Key navigationBarKey = ValueKey('app-navigation-bar');
  static const Key navigationRailKey = ValueKey('app-navigation-rail');

  void _onSelect(int index) => navigationShell.goBranch(
    index,
    // Re-selecting the current tab returns to its root.
    initialLocation: index == navigationShell.currentIndex,
  );

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (ref.watch(readingFocusProvider)) {
      return Scaffold(body: navigationShell);
    }
    return AppNavigationFrame(
      index: navigationShell.currentIndex,
      onSelect: _onSelect,
      child: navigationShell,
    );
  }
}

/// Keeps the main destinations available on screens pushed above the tabs.
class AppNavigationFrame extends StatelessWidget {
  const AppNavigationFrame({
    required this.index,
    required this.child,
    this.onSelect,
    super.key,
  });

  final int index;
  final Widget child;
  final ValueChanged<int>? onSelect;

  @override
  Widget build(BuildContext context) {
    final wide = MediaQuery.sizeOf(context).width >= AppBreakpoints.medium;
    final select =
        onSelect ?? (int position) => context.go(AppRoutes.tabs[position]);
    final scope = M3RuntimeScope.maybeOf(context);
    final home = scope?.runtime.home;
    // Custom/beta tab ordering is private-preview-only in M3. Even if a test
    // constructs a runtime directly, published builds never reorder the dock.
    final order =
        home != null &&
            home.enabled &&
            scope!.runtime.preview &&
            scope.runtime.preview
        ? home.tabs
        : _defaultTabOrder;
    final display = <(int, _Destination)>[
      for (final id in order)
        if (_destinationsById[id] case final destination?)
          (_defaultTabOrder.indexOf(id), destination),
    ];
    final selectedDisplay = display.indexWhere((item) => item.$1 == index);

    if (wide) {
      return Scaffold(
        body: Row(
          children: [
            SafeArea(
              right: false,
              left: false,
              child: NavigationRail(
                key: AppShell.navigationRailKey,
                selectedIndex: selectedDisplay < 0 ? 0 : selectedDisplay,
                onDestinationSelected: (position) =>
                    select(display[position].$1),
                labelType: NavigationRailLabelType.all,
                groupAlignment: -0.85,
                destinations: [
                  for (final item in display)
                    NavigationRailDestination(
                      icon: Icon(item.$2.icon),
                      selectedIcon: Icon(item.$2.selectedIcon),
                      label: Text(item.$2.label(context)),
                    ),
                ],
              ),
            ),
            const VerticalDivider(width: 1),
            Expanded(
              child: Column(
                children: [
                  Expanded(child: child),
                  const OfflineBanner(),
                  const AudioMiniPlayer(),
                ],
              ),
            ),
          ],
        ),
      );
    }

    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      body: child,
      bottomNavigationBar: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          const OfflineBanner(),
          const AudioMiniPlayer(),
          // The design's bar: a flat strip under a hairline, every tab with
          // its label, and a soft pill behind the current tab's icon.
          DecoratedBox(
            key: AppShell.navigationBarKey,
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLow,
              border: Border(top: BorderSide(color: scheme.outlineVariant)),
            ),
            child: SafeArea(
              top: false,
              minimum: const EdgeInsets.only(bottom: 10),
              child: Padding(
                padding: const EdgeInsets.fromLTRB(8, 8, 8, 0),
                child: Row(
                  children: [
                    for (final item in display)
                      Expanded(
                        child: _DockTab(
                          label: item.$2.label(context),
                          icon: item.$1 == index
                              ? item.$2.selectedIcon
                              : item.$2.icon,
                          current: item.$1 == index,
                          select: () => select(item.$1),
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _DockTab extends StatelessWidget {
  const _DockTab({
    required this.label,
    required this.icon,
    required this.current,
    required this.select,
  });

  final String label;
  final IconData icon;
  final bool current;
  final VoidCallback select;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final color = current ? scheme.primary : scheme.onSurfaceVariant;
    return Semantics(
      label: label,
      selected: current,
      button: true,
      onTap: select,
      excludeSemantics: true,
      child: Tooltip(
        message: label,
        child: InkWell(
          onTap: select,
          borderRadius: BorderRadius.circular(16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              AnimatedContainer(
                duration: const Duration(milliseconds: 220),
                curve: Curves.easeOutCubic,
                width: 58,
                height: 32,
                decoration: BoxDecoration(
                  color: current
                      ? scheme.primaryContainer
                      : scheme.primaryContainer.withValues(alpha: 0),
                  borderRadius: BorderRadius.circular(999),
                ),
                child: Icon(icon, size: 22, color: color),
              ),
              const SizedBox(height: 4),
              Text(
                label,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: theme.textTheme.labelSmall?.copyWith(
                  fontSize: 12,
                  color: color,
                  fontWeight: current ? FontWeight.w700 : FontWeight.w500,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
