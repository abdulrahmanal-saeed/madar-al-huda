import 'package:material_ui/material_ui.dart';

import '../theme/app_look.dart';
import 'm3_campaign.dart';
import 'm3_layout.dart';
import 'm3_parse.dart';

/// The look of the app's own parts and the few words the owner may change
/// (M5-07, schema 2). The rules are the ones of
/// `hosting/admin/design-style.php`, and both sides read
/// `test/core/config/style_cases.json`.
///
/// The backgrounds a screen may have, with how much of its colour lies over
/// the picture.
const _veils = {'strong': .94, 'medium': .88, 'soft': .8};

/// Decorative places only. Official marks and verses have no place here.
enum M3Decoration { welcome, empty, problem }

/// Words the owner may say differently. What is not named here cannot be
/// changed from outside: consent, permissions, warnings and religious text.
enum AppWord {
  appName(30),
  welcomeTitle(60),
  welcomeBody(240),
  setupTitle(60),
  splashWelcome(60),
  loading(40),
  emptyText(120),
  problemText(120),
  retry(24);

  const AppWord(this.max);

  /// In characters.
  final int max;
}

class M3PicturePair {
  const M3PicturePair(this.light, this.dark, {this.veil = 1});

  final M3CampaignPicture light;
  final M3CampaignPicture dark;

  /// The share of the page's colour over the picture.
  final double veil;

  M3CampaignPicture on(Brightness brightness) =>
      brightness == Brightness.dark ? dark : light;
}

class M3Style {
  const M3Style({
    this.look = const AppLook(),
    this.backgrounds = const {},
    this.pictures = const {},
  });

  final AppLook look;
  final Map<M3Screen, M3PicturePair> backgrounds;
  final Map<M3Decoration, M3PicturePair> pictures;

  Iterable<M3CampaignPicture> get all => [
    for (final pair in [...backgrounds.values, ...pictures.values]) ...[
      pair.light,
      pair.dark,
    ],
  ];

  static M3Style parse(Object? value, M3PictureReader pictures) {
    if (value == null) return const M3Style();
    final map = m3Object(value, 'Style');
    m3ExactKeys(map, {
      ...appLookChoices.keys,
      'backgrounds',
      'pictures',
    }, 'Style');
    final chosen = <String, String>{};
    for (final MapEntry(:key, value: names) in appLookChoices.entries) {
      if (!names.contains(map[key])) {
        throw FormatException('Style has an unknown $key');
      }
      chosen[key] = map[key]! as String;
    }
    Map<T, M3PicturePair> read<T extends Enum>(String group, List<T> places) {
      final set = m3Object(map[group], 'Style $group');
      m3ExactKeys(set, {for (final p in places) p.name}, 'Style $group');
      final out = <T, M3PicturePair>{};
      for (final place in places) {
        if (set[place.name] == null) continue;
        final label = 'Style $group ${place.name}';
        final pair = m3Object(set[place.name], label);
        final behind = group == 'backgrounds';
        m3ExactKeys(pair, {'light', 'dark', if (behind) 'veil'}, label);
        final veil = behind ? _veils[pair['veil']] : 1.0;
        if (veil == null) throw FormatException('$label has an unknown veil');
        out[place] = M3PicturePair(
          pictures.read(pair['light'], '$label light'),
          pictures.read(pair['dark'], '$label dark'),
          veil: veil,
        );
      }
      return out;
    }

    return M3Style(
      look: AppLook(chosen),
      backgrounds: read('backgrounds', M3Screen.values),
      pictures: read('pictures', M3Decoration.values),
    );
  }
}

/// The changed words only, by language.
Map<AppWord, Map<String, String>> m3ParseWords(Object? value) {
  if (value == null) return const {};
  final map = m3Object(value, 'Words');
  if (map.isEmpty) throw const FormatException('Words are empty');
  final hidden = RegExp(
    '[\u0000-\u001F\u007F-\u009F\u200B\u202A-\u202E\u2028\u2029'
    '\u2066-\u2069\uFEFF]',
  );
  final known = AppWord.values.asNameMap();
  return {
    for (final MapEntry(:key, :value) in map.entries)
      known[key] ??
          (throw const FormatException('Words name an unknown place')): _word(
        known[key]!,
        value,
        hidden,
      ),
  };
}

Map<String, String> _word(AppWord id, Object? value, RegExp hidden) {
  final label = 'Words ${id.name}';
  final pair = m3Bilingual(value, label, id.max * 4);
  for (final text in pair.values) {
    if (text.runes.length > id.max) throw FormatException('$label is too long');
    if (hidden.hasMatch(text)) {
      throw FormatException('$label has a hidden character');
    }
  }
  return pair;
}
