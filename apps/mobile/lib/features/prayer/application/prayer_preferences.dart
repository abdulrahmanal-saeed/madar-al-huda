import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/storage/storage_providers.dart';
import '../../worship/application/worship_location.dart';
import '../domain/iqama.dart';
import '../domain/prayer_schedule.dart';

/// The user's own adhan-to-iqama gaps, per prayer. Prayers left out follow
/// the country's defaults ([IqamaOffsets.forCountry]).
final iqamaOverridesProvider =
    NotifierProvider<IqamaOverrides, Map<PrayerSlot, int>>(IqamaOverrides.new);

class IqamaOverrides extends Notifier<Map<PrayerSlot, int>> {
  static const key = 'worship.iqama.v1';

  @override
  Map<PrayerSlot, int> build() =>
      decodeIqamaOverrides(ref.watch(keyValueStoreProvider).getString(key));

  Future<void> set(PrayerSlot slot, int minutes) async {
    final next = {...state, slot: minutes.clamp(0, maxIqamaMinutes)};
    await ref
        .read(keyValueStoreProvider)
        .setString(key, encodeIqamaOverrides(next));
    state = next;
  }

  /// Back to the country's defaults.
  Future<void> reset() async {
    await ref.read(keyValueStoreProvider).remove(key);
    state = const {};
  }
}

/// The adhan-to-iqama gaps in effect: the country's, with the user's changes.
final iqamaOffsetsProvider = Provider<IqamaOffsets>((ref) {
  final country = ref.watch(
    worshipLocationProvider.select((l) => l.place?.country ?? ''),
  );
  return IqamaOffsets.forCountry(country)
      .merge(ref.watch(iqamaOverridesProvider));
});

final hanafiAsrProvider = NotifierProvider<HanafiAsr, bool>(HanafiAsr.new);

class HanafiAsr extends Notifier<bool> {
  static const key = 'worship.hanafiAsr';

  @override
  bool build() => ref.watch(keyValueStoreProvider).getBool(key) ?? false;

  Future<void> select(bool value) async {
    await ref.read(keyValueStoreProvider).setBool(key, value: value);
    state = value;
  }
}
