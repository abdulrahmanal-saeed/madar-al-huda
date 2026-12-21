import 'dart:async';
import 'dart:io';

/// The approved public host whose requests the Dev lab build redirects to
/// the local loopback test server. The app still validates every original
/// HTTPS URL, digest, content type and size in the normal code path.
const labPublicHost = 'quran.abdulrahmanalsaeed.com';

/// Maps a request URI to the isolated loopback test server.
///
/// Only `http://127.0.0.1:<localPort>/...` and approved HTTPS URLs on
/// [labPublicHost] are mapped. Every other origin is sent to a local
/// blocked endpoint, so the Dev lab build cannot reach external services.
/// This is used only by `main_lab.dart`; production builds use `main.dart`.
Uri labTransportUri(Uri uri, {required int localPort}) {
  if (uri.scheme == 'http' &&
      uri.host == '127.0.0.1' &&
      uri.port == localPort) {
    return uri;
  }
  if (uri.scheme == 'https' &&
      uri.host == labPublicHost &&
      uri.port == 443 &&
      uri.userInfo.isEmpty) {
    return Uri(
      scheme: 'http',
      host: '127.0.0.1',
      port: localPort,
      path: uri.path,
      query: uri.hasQuery ? uri.query : null,
    );
  }
  return Uri(
    scheme: 'http',
    host: '127.0.0.1',
    port: localPort,
    path: '/__blocked_external__',
    query: 'url=${Uri.encodeQueryComponent(uri.toString())}',
  );
}

/// Test-only HttpOverrides for the isolated Dev lab entrypoint.
class LabHttpOverrides extends HttpOverrides {
  LabHttpOverrides({required this.localPort});

  final int localPort;

  @override
  HttpClient createHttpClient(SecurityContext? context) =>
      _LabHttpClient(super.createHttpClient(context), localPort);
}

class _LabHttpClient implements HttpClient {
  _LabHttpClient(this._inner, this._localPort);

  final HttpClient _inner;
  final int _localPort;

  Uri _map(Uri uri) => labTransportUri(uri, localPort: _localPort);

  @override
  Future<HttpClientRequest> openUrl(String method, Uri url) =>
      _inner.openUrl(method, _map(url));

  @override
  Future<HttpClientRequest> open(
    String method,
    String host,
    int port,
    String path,
  ) => openUrl(
    method,
    Uri.parse('${port == 443 ? 'https' : 'http'}://$host:$port$path'),
  );

  @override
  Future<HttpClientRequest> getUrl(Uri url) => openUrl('GET', url);

  @override
  Future<HttpClientRequest> get(String host, int port, String path) =>
      open('GET', host, port, path);

  @override
  Future<HttpClientRequest> postUrl(Uri url) => openUrl('POST', url);

  @override
  Future<HttpClientRequest> post(String host, int port, String path) =>
      open('POST', host, port, path);

  @override
  Future<HttpClientRequest> putUrl(Uri url) => openUrl('PUT', url);

  @override
  Future<HttpClientRequest> put(String host, int port, String path) =>
      open('PUT', host, port, path);

  @override
  Future<HttpClientRequest> deleteUrl(Uri url) => openUrl('DELETE', url);

  @override
  Future<HttpClientRequest> delete(String host, int port, String path) =>
      open('DELETE', host, port, path);

  @override
  Future<HttpClientRequest> patchUrl(Uri url) => openUrl('PATCH', url);

  @override
  Future<HttpClientRequest> patch(String host, int port, String path) =>
      open('PATCH', host, port, path);

  @override
  Future<HttpClientRequest> headUrl(Uri url) => openUrl('HEAD', url);

  @override
  Future<HttpClientRequest> head(String host, int port, String path) =>
      open('HEAD', host, port, path);

  @override
  Duration get idleTimeout => _inner.idleTimeout;
  @override
  set idleTimeout(Duration value) => _inner.idleTimeout = value;

  @override
  Duration? get connectionTimeout => _inner.connectionTimeout;
  @override
  set connectionTimeout(Duration? value) => _inner.connectionTimeout = value;

  @override
  int? get maxConnectionsPerHost => _inner.maxConnectionsPerHost;
  @override
  set maxConnectionsPerHost(int? value) =>
      _inner.maxConnectionsPerHost = value;

  @override
  bool get autoUncompress => _inner.autoUncompress;
  @override
  set autoUncompress(bool value) => _inner.autoUncompress = value;

  @override
  String? get userAgent => _inner.userAgent;
  @override
  set userAgent(String? value) => _inner.userAgent = value;

  @override
  set authenticate(
    Future<bool> Function(Uri url, String scheme, String? realm)? f,
  ) => _inner.authenticate = f;

  @override
  void addCredentials(
    Uri url,
    String realm,
    HttpClientCredentials credentials,
  ) => _inner.addCredentials(url, realm, credentials);

  @override
  set connectionFactory(
    Future<ConnectionTask<Socket>> Function(
      Uri url,
      String? proxyHost,
      int? proxyPort,
    )?
    f,
  ) => _inner.connectionFactory = f;

  @override
  set findProxy(String Function(Uri url)? f) => _inner.findProxy = f;

  @override
  set authenticateProxy(
    Future<bool> Function(String host, int port, String scheme, String? realm)?
    f,
  ) => _inner.authenticateProxy = f;

  @override
  void addProxyCredentials(
    String host,
    int port,
    String realm,
    HttpClientCredentials credentials,
  ) => _inner.addProxyCredentials(host, port, realm, credentials);

  @override
  set badCertificateCallback(
    bool Function(X509Certificate cert, String host, int port)? callback,
  ) => _inner.badCertificateCallback = callback;

  @override
  set keyLog(Function(String line)? callback) => _inner.keyLog = callback;

  @override
  void close({bool force = false}) => _inner.close(force: force);
}
