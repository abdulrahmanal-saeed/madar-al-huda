import 'dart:math' as math;

import '../../../core/localization/civil_hijri_date.dart';
import 'journey_calendar.dart';
import 'journey_definition.dart';
import 'journey_enrollment.dart';
import 'journey_pacing.dart';

/// Where one session stands today.
enum JourneySlotState {
  done,

  /// Asked for today: the day's share of a paced plan, or a dated session
  /// whose day is today.
  due,

  /// Available but not asked for today: reading ahead, an optional session,
  /// or a dated session from an earlier day that can still be caught up.
  open,

  /// Not yet: a later share of a paced plan or a dated session whose time
  /// has not come.
  upcoming,

  /// Waits for an earlier session the definition names as a prerequisite.
  locked,

  /// Does not apply this year, such as a thirtieth day in a 29-day month.
  skipped,
}

/// One session placed in time.
class JourneySlot {
  const JourneySlot({
    required this.session,
    required this.phaseId,
    required this.state,
    this.day,
    this.opensAt,
    this.timeKnown = true,
    this.dateExpected = false,
    this.mayNotApply = false,
  });

  final JourneySession session;
  final String phaseId;
  final JourneySlotState state;

  /// The civil day of a dated session, as a UTC date.
  final DateTime? day;

  /// When a dated session opens.
  final DateTime? opensAt;

  /// False when [opensAt] needs sunset and no place is set, so the session
  /// opens at the start of its day instead.
  final bool timeKnown;

  /// The date comes from the civil calendar and moon sighting can move it.
  final bool dateExpected;

  /// The session's condition depends on a month length that is not
  /// confirmed yet.
  final bool mayNotApply;

  String get id => session.id;
}

/// The sessions of one enrollment placed in time.
class JourneySchedule {
  const JourneySchedule({
    required this.definition,
    required this.slots,
    this.hijriYear,
  });

  final JourneyDefinition definition;
  final List<JourneySlot> slots;

  /// The Hijri year a calendar journey runs in, or null for a self-paced
  /// journey and when no year could be placed.
  final int? hijriYear;

  /// Sessions that count toward finishing: the definition's required ones
  /// and the conditional ones that apply this year.
  List<String> get requiredIds => [
    for (final slot in slots)
      if (!slot.session.optional && slot.state != JourneySlotState.skipped)
        slot.id,
  ];

  bool get isComplete {
    final done = {
      for (final slot in slots)
        if (slot.state == JourneySlotState.done) slot.id,
    };
    return requiredIds.every(done.contains);
  }

  List<JourneySlot> get due => [
    for (final slot in slots)
      if (slot.state == JourneySlotState.due) slot,
  ];

  /// Dated sessions from earlier days that are still open. Shown gently:
  /// the learner may catch up, and nothing counts them as failures.
  List<JourneySlot> catchUp(DateTime now) => [
    for (final slot in slots)
      if (slot.state == JourneySlotState.open &&
          slot.day != null &&
          slot.day!.isBefore(journeyDay(now)))
        slot,
  ];

  JourneySlot? slot(String id) =>
      slots.where((slot) => slot.id == id).firstOrNull;

  /// Places the sessions of [definition] for [enrollment] at [now].
  ///
  /// [maghribOn] gives sunset for a civil day where the learner's place is
  /// known. Without it, sessions that open at sunset open at the start of
  /// their day, never earlier than they should.
  static JourneySchedule build(
    JourneyDefinition definition,
    JourneyEnrollment enrollment, {
    required DateTime now,
    JourneyCalendar calendar = const JourneyCalendar(),
    DateTime? Function(DateTime day)? maghribOn,
  }) {
    final plan = definition.plan(enrollment.planId) ?? definition.plans.first;
    return plan.strategy.usesCalendar
        ? _calendar(definition, enrollment, plan, now, calendar, maghribOn)
        : _paced(definition, enrollment, plan, now);
  }

  static JourneySchedule _paced(
    JourneyDefinition definition,
    JourneyEnrollment enrollment,
    JourneyPlanOption plan,
    DateTime now,
  ) {
    final completed = enrollment.completedSessions;
    final pacing = enrollment.pacing(definition, now);
    // How many more required sessions today asks for. A sequential plan
    // asks for the next one; a paused journey asks for none.
    var dueLeft = switch (plan.strategy) {
      _ when enrollment.paused != null => 0,
      JourneyScheduleStrategy.sequential => 1,
      _ when enrollment.started == null => 1,
      _ => math.max(0, pacing.dailyQuota(now) - pacing.completedToday),
    };
    // One more session past today's share stays open for reading ahead.
    var aheadLeft = enrollment.paused == null ? 1 : 0;
    final slots = <JourneySlot>[];
    for (final phase in definition.phases) {
      for (final session in phase.sessions) {
        final JourneySlotState state;
        if (completed.contains(session.id)) {
          state = JourneySlotState.done;
        } else if (!session.prerequisites.every(completed.contains)) {
          state = JourneySlotState.locked;
        } else if (session.optional) {
          state = JourneySlotState.open;
        } else if (dueLeft > 0) {
          dueLeft--;
          state = JourneySlotState.due;
        } else if (plan.open) {
          state = JourneySlotState.open;
        } else if (aheadLeft > 0 &&
            plan.strategy != JourneyScheduleStrategy.sequential) {
          aheadLeft--;
          state = JourneySlotState.open;
        } else {
          state = JourneySlotState.upcoming;
        }
        slots.add(
          JourneySlot(session: session, phaseId: phase.id, state: state),
        );
      }
    }
    return JourneySchedule(
      definition: definition,
      slots: List.unmodifiable(slots),
    );
  }

