import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/hosted_feed.dart';

/// The policy the app shows on its own screen.
class PrivacyPolicy {
  const PrivacyPolicy({
    required this.effective,
    required this.arabic,
    required this.english,
  });

  /// The day this version took effect, as `2026-12-23`.
  final String effective;
  final String arabic;
  final String english;

  static PrivacyPolicy parse(Object? raw) {
    if (raw
        case {
          'version': 1,
          'effective': final String effective,
          'text': {'ar': final String arabic, 'en': final String english},
        }
        when arabic.trim().isNotEmpty && english.trim().isNotEmpty) {
      return PrivacyPolicy(
        effective: effective,
        arabic: arabic,
        english: english,
      );
    }
    throw const FormatException('Unknown privacy policy');
  }
}

const privacyAsset = 'assets/legal/privacy.json';

final privacyFeedUrl = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
  'feed': 'privacy',
});

/// The version in force, from the server or the last copy it gave; the one
/// shipped with the app when the phone has never reached it.
final privacyPolicyProvider = FutureProvider.autoDispose<PrivacyPolicy>(
  (ref) => ref
      .watch(hostedFeedProvider)
      .load<PrivacyPolicy>(
        url: privacyFeedUrl,
        cacheName: 'madar-privacy-v1',
        decode: PrivacyPolicy.parse,
        fallback: () async => PrivacyPolicy.parse(
          jsonDecode(await rootBundle.loadString(privacyAsset)),
        ),
      ),
);
