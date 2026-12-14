import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/rehearsal/rehearsal_client.dart';

void main() {
  test('only a plain loopback address is accepted', () {
    final page = Uri.parse('http://127.0.0.1:8799/journeys');
    expect(rehearsalOrigin('', page).toString(), 'http://127.0.0.1:8799');
    expect(rehearsalOrigin('https://127.0.0.1', page), isNull);
    expect(rehearsalOrigin('http://example.com', page), isNull);
    expect(rehearsalOrigin('', Uri.parse('https://example.com/')), isNull);
  });

  test('feeds go to this machine and nothing else leaves it', () async {
    final seen = <Uri>[];
    final client = RehearsalClient(
      MockClient((request) async {
        seen.add(request.url);
        return http.Response('{}', 200);
      }),
      Uri.parse('http://127.0.0.1:8799'),
    );
    await client.get(Uri.parse('https://example.com/admin/?feed=journeys'));
    final other = await client.get(Uri.parse('https://example.com/file.mp3'));
    expect(seen.single.host, '127.0.0.1');
    expect(seen.single.queryParameters['feed'], 'journeys');
    expect(other.statusCode, 404);
  });
}
