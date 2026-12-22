import 'package:material_ui/material_ui.dart';

import '../theme/app_tokens.dart';

/// A cover chosen on the dashboard. It is decoration beside a title that is
/// always written, so it is silent to a screen reader and takes no room when
/// it cannot be loaded (no connection, a removed picture).
class CoverImage extends StatelessWidget {
  const CoverImage(
    this.url, {
    this.width,
    this.height,
    this.borderRadius = AppRadii.mdAll,
    this.orElse,
    super.key,
  });

  final Uri url;
  final double? width;
  final double? height;
  final BorderRadius borderRadius;

  /// Shown when the picture cannot be loaded.
  final Widget? orElse;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: ClipRRect(
      borderRadius: borderRadius,
      child: Image.network(
        url.toString(),
        width: width,
        height: height,
        fit: BoxFit.cover,
        errorBuilder: (_, _, _) => orElse ?? const SizedBox.shrink(),
      ),
    ),
  );
}
