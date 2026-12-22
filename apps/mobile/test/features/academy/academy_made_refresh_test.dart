import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/features/academy/data/academy_made_data.dart';

/// The owner changed the curriculum while a copy of it is saved here: the
/// screen that is already open shows the change, not the next one opened.
void main() {
  test('a new version replaces the saved one while it is on screen', () async {
    final folder = Directory.systemTemp.createTempSync('made-refresh');
    addTearDown(() => folder.deleteSync(recursive: true));
    final outline =
        (jsonDecode(
              File('test/fixtures/academy_made/server.json').readAsStringSync(),
            ) as Map)['outline']
            as Map;
    var version = 1;
    ProviderContainer open() => ProviderContainer(
      overrides: [
        appSettingsProvider.overrideWithValue(
          const AppSettings(academyEnabled: true),
        ),
        hostedFeedProvider.overrideWithValue(
          HostedFeed(
            MockClient(
              (_) async => http.Response.bytes(
                utf8.encode(jsonEncode({...outline, 'version': version})),
                200,
                headers: {
                  'content-type': 'application/json',
                  'etag': '"$version"',
                },
              ),
            ),
            () async => folder,
          ),
        ),
      ],
    );
    final first = open();
    expect((await first.read(academyMadeProvider.future)).version, 1);
    first.dispose();

    version = 2;
    final second = open();
    addTearDown(second.dispose);
    final seen = <int>[];
    second.listen(
      academyMadeProvider,
      (_, next) => seen.add(next.asData?.value.version ?? 0),
      fireImmediately: true,
    );
    await second.read(academyMadeProvider.future);
    for (var i = 0; i < 100 && !seen.contains(2); i++) {
      await Future<void>.delayed(const Duration(milliseconds: 20));
    }
    expect(seen, [0, 1, 2]);
  });
}
