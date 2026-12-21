import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_config.dart';
import '../core/config/m3_config_controller.dart';
import '../core/routing/app_routes.dart';

/// Central guard for direct routes, deep links, notifications, widgets and
/// pushed back-stack targets. Unknown/local routes are never blocked; only
/// registered features disabled by signed configuration are redirected.
String? m3RouteRedirect(BuildContext context, String path, {DateTime? now}) {
  if (path == AppRoutes.unavailable) return null;
  final feature = m3FeatureForPath(path);
  if (feature == null) return null;
  final container = ProviderScope.containerOf(context, listen: false);
  final runtime = container.read(m3RuntimeConfigProvider);
  final client = container.read(m3ClientContextProvider);
  final installId = container.read(m3ConfigControllerProvider).installId;
  if (runtime.isRouteAllowed(
    path,
    context: client,
    now: now ?? DateTime.now(),
    installId: installId,
  )) {
    return null;
  }
  return Uri(
    path: AppRoutes.unavailable,
    queryParameters: {'from': path, 'feature': feature},
  ).toString();
}

class RouteUnavailableScreen extends StatelessWidget {
  const RouteUnavailableScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.maybeLocaleOf(context)?.languageCode == 'ar';
    final state = GoRouterState.of(context);
    final feature = state.uri.queryParameters['feature'] ?? '';
    final theme = Theme.of(context);
    final message = switch (feature) {
      'prayer' =>
        ar
            ? 'مواعيد الصلاة غير متاحة مؤقتًا بسبب صيانة.'
            : 'Prayer times are temporarily unavailable for maintenance.',
      'search' =>
        ar ? 'البحث غير متاح مؤقتًا.' : 'Search is temporarily unavailable.',
      'qibla' =>
        ar ? 'القبلة غير متاحة مؤقتًا.' : 'Qibla is temporarily unavailable.',
      'radio' =>
        ar ? 'الإذاعة غير متاحة مؤقتًا.' : 'Radio is temporarily unavailable.',
      'hadith' =>
        ar
            ? 'قسم الحديث غير متاح مؤقتًا.'
            : 'Hadith is temporarily unavailable.',
      'stories' =>
        ar
            ? 'قصص الأنبياء غير متاحة مؤقتًا.'
            : 'Prophet stories are temporarily unavailable.',
      _ =>
        ar ? 'هذا القسم غير متاح مؤقتًا. المحتوى المحلي المحفوظ يظل متاحًا.' : 'This section is temporarily unavailable. Your saved local content stays accessible.',
    };
    return Scaffold(
      appBar: AppBar(
        title: Text(ar ? 'غير متاح مؤقتًا' : 'Temporarily unavailable'),
      ),
      body: SafeArea(
        child: Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(
                  Icons.construction_outlined,
                  size: 48,
                  color: theme.colorScheme.primary,
                ),
                const SizedBox(height: 16),
                Text(
                  message,
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodyLarge,
                ),
                const SizedBox(height: 20),
                FilledButton.icon(
                  onPressed: () => context.go(AppRoutes.home),
                  icon: const Icon(Icons.home_outlined),
                  label: Text(ar ? 'العودة للرئيسية' : 'Back to Home'),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
