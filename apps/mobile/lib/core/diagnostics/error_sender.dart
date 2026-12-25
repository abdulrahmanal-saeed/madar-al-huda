import 'dart:async';
import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';

import '../localization/l10n_extension.dart';
import '../storage/key_value_store.dart';
import '../storage/storage_providers.dart';
import '../widgets/madar_surfaces.dart';
import 'error_log.dart';

/// Sends the errors [ErrorLog] keeps to the dashboard, so a fault on someone's
/// phone is seen without their having to write. Nothing says who the person
/// is: no account, no identifier, no location and nothing they typed. It is on
/// until they turn it off in the report page.
class ErrorSender {
  ErrorSender({
    required this.log,
    required this.store,
    required this.client,
    required this.build,
    this.device = describeDevice,
    this.now = DateTime.now,
  });

  final ErrorLog log;
  final KeyValueStore store;
  final http.Client client;

  /// The version code of this build.
  final int build;

  /// The phone's make, model and Android level.
  final Future<({String model, int sdk})> Function() device;
  final DateTime Function() now;

  static const enabledKey = 'error-report-send.v1';
  static const sentKey = 'error-report-sent.v1';

  /// The most different errors one phone sends in a day.
  static const perDay = 10;

  static final endpoint = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
    'client_error': '1',
  });

  static bool enabled(KeyValueStore store) => store.getBool(enabledKey) ?? true;

  static Future<({String model, int sdk})> describeDevice() async {
    try {
      final info = await const MethodChannel('madar/device')
          .invokeMapMethod<String, Object?>('describe');
      return (model: '${info?['model'] ?? ''}', sdk: info?['sdk'] as int? ?? 0);
    } on Exception {
      return (model: '', sdk: 0);
    }
  }

  Timer? _soon;
  bool _sending = false;

  /// Sends what is new a little later, so a burst of errors is one pass.
  void schedule() {
    _soon ??= Timer(const Duration(seconds: 5), () {
      _soon = null;
      unawaited(send());
    });
  }

  /// Sends each error not yet sent today, newest first. Any failure waits for
  /// the next pass; it never adds an error of its own.
  Future<void> send() async {
    if (_sending || !enabled(store)) return;
    _sending = true;
    try {
      final today = now().toUtc().toIso8601String().substring(0, 10);
      final sent = _sentOn(today);
      final entries = (await log.entries()).reversed;
      ({String model, int sdk})? phone;
      for (final entry in entries) {
        if (sent.length >= perDay || !enabled(store)) break;
        final report = scrubbedReport(entry);
        final mark = fingerprint(report);
        if (sent.contains(mark)) continue;
        phone ??= await device();
        final response = await client
            .post(
              endpoint,
              headers: const {'Content-Type': 'application/json'},
              body: jsonEncode({
                ...report,
                'build': build,
                'device': phone.model,
                'android': phone.sdk,
              }),
            )
            .timeout(const Duration(seconds: 15));
        // A report the server refuses is not sent again; a busy or broken
        // server is tried another time.
        if (response.statusCode == 429 || response.statusCode >= 500) break;
        sent.add(mark);
        await store.setString(
          sentKey,
          jsonEncode({'day': today, 'marks': sent.toList()}),
        );
      }
    } on Object {
      // No connection: the next pass tries again.
    } finally {
      _sending = false;
    }
  }

  Set<String> _sentOn(String day) {
    try {
      final saved = jsonDecode(store.getString(sentKey) ?? '{}') as Map;
      return saved['day'] == day
          ? {...(saved['marks'] as List).whereType<String>()}
          : {};
    } on Object {
      return {};
    }
  }
}

/// The same fault has the same mark: its type and where it was thrown.
String fingerprint(Map<String, Object?> report) {
  final stack = report['stack']! as List<String>;
  final place = stack.firstWhere(
    (line) => line.contains('madar_al_huda'),
    orElse: () => stack.firstOrNull ?? '${report['message']}',
  );
  return sha256
      .convert(utf8.encode('${report['type']}|$place'))
      .toString()
      .substring(0, 16);
}

/// What of one kept entry may leave the phone.
Map<String, Object?> scrubbedReport(Map<String, Object?> entry) => {
  'at': '${entry['at']}',
  'type': scrub('${entry['type']}', 80),
  'message': scrub('${entry['message']}', 200),
  if (entry['context'] != null) 'where': scrub('${entry['context']}', 120),
  'stack': <String>[
    for (final line in (entry['stack'] as List<Object?>? ?? const []).take(8))
      scrub('$line', 200),
  ],
};

/// The first line of [text] without anything that could be the person's: no
/// Arabic words, addresses, links beyond their host, files, long numbers or
/// quoted sentences.
String scrub(String text, int limit) {
  final line = text.split('\n').first;
  final clean = line
      .replaceAll(RegExp(r'[\w.+-]+@[\w-]+(\.[\w-]+)+'), '<email>')
      .replaceAllMapped(
        RegExp(r'(https?://[^/\s?#]+)[^\s]*'),
        (link) => link[1]!,
      )
      .replaceAll(
        RegExp(r'(/data|/storage|/sdcard|[A-Za-z]:\\)[^\s,)\x27"]*'),
        '<path>',
      )
      // A quoted sentence may be what was typed; a quoted name such as a
      // type is kept. An apostrophe inside a word opens nothing.
      .replaceAllMapped(
        RegExp('(?<![A-Za-z])(["\'])(.*?)\\1(?![A-Za-z])'),
        (quoted) => quoted[2]!.contains(RegExp(r'\s'))
            ? '${quoted[1]}…${quoted[1]}'
            : quoted[0]!,
      )
      .replaceAll(RegExp(r'[؀-ۿ]+(\s+[؀-ۿ]+)*'), '…')
      .replaceAll(RegExp(r'\d{6,}'), '<n>')
      .trim();
  return clean.length > limit ? '${clean.substring(0, limit)}…' : clean;
}

/// Settings row that turns the sending off and on.
class ErrorSendSwitch extends ConsumerStatefulWidget {
  const ErrorSendSwitch({super.key});

  @override
  ConsumerState<ErrorSendSwitch> createState() => _ErrorSendSwitchState();
}

class _ErrorSendSwitchState extends ConsumerState<ErrorSendSwitch> {
  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final store = ref.watch(keyValueStoreProvider);
    return SwitchListTile(
      key: const Key('error-report-send'),
      secondary: const MadarRowIcon(Icons.bug_report_outlined),
      title: Text(l10n.errorReportSend),
      subtitle: Text(l10n.errorReportSendBody),
      value: ErrorSender.enabled(store),
      onChanged: (value) async {
        await store.setBool(ErrorSender.enabledKey, value: value);
        if (mounted) setState(() {});
      },
    );
  }
}
