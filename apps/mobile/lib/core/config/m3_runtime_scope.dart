import 'dart:typed_data';

import 'package:material_ui/material_ui.dart';

import 'm3_asset_validation.dart';
import 'm3_config.dart';
import 'm3_design.dart';

/// Builds an Image directly (not a wrapper) so keys and widget contracts that
/// expect Image continue to work while remote cached bytes are verified.
Image m3ArtworkImage(
  BuildContext context, {
  required String slot,
  double? width,
  double? height,
  BoxFit fit = BoxFit.contain,
  bool excludeFromSemantics = true,
  Color? color,
  BlendMode? colorBlendMode,
  String? fallbackAsset,
  Key? key,
}) {
  final scope = M3RuntimeScope.maybeOf(context);
  final artworkSet = scope?.runtime.design.artwork;
  final ref = artworkSet?.ref(slot);
  final bytes = scope?.artwork[slot];
  if (ref != null && ref.isRemote) {
    final valid =
        bytes != null && m3ValidateArtworkBytes(bytes, sha256: ref.sha256!).ok;
    if (valid) {
      return Image.memory(
        bytes,
        key: key,
        width: width,
        height: height,
        fit: fit,
        color: color,
        colorBlendMode: colorBlendMode,
        excludeFromSemantics: excludeFromSemantics,
        gaplessPlayback: true,
      );
    }
  }
  final asset = ref != null && !ref.isRemote
      ? ref.asset!
      : fallbackAsset ??
            artworkSet?.fallbackAsset(slot) ??
            m3ArtworkFallbacks[slot]!;
  return Image.asset(
    asset,
    key: key,
    width: width,
    height: height,
    fit: fit,
    color: color,
    colorBlendMode: colorBlendMode,
    excludeFromSemantics: excludeFromSemantics,
    gaplessPlayback: true,
  );
}

/// Carries the active verified runtime configuration to the renderer. Standalone
/// widgets outside [MadarApp] see no scope and keep bundled defaults.
class M3RuntimeScope extends InheritedWidget {
  const M3RuntimeScope({
    required this.runtime,
    required this.artwork,
    required super.child,
    super.key,
  });

  final M3RuntimeConfig runtime;
  final Map<String, Uint8List> artwork;

  static M3RuntimeScope? maybeOf(BuildContext context) =>
      context.dependOnInheritedWidgetOfExactType<M3RuntimeScope>();

  static M3RuntimeConfig? runtimeOf(BuildContext context) =>
      maybeOf(context)?.runtime;

  @override
  bool updateShouldNotify(M3RuntimeScope oldWidget) =>
      oldWidget.runtime != runtime || oldWidget.artwork != artwork;
}

/// Brand artwork resolved by slot from the verified configuration. Bundled
/// slots use asset images; remote slots use SHA-256 checked cached bytes and
/// fall back to the bundled approved asset when missing or damaged.
class M3ArtworkImage extends StatelessWidget {
  const M3ArtworkImage({
    required this.slot,
    this.width,
    this.height,
    this.fit = BoxFit.contain,
    this.excludeFromSemantics = true,
    this.color,
    this.colorBlendMode,
    this.fallbackAsset,
    this.semanticLabel,
    super.key,
  });

  final String slot;
  final double? width;
  final double? height;
  final BoxFit fit;
  final bool excludeFromSemantics;
  final Color? color;
  final BlendMode? colorBlendMode;
  final String? fallbackAsset;
  final String? semanticLabel;

  @override
  Widget build(BuildContext context) {
    final scope = M3RuntimeScope.maybeOf(context);
    final artworkSet = scope?.runtime.design.artwork;
    final ref = artworkSet?.ref(slot);
    final bytes = scope?.artwork[slot];
    Widget image;
    if (ref != null && ref.isRemote) {
      final valid =
          bytes != null &&
          m3ValidateArtworkBytes(bytes, sha256: ref.sha256!).ok;
      image = valid
          ? Image.memory(
              bytes,
              width: width,
              height: height,
              fit: fit,
              color: color,
              colorBlendMode: colorBlendMode,
              excludeFromSemantics: excludeFromSemantics,
              gaplessPlayback: true,
            )
          : Image.asset(
              fallbackAsset ??
                  artworkSet?.fallbackAsset(slot) ??
                  m3ArtworkFallbacks[slot]!,
              width: width,
              height: height,
              fit: fit,
              color: color,
              colorBlendMode: colorBlendMode,
              excludeFromSemantics: excludeFromSemantics,
              gaplessPlayback: true,
            );
    } else {
      final asset =
          ref?.asset ??
          fallbackAsset ??
          artworkSet?.fallbackAsset(slot) ??
          m3ArtworkFallbacks[slot]!;
      image = Image.asset(
        asset,
        width: width,
        height: height,
        fit: fit,
        color: color,
        colorBlendMode: colorBlendMode,
        excludeFromSemantics: excludeFromSemantics,
        gaplessPlayback: true,
      );
    }
    if (semanticLabel == null) return image;
    return Semantics(image: true, label: semanticLabel, child: image);
  }
}
