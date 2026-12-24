import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/numbers.dart';

void main() {
  test('Arabic labels are joined with a comma, never a middle dot', () {
    final label = joinLabels('ar', [
      'جارية',
      '${decimalFormat('ar').format(17)} من ${decimalFormat('ar').format(120)}',
    ]);
    expect(label, 'جارية، ١٧ من ١٢٠');
    expect(label, isNot(contains('·')));
  });

  test('other languages keep the middle dot', () {
    expect(
      joinLabels('en', ['In progress', '17 of 120']),
      'In progress · 17 of 120',
    );
  });

  test('no Arabic text in the app joins labels with a middle dot', () {
    expect(
      File('lib/core/localization/arb/app_ar.arb').readAsStringSync(),
      isNot(contains('·')),
    );
    final arabic = RegExp('[\u0600-\u06FF]');
    // One single-quoted string literal on a line.
    final literal = RegExp("'[^']*'");
    final offending = <String>[
      for (final file in Directory('lib').listSync(recursive: true))
        if (file is File &&
            file.path.endsWith('.dart') &&
            !file.path.contains('generated'))
          for (final (index, line) in file.readAsLinesSync().indexed)
            if (!line.trimLeft().startsWith('//') &&
                literal
                    .allMatches(line)
                    .any((m) => m[0]!.contains('·') && arabic.hasMatch(m[0]!)))
              '${file.path}:${index + 1}',
    ];
    expect(offending, isEmpty);
  });

  test('a narration letter is Arabic beside Arabic figures', () {
    expect(localizedDigits('49a', 'ar'), '٤٩أ');
    expect(
      localizedDigits('صحيح مسلم: 2697b، 5e', 'ar'),
      'صحيح مسلم: ٢٦٩٧ب، ٥هـ',
    );
    expect(localizedDigits('49a', 'en'), '49a');
    // Only a single letter right after a figure is one.
    expect(localizedDigits('3rd', 'ar'), '٣rd');
  });
}
