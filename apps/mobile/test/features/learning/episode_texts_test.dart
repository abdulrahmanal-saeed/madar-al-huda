import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/learning/data/episode_texts.dart';

void main() {
  test('the index keeps only well-formed keys', () {
    expect(
      parseEpisodeTextIndex({
        'version': 1,
        'texts': {
          'adam:1': 'a1',
          'seerah-season-0123456789abcdef:4': 'b2',
          '../x:1': 'bad',
          'adam:': 'bad',
          'nuh:2': 3,
        },
      }),
      {'adam:1': 'a1', 'seerah-season-0123456789abcdef:4': 'b2'},
    );
    expect(() => parseEpisodeTextIndex({'version': 2}), throwsFormatException);
  });

  test('a text must match the episode asked for', () {
    final text = parseEpisodeText(
      {'series': 'adam', 'episode': 1, 'ar': 'نص', 'en': ''},
      'adam',
      1,
    );
    expect(text.inLanguage('ar'), 'نص');
    // Without English, English readers see the Arabic text.
    expect(text.inLanguage('en'), 'نص');
    expect(const EpisodeText(ar: 'نص', en: 'Text').inLanguage('en'), 'Text');
    expect(
      () => parseEpisodeText(
        {'series': 'adam', 'episode': 2, 'ar': 'نص'},
        'adam',
        1,
      ),
      throwsFormatException,
    );
    expect(
      () => parseEpisodeText(
        {'series': 'adam', 'episode': 1, 'ar': ' '},
        'adam',
        1,
      ),
      throwsFormatException,
    );
  });
}
