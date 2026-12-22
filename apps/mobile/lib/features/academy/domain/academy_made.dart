/// The curriculum the owner makes in the dashboard: levels, subjects, units,
/// lessons and exams, next to the built-in path of `academy_path.dart`.
///
/// Pure functions over the published outline and what the learner did on this
/// device. The rules are the server's (hosting/admin/academy-catalog-rules.php)
/// and both are held to docs/academy/catalog-fixtures.json.
///
/// * What a learner opened stays open and what they finished stays finished,
///   whatever a later version asks for.
/// * An exam is passed once; a later failure does not take it back.
/// * An outline this build cannot read is refused whole, so the last one it
///   could read stays in use.
library;

import 'academy_models.dart';
import 'certificate_template.dart';

/// The outline shape and reader protocol this build understands.
const academyMadeSchema = 1;
const academyMadeReader = 1;

enum AcademyMadeKind { level, subject, unit, lesson, exam }

final _madeId = RegExp(r'^X-(LV|SB|UN|LS|EX)-[0-9A-HJKMNP-TV-Z]{8}$');
final _madeMedia = RegExp(r'^X-MD-[0-9A-HJKMNP-TV-Z]{8}$');
const _codes = {
  AcademyMadeKind.level: 'LV',
  AcademyMadeKind.subject: 'SB',
  AcademyMadeKind.unit: 'UN',
  AcademyMadeKind.lesson: 'LS',
  AcademyMadeKind.exam: 'EX',
};

/// Whether [id] names something made in the dashboard.
bool isAcademyMadeId(String id, [AcademyMadeKind? kind]) {
  final code = _madeId.firstMatch(id)?[1];
  return code != null && (kind == null || code == _codes[kind]);
}

/// PHP writes an empty map as an empty list.
Map<Object?, Object?>? _map(Object? raw) => switch (raw) {
  final Map<Object?, Object?> map => map,
  final List<Object?> list when list.isEmpty => const {},
  _ => null,
};

/// One node of the outline, with its children.
final class AcademyMadeNode {
  AcademyMadeNode._({
    required this.id,
    required this.kind,
    required this.parent,
    required this.title,
    required this.description,
    required this.requires,
    this.ordered = false,
    this.optional = false,
    this.required = true,
    this.certificate = false,
    this.minLessons = 0,
    this.minutes = 0,
    this.rev = '',
    this.quizCompletes = false,
    this.quizCount = 0,
    this.quizPass = 0,
    this.questionCount = 0,
    this.passMark = 0,
    this.maxAttempts = 0,
    this.cooldownHours = 0,
    this.durationMinutes = 0,
    this.children = const [],
    this.exams = const [],
  });

  final String id;
  final AcademyMadeKind kind;

  /// The holder's id; a core level code for a subject added under one; empty
  /// for a level.
  final String parent;
  final AcademyText title;
  final AcademyText? description;

  /// Ids, core levels (`FND`) or core subjects (`FND-AQD`) to finish first.
  final List<String> requires;
  final bool ordered;
  final bool optional;

  /// An exam only: whether finishing its holder needs it.
  final bool required;

  /// A level or a subject: whether finishing it earns a certificate.
  final bool certificate;
  final int minLessons;
  final int minutes;

  /// Changes whenever the lesson or the exam does.
  final String rev;

  /// A lesson finished by passing its short quiz, not by reading alone.
  final bool quizCompletes;
  final int quizCount;
  final int quizPass;
  final int questionCount;
  final int passMark;
  final int maxAttempts;
  final int cooldownHours;
  final int durationMinutes;

  /// Subjects of a level, units of a subject, lessons and exams of a unit.
  final List<AcademyMadeNode> children;

  /// Exams at the end of a level or a subject.
  final List<AcademyMadeNode> exams;

  bool get isStep =>
      kind == AcademyMadeKind.lesson || kind == AcademyMadeKind.exam;

  String name(String languageCode) => title.forLanguage(languageCode) ?? id;
}

