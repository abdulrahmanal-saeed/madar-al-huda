/// Shared, data-driven description of a spiritual journey.
///
/// A definition holds structure and references only: stable ids, ordered
/// phases and sessions, the content each session points to, how it is paced
/// and how it completes. It never carries religious text itself. Sessions
/// point to records that already exist in the app (Quran ranges, tafsir,
/// hadith, Academy lessons and so on) by canonical id, and those records keep
/// their own review and publication rules.
library;

/// Stable ids for journeys, phases, sessions and blocks.
final journeyIdPattern = RegExp(r'^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$');

bool isJourneyId(Object? value) =>
    value is String && journeyIdPattern.hasMatch(value);

/// Arabic and English wording for a label. Either may be empty while a
/// definition is a draft; [validate] reports it.
class JourneyText {
  const JourneyText({required this.ar, required this.en});

  final String ar;
  final String en;

  String of(String languageCode) => languageCode == 'ar' ? ar : en;

  static JourneyText? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final ar = raw['ar'];
    final en = raw['en'];
    if (ar is! String || en is! String) return null;
    return JourneyText(ar: ar, en: en);
  }

  Map<String, String> toJson() => {'ar': ar, 'en': en};
}

enum JourneyCategory {
  quran('quran'),
  season('season'),
  worship('worship'),
  learning('learning'),
  character('character');

  const JourneyCategory(this.id);
  final String id;
}

/// How sessions are given out over time. The calendar strategies are part
/// of the contract now so definitions can name them; their date rules are
/// added with the schedules work.
enum JourneyScheduleStrategy {
  /// One session after another, with no daily amount.
  sequential('sequential'),

  /// A chosen number of sessions a day over a known number of days.
  fixedDuration('fixed-duration'),

  /// The learner sets the daily amount and the finish moves with it.
  flexible('flexible'),

  /// Sessions tied to dates, such as the days before and in Ramadan.
  calendarAnchored('calendar-anchored'),

  /// A calendar journey that is offered again every year.
  recurringAnnual('recurring-annual'),

  /// Calendar sessions that only apply when a date condition holds, such
  /// as a thirtieth day of Ramadan.
  conditionalCalendar('conditional-calendar');

  const JourneyScheduleStrategy(this.id);
  final String id;

  bool get usesCalendar => switch (this) {
    calendarAnchored || recurringAnnual || conditionalCalendar => true,
    sequential || fixedDuration || flexible => false,
  };
}

/// A pacing choice offered to the learner, such as "four units a day".
class JourneyPlanOption {
  const JourneyPlanOption({
    required this.id,
    required this.strategy,
    this.perDay,
  });

  final String id;
  final JourneyScheduleStrategy strategy;

  /// Sessions a day for a fixed plan; null where the learner sets it.
  final int? perDay;

  static JourneyPlanOption? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final id = raw['id'];
    final strategy = _strategy(raw['strategy']);
    final perDay = raw['perDay'];
    if (!isJourneyId(id) || strategy == null) return null;
    if (perDay != null && (perDay is! int || perDay < 1)) return null;
    return JourneyPlanOption(
      id: id as String,
      strategy: strategy,
      perDay: perDay as int?,
    );
  }

  Map<String, Object?> toJson() => {
    'id': id,
    'strategy': strategy.id,
    if (perDay != null) 'perDay': perDay,
  };
}

/// What a content block points to. [kind] names the kind of record and [id]
/// its canonical id in that kind's own registry.
class JourneyContentReference {
  const JourneyContentReference({
    required this.kind,
    required this.id,
    this.revision,
  });

  /// Kinds that resolve through existing services. A kind outside this list
  /// is kept in the definition and reported, never guessed at.
  static const kinds = {
    'quran-range',
    'tafsir',
    'recitation',
    'hadith',
    'fiqh',
    'adhkar',
    'hisn',
    'dua',
    'names-of-allah',
    'article',
    'story',
    'seerah',
    'companion-story',
    'academy-lesson',
    'academy-activity',
    'academy-assessment',
    'journey-session',
    'tafsir-journey-unit',
    'media',
  };

  final String kind;
  final String id;

  /// The source revision the session was reviewed against, when known.
  final String? revision;

  bool get isKnownKind => kinds.contains(kind);

  static JourneyContentReference? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final kind = raw['kind'];
    final id = raw['id'];
    final revision = raw['revision'];
    if (kind is! String || kind.isEmpty || id is! String || id.isEmpty) {
      return null;
    }
    if (revision != null && revision is! String) return null;
    return JourneyContentReference(
      kind: kind,
      id: id,
      revision: revision as String?,
    );
  }

  Map<String, Object?> toJson() => {
    'kind': kind,
    'id': id,
    if (revision != null) 'revision': revision,
  };
}

