/// What the Academy feed publishes, parsed defensively: a malformed record is
/// dropped, never half-shown. Nothing here holds learner data.
library;

/// Bilingual text as the feed carries it: a plain string or `{ar, en}`.
final class AcademyText {
  const AcademyText({this.ar, this.en});

  final String? ar;
  final String? en;

  static AcademyText? parse(Object? value) {
    if (value is String) return AcademyText(ar: value);
    if (value is Map) {
      final ar = value['ar'], en = value['en'];
      if (ar is! String && en is! String) return null;
      return AcademyText(
        ar: ar is String ? ar : null,
        en: en is String ? en : null,
      );
    }
    return null;
  }

  /// The text for [languageCode], falling back to the other language.
  /// An empty side counts as missing.
  String? forLanguage(String languageCode) {
    final a = ar == null || ar!.trim().isEmpty ? null : ar;
    final e = en == null || en!.trim().isEmpty ? null : en;
    return languageCode == 'ar' ? (a ?? e) : (e ?? a);
  }
}

final class AcademyOption {
  const AcademyOption({required this.id, required this.text});
  final String id;
  final AcademyText text;
}

/// A question as shown to the learner: no key.
final class AcademyQuestion {
  const AcademyQuestion({
    required this.id,
    required this.revision,
    required this.type,
    required this.prompt,
    required this.options,
    this.skill,
    this.objective,
    this.matches = const [],
  });

  /// Question types that take one option (a radio list). As in lesson
  /// quizzes, "multiple_choice" is one answer among several options;
  /// "multiple_select" takes several.
  static const singleChoiceTypes = {
    'single_choice',
    'multiple_choice',
    'true_false',
    'scenario',
  };

  final String id;

  /// The published revision the learner saw; attempts stay pinned to it.
  final int revision;
  final String type;
  final AcademyText prompt;
  final List<AcademyOption> options;
  final String? skill;
  final String? objective;

  /// The right-hand items of a matching question; empty otherwise.
  final List<AcademyOption> matches;

  bool get takesOneOption => singleChoiceTypes.contains(type);

  static List<AcademyOption>? _options(Object? raw) {
    final options = <AcademyOption>[];
    for (final option in (raw as List?) ?? const []) {
      if (option is! Map) return null;
      final optionId = option['id'];
      final text = AcademyText.parse(option['text']);
      if (optionId is! String || text == null) return null;
      options.add(AcademyOption(id: optionId, text: text));
    }
    return options;
  }

  static AcademyQuestion? parse(Object? raw) {
    if (raw is! Map) return null;
    final id = raw['id'], revision = raw['revision'];
    final prompt = AcademyText.parse(raw['prompt']);
    if (id is! String || revision is! int || prompt == null) return null;
    final options = _options(raw['options']);
    final matches = _options(raw['matches']);
    if (options == null || matches == null) return null;
    return AcademyQuestion(
      id: id,
      revision: revision,
      type: raw['type'] is String ? raw['type'] as String : 'multiple_choice',
      prompt: prompt,
      options: options,
      skill: raw['skill'] is String ? raw['skill'] as String : null,
      objective: raw['objective'] is String ? raw['objective'] as String : null,
      matches: matches,
    );
  }
}

/// The key of a lesson-quiz question (shipped only for offline lesson quizzes).
final class AcademyQuestionKey {
  const AcademyQuestionKey({
    required this.revision,
    required this.answer,
    this.feedback,
    this.evidence = const [],
  });

  final int revision;
  final String answer;
  final AcademyText? feedback;
  final List<String> evidence;

  static AcademyQuestionKey? parse(Object? raw) {
    if (raw is! Map) return null;
    final revision = raw['revision'], answer = raw['answer'];
    if (revision is! int || answer is! String) return null;
    return AcademyQuestionKey(
      revision: revision,
      answer: answer,
      feedback: AcademyText.parse(raw['feedback']),
      evidence: [
        for (final e in (raw['evidence'] as List?) ?? const [])
          if (e is String) e,
      ],
    );
  }
}

