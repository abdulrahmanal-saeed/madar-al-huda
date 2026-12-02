import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_preview.dart';

void main() {
  test('accepts variant narrator and prophetic attribution punctuation', () {
    const matn = 'مَتْنٌ تَجْرِيبِيٌّ مُشَكَّلٌ.';
    final introductions = [
      'عَنْ فُلَانٍ رَضِيَ اللَّهُ عَنْهُ، قَالَتْ: قَالَ: رَسُولُ اللَّهِ ﷺ: «',
      'عن فلان رضي الله عنه قال: حَفِظْتُ مِنْ رَسُولِ اللَّهِ '
          '\uF020صَلَّى اللَّهُ عَلَيْهِ وَسَلَّمَ: «\u200C',
      'عَنْ فُلَانٍ فِيمَا رَوَى قَالَ: عَنِ النَّبِيِّ ﷺ قَالَ\n',
      ': عَنْ فُلَانٍ رَضِيَ اللَّهُ عَنْهُ أَنَّ رَسُولَ اللَّهِ ﷺ '
          'قَالَ يَقُولُ اللَّهُ تَعَالَى : ',
    ];
    for (final intro in introductions) {
      expect(hadithMatnPreview('$intro$matn'), matn);
    }
  });

  test('keeps narrative context and punctuation inside the matn', () {
    const matn =
        'بَيْنَمَا كُنَّا فِي المَجْلِسِ، جَاءَ رَجُلٌ فَقَالَ: «سؤال».';
    expect(
      hadithMatnPreview('عَنْ فُلَانٍ رَضِيَ اللَّهُ عَنْهُ قَالَ: $matn'),
      matn,
    );
    expect(hadithMatnPreview(matn), matn);
  });

  test(
    'an unrecognized or incomplete introduction falls back to the source',
    () {
      const withoutBoundary = 'عن راو بلا فاصل معروف بين الاسم والكلام';
      const withoutBody = 'عن فلان رضي الله عنه قال: “';
      expect(hadithMatnPreview(withoutBoundary), withoutBoundary);
      expect(hadithMatnPreview(withoutBody), withoutBody);
    },
  );
}
