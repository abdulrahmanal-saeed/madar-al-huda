import 'dart:async';
import 'dart:io';

import 'package:http/http.dart' as http;

import '../../../core/localization/generated/app_localizations.dart';
import '../data/online/hadith_online_source.dart';
import '../data/packages/hadith_package.dart';

/// A clear, localized sentence for a failed download or install. The
/// exception's own text is for logs; the user reads this.
String hadithErrorMessage(AppLocalizations l10n, Object error) {
  if (error is HadithPackageException) {
    return switch (error.problem) {
      HadithPackageProblem.empty => l10n.hadithErrorEmpty,
      HadithPackageProblem.checksum => l10n.hadithErrorChecksum,
      HadithPackageProblem.incomplete => l10n.hadithErrorIncomplete,
      HadithPackageProblem.invalid => l10n.hadithErrorInvalid,
      HadithPackageProblem.unsupported => l10n.hadithErrorUnsupported,
      HadithPackageProblem.mismatch => l10n.hadithErrorMismatch,
      HadithPackageProblem.base => l10n.hadithErrorBase,
    };
  }
  if (error is SocketException ||
      error is HttpException ||
      error is TimeoutException ||
      error is http.ClientException ||
      error is HadithFeedException) {
    return l10n.hadithErrorNetwork;
  }
  return l10n.hadithDownloadFailed;
}
