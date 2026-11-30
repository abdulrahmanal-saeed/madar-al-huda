import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/storage/storage_providers.dart';

/// How remembrances and supplications are shown: one card at a time with
/// next and previous, or all of them in one scrolling list.
enum AdhkarLayout { cards, list }

/// Each kind of page keeps its own choice, and opens as it always has until
/// the user changes it: the adhkar reader as cards, the duas as a list.
enum AdhkarLayoutScope {
  adhkar('adhkar.layout.v1', AdhkarLayout.cards),
  duas('duas.layout.v1', AdhkarLayout.list);

  const AdhkarLayoutScope(this.key, this.fallback);
  final String key;
  final AdhkarLayout fallback;
}

final adhkarLayoutProvider =
    NotifierProvider.family<
      AdhkarLayoutChoice,
      AdhkarLayout,
      AdhkarLayoutScope
    >(AdhkarLayoutChoice.new);

class AdhkarLayoutChoice extends Notifier<AdhkarLayout> {
  AdhkarLayoutChoice(this.scope);

  final AdhkarLayoutScope scope;

  @override
  AdhkarLayout build() {
    final saved = ref.watch(keyValueStoreProvider).getString(scope.key);
    return AdhkarLayout.values.where((v) => v.name == saved).firstOrNull ??
        scope.fallback;
  }

  Future<void> toggle() async {
    final next = state == AdhkarLayout.cards
        ? AdhkarLayout.list
        : AdhkarLayout.cards;
    state = next;
    await ref.read(keyValueStoreProvider).setString(scope.key, next.name);
  }
}