final class AcademyQuiz {
  const AcademyQuiz({
    required this.id,
    required this.passMark,
    required this.questions,
  });
  final String id;
  final int? passMark;
  final List<AcademyQuestion> questions;

  static AcademyQuiz? parse(Object? raw) {
    if (raw is! Map || raw['id'] is! String) return null;
    final questions = [
      for (final q in (raw['questions'] as List?) ?? const [])
        ?AcademyQuestion.parse(q),
    ];
    return AcademyQuiz(
      id: raw['id'] as String,
      passMark: raw['passMark'] is int ? raw['passMark'] as int : null,
      questions: questions,
    );
  }
}

/// One published audio or video file of a lesson. The id is the slot name
/// (`FND-AQD-01-AR.mp3`); the private file name never reaches the app.
final class AcademyMedia {
  const AcademyMedia({
    required this.id,
    required this.language,
    required this.isVideo,
    required this.bytes,
    this.isSubtitle = false,
    this.sha256,
    this.durationSeconds,
  });

  static final _slot = RegExp(
    r'^(FND|INT|ADV)-(AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}-(AR|EN)\.(mp3|mp4|vtt)$',
  );

  final String id;
  final String language;
  final bool isVideo;

  /// WebVTT subtitles of the lesson's video in [language].
  final bool isSubtitle;
  final int bytes;
  final String? sha256;
  final int? durationSeconds;

  static AcademyMedia? parse(Object? raw) {
    if (raw is! Map) return null;
    final id = raw['id'], bytes = raw['bytes'], type = raw['type'];
    final match = id is String ? _slot.firstMatch(id) : null;
    if (match == null || bytes is! int || bytes < 1) return null;
    final ext = match.group(4);
    final expected = switch (ext) {
      'mp4' => 'video',
      'vtt' => 'subtitle',
      _ => 'audio',
    };
    if (type != expected) return null;
    final duration = raw['durationSeconds'];
    return AcademyMedia(
      id: id as String,
      language: match.group(3)!.toLowerCase(),
      isVideo: ext == 'mp4',
      isSubtitle: ext == 'vtt',
      bytes: bytes,
      sha256: raw['sha256'] is String ? raw['sha256'] as String : null,
      durationSeconds: duration is int && duration > 0 ? duration : null,
    );
  }
}

/// A resolved reference from a lesson to something the app already has.
/// The reference grammar mirrors the server's; anything else is ignored.
final class AcademyLink {
  const AcademyLink(this.type, this.ref);

  static const types = {
    'quran_verse',
    'hadith',
    'fiqh_issue',
    'adhkar',
    'article',
    'seerah_episode',
  };
  static final _safe = RegExp(r'^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$');
  static final _verse = RegExp(r'^([1-9][0-9]{0,2}):([1-9][0-9]{0,2})$');

  final String type;
  final String ref;

  static AcademyLink? parse(Object? raw) {
    if (raw is! Map) return null;
    final type = raw['targetType'], ref = raw['targetRef'];
    if (type is! String || ref is! String || !types.contains(type)) return null;
    if (type == 'quran_verse') {
      final match = _verse.firstMatch(ref);
      if (match == null || int.parse(match.group(1)!) > 114) return null;
    } else if (!_safe.hasMatch(ref)) {
      return null;
    }
    return AcademyLink(type, ref);
  }
}

/// A published lesson at one revision. The block content stays as published
/// (`body`); the UI layer renders the block types it knows and skips others.
final class AcademyLesson {
  const AcademyLesson({
    required this.id,
    required this.revision,
    required this.level,
    required this.track,
    required this.body,
    this.quiz,
    this.media = const [],
    this.links = const [],
    this.cards = const [],
    this.activities = const [],
  });

  final String id;
  final int revision;
  final String level;
  final String track;
  final Map<String, Object?> body;
  final AcademyQuiz? quiz;
  final List<AcademyMedia> media;
  final List<AcademyLink> links;
  final List<AcademyCard> cards;
  final List<AcademyActivity> activities;

