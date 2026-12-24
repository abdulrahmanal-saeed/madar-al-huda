import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/storage/storage_providers.dart';

/// The reader's own size for a journey's lessons, on top of the phone's.
class JourneyTextScale extends Notifier<double> {
  static const key = 'journeys.textScale.v1';
  static const min = 0.8;
  static const max = 1.8;

  @override
  double build() {
    final saved = double.tryParse(
      ref.watch(keyValueStoreProvider).getString(key) ?? '',
    );
    return saved == null ? 1 : saved.clamp(min, max);
  }

  Future<void> set(double value) async {
    final next = value.clamp(min, max);
    state = next;
    await ref
        .read(keyValueStoreProvider)
        .setString(key, next.toStringAsFixed(2));
  }
}

final journeyTextScaleProvider = NotifierProvider<JourneyTextScale, double>(
  JourneyTextScale.new,
);
