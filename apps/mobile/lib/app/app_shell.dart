import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/audio/audio_mini_player.dart';
import '../core/config/m3_icons.dart';
import '../core/connectivity/offline_banner.dart';
import '../core/routing/app_routes.dart';
import '../core/theme/app_look.dart';
import '../core/theme/app_tokens.dart';
import '../features/quran/application/reading_preferences.dart';
import 'app_tabs.dart';

/// The shell of the main tabs. Each tab keeps its own navigation stack and scroll state
/// (StatefulShellRoute.indexedStack). Uses a bottom bar on phones and a
/// navigation rail on wider screens.
class AppShell extends ConsumerWidget {
  const AppShell({required this.navigationShell, super.key});

  final StatefulNavigationShell navigationShell;

  static const Key navigationBarKey = ValueKey('app-navigation-bar');
  static const Key navigationRailKey = ValueKey('app-navigation-rail');

  /// The tab the reader is in, for Settings and the other pages opened above
  /// the tabs: they belong to no tab, so they keep the one they came from.
  static int currentTab = 0;

  void _onSelect(int index) => navigationShell.goBranch(
    index,
    // Re-selecting the current tab returns to its root.
    initialLocation: index == navigationShell.currentIndex,
  );

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    currentTab = navigationShell.currentIndex;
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
    final navigation = appNavigation(context);
    final wide =
        navigation.railWhenWide &&
        MediaQuery.sizeOf(context).width >= AppBreakpoints.medium;
    final select =
        onSelect ?? (int position) => context.go(AppRoutes.tabs[position]);
    final display = [
      for (final tab in navigation.tabs)
        (
          branch: appBranches.indexOf(tab.id),
          label: appTabLabel(context, tab),
          icon: m3Icons[tab.icon]!.$1,
          current: navigation.filledCurrent
              ? m3Icons[tab.icon]!.$2
              : m3Icons[tab.icon]!.$1,
        ),
    ];
    // A page whose tab was taken away stays open, with no tab marked.
    final selected = display.indexWhere((item) => item.branch == index);

    if (wide) {
      return Scaffold(
        body: Row(
          children: [
            SafeArea(
              right: false,
              left: false,
              child: NavigationRail(
                key: AppShell.navigationRailKey,
                selectedIndex: selected < 0 ? null : selected,
                onDestinationSelected: (position) =>
                    select(display[position].branch),
                labelType: NavigationRailLabelType.all,
                groupAlignment: -0.85,
                destinations: [
                  for (final item in display)
                    NavigationRailDestination(
                      icon: Icon(item.icon),
                      selectedIcon: Icon(item.current),
                      label: Text(item.label),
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
                          label: item.label,
                          icon: item.branch == index ? item.current : item.icon,
                          current: item.branch == index,
                          select: () => select(item.branch),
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
          borderRadius: context.corners(16),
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
