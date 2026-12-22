import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// What the download notification shows. [total] of 0 means the size is not
/// known. Without [stop] the notification has no button.
typedef DownloadNotice = ({
  String title,
  String text,
  int done,
  int total,
  String? stop,
});

/// Shows one notification for the downloads the user started. The default
/// does nothing, so tests and other platforms never touch the channel; `main`
/// installs [AndroidDownloadNotices].
final downloadNoticesProvider = Provider<DownloadNotices>(
  (_) => const DownloadNotices(),
);

class DownloadNotices {
  const DownloadNotices();

  /// Calls [onStop] when the button on the notification is pressed.
  void listen(void Function() onStop) {}

  Future<void> show(DownloadNotice notice, {required String route}) async {}

  Future<void> hide() async {}
}

/// Android: DownloadNotices.kt.
final class AndroidDownloadNotices extends DownloadNotices {
  const AndroidDownloadNotices();

  static const channel = MethodChannel('madar/downloads');

  @override
  void listen(void Function() onStop) =>
      channel.setMethodCallHandler((call) async {
        if (call.method == 'stop') onStop();
      });

  @override
  Future<void> show(DownloadNotice notice, {required String route}) =>
      _send('show', {
        'title': notice.title,
        'text': notice.text,
        'done': notice.done,
        'total': notice.total,
        'stop': notice.stop,
        'route': route,
      });

  @override
  Future<void> hide() => _send('hide');

  Future<void> _send(String method, [Map<String, Object?>? arguments]) async {
    try {
      await channel.invokeMethod<void>(method, arguments);
    } on Object {
      // The download goes on without its notification.
    }
  }
}
