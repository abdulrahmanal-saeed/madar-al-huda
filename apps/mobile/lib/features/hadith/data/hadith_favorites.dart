import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/storage/storage_providers.dart';
import 'hadith_repository.dart';
import 'local/hadith_user_store.dart';

final hadithFavoritesProvider = NotifierProvider<HadithFavorites, Set<String>>(
  HadithFavorites.new,
);

/// Favorite HadeethEnc hadiths.
///
/// [key] stays the source of truth for these ids, so builds before the
/// offline encyclopedia keep seeing the same favorites. Each change is also
/// copied to the device's hadith database under the record's stable id.
class HadithFavorites extends Notifier<Set<String>> {
  static const key = 'hadith.favorites.v1';
  static final _id = RegExp(r'^[0-9]+$');
  Future<void> _writes = Future.value();

  /// The ids stored under [key]; anything malformed is ignored.
  static Set<String> parse(String? value) =>
      (value ?? '').split(',').where(_id.hasMatch).toSet();

  @override
  Set<String> build() => parse(ref.watch(keyValueStoreProvider).getString(key));

  Future<void> toggle(String id) {
    if (!_id.hasMatch(id)) throw ArgumentError.value(id, 'id');
    final write = _writes.then((_) async {
      final favorites = {...state};
      final added = !favorites.remove(id);
      if (added) favorites.add(id);
      await ref.read(keyValueStoreProvider).setString(key, favorites.join(','));
      state = favorites;
      unawaited(_mirror(id, favorite: added));
    });
    _writes = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }

  /// Best effort: a missed copy is repaired from [key] on the next start.
  Future<void> _mirror(String id, {required bool favorite}) async {
    try {
      final local = await ref.read(hadithLocalProvider.future);
      await local?.user.setFavorite(hadeethEncStableId(id), value: favorite);
    } on Object {
      // The preference above already holds the change.
    }
  }
}
