import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/storage/storage_providers.dart';
import '../../worship/application/worship_location.dart';

/// Travel mode is only ever switched by the user. It keeps the home place so
/// both timetables can be shown; no position is followed.
class TravelMode {
  const TravelMode({this.on = false, this.home});

  final bool on;
  final WorshipPlace? home;
}

final travelModeProvider = NotifierProvider<TravelModeController, TravelMode>(
  TravelModeController.new,
);

class TravelModeController extends Notifier<TravelMode> {
  static const key = 'worship.travel.v1';

  @override
  TravelMode build() {
    try {
      final data = jsonDecode(
        ref.watch(keyValueStoreProvider).getString(key) ?? '{}',
      );
      if (data is! Map<String, dynamic>) return const TravelMode();
      return TravelMode(
        on: data['on'] == true,
        home: WorshipPlace.fromJson(data['home']),
      );
    } on Object {
      return const TravelMode();
    }
  }

  Future<void> _save(TravelMode next) async {
    await ref
        .read(keyValueStoreProvider)
        .setString(
          key,
          jsonEncode({'on': next.on, 'home': ?next.home?.toJson()}),
        );
    state = next;
  }

  /// Starting a journey remembers the place prayer times are shown for now as
  /// home, unless one is already kept.
  Future<void> set({required bool on}) => _save(
    TravelMode(
      on: on,
      home: on ? state.home ?? ref.read(worshipLocationProvider).place : null,
    ),
  );

  Future<void> setHome(WorshipPlace home) =>
      _save(TravelMode(on: state.on, home: home));
}
