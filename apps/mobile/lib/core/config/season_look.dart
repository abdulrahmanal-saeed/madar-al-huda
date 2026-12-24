import 'campaign_schedule.dart';
import 'm3_config.dart';
import 'm3_parse.dart';

/// The launcher icon and the widget look the owner chose for a campaign
/// (M7-07, schema 3). Both are drawings inside this build: the server only
/// names one.
typedef SeasonLook = ({String icon, String widgets});

const originalLook = 'original';

/// The drawings of this build; `SeasonLookRules.kt` holds the same names.
const seasonLookNames = {originalLook, 'ramadan', 'eid', 'hajj'};

/// A name this build does not draw stays the original.
Map<String, SeasonLook> m3ParseLooks(Object? value) {
  final raw = m3Array(value, 'Season looks');
  if (raw.length > 8) throw const FormatException('Too many season looks');
  final out = <String, SeasonLook>{};
  for (final item in raw) {
    final map = m3Object(item, 'Season look');
    m3ExactKeys(map, const {'campaign', 'icon', 'widgets'}, 'Season look');
    final campaign = m3String(map['campaign'], 'Season look', maxBytes: 48);
    if (out.containsKey(campaign)) {
      throw const FormatException('Season look is repeated');
    }
    String known(String key) {
      final name = m3String(map[key], 'Season look', maxBytes: 48);
      return seasonLookNames.contains(name) ? name : originalLook;
    }

    out[campaign] = (icon: known('icon'), widgets: known('widgets'));
  }
  return Map.unmodifiable(out);
}

/// Days `yyyy-MM-dd`, both included, that share a look.
typedef SeasonLookRun = ({String from, String to, String icon, String widgets});

/// The coming days that are not the original, worked out ahead so that the
/// phone can open and close them at its own midnight while the app is closed.
/// The campaign of a day is the one its pictures come from.
List<SeasonLookRun> seasonLookRuns(
  M3RuntimeConfig runtime,
  DateTime today, {
  int days = 400,
}) {
  if (runtime.looks.isEmpty) return const [];
  final campaigns = [
    for (final campaign in runtime.campaigns)
      (id: campaign.id, priority: campaign.priority, window: campaign.window),
  ];
  final runs = <SeasonLookRun>[];
  SeasonLook? before;
  for (var ahead = 0; ahead < days; ahead++) {
    final day = DateTime(today.year, today.month, today.day + ahead);
    final open = campaignOn(campaigns, day);
    var look = open == null ? null : runtime.looks[open.id];
    if (look == (icon: originalLook, widgets: originalLook)) look = null;
    if (look != null) {
      final at = dayKey(day);
      if (look == before) {
        runs.add((
          from: runs.removeLast().from,
          to: at,
          icon: look.icon,
          widgets: look.widgets,
        ));
      } else {
        runs.add((from: at, to: at, icon: look.icon, widgets: look.widgets));
      }
    }
    before = look;
  }
  return runs;
}