  AcademyText? get title => AcademyText.parse(body['title']);

  static AcademyLesson? parse(
    String level,
    String track,
    String id,
    Object? raw,
  ) {
    if (raw is! Map || raw['revision'] is! int) return null;
    final lesson = raw['lesson'];
    if (lesson is! Map) return null;
    return AcademyLesson(
      id: id,
      revision: raw['revision'] as int,
      level: level,
      track: track,
      body: Map<String, Object?>.from(lesson),
      quiz: AcademyQuiz.parse(raw['quiz']),
      media: [
        for (final item
            in raw['media'] is List ? raw['media'] as List : const [])
          ?AcademyMedia.parse(item),
      ],
      links: [
        for (final item
            in raw['links'] is List ? raw['links'] as List : const [])
          ?AcademyLink.parse(item),
      ],
      cards: [
        for (final item
            in raw['cards'] is List ? raw['cards'] as List : const [])
          ?AcademyCard.parse(item),
      ],
      activities: [
        for (final item
            in raw['activities'] is List ? raw['activities'] as List : const [])
          ?AcademyActivity.parse(item),
      ],
    );
  }
}

final class AcademyExamBlueprint {
  const AcademyExamBlueprint({
    required this.id,
    required this.questionCount,
    required this.passMark,
    required this.body,
  });

  final String id;
  final int questionCount;
  final int passMark;
  final Map<String, Object?> body;

  static AcademyExamBlueprint? parse(String id, Object? raw) {
    if (raw is! Map) return null;
    final count = raw['questionCount'], pass = raw['passMark'];
    if (count is! int ||
        pass is! int ||
        count < 1 ||
        pass < 1 ||
        pass > count) {
      return null;
    }
    return AcademyExamBlueprint(
      id: id,
      questionCount: count,
      passMark: pass,
      body: Map<String, Object?>.from(raw),
    );
  }
}

/// The published Academy: the catalog, lessons by track, lesson-quiz keys and
/// exam blueprints. Empty until the owner publishes something.
final class AcademyCatalog {
  const AcademyCatalog({
    this.outlineVersion,
    this.levels = const {},
    this.planned = const {},
    this.lessons = const {},
    this.keys = const {},
    this.exams = const {},
  });

  static const empty = AcademyCatalog();

  /// Present only when lessons are lightweight entries awaiting a detail fetch.
  final String? outlineVersion;

  /// Published lesson ids: level → track → ids in order.
  final Map<String, Map<String, List<String>>> levels;

  /// Planned lesson counts per level (`{FND: 80, …}`), for progress totals.
  final Map<String, int> planned;
  final Map<String, AcademyLesson> lessons;

  /// Question id → key, for offline lesson quizzes only.
  final Map<String, AcademyQuestionKey> keys;
  final Map<String, AcademyExamBlueprint> exams;

  bool get isEmpty => lessons.isEmpty;

