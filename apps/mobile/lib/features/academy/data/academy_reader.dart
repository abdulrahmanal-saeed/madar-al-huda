import 'dart:convert';

import '../../../core/content/hosted_feed.dart';
import '../domain/academy_models.dart';
import 'academy_cache.dart';

/// The outline is the authority for membership, sequence and quiz prerequisites.
/// A lesson is expanded only when a reader, quiz or linked activity needs it.
class AcademyReader {
  AcademyReader(this.feed, this.cache, this.base);

  final HostedFeed feed;
  final AcademyCache cache;
  final Uri base;
  static final _id = RegExp(r'^[A-Z]{3}-[A-Z]{3}-[0-9]{2,3}$');

  AcademyCatalog parseOutline(String body) {
    final data = jsonDecode(body) as Map<String, Object?>;
    final rows = data['outline'];
    final counts = data['counts'];
    final version = data['contentVersion'];
    if (data['schema'] != 3 ||
        data['protocol'] != 3 ||
        version is! String ||
        version.isEmpty ||
        rows is! List ||
        counts is! Map ||
        rows.length != counts['lessons']) {
      throw const FormatException('Incomplete Academy outline');
    }
    final levels = <String, Map<String, List<String>>>{};
    final lessons = <String, AcademyLesson>{};
    for (final row in rows.cast<Map<String, Object?>>()) {
      final id = row['id'] as String;
      final level = row['level'] as String;
      final track = row['track'] as String;
      final quiz = row['quizId'] as String?;
      if (!_id.hasMatch(id) ||
          !id.startsWith('$level-$track-') ||
          lessons.containsKey(id) ||
          (quiz != null && quiz != '$id-QUIZ')) {
        throw const FormatException('Invalid Academy lesson');
      }
      (levels[level] ??= {}).putIfAbsent(track, () => []).add(id);
      lessons[id] = AcademyLesson(
        id: id,
        level: level,
        track: track,
        revision: row['revision'] as int,
        body: {'title': row['title']},
        quiz: quiz == null
            ? null
            : AcademyQuiz(id: quiz, passMark: null, questions: const []),
      );
    }
    final exams = <String, AcademyExamBlueprint>{};
    for (final exam in (data['exams'] as List).cast<Map<String, Object?>>()) {
      final id = exam['id'] as String;
      final blueprint = AcademyExamBlueprint.parse(id, exam);
      if (blueprint != null) exams[id] = blueprint;
    }
    return AcademyCatalog(
      outlineVersion: version,
      levels: levels,
      lessons: lessons,
      planned: Map<String, int>.from(data['planned'] as Map),
      exams: exams,
    );
  }

  Future<String?> _read(String key) async {
    try {
      return await cache.read(key);
    } on Object {
      return null;
    }
  }

  Future<void> _save(String key, String data, bool required) async {
    try {
      await cache.write(key, data);
    } on Object {
      // Private browsing or a full disk must not block an online reader.
      if (required) rethrow;
    }
  }

  Future<AcademyCatalog> outline({bool download = false}) async {
    final url = base.replace(
      queryParameters: const {
        'feed': 'academy-manifest',
        'v': '3',
        'outline': '1',
      },
    );
    try {
      final response = await feed.fetchJson(url, null);
      if (response == null) throw const FormatException('Missing outline');
      final catalog = parseOutline(response.body);
      await _save('outline', response.body, download);
      return catalog;
    } on Object {
      if (download) rethrow;
      final saved = await _read('outline');
      if (saved == null) rethrow;
      return parseOutline(saved);
    }
  }

  AcademyCatalog _expand(
    AcademyCatalog index,
    AcademyLesson summary,
    Map<String, Object?> raw,
  ) {
    if (raw['schema'] != 3 ||
        raw['id'] != summary.id ||
        raw['revision'] != summary.revision ||
        raw['level'] != summary.level ||
        raw['track'] != summary.track) {
      throw const FormatException('Lesson does not match outline');
    }
    final lesson = AcademyLesson.parse(
      summary.level,
      summary.track,
      summary.id,
      raw,
    );
    if (lesson == null || lesson.quiz?.id != summary.quiz?.id) {
      throw const FormatException('Invalid lesson');
    }
    final keys = <String, AcademyQuestionKey>{};
    final answers = raw['quizKeys'];
    if (answers is Map) {
      for (final question
          in lesson.quiz?.questions ?? const <AcademyQuestion>[]) {
        final key = AcademyQuestionKey.parse(answers[question.id]);
        if (key != null && key.revision == question.revision) {
          keys[question.id] = key;
        }
      }
    }
    return AcademyCatalog(
      levels: index.levels,
      planned: index.planned,
      exams: index.exams,
      lessons: {...index.lessons, summary.id: lesson},
      keys: keys,
    );
  }

  Future<AcademyCatalog> lesson(
    AcademyCatalog index,
    String id, {
    bool download = false,
  }) async {
    final summary = index.lessons[id];
    final version = index.outlineVersion;
    if (summary == null || version == null) return index;
    final name = 'detail-$id';
    final saved = await _read(name);
    if (saved != null) {
      try {
        final raw = jsonDecode(saved) as Map<String, Object?>;
        if (raw['outlineVersion'] == version) {
          return _expand(index, summary, raw);
        }
      } on Object {
        // Discard a corrupt or mismatched entry and fetch this lesson alone.
      }
    }
    final url = base.replace(
      queryParameters: {'feed': 'academy-lesson', 'id': id},
    );
    final response = await feed.fetchJson(url, null);
    if (response == null) throw const FormatException('Missing lesson');
    final raw = jsonDecode(response.body) as Map<String, Object?>;
    final result = _expand(index, summary, raw);
    raw['outlineVersion'] = version;
    await _save(name, jsonEncode(raw), download);
    return result;
  }
}
