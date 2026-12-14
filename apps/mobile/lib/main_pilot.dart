import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:path_provider/path_provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'pilot/pilot_reader.dart';

/// The private lesson reader for the owner's device trial. A separate entry
/// point: the app itself never imports it. The lessons are a file the owner
/// copies to the phone, so the APK holds no lesson text and no key, and the
/// reader makes no network request.
///
/// Build: flutter build apk -t lib/main_pilot.dart (with MADAR_CHANNEL=pilot).
Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final directory =
      await getExternalStorageDirectory() ??
      await getApplicationSupportDirectory();
  final preferences = await SharedPreferencesWithCache.create(
    cacheOptions: const SharedPreferencesWithCacheOptions(),
  );
  runApp(
    ProviderScope(
      child: PilotApp(
        file: File('${directory.path}/$pilotFileName'),
        preferences: preferences,
      ),
    ),
  );
}