  /// Parses the assembled sections (`catalog`, `exams`, `lessons/…`,
  /// `quizKeys/…`). Anything malformed is skipped.
  static AcademyCatalog fromFeed(Object? feed) {
    if (feed is! Map) return empty;
    final levels = <String, Map<String, List<String>>>{};
    final catalog = feed['catalog'];
    if (catalog is Map && catalog['levels'] is Map) {
      (catalog['levels'] as Map).forEach((level, tracks) {
        if (level is! String || tracks is! Map) return;
        tracks.forEach((track, ids) {
          if (track is! String || ids is! List) return;
          levels.putIfAbsent(level, () => {})[track] = [
            for (final id in ids)
              if (id is String) id,
          ];
        });
      });
    }
    final planned = <String, int>{};
    if (catalog is Map && catalog['planned'] is Map) {
      (catalog['planned'] as Map).forEach((level, count) {
        if (level is String && count is int) planned[level] = count;
      });
    }
    final lessons = <String, AcademyLesson>{};
    final lessonSections = feed['lessons'];
    if (lessonSections is Map) {
      lessonSections.forEach((level, tracks) {
        if (level is! String || tracks is! Map) return;
        tracks.forEach((track, entries) {
          if (track is! String || entries is! Map) return;
          entries.forEach((id, entry) {
            final lesson = id is String
                ? AcademyLesson.parse(level, track, id, entry)
                : null;
            if (lesson != null) lessons[lesson.id] = lesson;
          });
        });
      });
    }
    final keys = <String, AcademyQuestionKey>{};
    final keySections = feed['quizKeys'];
    if (keySections is Map) {
      for (final tracks
          in keySections.values.whereType<Map<Object?, Object?>>()) {
        for (final entries
            in tracks.values.whereType<Map<Object?, Object?>>()) {
          entries.forEach((id, key) {
            final parsed = AcademyQuestionKey.parse(key);
            if (id is String && parsed != null) keys[id] = parsed;
          });
        }
      }
    }
    final exams = <String, AcademyExamBlueprint>{};
    final examSection = feed['exams'];
    if (examSection is Map) {
      examSection.forEach((id, body) {
        final exam = id is String ? AcademyExamBlueprint.parse(id, body) : null;
        if (exam != null) exams[exam.id] = exam;
      });
    }
    // Only lessons the catalog lists are shown, in the catalog's order.
    levels.updateAll(
      (_, tracks) => {
        for (final track in tracks.entries)
          track.key: [
            for (final id in track.value)
              if (lessons.containsKey(id)) id,
          ],
      },
    );
    return AcademyCatalog(
      levels: levels,
      planned: planned,
      lessons: lessons,
      keys: keys,
      exams: exams,
    );
  }
}

/// A built online exam attempt: questions without keys, options shuffled by
/// the server with their ids kept.
final class AcademyExamAttempt {
  const AcademyExamAttempt({
    required this.examId,
    required this.examRevision,
    required this.questionCount,
    required this.passMark,
    required this.questions,
    this.attemptId,
    this.endsAt,
    this.raw = const {},
  });

  final String examId;
  final int examRevision;
  final int questionCount;
  final int passMark;
  final List<AcademyQuestion> questions;

  /// The server's signed id pinning this attempt to the exam version it began
  /// with; null from servers that predate pinning. Grading with it is
  /// idempotent: the same answers return the same stored result.
  final String? attemptId;

  /// When the time is over, on this device's clock; null without a limit.
  final DateTime? endsAt;

  /// The attempt as the server sent it, kept so an unfinished attempt can be
  /// resumed after the app closes. Holds no keys (the server never sends any).
  final Map<String, Object?> raw;

  static AcademyExamAttempt? parse(Object? raw) {
    if (raw is! Map) return null;
    final id = raw['examId'], revision = raw['examRevision'];
    final count = raw['questionCount'], pass = raw['passMark'];
    if (id is! String || revision is! int || count is! int || pass is! int) {
      return null;
    }
    final questions = [
      for (final q in (raw['questions'] as List?) ?? const [])
        ?AcademyQuestion.parse(q),
    ];
    // A partial exam is never offered: the count must match exactly.
    if (questions.length != count) return null;
    final attemptId = raw['attemptId'];
    return AcademyExamAttempt(
      examId: id,
      examRevision: revision,
      questionCount: count,
      passMark: pass,
      questions: questions,
      attemptId: attemptId is String && attemptId.length <= 160
          ? attemptId
          : null,
      endsAt: switch ((raw['startedHere'], raw['seconds'])) {
        (final int start, final int seconds) =>
          DateTime.fromMillisecondsSinceEpoch(start)
              .add(Duration(seconds: seconds)),
        _ => null,
      },
      raw: {for (final e in raw.entries) '${e.key}': e.value},
    );
  }
}

final class AcademyReviewLine {
  const AcademyReviewLine({
    required this.id,
    required this.revision,
    required this.given,
    required this.correct,
    required this.answer,
    this.feedback,
  });

  final String id;
  final int revision;
  final String? given;
  final bool correct;
  final String? answer;
  final AcademyText? feedback;
}

