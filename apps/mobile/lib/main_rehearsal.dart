import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

import 'core/content/hosted_feed.dart';
import 'main.dart';
import 'rehearsal/rehearsal_client.dart';

/// The whole app, with its content feeds read from this machine, to try
/// private draft lessons in the real journeys. Never a release entry point:
/// it starts only against a loopback address.
/// Build: flutter build web -t lib/main_rehearsal.dart, served locally, or
/// with --dart-define=MADAR_REHEARSAL_ORIGIN=http://127.0.0.1:8799 on a
/// device that reaches that port (adb reverse).
Future<void> main() {
  final origin = rehearsalOrigin(
    const String.fromEnvironment('MADAR_REHEARSAL_ORIGIN'),
    Uri.base,
  );
  if (origin == null) {
    throw StateError('The rehearsal build needs a loopback origin.');
  }
  return runMadar(
    overrides: [
      hostedFeedProvider.overrideWith((ref) {
        final client = RehearsalClient(http.Client(), origin);
        ref.onDispose(client.close);
        return HostedFeed(client, getApplicationSupportDirectory);
      }),
    ],
  );
}