/// The owner's names, order, visibility and rules for the built-in levels and
/// subjects. Their ids never change, and [AcademyCore.standard] is exactly
/// what the app does without them.
final class AcademyCore {
  const AcademyCore({
    this.levelNames = const {},
    this.trackNames = const {},
    this.levelNotes = const {},
    this.trackNotes = const {},
    this.hiddenLevels = const {},
    this.hiddenTracks = const {},
    this.levelOrder = levels,
    this.trackOrder = tracks,
    this.lessonsInOrder = true,
    this.tracksInOrder = true,
    this.levelsInOrder = true,
    this.trackDone = 'lessons_or_exam',
    this.levelDone = 'tracks',
  });

  static const standard = AcademyCore();
  static const levels = ['FND', 'INT', 'ADV'];
  static const tracks = [
    'AQD',
    'PUR',
    'SAL',
    'FST',
    'ZAK',
    'HAJ',
    'ETH',
    'QUR',
    'HAD',
    'USL',
  ];

  final Map<String, AcademyText> levelNames;
  final Map<String, AcademyText> trackNames;

  /// A description for each, where the owner wrote one.
  final Map<String, AcademyText> levelNotes;
  final Map<String, AcademyText> trackNotes;
  final Set<String> hiddenLevels;
  final Set<String> hiddenTracks;
  final List<String> levelOrder;
  final List<String> trackOrder;
  final bool lessonsInOrder;
  final bool tracksInOrder;
  final bool levelsInOrder;

  /// `lessons_or_exam`, `lessons` or `lessons_and_exam`.
  final String trackDone;

  /// `tracks` or `tracks_and_final`.
  final String levelDone;

  static AcademyCore _parse(Object? raw) {
    if (raw is! Map) throw const FormatException('Invalid Academy core');
    ({
      Map<String, AcademyText> names,
      Map<String, AcademyText> notes,
      Set<String> hidden,
    })
    overlay(Object? given, List<String> codes) {
      final rows = _map(given);
      if (rows == null) throw const FormatException('Invalid Academy names');
      final names = <String, AcademyText>{};
      final notes = <String, AcademyText>{};
      final hidden = <String>{};
      for (final MapEntry(:key, :value) in rows.entries) {
        if (!codes.contains(key) || value is! Map) {
          throw const FormatException('Unknown Academy level or subject');
        }
        final title = AcademyText.parse(value['title']);
        if (title != null) names[key as String] = title;
        final note = AcademyText.parse(value['description']);
        if (note != null) notes[key as String] = note;
        if (value['hidden'] == true) hidden.add(key as String);
      }
      return (names: names, notes: notes, hidden: hidden);
    }

    List<String> order(Object? given, List<String> codes) {
      final list = [
        if (given is List)
          for (final code in given)
            if (code is String) code,
      ];
      if (list.length != codes.length || !list.toSet().containsAll(codes)) {
        throw const FormatException('Invalid Academy order');
      }
      return list;
    }

    final rules = raw['rules'];
    T rule<T>(String name, List<T> known) {
      final value = rules is Map ? rules[name] : null;
      if (!known.contains(value)) {
        throw const FormatException('Unknown Academy rule');
      }
      return value as T;
    }

    final levelRows = overlay(raw['levels'], levels);
    final trackRows = overlay(raw['subjects'], tracks);
    return AcademyCore(
      levelNames: levelRows.names,
      trackNames: trackRows.names,
      levelNotes: levelRows.notes,
      trackNotes: trackRows.notes,
      hiddenLevels: levelRows.hidden,
      hiddenTracks: trackRows.hidden,
      levelOrder: order(raw['levelOrder'], levels),
      trackOrder: order(raw['subjectOrder'], tracks),
      lessonsInOrder: rule('lessonsInOrder', [true, false]),
      tracksInOrder: rule('tracksInOrder', [true, false]),
      levelsInOrder: rule('levelsInOrder', [true, false]),
      trackDone: rule('trackDone', [
        'lessons_or_exam',
        'lessons',
        'lessons_and_exam',
      ]),
      levelDone: rule('levelDone', ['tracks', 'tracks_and_final']),
    );
  }
}

