import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_grade.dart';

void main() {
  void expectLevel(
    String text,
    HadithGradeLevel level, {
    bool isnadOnly = false,
  }) {
    final reading = readHadithGrade(text);
    expect(reading.level, level, reason: text);
    expect(reading.isnadOnly, isnadOnly, reason: text);
    expect(reading.original, text, reason: 'original wording is kept');
  }

  group('Arabic grades', () {
    const cases = {
      'صحيح': HadithGradeLevel.sahih,
      'صَحِيحٌ': HadithGradeLevel.sahih,
      '  صحيح.  ': HadithGradeLevel.sahih,
      'حسن صحيح': HadithGradeLevel.hasanSahih,
      'حَسَنٌ صَحِيحٌ': HadithGradeLevel.hasanSahih,
      'صحيح لغيره': HadithGradeLevel.sahihLighayrihi,
      'حسن': HadithGradeLevel.hasan,
      'حسن لغيره': HadithGradeLevel.hasanLighayrihi,
      'ضعيف': HadithGradeLevel.daif,
      'ضعيف جدًا': HadithGradeLevel.daifJiddan,
      'ضعيف جدا': HadithGradeLevel.daifJiddan,
      'موضوع': HadithGradeLevel.mawdu,
      'مختلف في درجته': HadithGradeLevel.disputed,
    };
    for (final entry in cases.entries) {
      test(entry.key, () => expectLevel(entry.key, entry.value));
    }
  });

  group('English grades', () {
    const cases = {
      'Sahih': HadithGradeLevel.sahih,
      'Authentic': HadithGradeLevel.sahih,
      'Ṣaḥīḥ': HadithGradeLevel.sahih,
      'Sahih (Authentic)': HadithGradeLevel.sahih,
      'Hasan Sahih': HadithGradeLevel.hasanSahih,
      'Sahih li ghayrihi': HadithGradeLevel.sahihLighayrihi,
      'Hasan/Good': HadithGradeLevel.hasan,
      'Hasan li ghayrihi': HadithGradeLevel.hasanLighayrihi,
      "Da'if": HadithGradeLevel.daif,
      'Weak': HadithGradeLevel.daif,
      'Very weak': HadithGradeLevel.daifJiddan,
      'Fabricated': HadithGradeLevel.mawdu,
      'Disputed': HadithGradeLevel.disputed,
    };
    for (final entry in cases.entries) {
      test(entry.key, () => expectLevel(entry.key, entry.value));
    }
  });

  group('negations never read as positive', () {
    for (final text in [
      'غير صحيح',
      'ليس بصحيح',
      'لا يصح',
      'لم يثبت',
      'Not authentic',
      'not sahih',
      'Inauthentic',
      'Unauthentic',
    ]) {
      test(text, () {
        final reading = readHadithGrade(text);
        expect(reading.level, HadithGradeLevel.needsReview);
        expect(reading.tone, HadithGradeTone.neutral);
      });
    }
  });

  group('chain-only judgements are not grades of the hadith', () {
    for (final text in [
      'إسناده صحيح',
      'اسناده حسن',
      'إسناده ضعيف',
      'سنده صحيح',
      'Its chain is sahih',
      'Sahih isnad',
    ]) {
      test(text, () {
        expectLevel(text, HadithGradeLevel.needsReview, isnadOnly: true);
        expect(readHadithGrade(text).tone, HadithGradeTone.neutral);
      });
    }
  });

  group('takhrij is not a grade', () {
    test('«متفق عليه» alone', () {
      expectLevel('متفق عليه', HadithGradeLevel.unspecified);
      expectLevel('Agreed upon', HadithGradeLevel.unspecified);
      expectLevel('رواه مسلم', HadithGradeLevel.unspecified);
    });
    test('next to a grade it is ignored', () {
      expectLevel('صحيح - متفق عليه', HadithGradeLevel.sahih);
      expectLevel('حسن - رواه الترمذي', HadithGradeLevel.hasan);
      expectLevel('Sahih - Agreed upon', HadithGradeLevel.sahih);
    });
  });

  group('compound and conflicting gradings', () {
    test('agreeing parts keep their level', () {
      expectLevel('صحيح / صحيح', HadithGradeLevel.sahih);
    });
    test('conflicting parts are disputed', () {
      expectLevel('صحيح - ضعيف', HadithGradeLevel.disputed);
      expectLevel('Hasan / Weak', HadithGradeLevel.disputed);
      expect(readHadithGrade('صحيح - ضعيف').tone, HadithGradeTone.neutral);
    });
  });

  group('unknown and empty', () {
    test('empty is unspecified', () {
      expectLevel('', HadithGradeLevel.unspecified);
      expectLevel('   ', HadithGradeLevel.unspecified);
    });
    test('unknown wording needs review', () {
      expectLevel('منكر', HadithGradeLevel.needsReview);
      expectLevel('صحيح بمجموع طرقه', HadithGradeLevel.needsReview);
      expectLevel(
        'Authentic hadith with extra words',
        HadithGradeLevel.needsReview,
      );
    });
  });

  test('tones', () {
    expect(readHadithGrade('صحيح').tone, HadithGradeTone.authentic);
    expect(readHadithGrade('حسن صحيح').tone, HadithGradeTone.authentic);
    expect(readHadithGrade('حسن').tone, HadithGradeTone.good);
    expect(readHadithGrade('ضعيف').tone, HadithGradeTone.weak);
    expect(readHadithGrade('موضوع').tone, HadithGradeTone.weak);
    expect(readHadithGrade('').tone, HadithGradeTone.neutral);
  });
}
