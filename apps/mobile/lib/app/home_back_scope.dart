import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/routing/app_routes.dart';

/// For a page a link, widget, reminder or search result can open with nothing
/// under it: it keeps its back arrow, and Back goes Home instead of leaving
/// the app. Opened over another page, it changes nothing.
class HomeBackScope extends StatefulWidget {
  const HomeBackScope({required this.child, super.key});

  final Widget child;

  @override
  State<HomeBackScope> createState() => _HomeBackScopeState();
}

class _HomeBackScopeState extends State<HomeBackScope> {
  LocalHistoryEntry? _entry;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final route = ModalRoute.of(context);
    if (_entry != null || route == null || !route.isFirst) return;
    final router = GoRouter.of(context);
    _entry = LocalHistoryEntry(
      onRemove: () => WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) router.go(AppRoutes.home);
      }),
    );
    route.addLocalHistoryEntry(_entry!);
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