/// A published version of everything the owner made.
final class AcademyMadeOutline {
  AcademyMadeOutline._({
    required this.version,
    required this.core,
    required this.attached,
    required this.levels,
    required this.certificate,
    this.certificateJson,
  }) {
    void add(AcademyMadeNode node) {
      if (nodes.containsKey(node.id)) {
        throw const FormatException('Repeated Academy id');
      }
      nodes[node.id] = node;
      node.children.forEach(add);
      node.exams.forEach(add);
    }

    attached.values.expand((list) => list).forEach(add);
    levels.forEach(add);
  }

  /// Nothing published: the built-in Academy as it is.
  static final empty = AcademyMadeOutline._(
    version: 0,
    core: AcademyCore.standard,
    attached: const {},
    levels: const [],
    certificate: null,
  );

  final int version;
  final AcademyCore core;

  /// Core level → the subjects added under it.
  final Map<String, List<AcademyMadeNode>> attached;
  final List<AcademyMadeNode> levels;

  /// The owner's certificate wording; null prints the app's own.
  final CertificateTemplate? certificate;

  /// The same as published, to be kept inside a certificate when issued.
  final Object? certificateJson;

  /// Every node by id, holders before what they hold.
  final Map<String, AcademyMadeNode> nodes = {};

  bool get isEmpty => nodes.isEmpty;

  /// Throws when any part is not understood.
  static AcademyMadeOutline parse(Object? raw) {
    if (raw is! Map ||
        raw['schema'] != academyMadeSchema ||
        raw['version'] is! int ||
        raw['minReader'] is! int ||
        (raw['minReader'] as int) > academyMadeReader ||
        _map(raw['attached']) == null ||
        raw['levels'] is! List) {
      throw const FormatException('Unsupported Academy catalog');
    }
    final attached = <String, List<AcademyMadeNode>>{};
    for (final MapEntry(:key, :value) in _map(raw['attached'])!.entries) {
      if (!AcademyCore.levels.contains(key)) {
        throw const FormatException('Unknown Academy level');
      }
      attached[key as String] = _nodes(value, AcademyMadeKind.subject, key);
    }
    // Wording that breaks a rule is dropped, never repaired.
    final certificate = CertificateTemplate.fromFeed(raw['certificate']);
    return AcademyMadeOutline._(
      version: raw['version'] as int,
      core: AcademyCore._parse(raw['core']),
      attached: attached,
      levels: _nodes(raw['levels'], AcademyMadeKind.level, ''),
      certificate: certificate,
      certificateJson: certificate == null ? null : raw['certificate'],
    );
  }

  static List<AcademyMadeNode> _nodes(
    Object? raw,
    AcademyMadeKind? kind,
    String parent,
  ) {
    if (raw is! List) throw const FormatException('Invalid Academy list');
    return [for (final item in raw) _node(item, kind, parent)];
  }