/// The server's grade of an exam: 1 point per correct answer, no negative
/// marking, `passed = score >= passMark`.
final class AcademyExamResult {
  const AcademyExamResult({
    required this.examId,
    required this.score,
    required this.total,
    required this.passMark,
    required this.passed,
    required this.byLevel,
    required this.byTrack,
    required this.review,
  });

  final String examId;
  final int score;
  final int total;
  final int passMark;
  final bool passed;
  final Map<String, ({int correct, int total})> byLevel;
  final Map<String, ({int correct, int total})> byTrack;
  final List<AcademyReviewLine> review;

  static Map<String, ({int correct, int total})> _breakdown(Object? raw) {
    final out = <String, ({int correct, int total})>{};
    if (raw is Map) {
      raw.forEach((key, value) {
        if (key is String &&
            value is Map &&
            value['correct'] is int &&
            value['total'] is int) {
          out[key] = (
            correct: value['correct'] as int,
            total: value['total'] as int,
          );
        }
      });
    }
    return out;
  }

  static AcademyExamResult? parse(Object? raw) {
    if (raw is! Map) return null;
    final id = raw['examId'];
    final score = raw['score'], total = raw['total'], pass = raw['passMark'];
    if (id is! String || score is! int || total is! int || pass is! int) {
      return null;
    }
    final breakdown = raw['breakdown'];
    return AcademyExamResult(
      examId: id,
      score: score,
      total: total,
      passMark: pass,
      // Recomputed locally from the same rule, so a result is never trusted
      // to contradict its own score.
      passed: score >= pass,
      byLevel: _breakdown(breakdown is Map ? breakdown['level'] : null),
      byTrack: _breakdown(breakdown is Map ? breakdown['track'] : null),
      review: [
        for (final line in (raw['review'] as List?) ?? const [])
          if (line is Map && line['id'] is String && line['revision'] is int)
            AcademyReviewLine(
              id: line['id'] as String,
              revision: line['revision'] as int,
              given: line['given'] is String ? line['given'] as String : null,
              correct: line['correct'] == true,
              answer: line['answer'] is String
                  ? line['answer'] as String
                  : null,
              feedback: AcademyText.parse(line['feedback']),
            ),
      ],
    );
  }
}

/// Scores a lesson quiz offline: one point per correct answer, zero for wrong
/// or unanswered, no negative marking, no rounding. [passMark] absent means
/// the quiz is practice only and never "passed".
({int score, int total, bool? passed}) scoreQuiz({
  required List<AcademyQuestion> questions,
  required Map<String, AcademyQuestionKey> keys,
  required Map<String, String> answers,
  int? passMark,
}) {
  var score = 0;
  for (final q in questions) {
    final key = keys[q.id];
    // A key from another revision of the question never grades this one.
    if (key != null &&
        key.revision == q.revision &&
        answers[q.id] == key.answer) {
      score++;
    }
  }
  return (
    score: score,
    total: questions.length,
    passed: passMark == null ? null : score >= passMark,
  );
}

/// A published review card: a front and a back, nothing else.
final class AcademyCard {
  const AcademyCard({
    required this.id,
    required this.revision,
    required this.front,
    required this.back,
  });
  final String id;
  final int revision;
  final AcademyText front;
  final AcademyText back;

  static AcademyCard? parse(Object? raw) {
    if (raw is! Map || raw['id'] is! String || raw['revision'] is! int) {
      return null;
    }
    final front = AcademyText.parse(raw['front']);
    final back = AcademyText.parse(raw['back']);
    if (front == null || back == null) return null;
    return AcademyCard(
      id: raw['id'] as String,
      revision: raw['revision'] as int,
      front: front,
      back: back,
    );
  }
}

