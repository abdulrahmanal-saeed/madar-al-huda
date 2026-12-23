import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_campaign.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_style.dart';
import 'package:madar_al_huda/core/theme/app_look.dart';

import 'm3_test_fixture.dart';

/// The rules of the look and the words on the cases that
/// `hosting/tests/design_test.php` reads too.
void main() {
  final cases = jsonDecode(
    File('test/core/config/style_cases.json').readAsStringSync(),
  ) as Map<String, Object?>;

  void group_(String key, String field, void Function(Object?) read) =>
      group(key, () {
        for (final item in (cases[key]! as List).cast<Map<String, Object?>>()) {
          test(item['name']! as String, () {
            if (item['ok']! as bool) {
              read(item[field]);
            } else {
              expect(() => read(item[field]), throwsFormatException);
            }
          });
        }
      });

  group_('styles', 'style', (raw) => M3Style.parse(raw, M3PictureReader()));
  group_('words', 'words', m3ParseWords);

  test('the app draws every choice the dashboard offers, in one order', () {
    expect(appLookChoices, cases['choices']);
  });

  test('a release brings them, and an older schema leaves the app as is', () {
    M3RuntimeConfig read(Map<String, Object?> envelope) =>
        M3RuntimeConfig.fromPayload(
          envelope['payload']! as Map<String, Object?>,
          now: DateTime.now(),
        );
    final changed = read(
      m3TestEnvelope(
        style: m3TestStyle({'field': 'line'}),
        words: {
          'retry': {'ar': 'أعد', 'en': 'Again'},
        },
      ),
    );
    expect(changed.style.look['field'], 'line');
    expect(changed.words[AppWord.retry]?['en'], 'Again');
    final older = read(m3TestEnvelope());
    expect(older.style.look, const AppLook());
    expect(older.words, isEmpty);
  });
}
