import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_screen.dart';

void main() {
  const arabic = QuranResource(1, 'Ibn Kathir', language: 'arabic');
  const english = QuranResource(2, 'Ibn Kathir', language: 'English');
  const unknown = QuranResource(3, 'Unlabelled');

  test('the tafsir sheet opens in the interface language', () {
    expect(tafsirInLanguage([arabic, english], 'en'), english);
    expect(tafsirInLanguage([english, arabic], 'ar'), arabic);
  });

  test('no tafsir in the interface language gives none, not another', () {
    // The English sheet then opens the English meaning instead.
    expect(tafsirInLanguage([arabic, unknown], 'en'), isNull);
    expect(tafsirInLanguage(const [], 'ar'), isNull);
  });
}