/// One part of a session, rendered by the block type's renderer.
class JourneyContentBlock {
  const JourneyContentBlock({
    required this.id,
    required this.type,
    this.required = true,
    this.reference,
  });

  final String id;

  /// The renderer that shows the block, for example `quran-passage`,
  /// `tafsir`, `hadith`, `reflection` or `quiz`.
  final String type;
  final bool required;
  final JourneyContentReference? reference;

  static JourneyContentBlock? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final id = raw['id'];
    final type = raw['type'];
    final required = raw['required'] ?? true;
    final reference = raw['ref'];
    if (!isJourneyId(id) || type is! String || type.isEmpty) return null;
    if (required is! bool) return null;
    final parsed = reference == null
        ? null
        : JourneyContentReference.parse(reference);
    if (reference != null && parsed == null) return null;
    return JourneyContentBlock(
      id: id as String,
      type: type,
      required: required,
      reference: parsed,
    );
  }

  Map<String, Object?> toJson() => {
    'id': id,
    'type': type,
    if (!required) 'required': false,
    if (reference case final ref?) 'ref': ref.toJson(),
  };
}

class JourneySession {
  const JourneySession({
    required this.id,
    this.title,
    this.minutes,
    this.optional = false,
    this.prerequisites = const [],
    this.blocks = const [],
  });

  final String id;
  final JourneyText? title;

  /// Suggested length, shown to the learner.
  final int? minutes;

  /// An optional session does not count toward completing the journey.
  final bool optional;

  /// Sessions that must be completed first.
  final List<String> prerequisites;
  final List<JourneyContentBlock> blocks;

  static JourneySession? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final id = raw['id'];
    final minutes = raw['minutes'];
    final optional = raw['optional'] ?? false;
    final prerequisites = raw['prerequisites'] ?? const <Object?>[];
    final blocks = raw['blocks'] ?? const <Object?>[];
    if (!isJourneyId(id) || optional is! bool) return null;
    if (minutes != null && (minutes is! int || minutes < 1)) return null;
    if (prerequisites is! List || !prerequisites.every(isJourneyId)) {
      return null;
    }
    if (blocks is! List) return null;
    final parsedBlocks = blocks.map(JourneyContentBlock.parse).toList();
    if (parsedBlocks.contains(null)) return null;
    return JourneySession(
      id: id as String,
      title: JourneyText.parse(raw['title']),
      minutes: minutes as int?,
      optional: optional,
      prerequisites: List.unmodifiable(prerequisites.cast<String>()),
      blocks: List.unmodifiable(parsedBlocks.cast<JourneyContentBlock>()),
    );
  }

  Map<String, Object?> toJson() => {
    'id': id,
    if (title case final text?) 'title': text.toJson(),
    if (minutes != null) 'minutes': minutes,
    if (optional) 'optional': true,
    if (prerequisites.isNotEmpty) 'prerequisites': prerequisites,
    if (blocks.isNotEmpty) 'blocks': [for (final b in blocks) b.toJson()],
  };
}

class JourneyPhase {
  const JourneyPhase({required this.id, required this.sessions, this.title});

  final String id;
  final JourneyText? title;
  final List<JourneySession> sessions;

  static JourneyPhase? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final id = raw['id'];
    final sessions = raw['sessions'];
    if (!isJourneyId(id) || sessions is! List) return null;
    final parsed = sessions.map(JourneySession.parse).toList();
    if (parsed.contains(null)) return null;
    return JourneyPhase(
      id: id as String,
      title: JourneyText.parse(raw['title']),
      sessions: List.unmodifiable(parsed.cast<JourneySession>()),
    );
  }

  Map<String, Object?> toJson() => {
    'id': id,
    if (title case final text?) 'title': text.toJson(),
    'sessions': [for (final s in sessions) s.toJson()],
  };
}

/// Where a definition stands. Only [published] definitions are shown to
/// learners; the engine never moves a definition between states itself.
enum JourneyPublicationState {
  draft('draft'),
  inReview('in-review'),
  published('published'),
  withdrawn('withdrawn');

  const JourneyPublicationState(this.id);
  final String id;
}

class JourneyDefinition {
  const JourneyDefinition({
    required this.id,
    required this.version,
    required this.title,
    required this.category,
    required this.phases,
    required this.plans,
    this.description,
    this.icon,
    this.publication = JourneyPublicationState.draft,
  });

  final String id;

  /// Raised whenever the structure changes. Progress keeps the version it
  /// was made against so later versions can carry it over by session id.
  final int version;
  final JourneyText title;
  final JourneyText? description;
  final JourneyCategory category;

