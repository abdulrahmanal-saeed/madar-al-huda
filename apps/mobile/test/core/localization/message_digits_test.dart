import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations_ar.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations_en.dart';
import 'package:madar_al_huda/core/localization/l10n_extension.dart';

void main() {
  final ar = AppLocalizationsAr();
  final en = AppLocalizationsEn();

  test('counted messages use the digits of the language', () {
    expect(ar.digits(ar.occasionInDays(48)), 'بعد ٤٨ يومًا');
    expect(ar.digits(ar.academyStepsDone(6, 35)), contains('٣٥'));
    expect(en.digits(en.occasionInDays(48)), 'In 48 days');
  });

  test('the exam introduction counts its questions correctly', () {
    String first(String text) => text.split('.').first;
    expect(first(ar.digits(ar.academyExamIntro(1, 1))), 'سؤال واحد');
    expect(first(ar.digits(ar.academyExamIntro(2, 1))), 'سؤالان');
    expect(first(ar.digits(ar.academyExamIntro(3, 2))), '٣ أسئلة');
    expect(first(ar.digits(ar.academyExamIntro(20, 12))), '٢٠ سؤالًا');
    expect(first(en.academyExamIntro(1, 1)), '1 question');
  });

  test('no screen shows a counted message with raw digits', () {
    Map<String, Object?> arb(String language) => jsonDecode(
      File('lib/core/localization/arb/app_$language.arb').readAsStringSync(),
    ) as Map<String, Object?>;
    final template = arb('en');
    final raw = <String>[
      for (final MapEntry(:key, :value) in arb('ar').entries)
        if (template['@$key']
            case {'placeholders': final Map<String, Object?> p}
            when p.entries.any(
              (e) =>
                  e.value is Map &&
                  (e.value! as Map)['type'] == 'int' &&
                  (e.value! as Map)['format'] == null &&
                  '$value'.contains('{${e.key}}'),
            ))
          key,
    ];
    expect(raw, isNotEmpty);
    final call = RegExp(
      '(digits\\(\\s*)?(?:context\\s*\\.\\s*)?\\bl10n\\s*\\.\\s*(${raw.join('|')})\\(',
    );
    final wrong = <String>[
      for (final file in Directory('lib').listSync(recursive: true))
        if (file is File &&
            file.path.endsWith('.dart') &&
            !file.path.contains('generated'))
          for (final m in call.allMatches(file.readAsStringSync()))
            if (m[1] == null) '${file.path}: ${m[2]}',
    ];
    expect(wrong, isEmpty);
  });
}
