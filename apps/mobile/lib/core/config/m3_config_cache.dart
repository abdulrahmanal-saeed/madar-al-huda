import 'm3_config_cache_base.dart';
import 'm3_config_cache_stub.dart'
    if (dart.library.io) 'm3_config_cache_io.dart'
    as platform;

M3ConfigCache createPlatformM3ConfigCache() =>
    platform.createPlatformM3ConfigCache();
