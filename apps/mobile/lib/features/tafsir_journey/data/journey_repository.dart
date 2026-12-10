import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

import '../domain/journey_content.dart';
import '../domain/journey_progress.dart';

typedef JourneyQuery = ({int order, List<String> verses});

/// The public release path is separately enabled. It never searches the owner workspace.
const journeyReleaseEnabled = bool.fromEnvironment(
  'MADAR_TAFSIR_JOURNEY_RELEASE',
);

final journeyRepositoryProvider = Provider<JourneyRepository>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  const debugPort = int.fromEnvironment('MADAR_TAFSIR_JOURNEY_LOCAL_PORT');
  final local = !journeyPreviewEnabled
      ? null
      : kIsWeb
      ? localJourneyOrigin(Uri.base)
      : kDebugMode && debugPort > 0 && debugPort <= 65535
      ? Uri(scheme: 'http', host: '127.0.0.1', port: debugPort)
      : null;
  return JourneyRepository(
    client,
    origin:
        local ??
        (journeyReleaseEnabled
            ? Uri.https('quran.abdulrahmanalsaeed.com')
            : null),
    mode: local == null
        ? JourneyVisibility.published
        : JourneyVisibility.privateStaging,
  );
});

/// Web drafts come from the exact same loopback origin as the preview app.
Uri? localJourneyOrigin(Uri origin) =>
    origin.scheme == 'http' && {'127.0.0.1', 'localhost'}.contains(origin.host)
    ? Uri(scheme: 'http', host: origin.host, port: origin.port)
    : null;

final journeyPreviewTitlesProvider =
    FutureProvider.autoDispose<Map<int, JourneyTitle>>((ref) {
      return ref.watch(journeyRepositoryProvider).readPreviewTitles();
    });

class JourneyRepository {
  const JourneyRepository(this.client, {this.origin, required this.mode});

  final http.Client client;
  final Uri? origin;
  final JourneyVisibility mode;
  bool get configured => origin != null;

  Future<Map<int, JourneyTitle>> readPreviewTitles() async {
    final local = origin;
    if (mode != JourneyVisibility.privateStaging ||
        local == null ||
        localJourneyOrigin(local) == null) {
      return const {};
    }
    final raw = await _readJson(local.resolve('/__qtj_preview/titles.json'));
    if (raw == null) return const {};
    final json = jsonDecode(raw);
    if (json is! Map<String, dynamic> ||
        json['version'] != 1 ||
        json['titles'] is! Map<String, dynamic>) {
      throw const FormatException('Unexpected Journey title index');
    }
    final rows = json['titles'] as Map<String, dynamic>;
    return Map.unmodifiable({
      for (var order = 1; order <= journeyUnitCount; order++)
        if (rows[journeyUnitId(order)]
            case {'ar': final String ar, 'en': final String en}
            when ar.trim().isNotEmpty &&
                en.trim().isNotEmpty &&
                ar.length <= 160 &&
                en.length <= 160)
          order: (ar: ar, en: en),
    });
  }

  Future<({JourneyUnitContent content, String json})?> read(
    JourneyQuery query,
  ) async {
    final base = origin;
    if (base == null) return null;
    final id = journeyUnitId(query.order);
    final uri = mode == JourneyVisibility.privateStaging
        ? base.resolve('/__qtj_preview/units/$id.json')
        : base.resolve('/tafsir-journey-data/units/$id.json');
    final raw = await _readJson(uri);
    if (raw == null) return null;
    return (
      content: JourneyUnitContent.decode(
        raw,
        order: query.order,
        verses: query.verses,
        expected: mode,
      ),
      json: raw,
    );
  }

  Future<String?> _readJson(Uri uri) async {
    final request = http.Request('GET', uri)..followRedirects = false;
    final response = await client
        .send(request)
        .timeout(const Duration(seconds: 15));
    if (response.statusCode != 200 ||
        (response.contentLength ?? 0) > JourneyUnitContent.maxBytes ||
        response.headers['content-type']?.split(';').first.trim() !=
            'application/json') {
      await response.stream.listen(null).cancel();
      if (response.statusCode == 404 || response.statusCode == 410) return null;
      if (response.statusCode == 429 || response.statusCode >= 500) {
        throw http.ClientException(
          'Tafsir Journey is temporarily unavailable',
          uri,
        );
      }
      throw const FormatException('Unexpected Tafsir Journey response');
    }
    final bytes = <int>[];
    await for (final chunk in response.stream.timeout(
      const Duration(seconds: 15),
    )) {
      bytes.addAll(chunk);
      if (bytes.length > JourneyUnitContent.maxBytes) {
        throw const FormatException(
          'Tafsir Journey response exceeds the size budget',
        );
      }
    }
    return utf8.decode(bytes);
  }
}
