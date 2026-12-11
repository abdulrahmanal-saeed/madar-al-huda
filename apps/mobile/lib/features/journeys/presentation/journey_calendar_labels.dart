import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/numbers.dart';
import '../application/journeys_catalog.dart';
import '../domain/journey_definition.dart';
import 'journey_sections.dart';

String _language(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

/// "غدًا", "بعد يومين", "بعد ٥ أيام", "بعد ١٢ يومًا"; "tomorrow",
/// "in 2 days".
String journeyInDays(BuildContext context, int days) {
  final language = _language(context);
  final number = decimalFormat(language).format(days);
  if (language != 'ar') {
    return days == 1 ? 'tomorrow' : 'in $number days';
  }
  return switch (days) {
    1 => 'غدًا',
    2 => 'بعد يومين',
    >= 3 && <= 10 => 'بعد $number أيام',
    _ => 'بعد $number يومًا',
  };
}

String journeyEventName(BuildContext context, JourneyCalendarEvent event) =>
    switch (event) {
      JourneyCalendarEvent.ramadanStart => journeyCopy(
        context,
        'رمضان',
        'Ramadan',
      ),
      JourneyCalendarEvent.eidAlFitr => journeyCopy(context, 'العيد', 'Eid'),
      JourneyCalendarEvent.dhulHijjahStart => journeyCopy(
        context,
        'ذو الحجة',
        'Dhul Hijjah',
      ),
    };

/// The short Home badge before a calendar journey's first day: "بعد ١٢
/// يومًا", "غدًا".
String? journeyCountdownBadge(BuildContext context, JourneySummary summary) {
  final days = summary.calendar?.daysUntil;
  if (days == null) return null;
  final text = journeyInDays(context, days);
  return _language(context) == 'ar'
      ? text
      : '${text[0].toUpperCase()}${text.substring(1)}';
}

/// Where a calendar journey stands today, in a line: "تبدأ الرحلة بعد ١٢
/// يومًا", "رمضان بعد ٥ أيام", "اليوم ٥ من رمضان", "يوم العيد".
String? journeyCalendarLine(BuildContext context, JourneySummary summary) {
  final status = summary.calendar;
  if (status == null) return null;
  final language = _language(context);
  final number = decimalFormat(language).format;
  if (status.daysUntil case final days?) {
    return journeyCopy(
      context,
      'تبدأ الرحلة ${journeyInDays(context, days)}',
      'Starts ${journeyInDays(context, days)}',
    );
  }
  if (status.phase?.title case final title?) {
    final text = title.of(language).trim();
    if (text.isNotEmpty) return text;
  }
  final event = status.event;
  final offset = status.dayOffset;
  if (event == null || offset == null) return null;
  final name = journeyEventName(context, event);
  if (offset < 0) {
    final when = journeyInDays(context, -offset);
    return journeyCopy(context, '$name $when', '$name ${when.trim()}');
  }
  final day = number(offset + 1);
  return switch (event) {
    JourneyCalendarEvent.eidAlFitr when offset == 0 => journeyCopy(
      context,
      'يوم العيد',
      'Eid day',
    ),
    JourneyCalendarEvent.eidAlFitr => journeyCopy(
      context,
      'العيد، اليوم $day',
      'Eid, day $day',
    ),
    JourneyCalendarEvent.ramadanStart => journeyCopy(
      context,
      'اليوم $day من رمضان',
      'Day $day of Ramadan',
    ),
    JourneyCalendarEvent.dhulHijjahStart => journeyCopy(
      context,
      'اليوم $day من ذي الحجة',
      'Day $day of Dhul Hijjah',
    ),
  };
}

/// A phase's heading: its own title, or one read from where its sessions
/// sit on the calendar ("قبل رمضان", "رمضان", "العيد وما بعده").
String journeyPhaseTitle(BuildContext context, JourneyPhase phase, int index) {
  final language = _language(context);
  if (phase.title case final title?) {
    final text = title.of(language).trim();
    if (text.isNotEmpty) return text;
  }
  final anchor = phase.sessions.firstOrNull?.anchor;
  if (anchor != null) {
    final name = journeyEventName(context, anchor.event);
    return switch (anchor.event) {
      JourneyCalendarEvent.eidAlFitr => journeyCopy(
        context,
        'العيد وما بعده',
        'Eid and after',
      ),
      _ when anchor.offsetDays < 0 => journeyCopy(
        context,
        'قبل $name',
        'Before $name',
      ),
      _ => name,
    };
  }
  final number = decimalFormat(language).format(index + 1);
  return journeyCopy(context, 'المرحلة $number', 'Stage $number');
}

/// A session's day, as "الأحد ٨ فبراير" or "Sunday, February 8".
String journeyDayLabel(BuildContext context, DateTime day) {
  final language = _language(context);
  final format = DateFormat.MMMMEEEEd(numberLocale(language));
  return format.format(DateTime(day.year, day.month, day.day));
}
