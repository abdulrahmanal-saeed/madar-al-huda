import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../downloads/data/download_usage.dart';
import 'academy_cache_io.dart'
    if (dart.library.js_interop) 'academy_cache_web.dart';

export 'academy_cache_io.dart'
    if (dart.library.js_interop) 'academy_cache_web.dart';

final academyCacheProvider = Provider<AcademyCache>(
  (ref) => AcademyCache(ref.watch(downloadRootProvider)),
);

/// Size of the saved copy; refreshed after a clear or an update.
final academyCacheSizeProvider = FutureProvider.autoDispose<int>(
  (ref) => ref.watch(academyCacheProvider).sizeBytes(),
  retry: (_, _) => null,
);
