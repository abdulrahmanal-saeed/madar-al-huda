import 'dart:js_interop';

import 'package:flutter/foundation.dart';

import 'core/platform/web_app.dart';
import 'features/academy/data/academy_data.dart';
import 'main.dart';
import 'screen_preview/memory_learner.dart';
import 'screen_preview/screen_probe.dart';

/// Given by the script of the private preview page (m4-screen-shim.js) before
/// the app starts. Absent anywhere else.
@JS('madarScreen')
external _MadarScreen? get _screen;

extension type _MadarScreen(JSObject _) implements JSObject {
  external String get learner;
  external void report(String json);
}

/// The whole app, unchanged, for the dashboard's private screen preview
/// (M4-13): the same screens, fonts, navigation and readers, with a made-up
/// learner in memory and a probe that reads what was drawn. Never a release
/// entry point: without the preview page it does not start.
/// Build: tool/screen_app/build.py.
Future<void> main() async {
  final screen = _screen;
  if (screen == null) {
    throw StateError('The screen build runs only in the dashboard preview.');
  }
  screenPreviewOfPhone =
      defaultTargetPlatform == TargetPlatform.android ||
      defaultTargetPlatform == TargetPlatform.iOS;
  final learner = MemoryLearner.from(screen.learner, DateTime.now());
  await runMadar(
    overrides: [academyUserStoreProvider.overrideWith((ref) async => learner)],
  );
  ScreenProbe((json) => screen.report(json)).start();
}
