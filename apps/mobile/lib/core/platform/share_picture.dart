import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter/rendering.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:share_plus/share_plus.dart';

/// Hands a PNG picture to the system share sheet; browsers without file
/// sharing download it. False when it could not be shared.
typedef PictureSharer = Future<bool> Function(Uint8List png, String name);

final pictureSharerProvider = Provider<PictureSharer>(
  (_) => (png, name) async {
    try {
      await SharePlus.instance.share(
        ShareParams(
          files: [XFile.fromData(png, mimeType: 'image/png')],
          fileNameOverrides: [name],
          title: name,
        ),
      );
      return true;
    } on Object {
      return false;
    }
  },
);

/// The picture inside the [RepaintBoundary] with this [key].
Future<Uint8List> pictureOf(GlobalKey key, {double pixelRatio = 3}) async {
  final boundary =
      key.currentContext!.findRenderObject()! as RenderRepaintBoundary;
  final image = await boundary.toImage(pixelRatio: pixelRatio);
  try {
    final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
    return bytes!.buffer.asUint8List();
  } finally {
    image.dispose();
  }
}
