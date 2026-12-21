import 'dart:io';

import 'dev_lab/lab_network.dart';
import 'main.dart' as app;

/// Dev-lab entrypoint: only `http://127.0.0.1:<port>` is reachable and the
/// approved public configuration/journey/artwork origin is redirected to the
/// local test server. Production builds use `lib/main.dart` and never apply
/// this transport mapping. Build with:
///   flutter build apk --release -t lib/main_lab.dart ...
/// with MADAR_CONFIG_URL=http://127.0.0.1:58941/ in the build defines.
const _labPort = int.fromEnvironment('MADAR_LAB_PORT', defaultValue: 58941);

Future<void> main() async {
  HttpOverrides.global = LabHttpOverrides(localPort: _labPort);
  await app.runMadar();
}
