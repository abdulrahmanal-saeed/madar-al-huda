/// The library cards that fill the Today and Adhkar cards between
/// remembrance times, as set on the dashboard («بطاقات المكتبة», feed
/// `app.promo`). Without one, every kind shows in the default order.
enum PromoKind { name, story, fiqh, article, series, radio }

/// Pages a custom card may open.
const promoRoutes = {
  'quran',
  'adhkar',
  'library',
  'fiqh',
  'articles',
  'stories',
  'names',
  'hadith',
  'prayer',
};

/// One kind of card. A series slot names its library [section] (one card
/// per section); without one it stands for every section. [pin] is the
/// item shown instead of the daily pick (for a series, a season id).
typedef PromoSlot = ({PromoKind kind, String? pin, String? section});

/// A card written on the dashboard.
class CustomPromo {
  const CustomPromo({
    required this.ar,
    required this.en,
    required this.subtitleAr,
    required this.subtitleEn,
    required this.tone,
    required this.icon,
    this.route,
    this.section,
    this.link,
  });

  final String ar;
  final String en;
  final String subtitleAr;
  final String subtitleEn;

  /// 0–3: one of the brand colour pairs.
  final int tone;
  final String icon;

  /// One of [promoRoutes]; or [section], a library section id; or [link].
  final String? route;
  final String? section;
  final Uri? link;

  String title(String language) => language == 'ar' ? ar : en;
  String subtitle(String language) =>
      language == 'ar' ? subtitleAr : subtitleEn;
}

class LibraryPromo {
  const LibraryPromo({
    this.enabled = true,
    this.seconds = 3,
    this.slots = defaultSlots,
    this.custom = const [],
  });

  static const defaultSlots = <PromoSlot>[
    (kind: PromoKind.name, pin: null, section: null),
    (kind: PromoKind.story, pin: null, section: null),
    (kind: PromoKind.fiqh, pin: null, section: null),
    (kind: PromoKind.article, pin: null, section: null),
    (kind: PromoKind.series, pin: null, section: null),
    (kind: PromoKind.radio, pin: null, section: null),
  ];

  final bool enabled;

  /// How long each card stays, 2–10 seconds.
  final int seconds;

  /// The kinds shown, in order, each optionally pinned to one item id.
  final List<PromoSlot> slots;
  final List<CustomPromo> custom;

  static String? _text(Object? value, int max) {
    if (value is! String) return null;
    final text = value.trim();
    return text.isEmpty || text.length > max ? null : text;
  }

  /// Reads `app.promo`; anything malformed falls back to the defaults, and
  /// a malformed custom card is skipped rather than shown half-filled.
  factory LibraryPromo.fromJson(Object? raw, DateTime today) {
    if (raw is! Map) return const LibraryPromo();
    final seconds = raw['seconds'];
    final rawSlots = raw['slots'];
    final slots = <PromoSlot>[];
    if (rawSlots is List) {
      final seen = <String>{};
      final id = RegExp(r'^[A-Za-z0-9_.:-]{1,120}$');
      for (final row in rawSlots) {
        if (row is! Map) continue;
        final kind = PromoKind.values
            .where((kind) => kind.name == row['kind'])
            .firstOrNull;
        if (kind == null) continue;
        final rawSection = row['section'];
        final section =
            kind == PromoKind.series &&
                rawSection is String &&
                RegExp(r'^[a-z0-9-]{1,64}$').hasMatch(rawSection)
            ? rawSection
            : null;
        if (!seen.add('${kind.name}/${section ?? ''}')) continue;
        final pin = row['pin'];
        slots.add((
          kind: kind,
          pin: pin is String && id.hasMatch(pin) ? pin : null,
          section: section,
        ));
      }
    }
    final custom = <CustomPromo>[];
    final rawCustom = raw['custom'];
    if (rawCustom is List) {
      final day = DateTime(today.year, today.month, today.day);
      for (final row in rawCustom.take(6)) {
        if (row is! Map) continue;
        final until = DateTime.tryParse('${row['until'] ?? ''}');
        if (until != null && day.isAfter(until)) continue;
        final ar = _text(row['ar'], 80);
        if (ar == null) continue;
        final route = row['route'];
        final section = row['section'];
        final link = Uri.tryParse('${row['link'] ?? ''}');
        final validLink =
            link != null &&
            link.scheme == 'https' &&
            link.host.isNotEmpty &&
            link.userInfo.isEmpty;
        final validRoute = route is String && promoRoutes.contains(route);
        final validSection =
            section is String && RegExp(r'^[a-z0-9-]{1,64}$').hasMatch(section);
        if (!validRoute && !validSection && !validLink) continue;
        final tone = row['tone'];
        final icon = row['icon'];
        custom.add(
          CustomPromo(
            ar: ar,
            en: _text(row['en'], 80) ?? ar,
            subtitleAr: _text(row['subtitle_ar'], 160) ?? '',
            subtitleEn:
                _text(row['subtitle_en'], 160) ??
                _text(row['subtitle_ar'], 160) ??
                '',
            tone: tone is int && tone >= 0 && tone <= 3 ? tone : 0,
            icon: icon is String ? icon : 'star',
            route: validRoute ? route : null,
            section: !validRoute && validSection ? section : null,
            link: !validRoute && !validSection && validLink ? link : null,
          ),
        );
      }
    }
    return LibraryPromo(
      enabled: raw['enabled'] != false,
      seconds: seconds is int && seconds >= 2 && seconds <= 10 ? seconds : 3,
      slots: rawSlots is List ? List.unmodifiable(slots) : defaultSlots,
      custom: List.unmodifiable(custom),
    );
  }
}
