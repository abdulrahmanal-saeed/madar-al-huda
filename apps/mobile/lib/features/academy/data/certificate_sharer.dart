/// Hands a certificate PDF to the system share sheet (save to files, send,
/// print). On browsers without file sharing, share_plus downloads the file.
library;

import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:share_plus/share_plus.dart';

enum CertificateShareResult { shared, dismissed, unavailable }

abstract interface class CertificateSharer {
  /// [fileName] is the PDF's name, e.g. `Madar-Al-Huda-MAH-….pdf`.
  Future<CertificateShareResult> share(Uint8List pdf, String fileName);
}

class SharePlusCertificateSharer implements CertificateSharer {
  const SharePlusCertificateSharer();

  @override
  Future<CertificateShareResult> share(Uint8List pdf, String fileName) async {
    try {
      final result = await SharePlus.instance.share(
        ShareParams(
          files: [XFile.fromData(pdf, mimeType: 'application/pdf')],
          fileNameOverrides: [fileName],
          title: fileName,
        ),
      );
      return result.status == ShareResultStatus.dismissed
          ? CertificateShareResult.dismissed
          : CertificateShareResult.shared;
    } on Object {
      // No share target, or a platform without file sharing.
      return CertificateShareResult.unavailable;
    }
  }
}

final certificateSharerProvider = Provider<CertificateSharer>(
  (_) => const SharePlusCertificateSharer(),
);

/// The PDF's file name for a certificate id.
String certificateFileName(String certificateId) =>
    'Madar-Al-Huda-$certificateId.pdf';