/// A published practice activity. Activities are never scored toward a
/// certificate; the key is shipped so the learner can check themselves.
final class AcademyActivity {
  const AcademyActivity({
    required this.id,
    required this.revision,
    required this.type,
    required this.instructions,
    required this.items,
    required this.categories,
    required this.key,
    required this.feedback,
    this.title,
    this.objective,
    this.isPrivate = false,
    this.strings = const {},
    this.itemOptions = const {},
    this.trackCompletion = true,
    this.gradingMode,
    this.completionMode,
    this.blocks = const [],
    this.prompts = const [],
    this.modelBlocks = const [],
    this.modelByPrompt = const {},
    this.completionNote,
    this.declaredType,
    this.alternatives = const {},
  });
  final String id;
  final int revision;
  final String type;

  /// Schema 2: `automatic`, `self_assessed` or `ungraded` (null on older
  /// records, whose mode follows from their type and key).
  final String? gradingMode;

  /// Schema 2: `submit_answer`, `complete_interaction`, `view_model_answer`
  /// or `mark_complete`.
  final String? completionMode;

  /// The activity's text as written: headings, paragraphs, list items,
  /// quotations and tables.
  final List<AcademyActivityBlock> blocks;

  /// Open questions or research steps, each answered in its own box.
  final List<AcademyActivityPrompt> prompts;

  /// The model answer as a whole, and per prompt; shown only on request.
  final List<AcademyActivityBlock> modelBlocks;
  final Map<String, List<AcademyText>> modelByPrompt;

  /// What counts as finishing the activity, as the source words it.
  final AcademyText? completionNote;

  /// A graded type the source declared but whose key it does not give: the
  /// activity is shown open, never graded with an invented key.
  final String? declaredType;

  /// An open, research or reflective activity: written, studied or compared
  /// with a model answer, never graded automatically.
  bool get isOpen =>
      (gradingMode != null && gradingMode != 'automatic') ||
      prompts.isNotEmpty ||
      (blocks.isNotEmpty && key.isEmpty);

  /// Item id to further accepted written answers (fill in the blanks).
  final Map<String, List<String>> alternatives;

  bool get hasModelAnswer => modelBlocks.isNotEmpty || modelByPrompt.isNotEmpty;
  final AcademyText? title;
  final AcademyText? objective;

  /// A reflection: what the learner writes stays on the screen only.
  final bool isPrivate;

  /// Whether marking the activity done may persist a completion marker.
  final bool trackCompletion;

  /// Button and completion wording from the source (check, retry, complete).
  final Map<String, AcademyText> strings;
  final AcademyText? instructions;
  final List<AcademyOption> items;
  final List<AcademyOption> categories;

  /// Explicit choices for each item in a mixed or scenario activity.
  final Map<String, List<AcademyOption>> itemOptions;

  /// Item id to the target ids that are right for it.
  final Map<String, List<String>> key;

  /// Item id to its feedback `{correct, incorrect}`.
  final Map<String, ({AcademyText? correct, AcademyText? incorrect})> feedback;