  /// A name from the app's icon set, never an image URL.
  final String? icon;
  final List<JourneyPhase> phases;
  final List<JourneyPlanOption> plans;
  final JourneyPublicationState publication;

  /// Every session in order, across phases.
  List<JourneySession> get sessions => [
    for (final phase in phases) ...phase.sessions,
  ];

  /// Session ids in order, without optional sessions.
  List<String> get requiredSessionIds => [
    for (final session in sessions)
      if (!session.optional) session.id,
  ];

  JourneyPlanOption? plan(String? id) =>
      plans.where((plan) => plan.id == id).firstOrNull;

  /// Reads a definition, or null when any part of it is malformed. A
  /// definition is all or nothing: a half-read journey would hand out the
  /// wrong sessions.
  static JourneyDefinition? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final id = raw['id'];
    final version = raw['version'];
    final title = JourneyText.parse(raw['title']);
    final category = JourneyCategory.values
        .where((item) => item.id == raw['category'])
        .firstOrNull;
    final phases = raw['phases'];
    final plans = raw['plans'];
    final publication = raw['publication'] == null
        ? JourneyPublicationState.draft
        : JourneyPublicationState.values
              .where((item) => item.id == raw['publication'])
              .firstOrNull;
    final icon = raw['icon'];
    if (!isJourneyId(id) ||
        version is! int ||
        version < 1 ||
        title == null ||
        category == null ||
        publication == null ||
        phases is! List ||
        plans is! List ||
        (icon != null && icon is! String)) {
      return null;
    }
    final parsedPhases = phases.map(JourneyPhase.parse).toList();
    final parsedPlans = plans.map(JourneyPlanOption.parse).toList();
    if (parsedPhases.contains(null) || parsedPlans.contains(null)) return null;
    final description = raw['description'];
    final parsedDescription = description == null
        ? null
        : JourneyText.parse(description);
    if (description != null && parsedDescription == null) return null;
    return JourneyDefinition(
      id: id as String,
      version: version,
      title: title,
      description: parsedDescription,
      category: category,
      icon: icon as String?,
      phases: List.unmodifiable(parsedPhases.cast<JourneyPhase>()),
      plans: List.unmodifiable(parsedPlans.cast<JourneyPlanOption>()),
      publication: publication,
    );
  }

  Map<String, Object?> toJson() => {
    'id': id,
    'version': version,
    'title': title.toJson(),
    if (description case final text?) 'description': text.toJson(),
    'category': category.id,
    if (icon != null) 'icon': icon,
    'publication': publication.id,
    'plans': [for (final plan in plans) plan.toJson()],
    'phases': [for (final phase in phases) phase.toJson()],
  };

  /// Structural problems that stop a definition from being offered. An empty
  /// list means the structure is sound; content readiness (whether each
  /// reference resolves to approved content) is checked separately.
  List<String> validate() {
    final issues = <String>[];
    if (title.ar.trim().isEmpty || title.en.trim().isEmpty) {
      issues.add('title: Arabic and English are both required');
    }
    if (plans.isEmpty) issues.add('plans: at least one plan is required');
    final planIds = <String>{};
    for (final plan in plans) {
      if (!planIds.add(plan.id)) issues.add('plans: duplicate id ${plan.id}');
      if (plan.strategy == JourneyScheduleStrategy.fixedDuration &&
          plan.perDay == null) {
        issues.add('plans: ${plan.id} needs perDay');
      }
    }
    final phaseIds = <String>{};
    final seen = <String>{};
    for (final phase in phases) {
      if (!phaseIds.add(phase.id)) {
        issues.add('phases: duplicate id ${phase.id}');
      }
      if (phase.sessions.isEmpty) issues.add('phase ${phase.id}: no sessions');
      for (final session in phase.sessions) {
        if (!seen.add(session.id)) {
          issues.add('sessions: duplicate id ${session.id}');
        }
        for (final before in session.prerequisites) {
          if (!seen.contains(before)) {
            issues.add(
              'session ${session.id}: prerequisite $before must come earlier',
            );
          }
        }
        final blockIds = <String>{};
        for (final block in session.blocks) {
          if (!blockIds.add(block.id)) {
            issues.add('session ${session.id}: duplicate block ${block.id}');
          }
          if (block.reference case final ref? when !ref.isKnownKind) {
            issues.add(
              'session ${session.id}: unknown reference kind ${ref.kind}',
            );
          }
        }
      }
    }
    if (requiredSessionIds.isEmpty) {
      issues.add('sessions: at least one required session is needed');
    }
    return issues;
  }
}

JourneyScheduleStrategy? _strategy(Object? raw) =>
    JourneyScheduleStrategy.values.where((item) => item.id == raw).firstOrNull;
