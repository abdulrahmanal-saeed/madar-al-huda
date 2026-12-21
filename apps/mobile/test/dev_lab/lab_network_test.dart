import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/dev_lab/lab_network.dart';

void main() {
  test('R07 lab transport maps only the approved origin and blocks others', () {
    expect(
      labTransportUri(
        Uri.parse('https://quran.abdulrahmanalsaeed.com/madar-web/a.png'),
        localPort: 58941,
      ),
      Uri.parse('http://127.0.0.1:58941/madar-web/a.png'),
    );
    expect(
      labTransportUri(
        Uri.parse(
          'https://quran.abdulrahmanalsaeed.com/admin/?feed=journey-session&journey=ramadan-v2&session=RAM-BEF-01',
        ),
        localPort: 58941,
      ),
      Uri.parse(
        'http://127.0.0.1:58941/admin/?feed=journey-session&journey=ramadan-v2&session=RAM-BEF-01',
      ),
    );
    expect(
      labTransportUri(
        Uri.parse('http://127.0.0.1:58941/?feed=m3-config'),
        localPort: 58941,
      ),
      Uri.parse('http://127.0.0.1:58941/?feed=m3-config'),
    );
    final blocked = labTransportUri(
      Uri.parse('https://example.com/private'),
      localPort: 58941,
    );
    expect(blocked.host, '127.0.0.1');
    expect(blocked.port, 58941);
    expect(blocked.path, '/__blocked_external__');
    expect(
      labTransportUri(
        Uri.parse('http://quran.abdulrahmanalsaeed.com/madar-web/a.png'),
        localPort: 58941,
      ).path,
      '/__blocked_external__',
    );
  });

  test(
    'R07 lab loopback serves external artwork URL through production validator',
    () async {
      final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
      final requests = <Uri>[];
      final image = base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4////fwAJ+wP9KobjigAAAABJRU5ErkJggg==',
      );
      final sub = server.listen((request) async {
        requests.add(request.requestedUri);
        if (request.uri.path == '/madar-web/test-logo.png') {
          request.response.headers.contentType = ContentType('image', 'png');
          request.response.add(image);
        } else if (request.uri.path == '/bad-type.png') {
          request.response.headers.contentType = ContentType.text;
          request.response.write('not an image');
        } else {
          request.response.statusCode = HttpStatus.notFound;
        }
        await request.response.close();
      });
      addTearDown(() async {
        await sub.cancel();
        await server.close(force: true);
      });
      final previous = HttpOverrides.current;
      HttpOverrides.global = LabHttpOverrides(localPort: server.port);
      try {
        final client = http.Client();
        addTearDown(client.close);
        final original = Uri.parse(
          'https://quran.abdulrahmanalsaeed.com/madar-web/test-logo.png',
        );
        expect(await m3ReadArtwork(client, original), image);
        expect(requests.single.host, '127.0.0.1');
        expect(requests.single.port, server.port);
        expect(requests.single.path, '/madar-web/test-logo.png');
        expect(
          await m3ReadArtwork(
            client,
            Uri.parse(
              'http://quran.abdulrahmanalsaeed.com/madar-web/test-logo.png',
            ),
          ),
          isNull,
        );
        expect(
          await m3ReadArtwork(
            client,
            Uri.parse(
              'https://quran.abdulrahmanalsaeed.com/madar-web/bad-type.png',
            ),
          ),
          isNull,
        );
      } finally {
        HttpOverrides.global = previous;
      }
    },
  );
}
