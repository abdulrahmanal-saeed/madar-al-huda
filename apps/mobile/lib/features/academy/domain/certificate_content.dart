/// The wording of a locally issued Academy certificate, in both languages.
///
/// A certificate is a record of self-study that the app produced on the
/// learner's own device. Whatever else changes, the disclaimer stays on the
/// page: it is not an ijazah, not an accredited qualification and not a
/// fatwa, and it cannot be verified centrally.
library;

import 'dart:math';

typedef CertificateScore = ({String labelAr, String labelEn, String result});

const certificateDisclaimerAr =
    'شهادة إتمام دراسة ذاتية صادرة محليًا من التطبيق على جهاز المتعلّم. '
    'ليست إجازة علمية، ولا شهادة معتمدة من جهة أكاديمية، ولا فتوى، '
    'ولا يمكن التحقق منها مركزيًا.';

const certificateDisclaimerEn =
    'A self-study completion certificate issued locally by the app on the '
    "learner's own device. It is not an ijazah, not an accredited "
    'qualification and not a fatwa, and it cannot be verified centrally.';

/// The wording the app prints when no template is applied.
const certificateTitleAr = 'شهادة إتمام دراسة ذاتية';
const certificateTitleEn = 'Self-study Completion Certificate';

/// Everything printed on a certificate.
final class CertificateContent {
  const CertificateContent({
    required this.id,
    required this.issuedOn,
    required this.scopeAr,
    required this.scopeEn,
    this.learnerName,
    this.scoreLines = const [],
    this.titleAr = certificateTitleAr,
    this.titleEn = certificateTitleEn,
    this.lineAr = '',
    this.lineEn = '',
  });

  /// The certificate's heading and an optional completion sentence under it,
  /// in each language. Only a validated template changes them
  /// (certificate_template.dart); the disclaimer below never changes.
  final String titleAr;
  final String titleEn;
  final String lineAr;
  final String lineEn;

  final String id;
  final DateTime issuedOn;

  /// What was completed, in each language (a track, a level or the whole).
  final String scopeAr;
  final String scopeEn;

  /// The name the learner typed, if any. Never sent anywhere.
  final String? learnerName;

  /// The printed exam title in each language and its score.
  final List<CertificateScore> scoreLines;

  String get dateText =>
      '${issuedOn.year}-${issuedOn.month.toString().padLeft(2, '0')}-'
      '${issuedOn.day.toString().padLeft(2, '0')}';
}

/// A random certificate id like `MAH-7K2Q-9XPD-4M6T`. It carries no learner
/// data and exists only so the learner can tell certificates apart.
String newCertificateId([Random? random]) {
  const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no look-alikes
  final r = random ?? Random.secure();
  String group() => String.fromCharCodes([
    for (var i = 0; i < 4; i++) alphabet.codeUnitAt(r.nextInt(alphabet.length)),
  ]);
  return 'MAH-${group()}-${group()}-${group()}';
}