  static AcademyMadeNode _node(
    Object? raw,
    AcademyMadeKind? expected,
    String parent,
  ) {
    if (raw is! Map) throw const FormatException('Invalid Academy entry');
    final kind =
        expected ??
        switch (raw['type']) {
          'lesson' => AcademyMadeKind.lesson,
          'exam' => AcademyMadeKind.exam,
          _ => throw const FormatException('Unknown Academy entry'),
        };
    final id = raw['id'];
    final title = AcademyText.parse(raw['title']);
    if (id is! String || !isAcademyMadeId(id, kind) || title == null) {
      throw const FormatException('Invalid Academy entry');
    }
    int number(String name) {
      final value = raw[name];
      if (value is! int || value < 0) {
        throw const FormatException('Invalid Academy number');
      }
      return value;
    }

    bool flag(String name) {
      final value = raw[name];
      if (value is! bool) throw const FormatException('Invalid Academy flag');
      return value;
    }

    final requires = [
      for (final ref in raw['requires'] as List? ?? const [])
        if (ref is String)
          ref
        else
          throw const FormatException('Invalid Academy condition'),
    ];
    final description = AcademyText.parse(raw['description']);
    switch (kind) {
      case AcademyMadeKind.level || AcademyMadeKind.subject:
        final level = kind == AcademyMadeKind.level;
        return AcademyMadeNode._(
          id: id,
          kind: kind,
          parent: parent,
          title: title,
          description: description,
          requires: requires,
          ordered: flag('ordered'),
          certificate: flag('certificate'),
          children: _nodes(
            raw[level ? 'subjects' : 'units'],
            level ? AcademyMadeKind.subject : AcademyMadeKind.unit,
            id,
          ),
          exams: _nodes(raw['exams'], AcademyMadeKind.exam, id),
        );
      case AcademyMadeKind.unit:
        return AcademyMadeNode._(
          id: id,
          kind: kind,
          parent: parent,
          title: title,
          description: description,
          requires: requires,
          ordered: flag('ordered'),
          optional: flag('optional'),
          minLessons: number('minLessons'),
          children: _nodes(raw['items'], null, id),
        );
      case AcademyMadeKind.lesson:
        final completion = raw['completion'];
        final quiz = raw['quiz'];
        if (!const {'read', 'quiz'}.contains(completion) ||
            (completion == 'quiz' && quiz is! Map)) {
          throw const FormatException('Unknown Academy completion');
        }
        return AcademyMadeNode._(
          id: id,
          kind: kind,
          parent: parent,
          title: title,
          description: description,
          requires: requires,
          minutes: number('minutes'),
          rev: '${raw['rev']}',
          quizCompletes: completion == 'quiz',
          quizCount: quiz is Map ? quiz['count'] as int : 0,
          quizPass: quiz is Map ? quiz['passMark'] as int : 0,
        );
      case AcademyMadeKind.exam:
        return AcademyMadeNode._(
          id: id,
          kind: kind,
          parent: parent,
          title: title,
          description: description,
          requires: requires,
          required: flag('required'),
          rev: '${raw['rev']}',
          questionCount: number('questionCount'),
          passMark: number('passMark'),
          maxAttempts: number('maxAttempts'),
          cooldownHours: number('cooldownHours'),
          durationMinutes: number('durationMinutes'),
        );
    }
  }

  /// What must be finished before [node] opens, beyond its holder being open.
  List<String> needsOf(AcademyMadeNode node) {
    final needs = <String>{...node.requires};
    final parent = nodes[node.parent];
    final inUnit = parent?.kind == AcademyMadeKind.unit;
    if (node.isStep && inUnit) {
      if (node.kind == AcademyMadeKind.exam || parent!.ordered) {
        for (final before in parent!.children) {
          if (before.id == node.id) break;
          if (before.kind == AcademyMadeKind.lesson || before.required) {
            needs.add(before.id);
          }
        }
      }
    } else if (node.kind == AcademyMadeKind.exam) {
      for (final child in parent!.children) {
        if (!child.optional) needs.add(child.id);
      }
    } else if (parent != null && parent.ordered) {
      for (final before in parent.children) {
        if (before.id == node.id) break;
        if (!before.optional) needs.add(before.id);
      }
    }
    return needs.toList();
  }

  /// What [node] needs to be complete.
  static List<AcademyMadeNode> partsOf(AcademyMadeNode node) => [
    for (final child in node.children)
      if (switch (child.kind) {
        AcademyMadeKind.lesson => true,
        AcademyMadeKind.exam => child.required,
        _ => !child.optional,
      })
        child,
    for (final exam in node.exams)
      if (exam.required) exam,
  ];
}

/// What the learner did with the made curriculum.
final class AcademyMadeProgress {
  const AcademyMadeProgress({
    this.read = const {},
    this.passed = const {},
    this.touched = const {},
    this.kept = const {},
    this.core = const {},
  });

  /// Lessons finished by reading.
  final Set<String> read;

  /// Exams passed, and lessons whose short quiz was passed.
  final Set<String> passed;

  /// Anything opened before.
  final Set<String> touched;

  /// Holders finished before.
  final Set<String> kept;

  /// Core levels and level-subject codes finished.
  final Set<String> core;
}

enum AcademyMadeStatus { locked, open, done }

