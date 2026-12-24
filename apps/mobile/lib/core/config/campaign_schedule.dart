import '../localization/civil_hijri_date.dart';

/// When a campaign shows (M5-04, REQ-009). The device decides at its own
/// midnight from the civil Hijri calendar: no connection, no location and no
/// server clock. The rules are the ones of
/// `hosting/admin/campaign-schedule.php`; both are tested on the same cases.
sealed class CampaignWindow {
  const CampaignWindow();

  /// Null when the shape is not one this build knows: such a campaign never
  /// shows.
  static CampaignWindow? parse(Object? raw) {
    if (raw is! Map) return null;
    final (from, to) = (raw['from'], raw['to']);
    if (from is! String || to is! String) return null;
    switch (raw['type']) {
      case 'hijri':
        final day = RegExp(r'^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|30)$');
        final year = raw['year'];
        if (!day.hasMatch(from) || !day.hasMatch(to)) return null;
        if (year != null && (year is! int || year < 1400 || year > 1600)) {
          return null;
        }
        return HijriWindow(from, to, year as int?);
      case 'dates':
        if (!_isDay(from) || !_isDay(to) || to.compareTo(from) < 0) return null;
        return DatesWindow(from, to);
    }
    return null;
  }

  bool isOpen(DateTime date);
}

/// Hijri days `MM-dd`, both included, every year or in one Hijri year.
final class HijriWindow extends CampaignWindow {
  const HijriWindow(this.from, this.to, this.year);

  final String from;
  final String to;
  final int? year;

  @override
  bool isOpen(DateTime date) {
    final hijri = civilHijri(date);
    if (hijri == null) return false;
    final at = '${_two(hijri.month)}-${_two(hijri.day)}';
    final afterStart = at.compareTo(from) >= 0;
    final beforeEnd = at.compareTo(to) <= 0;
    final crosses = to.compareTo(from) < 0;
    if (!(crosses ? afterStart || beforeEnd : afterStart && beforeEnd)) {
      return false;
    }
    // One year means the year the window starts in.
    return year == null || year == hijri.year - (crosses && beforeEnd ? 1 : 0);
  }
}

/// Days `yyyy-MM-dd` of the device's own calendar, both included.
final class DatesWindow extends CampaignWindow {
  const DatesWindow(this.from, this.to);

  final String from;
  final String to;

  @override
  bool isOpen(DateTime date) {
    final at = dayKey(date);
    return at.compareTo(from) >= 0 && at.compareTo(to) <= 0;
  }
}

typedef ScheduledCampaign = ({String id, int priority, CampaignWindow window});

/// The campaign of [date]: the highest priority among the open ones, or null
/// for the ordinary design.
ScheduledCampaign? campaignOn(
  Iterable<ScheduledCampaign> campaigns,
  DateTime date,
) {
  ScheduledCampaign? best;
  for (final campaign in campaigns) {
    if (!campaign.window.isOpen(date)) continue;
    if (best == null ||
        campaign.priority > best.priority ||
        (campaign.priority == best.priority &&
            campaign.id.compareTo(best.id) < 0)) {
      best = campaign;
    }
  }
  return best;
}

bool _isDay(String text) {
  if (!RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(text)) return false;
  final day = DateTime.tryParse('${text}T00:00:00Z');
  return day != null && day.toIso8601String().startsWith(text);
}

/// `yyyy-MM-dd`, in ASCII digits whatever the language.
String dayKey(DateTime date) =>
    '${'${date.year}'.padLeft(4, '0')}-${_two(date.month)}-${_two(date.day)}';

String _two(int n) => '$n'.padLeft(2, '0');