  static JourneySchedule _calendar(
    JourneyDefinition definition,
    JourneyEnrollment enrollment,
    JourneyPlanOption plan,
    DateTime now,
    JourneyCalendar calendar,
    DateTime? Function(DateTime day)? maghribOn,
  ) {
    final today = journeyDay(now);
    final year = plan.hijriYear ?? _nearestYear(definition, calendar, today);
    final placed = year == null
        ? null
        : _place(definition, calendar, year, maghribOn);
    if (placed == null) {
      return JourneySchedule(
        definition: definition,
        slots: [
          for (final phase in definition.phases)
            for (final session in phase.sessions)
              JourneySlot(
                session: session,
                phaseId: phase.id,
                state: JourneySlotState.upcoming,
              ),
        ],
      );
    }
    // Progress counts for this year's run only, so the same journey can be
    // taken again next Ramadan without last year's ticks.
    final windowStart = placed
        .map((slot) => slot.day!)
        .reduce((a, b) => a.isBefore(b) ? a : b);
    final completed = {
      for (final entry in enrollment.sessions.entries)
        if (entry.value.completed &&
            (entry.value.completedOn == null ||
                !entry.value.completedOn!.isBefore(
                  windowStart.subtract(const Duration(days: 1)),
                )))
          entry.key,
    };
    final slots = <JourneySlot>[];
    for (final slot in placed) {
      final JourneySlotState state;
      if (slot.state == JourneySlotState.skipped) {
        state = JourneySlotState.skipped;
      } else if (completed.contains(slot.id)) {
        state = JourneySlotState.done;
      } else if (!slot.session.prerequisites.every(completed.contains)) {
        state = JourneySlotState.locked;
      } else if (now.isBefore(slot.opensAt!)) {
        state = JourneySlotState.upcoming;
      } else if (slot.day == today ||
          // An eve session opens the evening before its day.
          (slot.day!.isAfter(today) &&
              slot.session.anchor?.unlock == JourneyUnlock.eve)) {
        state = JourneySlotState.due;
      } else {
        state = JourneySlotState.open;
      }
      slots.add(
        JourneySlot(
          session: slot.session,
          phaseId: slot.phaseId,
          state: state,
          day: slot.day,
          opensAt: slot.opensAt,
          timeKnown: slot.timeKnown,
          dateExpected: slot.dateExpected,
          mayNotApply: slot.mayNotApply,
        ),
      );
    }
    return JourneySchedule(
      definition: definition,
      slots: List.unmodifiable(slots),
      hijriYear: year,
    );
  }

  /// The earliest year whose last dated session has not passed.
  static int? _nearestYear(
    JourneyDefinition definition,
    JourneyCalendar calendar,
    DateTime today,
  ) {
    final current = civilHijri(today)?.year;
    if (current == null) return null;
    for (final year in [current - 1, current, current + 1]) {
      final placed = _place(definition, calendar, year, null);
      if (placed == null) continue;
      final last = placed
          .where((slot) => slot.state != JourneySlotState.skipped)
          .map((slot) => slot.day!)
          .fold<DateTime?>(
            null,
            (latest, day) =>
                latest == null || day.isAfter(latest) ? day : latest,
          );
      if (last != null && !last.isBefore(today)) return year;
    }
    return null;
  }

  /// Dates and opening times for every session in [year], with skipped
  /// conditional sessions marked; states other than skipped are left as
  /// upcoming for the caller to settle.
  static List<JourneySlot>? _place(
    JourneyDefinition definition,
    JourneyCalendar calendar,
    int year,
    DateTime? Function(DateTime day)? maghribOn,
  ) {
    final slots = <JourneySlot>[];
    for (final phase in definition.phases) {
      for (final session in phase.sessions) {
        final anchor = session.anchor;
        if (anchor == null) return null;
        final dates = calendar.month(year, anchor.event.month);
        final eventDay = calendar.eventDay(anchor.event, year);
        if (dates == null || eventDay == null) return null;
        final day = eventDay.add(Duration(days: anchor.offsetDays));
        final sunsetDay = switch (anchor.unlock) {
          JourneyUnlock.dayStart => null,
          JourneyUnlock.eve => day.subtract(const Duration(days: 1)),
          JourneyUnlock.maghrib => day,
        };
        final sunset = sunsetDay == null ? null : maghribOn?.call(sunsetDay);
        final opensAt = sunset ?? DateTime(day.year, day.month, day.day);
        final applies = switch (anchor.condition) {
          null => true,
          JourneyCondition.monthHas30Days => dates.length == 30,
        };
        slots.add(
          JourneySlot(
            session: session,
            phaseId: phase.id,
            state: applies
                ? JourneySlotState.upcoming
                : JourneySlotState.skipped,
            day: day,
            opensAt: opensAt,
            timeKnown: sunsetDay == null || sunset != null,
            dateExpected: switch (anchor.event) {
              JourneyCalendarEvent.eidAlFitr => !dates.lengthConfirmed,
              JourneyCalendarEvent.ramadanStart ||
              JourneyCalendarEvent.dhulHijjahStart =>
                dates.source == JourneyDateSource.expected,
            },
            mayNotApply: anchor.condition != null && !dates.lengthConfirmed,
          ),
        );
      }
    }
    return slots;
  }
}
