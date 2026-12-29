import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';

/// Whether the app's screen is there.
bool get appOnScreen =>
    WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed;

/// Tells the phone something only `MadarActivity` can take, such as the alarms
/// to ring.
///
/// On Android the whole app can be running with no screen: `audio_service`
/// starts it when the system or a headset asks for its media service, and the
/// activity, which answers the channels, comes only when the user opens the
/// app. What [send] could not say then is not an error, but it must not be lost
/// either: [again] runs once the app is on screen, to work it out afresh and
/// send it. Until then the phone keeps what it was told before.
///
/// Any other failure, and a channel that is missing while the app is on
/// screen, is thrown. Returns whether the phone was told.
Future<bool> tellPhone(
  Future<void> Function() send, {
  required void Function() again,
}) async {
  final onScreen = appOnScreen;
  try {
    await send();
    return true;
  } on MissingPluginException {
    if (onScreen) rethrow;
    unawaited(_untilOnScreen().then((_) => again()));
    return false;
  }
}

Future<void> _untilOnScreen() {
  // Opened while the answer was on its way.
  if (appOnScreen) return Future.value();
  final opened = Completer<void>();
  late final AppLifecycleListener listener;
  listener = AppLifecycleListener(
    onResume: () {
      listener.dispose();
      opened.complete();
    },
  );
  return opened.future;
}