final class AcademyMadeStanding {
  const AcademyMadeStanding._(this.status, this.blockers, this.next);

  final Map<String, AcademyMadeStatus> status;

  /// Locked id → what it waits for.
  final Map<String, List<String>> blockers;

  /// The next lesson or required exam to take.
  final String? next;

  AcademyMadeStatus of(String id) => status[id] ?? AcademyMadeStatus.locked;
  bool isOpen(String id) => of(id) != AcademyMadeStatus.locked;
  bool isDone(String id) => of(id) == AcademyMadeStatus.done;

  /// Holders finished now, to be remembered.
  Set<String> finished(AcademyMadeOutline outline) => {
    for (final node in outline.nodes.values)
      if (!node.isStep && isDone(node.id)) node.id,
  };
}

AcademyMadeStanding computeAcademyMadeStanding(
  AcademyMadeOutline outline,
  AcademyMadeProgress progress, {
  bool openAll = false,
}) {
  final nodes = outline.nodes;
  final memo = <String, bool>{};
  bool isDone(String id) => memo[id] ??= () {
    final node = nodes[id];
    if (node == null) return progress.core.contains(id);
    if (progress.kept.contains(id) || progress.passed.contains(id)) return true;
    if (node.kind == AcademyMadeKind.lesson) {
      return !node.quizCompletes && progress.read.contains(id);
    }
    if (node.kind == AcademyMadeKind.exam) return false;
    var parts = AcademyMadeOutline.partsOf(node);
    if (parts.isEmpty) return false;
    if (node.minLessons > 0) {
      final done = parts.where(
        (p) => p.kind == AcademyMadeKind.lesson && isDone(p.id),
      );
      if (done.length < node.minLessons) return false;
      parts = [
        for (final p in parts)
          if (p.kind != AcademyMadeKind.lesson) p,
      ];
    }
    return parts.every((p) => isDone(p.id));
  }();

  // Anything reached keeps itself and everything around it open.
  final reached = <String>{};
  for (final id in {
    ...progress.read,
    ...progress.passed,
    ...progress.touched,
    ...progress.kept,
  }) {
    for (var node = nodes[id]; node != null; node = nodes[node.parent]) {
      reached.add(node.id);
    }
  }

  final status = <String, AcademyMadeStatus>{};
  final blockers = <String, List<String>>{};
  String? next;
  for (final node in nodes.values) {
    final id = node.id;
    final inside = nodes.containsKey(node.parent);
    final needs = [
      for (final need in outline.needsOf(node))
        if (!isDone(need)) need,
    ];
    final parentOpen =
        !inside || status[node.parent] != AcademyMadeStatus.locked;
    final open =
        openAll ||
        reached.contains(id) ||
        (parentOpen && (needs.isEmpty || (inside && isDone(node.parent))));
    final now = isDone(id)
        ? AcademyMadeStatus.done
        : open
        ? AcademyMadeStatus.open
        : AcademyMadeStatus.locked;
    status[id] = now;
    if (now == AcademyMadeStatus.locked) {
      blockers[id] = parentOpen ? needs : [node.parent];
    }
    if (next == null &&
        now == AcademyMadeStatus.open &&
        node.isStep &&
        node.required) {
      next = id;
    }
  }
  return AcademyMadeStanding._(status, blockers, next);
}

/// Whether an exam may be taken now. [starts]: the start times of this
/// learner's attempts since the last pass, oldest first, in seconds. After
/// the limit they wait, and the count starts again; a clock set back does not
/// shorten the wait. The count lives on this device only.
({bool allowed, int? left, int? retryAt}) academyMadeAttempts({
  required int maxAttempts,
  required int cooldownHours,
  required List<int> starts,
  required int now,
}) {
  if (maxAttempts == 0) return (allowed: true, left: null, retryAt: null);
  var used = 0;
  var last = 0;
  for (final at in starts) {
    if (used >= maxAttempts) used = 0;
    used++;
    if (at > last) last = at;
  }
  if (used < maxAttempts) {
    return (allowed: true, left: maxAttempts - used, retryAt: null);
  }
  final retryAt = last + cooldownHours * 3600;
  return now >= retryAt
      ? (allowed: true, left: maxAttempts, retryAt: null)
      : (allowed: false, left: 0, retryAt: retryAt);
}

