import 'dart:async';
import 'dart:typed_data';

import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../core/config/campaign_schedule.dart';
import '../core/config/m3_campaign.dart';
import '../core/config/m3_config.dart';
import '../core/config/m3_config_controller.dart';
import '../core/config/m3_design.dart';
import '../core/theme/brand_season.dart';
import '../features/settings/application/settings_controller.dart';
import 'preview_asks.dart';

/// Today by this device's own clock. It changes at midnight, and when the app
/// comes back after the date moved without it (sleep, travel, a changed clock).
final localDayProvider = Provider<DateTime>((ref) {
  final now = DateTime.now();
  final today = DateTime(now.year, now.month, now.day);
  final timer = Timer(
    DateTime(now.year, now.month, now.day + 1).difference(now),
    ref.invalidateSelf,
  );
  final life = AppLifecycleListener(
    onResume: () {
      final at = DateTime.now();
      if (DateTime(at.year, at.month, at.day) != today) ref.invalidateSelf();
    },
  );
  ref.onDispose(timer.cancel);
  ref.onDispose(life.dispose);
  return today;
});

/// What the owner asked the private preview to imagine: another day
/// (`m3_day=2027-02-08`), another hour (`m3_time=21:00`) and a reader without
/// decorations (`m3_season=off`).
/// Outside a private preview it is never read.
final previewAddressProvider = Provider<Uri>((_) => Uri.base);

/// The clock the conditions of a screen are read by: this device's own, or the
/// one a private preview was asked to imagine.
DateTime layoutNow(WidgetRef ref, DateTime now) {
  if (!ref.watch(m3ConfigControllerProvider.select((c) => c.isPreview))) {
    return now;
  }
  final asked = ref.watch(previewAddressProvider).queryParameters;
  final day = DateTime.tryParse(asked['m3_day'] ?? '') ?? now;
  final time = RegExp(r'^([01]\d|2[0-3]):([0-5]\d)$')
      .firstMatch(asked['m3_time'] ?? '');
  return DateTime(
    day.year,
    day.month,
    day.day,
    time == null ? now.hour : int.parse(time[1]!),
    time == null ? now.minute : int.parse(time[2]!),
  );
}

/// The look of the day: a campaign, else a season the app has always had, else
/// the ordinary design.
class SeasonView {
  const SeasonView({
    required this.season,
    required this.runtime,
    required this.artwork,
    this.campaign,
    this.decorated = true,
  });

  final BrandSeason season;

  /// The verified configuration with the campaign laid over it.
  final M3RuntimeConfig runtime;
  final Map<String, Uint8List> artwork;
  final M3Campaign? campaign;

  /// False when the reader turned seasonal decorations off.
  final bool decorated;

  Map<String, Color>? colors({required bool dark}) => !decorated
      ? null
      : dark
      ? campaign?.darkColors
      : campaign?.lightColors;

  String greeting({required bool arabic}) => !decorated
      ? ''
      : (arabic ? campaign?.greetingAr : campaign?.greetingEn) ?? '';

  ImageProvider? garland({required bool dark}) =>
      _picture('garland', 'top-garland', dark);

  ImageProvider? background({required bool dark}) =>
      _picture('background', 'screen-background', dark);

  ImageProvider? _picture(String slot, String kind, bool dark) {
    if (!decorated) return null;
    return campaign?.artwork['$slot${dark ? 'Dark' : 'Light'}']?.image(
          artwork,
        ) ??
        // A missing picture falls back to the look the campaign starts from.
        (season == BrandSeason.regular
            ? null
            : AssetImage(season.asset(kind, dark: dark)));
  }

  static SeasonView of({
    required M3RuntimeConfig runtime,
    required Map<String, Uint8List> artwork,
    required DateTime day,
    required bool decorations,
  }) {
    final open = campaignOn([
      for (final campaign in runtime.campaigns)
        (id: campaign.id, priority: campaign.priority, window: campaign.window),
    ], day);
    if (open == null) {
      return SeasonView(
        season: decorations ? BrandSeason.on(day) : BrandSeason.regular,
        runtime: runtime,
        artwork: artwork,
        decorated: decorations,
      );
    }
    final campaign = runtime.campaigns.firstWhere((c) => c.id == open.id);
    final slots = <String, M3ArtworkRef>{};
    final bytes = <String, Uint8List>{};
    if (decorations) {
      for (final MapEntry(key: slot, value: picture)
          in campaign.artwork.entries) {
        if (!m3ArtworkSlots.contains(slot)) continue;
        if (picture.key == null) {
          slots[slot] = picture.ref;
        } else if (artwork[picture.key] case final held?) {
          // Until its bytes are here the ordinary picture stays.
          slots[slot] = picture.ref;
          bytes[slot] = held;
        }
      }
    }
    return SeasonView(
      season: decorations ? campaign.season : BrandSeason.regular,
      runtime: runtime.withCampaign(artwork: slots, layout: campaign.layout),
      artwork: bytes.isEmpty ? artwork : {...artwork, ...bytes},
      campaign: campaign,
      decorated: decorations,
    );
  }
}

final seasonViewProvider = Provider<SeasonView>((ref) {
  final config = ref.watch(m3ConfigControllerProvider);
  final runtime = ref.watch(m3RuntimeConfigProvider);
  var day = ref.watch(localDayProvider);
  var decorations = ref.watch(
    settingsControllerProvider.select((s) => s.seasonalDecorations),
  );
  if (config.isPreview) {
    final asked = ref.watch(previewAddressProvider).queryParameters;
    day = DateTime.tryParse(asked['m3_day'] ?? '') ?? day;
    if (asked['m3_season'] == 'off') decorations = false;
  }
  return SeasonView.of(
    runtime: runtime,
    artwork: ref.watch(previewAsksProvider).pictures
        ? config.artwork
        : const {},
    day: day,
    decorations: decorations,
  );
});
