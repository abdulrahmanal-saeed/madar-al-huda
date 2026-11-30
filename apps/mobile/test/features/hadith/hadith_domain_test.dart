import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_highlight.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_share.dart';

import 'fakes.dart';

void main() {
  group('highlight', () {
    List<String> marked(String text, String query) => [
      for (final s in highlightSegments(text, query))
        if (s.match) s.text,
    ];

    test('marks whole words and never alters the text', () {
      const text =
          'إِنَّمَا الأَعْمَالُ بِالنِّيَّاتِ، وَإِنَّمَا لِكُلِّ امْرِئٍ';
      final segments = highlightSegments(text, 'الاعمال');
      expect(segments.map((s) => s.text).join(), text);
      expect(marked(text, 'الاعمال'), ['الأَعْمَالُ']);
    });

    test('finds a word that carries an attached particle', () {
      expect(marked('إِنَّمَا الأَعْمَالُ بِالنِّيَّاتِ', 'النيات'), [
        'بِالنِّيَّاتِ',
      ]);
    });

    test('prefixes and English case', () {
      expect(marked('Actions are judged by Intentions', 'inten'), [
        'Intentions',
      ]);
      expect(marked('Actions are judged', 'zzz'), isEmpty);
    });

    test('an empty query marks nothing', () {
      expect(highlightSegments('نص', '  '), [(text: 'نص', match: false)]);
    });

    test('a snippet is a slice around the first match', () {
      final text =
          '${List.filled(60, 'كلمة').join(' ')} النية ${List.filled(60, 'كلمة').join(' ')}';
      final snippet = hadithSnippet(text, 'النية', length: 80);
      expect(snippet, contains('النية'));
      expect(snippet.length, lessThan(100));
      expect(snippet.startsWith('…'), isTrue);
      expect(hadithSnippet('قصير', 'x'), 'قصير');
    });
  });

  group('share text and credits', () {
    final hadith = testRecords['hadeethenc:9001']!;

    test(
      'names the classical source and the credit only for a translation',
      () {
        final credits = hadithCreditLines(hadith, 'en', (v) => 'version $v');
        expect(credits, ['Test publisher · version 2.0.0']);
        final english = hadithShareText(
          hadith,
          'en',
          credits: credits,
          number: 'Hadith 1',
        );
        expect(english, contains('Hadith 1'));
        expect(english, contains('نص أول عن النية'));
        expect(english, contains('First text about intention'));
        expect(english, contains('Agreed upon'));
        expect(english, contains('Reference book 12'));
        expect(english, contains('Authentic — First scholar'));
        expect(english, contains('Weak — Second scholar'));
        expect(english, contains('Test publisher · version 2.0.0'));
        expect(english, isNot(contains('hadeethenc.com')));

        // Arabic alone carries no translation, so no translation credit.
        final arabic = hadithShareText(hadith, 'ar', credits: credits);
        expect(arabic, isNot(contains('Test publisher')));
        expect(arabic, isNot(contains('First text about intention')));
      },
    );

    test('a record with nothing from a publisher has no credit', () {
      expect(
        hadithCreditLines(testRecords['mh:sparse']!, 'en', (v) => v),
        isEmpty,
      );
    });
  });

  test('sizes are shown in the app language', () {
    expect(hadithByteSize(900, 'en'), '900 B');
    expect(hadithByteSize(2048, 'en'), '2 KB');
    expect(hadithByteSize(3 * 1024 * 1024 + 300 * 1024, 'en'), '3.3 MB');
    expect(hadithByteSize(2 * 1024 * 1024, 'ar'), '٢٫٠ م.ب');
  });

  test('LocalizedText picks without inventing', () {
    const text = LocalizedText(ar: 'عربي');
    expect(text.pick('en'), 'عربي');
    expect(text.exactly('en'), '');
  });
}
