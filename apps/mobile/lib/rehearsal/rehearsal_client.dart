import 'package:http/http.dart' as http;

/// The local address the rehearsal reads from: [configured], or the page's
/// own address on the web. Anything but plain http on loopback gives null.
Uri? rehearsalOrigin(String configured, Uri page) {
  final uri = configured.isEmpty ? page : Uri.tryParse(configured);
  if (uri == null ||
      uri.scheme != 'http' ||
      !const {'127.0.0.1', 'localhost'}.contains(uri.host)) {
    return null;
  }
  return Uri(scheme: 'http', host: uri.host, port: uri.port);
}

/// Sends the public feed requests to [origin] and lets nothing else out, so
/// a rehearsal reads no production content.
class RehearsalClient extends http.BaseClient {
  RehearsalClient(this._inner, this.origin);

  final http.Client _inner;
  final Uri origin;

  @override
  Future<http.StreamedResponse> send(http.BaseRequest request) {
    final url = request.url;
    if (url.path != '/admin/' || !url.queryParameters.containsKey('feed')) {
      return Future.value(http.StreamedResponse(const Stream.empty(), 404));
    }
    final local = http.Request(
      request.method,
      origin.replace(
        path: '/__rehearsal/admin/',
        queryParameters: url.queryParameters,
      ),
    )..followRedirects = false;
    local.headers.addAll(request.headers);
    return _inner.send(local);
  }

  @override
  void close() => _inner.close();
}
