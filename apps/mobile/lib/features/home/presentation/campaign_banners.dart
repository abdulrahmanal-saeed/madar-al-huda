import 'dart:async';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/config/m3_campaign.dart';
import '../../../core/config/m3_runtime_scope.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';

/// Opens a screen a published card points to: the ones inside a tab replace
/// the page, the ones above the tabs come back to it.
void openHomeRoute(BuildContext context, String route) {
  final above =
      route.startsWith(AppRoutes.settings) ||
      const {
        AppRoutes.dailyReading,
        AppRoutes.qibla,
        AppRoutes.worship,
        AppRoutes.tasbih,
        AppRoutes.memorize,
        AppRoutes.stats,
        AppRoutes.zakat,
        AppRoutes.ramadan,
        AppRoutes.widgetContent,
      }.contains(route);
  if (above) {
    unawaited(context.push(route));
  } else {
    context.go(route);
  }
}

/// The open campaign's banners: one card, or a row to swipe through. It never
/// moves by itself.
class CampaignBanners extends StatelessWidget {
  const CampaignBanners({required this.banners, super.key});

  final List<M3CampaignBanner> banners;

  @override
  Widget build(BuildContext context) {
    if (banners.length == 1) return _Banner(banner: banners.single);
    return LayoutBuilder(
      builder: (context, box) => SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        clipBehavior: Clip.none,
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          spacing: AppSpacing.md,
          children: [
            for (final banner in banners)
              // The next one shows at the edge: that is what says "swipe".
              SizedBox(
                width: box.maxWidth * .88,
                child: _Banner(banner: banner),
              ),
          ],
        ),
      ),
    );
  }
}

class _Banner extends StatelessWidget {
  const _Banner({required this.banner});

  final M3CampaignBanner banner;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final body = ar ? banner.bodyAr : banner.bodyEn;
    final image = banner.picture?.image(
      M3RuntimeScope.maybeOf(context)?.artwork ?? const {},
    );
    return MadarCard(
      key: ValueKey('campaign-banner-${banner.id}'),
      onTap: () => openHomeRoute(context, banner.route),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // Without its picture the banner stays, as words.
          if (image != null) ...[
            ClipRRect(
              borderRadius: BorderRadius.circular(12),
              child: AspectRatio(
                aspectRatio: 16 / 7,
                child: Image(
                  image: image,
                  fit: BoxFit.cover,
                  alignment: banner.crop,
                  excludeFromSemantics: true,
                  gaplessPlayback: true,
                  errorBuilder: (_, _, _) => const SizedBox.shrink(),
                ),
              ),
            ),
            const SizedBox(height: AppSpacing.sm),
          ],
          Text(
            ar ? banner.titleAr : banner.titleEn,
            style: theme.textTheme.titleMedium,
          ),
          if (body.isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(
              body,
              style: theme.textTheme.bodySmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
          ],
        ],
      ),
    );
  }
}
