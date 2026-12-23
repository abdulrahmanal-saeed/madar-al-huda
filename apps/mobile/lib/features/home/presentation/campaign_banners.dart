import 'dart:async';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/config/m3_campaign.dart';
import '../../../core/config/m3_runtime_scope.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';

/// Opens a screen a published card points to: the ones inside a tab replace
/// the page, the ones above the tabs come back to it.
void openHomeRoute(BuildContext context, String route) {
  // Under a main tab the page has its way back there; anything else is put
  // above the page it was opened from.
  final path = Uri.parse(route).path;
  final above = !AppRoutes.tabs.any(
    (tab) => path == tab || path.startsWith('$tab/'),
  );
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
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    return BannerCard(
      key: ValueKey('campaign-banner-${banner.id}'),
      title: ar ? banner.titleAr : banner.titleEn,
      body: ar ? banner.bodyAr : banner.bodyEn,
      picture: banner.picture,
      crop: banner.crop,
      route: banner.route,
    );
  }
}

/// A picture over a title and a line of text; the whole card opens [route].
class BannerCard extends StatelessWidget {
  const BannerCard({
    required this.title,
    required this.route,
    super.key,
    this.body = '',
    this.picture,
    this.crop = Alignment.center,
    this.color,
    this.ink,
  });

  final String title;
  final String body;
  final M3CampaignPicture? picture;
  final Alignment crop;
  final String route;
  final Color? color;
  final Color? ink;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final image = picture?.image(
      M3RuntimeScope.maybeOf(context)?.artwork ?? const {},
    );
    return MadarCard(
      color: color,
      onTap: () => openHomeRoute(context, route),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // Without its picture the banner stays, as words.
          if (image != null) ...[
            ClipRRect(
              borderRadius: context.corners(12),
              child: AspectRatio(
                aspectRatio: 16 / 7,
                child: Image(
                  image: image,
                  fit: BoxFit.cover,
                  alignment: crop,
                  excludeFromSemantics: true,
                  gaplessPlayback: true,
                  errorBuilder: (_, _, _) => const SizedBox.shrink(),
                ),
              ),
            ),
            const SizedBox(height: AppSpacing.sm),
          ],
          Text(title, style: theme.textTheme.titleMedium?.copyWith(color: ink)),
          if (body.isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(
              body,
              style: theme.textTheme.bodySmall?.copyWith(
                color: ink ?? theme.colorScheme.onSurfaceVariant,
              ),
            ),
          ],
        ],
      ),
    );
  }
}
