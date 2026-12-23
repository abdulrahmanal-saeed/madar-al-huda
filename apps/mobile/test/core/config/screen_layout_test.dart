import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_campaign.dart';
import 'package:madar_al_huda/core/config/m3_layout.dart';

/// The rules of screens and tabs on the cases `hosting/tests/screens_test.php`
/// reads too: a signed arrangement the dashboard accepts is one this app shows.
void main() {
  final cases = jsonDecode(
    File('test/core/config/screen_layout_cases.json').readAsStringSync(),
  ) as Map<String, Object?>;
  List<Map<String, Object?>> of(String key) =>
      (cases[key]! as List).cast<Map<String, Object?>>();

  void verdict(String name, bool ok, void Function() read) => test(
    name,
    () => ok ? read() : expect(read, throwsFormatException, reason: name),
  );

  group('layouts', () {
    for (final item in of('layouts')) {
      verdict(
        item['name']! as String,
        item['ok']! as bool,
        () => m3ParseLayout(
          M3Screen.values.byName(item['screen']! as String),
          item['blocks'],
          M3PictureReader(),
        ),
      );
    }
  });

  group('navigation', () {
    for (final item in of('navigation')) {
      verdict(
        item['name']! as String,
        item['ok']! as bool,
        () => M3Navigation.parse(item['navigation']),
      );
    }
  });

  group('conditions', () {
    for (final item in of('open')) {
      test('${item['when']} at ${item['at']}', () {
        expect(
          M3When.parse(item['when'])!
              .isOpen(DateTime.parse(item['at']! as String)),
          item['open'],
        );
      });
    }
  });

  test('every screen is named, no more and no less', () {
    final none = {for (final screen in M3Screen.values) screen.name: null};
    expect(m3ParseLayouts(none, M3PictureReader()), isEmpty);
    expect(
      () => m3ParseLayouts({...none, 'extra': null}, M3PictureReader()),
      throwsFormatException,
    );
    expect(
      () => m3ParseLayouts({...none}..remove('home'), M3PictureReader()),
      throwsFormatException,
    );
  });
}