  static AcademyActivity? parse(Object? raw) {
    if (raw is! Map || raw['id'] is! String || raw['revision'] is! int) {
      return null;
    }
    if (raw['type'] is! String) return null;
    List<AcademyOption> options(Object? list) => [
      for (final o in list is List ? list : const [])
        if (o is Map && o['id'] is String)
          if (AcademyText.parse(o['text']) case final text?)
            AcademyOption(id: o['id'] as String, text: text),
    ];
    final key = <String, List<String>>{};
    final rawKey = raw['key'];
    if (rawKey is Map) {
      for (final e in rawKey.entries) {
        if (e.key is String && e.value is List) {
          key[e.key as String] = [
            for (final t in e.value as List)
              if (t is String) t,
          ];
        }
      }
    }
    final feedback =
        <String, ({AcademyText? correct, AcademyText? incorrect})>{};
    final rawFeedback = raw['feedback'];
    if (rawFeedback is Map) {
      for (final e in rawFeedback.entries) {
        if (e.key is String && e.value is Map) {
          final v = e.value as Map;
          feedback[e.key as String] = (
            correct: AcademyText.parse(v['correct']),
            incorrect: AcademyText.parse(v['incorrect']),
          );
        }
      }
    }
    return AcademyActivity(
      id: raw['id'] as String,
      revision: raw['revision'] as int,
      type: raw['type'] as String,
      instructions: AcademyText.parse(raw['instructions']),
      items: options(raw['items']),
      categories: options(raw['categories']),
      itemOptions: {
        if (raw['items'] case final List<Object?> items)
          for (final item in items)
            if (item is Map && item['id'] is String && item['options'] is List)
              item['id'] as String: options(item['options']),
      },
      key: key,
      feedback: feedback,
      title: AcademyText.parse(raw['title']),
      objective: AcademyText.parse(raw['objective']),
      isPrivate: raw['private'] == true || raw['type'] == 'reflection',
      trackCompletion: raw['trackCompletion'] != false,
      strings: {
        if (raw['strings'] case final Map<Object?, Object?> strings)
          for (final e in strings.entries)
            if (e.key case final String name) name: ?AcademyText.parse(e.value),
      },
      gradingMode: raw['gradingMode'] is String
          ? raw['gradingMode'] as String
          : null,
      completionMode: raw['completionMode'] is String
          ? raw['completionMode'] as String
          : null,
      blocks: AcademyActivityBlock.parseList(raw['blocks']),
      prompts: [
        for (final p in raw['prompts'] is List ? raw['prompts'] as List : [])
          if (p is Map && p['id'] is String)
            if (AcademyText.parse(p['text']) case final text?)
              AcademyActivityPrompt(
                id: p['id'] as String,
                text: text,
                evidence: [
                  for (final e
                      in p['evidence'] is List ? p['evidence'] as List : [])
                    if (e is String) e,
                ],
              ),
      ],
      modelBlocks: raw['modelAnswer'] is Map
          ? AcademyActivityBlock.parseList(
              (raw['modelAnswer'] as Map)['blocks'],
            )
          : const [],
      modelByPrompt: {
        if (raw['modelAnswer'] case final Map<Object?, Object?> model)
          if (model['byPrompt'] case final Map<Object?, Object?> byPrompt)
            for (final e in byPrompt.entries)
              if (e.key case final String pid)
                if (e.value case final List<Object?> parts)
                  pid: [for (final part in parts) ?AcademyText.parse(part)],
      },
      completionNote: AcademyText.parse(raw['completion']),
      declaredType: raw['declaredType'] is String
          ? raw['declaredType'] as String
          : null,
      alternatives: {
        if (raw['acceptedAlternatives'] case final Map<Object?, Object?> alt)
          for (final e in alt.entries)
            if (e.key case final String id)
              if (e.value case final List<Object?> answers)
                id: [
                  for (final a in answers)
                    if (a is String) a,
                ],
      },
    );
  }
}

/// One block of an activity's text, kept in the order the source gives it.
final class AcademyActivityBlock {
  const AcademyActivityBlock({
    required this.type,
    this.text,
    this.rows = const [],
  });

  /// `heading`, `paragraph`, `list_item`, `quote` or `table`.
  final String type;
  final AcademyText? text;

  /// A table's cells, row by row.
  final List<List<AcademyText>> rows;

  static const types = {'heading', 'paragraph', 'list_item', 'quote', 'table'};

  static List<AcademyActivityBlock> parseList(Object? raw) => [
    for (final b in raw is List ? raw : const [])
      if (b is Map && types.contains(b['type']))
        if (b['type'] == 'table')
          AcademyActivityBlock(
            type: 'table',
            rows: [
              for (final row in b['rows'] is List ? b['rows'] as List : [])
                if (row is List)
                  [
                    for (final cell in row)
                      AcademyText.parse(cell) ?? const AcademyText(),
                  ],
            ],
          )
        else if (AcademyText.parse(b['text']) case final text?)
          AcademyActivityBlock(type: b['type'] as String, text: text),
  ];
}

/// An open question or research step with its own answer box.
final class AcademyActivityPrompt {
  const AcademyActivityPrompt({
    required this.id,
    required this.text,
    this.evidence = const [],
  });
  final String id;
  final AcademyText text;
  final List<String> evidence;
}
