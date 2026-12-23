import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/storage/storage_providers.dart';

final accountNameProvider = NotifierProvider<AccountName, String?>(
  AccountName.new,
);

/// The name the user goes by here: Google's at first, then whatever they
/// choose. Used in the greeting and offered on a certificate.
class AccountName extends Notifier<String?> {
  static const key = 'account.name.v1';
  static const maxLength = 60;

  @override
  String? build() => _clean(ref.watch(keyValueStoreProvider).getString(key));

  static String? _clean(String? value) {
    final name = value?.replaceAll(RegExp(r'\s+'), ' ').trim() ?? '';
    if (name.isEmpty) return null;
    final runes = name.runes;
    return runes.length <= maxLength
        ? name
        : String.fromCharCodes(runes.take(maxLength)).trim();
  }

  Future<void> save(String? value) async {
    final name = _clean(value);
    final store = ref.read(keyValueStoreProvider);
    name == null ? await store.remove(key) : await store.setString(key, name);
    state = name;
  }
}

/// First words that are only half a name: «عبد الرحمن», «Abu Bakr».
const _halves = {
  'عبد', 'أبو', 'ابو', 'أم', 'ام', 'أبي', 'ابن', 'بن', //
  'abd', 'abdul', 'abdel', 'abdal', 'abu', 'umm', 'um', 'ibn', 'bint',
};

/// The part of a full name to greet someone by.
String givenName(String name) {
  final words = name.split(' ');
  final both = words.length > 1 && _halves.contains(words.first.toLowerCase());
  return both ? '${words[0]} ${words[1]}' : words.first;
}
