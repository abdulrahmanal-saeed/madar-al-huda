import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../storage/storage_providers.dart';

const _channel = MethodChannel('madar/content_news');

final contentNewsProvider = NotifierProvider<ContentNewsPreference, bool>(
  ContentNewsPreference.new,
);

class ContentNewsPreference extends Notifier<bool> {
  static const key = 'contentNews.enabled';
  Future<void> _writes = Future.value();

  @override
  bool build() => ref.watch(keyValueStoreProvider).getBool(key) ?? true;

  Future<void> set(bool enabled) {
    state = enabled;
    final store = ref.read(keyValueStoreProvider);
    final write = _writes.then((_) => store.setBool(key, value: enabled));
    _writes = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }
}

/// The kinds of news a user may turn off one by one, as the dashboard names
/// them (NOTIFY_CATEGORIES in hosting/admin/news-campaigns.php).
const contentNewsCategories = {
  'academy': (ar: 'الأكاديمية والدروس', en: 'Academy and lessons'),
  'library': (ar: 'المكتبة والمقالات', en: 'Library and articles'),
  'worship': (ar: 'العبادة والمواسم', en: 'Worship and seasons'),
  'app': (ar: 'جديد التطبيق', en: 'New in the app'),
};

/// The kinds this user turned off.
final contentNewsMutedProvider =
    NotifierProvider<ContentNewsMuted, Set<String>>(ContentNewsMuted.new);

class ContentNewsMuted extends Notifier<Set<String>> {
  static const key = 'contentNews.muted';
  Future<void> _writes = Future.value();

  @override
  Set<String> build() => {
    ...?ref
        .watch(keyValueStoreProvider)
        .getString(key)
        ?.split(',')
        .where(contentNewsCategories.containsKey),
  };

  Future<void> set(String category, {required bool muted}) {
    state = {
      for (final id in contentNewsCategories.keys)
        if (id == category ? muted : state.contains(id)) id,
    };
    final value = state.join(',');
    final store = ref.read(keyValueStoreProvider);
    final write = _writes.then((_) => store.setString(key, value));
    _writes = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }
}

/// Minutes after midnight between which no news is shown; it waits.
typedef QuietHours = ({int start, int end});

class ContentNewsSync extends ConsumerStatefulWidget {
  const ContentNewsSync({required this.quiet, required this.child, super.key});

  final QuietHours quiet;
  final Widget child;

  @override
  ConsumerState<ContentNewsSync> createState() => _ContentNewsSyncState();
}

class _ContentNewsSyncState extends ConsumerState<ContentNewsSync> {
  late final AppLifecycleListener _lifecycle;
  (bool, String, String, QuietHours)? _configuration;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(
      onResume: () {
        if (_configuration case final configuration?) _sync(configuration);
      },
    );
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  Future<void> _sync((bool, String, String, QuietHours) configuration) async {
    final (enabled, language, muted, quiet) = configuration;
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) return;
    try {
      await _channel.invokeMethod<void>('configure', {
        'enabled': enabled,
        'language': language,
        'muted': [...muted.split(',').where((id) => id.isNotEmpty)],
        'quietStart': quiet.start,
        'quietEnd': quiet.end,
      });
    } on PlatformException {
      // The Android service will be retried on resume.
    } on MissingPluginException {
      // Settings and widget tests run without the native Android receiver.
    }
  }

  @override
  Widget build(BuildContext context) {
    final configuration = (
      ref.watch(contentNewsProvider),
      Localizations.localeOf(context).languageCode,
      ref.watch(contentNewsMutedProvider).join(','),
      widget.quiet,
    );
    if (_configuration != configuration) {
      _configuration = configuration;
      _sync(configuration);
    }
    return widget.child;
  }
}

class ContentNewsTile extends ConsumerWidget {
  const ContentNewsTile({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final enabled = ref.watch(contentNewsProvider);
    final muted = ref.watch(contentNewsMutedProvider);
    final main = SwitchListTile(
      title: Text(ar ? 'أخبار المحتوى' : 'Content news'),
      subtitle: Text(
        ar
            ? 'إشعارات المواسم والحلقات والميزات الجديدة'
            : 'Notifications for new seasons, episodes and features',
      ),
      value: enabled,
      onChanged: (enabled) async {
        try {
          if (enabled &&
              !kIsWeb &&
              defaultTargetPlatform == TargetPlatform.android) {
            await _channel.invokeMethod<void>('permission');
          }
          await ref.read(contentNewsProvider.notifier).set(enabled);
        } on PlatformException {
          // Android notification access remains editable in device settings.
        } on MissingPluginException {
          await ref.read(contentNewsProvider.notifier).set(enabled);
        }
      },
    );
    if (!enabled) return main;
    return Column(
      children: [
        main,
        for (final MapEntry(key: id, value: name)
            in contentNewsCategories.entries)
          SwitchListTile(
            key: ValueKey('content-news-$id'),
            dense: true,
            contentPadding: const EdgeInsetsDirectional.only(
              start: 32,
              end: 16,
            ),
            title: Text(ar ? name.ar : name.en),
            value: !muted.contains(id),
            onChanged: (on) =>
                ref.read(contentNewsMutedProvider.notifier).set(id, muted: !on),
          ),
      ],
    );
  }
}