/// One published lesson with its text, files and short quiz.
final class AcademyMadeLesson {
  const AcademyMadeLesson({
    required this.id,
    required this.title,
    required this.body,
    required this.minutes,
    required this.references,
    required this.media,
    required this.quizPass,
    required this.questions,
    required this.keys,
  });

  final String id;
  final AcademyText title;

  /// Holds `blocks`, read by `lessonBlocks`.
  final Map<String, Object?> body;
  final int minutes;
  final String references;
  final List<AcademyMedia> media;
  final int quizPass;
  final List<AcademyQuestion> questions;

  /// The answers of the short quiz: a self-check marked on the device.
  final Map<String, AcademyQuestionKey> keys;

  static AcademyMadeLesson parse(Object? raw, String id) {
    final title = raw is Map ? AcademyText.parse(raw['title']) : null;
    if (raw is! Map ||
        raw['schema'] != academyMadeSchema ||
        raw['id'] != id ||
        raw['blocks'] is! List ||
        title == null) {
      throw const FormatException('Invalid Academy lesson');
    }
    final quiz = raw['quiz'];
    final questions = <AcademyQuestion>[];
    final keys = <String, AcademyQuestionKey>{};
    if (quiz is Map) {
      for (final item in quiz['questions'] as List) {
        final question = academyMadeQuestion(item);
        final answer = (item as Map)['answer'];
        if (question == null || answer is! String) {
          throw const FormatException('Invalid Academy question');
        }
        questions.add(question);
        keys[question.id] = AcademyQuestionKey(
          revision: question.revision,
          answer: answer,
          feedback: academyMadeFeedback(item['explanation'], item['reference']),
        );
      }
    }
    return AcademyMadeLesson(
      id: id,
      title: title,
      body: {'blocks': raw['blocks']},
      minutes: raw['minutes'] is int ? raw['minutes'] as int : 0,
      references: _lines(raw['references']),
      media: [
        for (final item in raw['media'] as List? ?? const []) ?_media(item),
      ],
      quizPass: quiz is Map ? quiz['passMark'] as int : 0,
      questions: questions,
      keys: keys,
    );
  }

  static String _lines(Object? raw) => switch (raw) {
    final String text => text.trim(),
    final List<Object?> list => list.whereType<String>().join('\n').trim(),
    _ => '',
  };

  static AcademyMedia? _media(Object? raw) {
    if (raw is! Map) return null;
    final id = raw['id'], bytes = raw['bytes'], language = raw['language'];
    final video = raw['type'] == 'video';
    if (id is! String ||
        !_madeMedia.hasMatch(id) ||
        bytes is! int ||
        bytes < 1 ||
        !const {'ar', 'en'}.contains(language) ||
        (!video && raw['type'] != 'audio')) {
      return null;
    }
    return AcademyMedia(
      id: '$id.${video ? 'mp4' : 'mp3'}',
      language: language as String,
      isVideo: video,
      bytes: bytes,
      sha256: raw['sha256'] is String ? raw['sha256'] as String : null,
      durationSeconds: raw['durationSeconds'] is int
          ? raw['durationSeconds'] as int
          : null,
    );
  }
}

/// The explanation of an answer, and where it comes from under it.
AcademyText? academyMadeFeedback(Object? explanation, Object? reference) {
  final text = AcademyText.parse(explanation);
  final source = reference is String ? reference.trim() : '';
  if (source.isEmpty) return text;
  String join(String? side) =>
      side == null || side.trim().isEmpty ? source : '$side\n$source';
  return AcademyText(
    ar: join(text?.forLanguage('ar')),
    en: join(text?.forLanguage('en')),
  );
}

/// A made question has no revision of its own: the version of the lesson or
/// of the attempt pins it.
AcademyQuestion? academyMadeQuestion(Object? raw) =>
    raw is Map ? AcademyQuestion.parse({...raw, 'revision': 0}) : null;
