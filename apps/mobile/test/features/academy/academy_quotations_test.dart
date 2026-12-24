import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/domain/academy_blocks.dart';

/// Quotations are set apart, and not a letter of the paragraph is changed.
void main() {
  String bare(String s) => s.replaceAll(RegExp(r'\s'), '');

  String joined(List<AcademyPart> parts) =>
      parts.map((p) => '${p.text}${p.source ?? ''}').join();

  test('a verse with its place becomes a card', () {
    const text =
        'قال الله تعالى: ﴿لَيْسَ كَمِثْلِهِ شَيْءٌ ۖ وَهُوَ السَّمِيعُ الْبَصِيرُ﴾ '
        '[الشورى: 11]. ثم يأتي الشرح.';
    final parts = splitQuotations(text);
    expect(parts.map((p) => p.quotation), [false, true, false]);
    expect(parts[1].quran, isTrue);
    expect(parts[1].source, '[الشورى: 11]');
    expect(parts.last.text, 'ثم يأتي الشرح.');
    // Every mark is still there; the full stop stays with the verse.
    expect(parts[1].text, endsWith('﴾.'));
    expect(bare(joined(parts)).length, bare(text).length);
  });

  test('a saying of the Prophet becomes a card with its full stop', () {
    const text =
        'قال النبي ﷺ: «إِنَّمَا الأَعْمَالُ بِالنِّيَّاتِ». هذا طرف حديث.';
    final parts = splitQuotations(text);
    expect(parts.map((p) => p.quotation), [false, true, false]);
    expect(parts[1].quran, isFalse);
    expect(parts[1].text, endsWith('».'));
    expect(bare(joined(parts)), bare(text));
  });

  test('words mentioned in passing stay in their sentence', () {
    for (final text in [
      'تأمل لفظ ﴿الصَّمَدُ﴾ في السورة.',
      'كتب قارئ في الهامش: «هذا ثابت في صحيح مسلم» ثم مضى.',
      'قول النبي ﷺ: «لا عدوى»، والنهي.',
      'فقرة بلا اقتباس.',
    ]) {
      final parts = splitQuotations(text);
      expect(parts, hasLength(1), reason: text);
      expect(parts.single.quotation, isFalse);
      expect(parts.single.text, text);
    }
  });
}
