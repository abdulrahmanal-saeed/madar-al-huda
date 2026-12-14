import 'dart:convert';

import '../../journeys/domain/lesson_markup.dart';
import 'journey_progress.dart';

typedef JourneyTitle = ({String ar, String en});
typedef JourneyLesson = ({String text, Map<String, String> verses});
typedef JourneyOption = ({String id, String text});
typedef JourneyResourceText = ({String title, String body});
typedef JourneyRelated = ({
  String type,
  String id,
  String scope,
  String relation,
  Map<String, JourneyResourceText> previewText,
});
typedef JourneyQuestion = ({
  String id,
  String prompt,
  List<JourneyOption> options,
  String answer,
  String answerSource,
});

enum JourneyVisibility { privateStaging, published }

/// A word in the unit and its meaning, from the reviewed lesson document.
typedef JourneyVocabulary = ({String term, String meaning, String? verse});

/// The optional parts of a lesson beyond the verse-by-verse explanation.
/// Each is shown only when the reviewed lesson document has it; the app
/// never fills one in.
class JourneyLessonSections {
  const JourneyLessonSections({
    this.overview,
    this.vocabulary = const [],
    this.reflection,
  });

  static const maxVocabulary = 40;

  /// The general meaning of the whole passage.
  final String? overview;
  final List<JourneyVocabulary> vocabulary;

  /// A closing reflection.
  final String? reflection;

  bool get isEmpty =>
      overview == null && vocabulary.isEmpty && reflection == null;

  /// Reads `lessons.<language>.sections`. Absent is empty; present but
  /// malformed throws, like the rest of the unit.
  static JourneyLessonSections decode(Object? raw, List<String> verses) {
    const malformed = FormatException('Invalid Tafsir Journey sections');
    if (raw == null) return const JourneyLessonSections();
    if (raw is! Map) throw malformed;
    String? optional(Object? value) {
      if (value == null) return null;
      if (value is! String || value.trim().isEmpty) throw malformed;
      return value;
    }

    final rows = raw['vocabulary'] ?? const <Object?>[];
    if (rows is! List || rows.length > maxVocabulary) throw malformed;
    final vocabulary = <JourneyVocabulary>[];
    for (final row in rows) {
      if (row is! Map) throw malformed;
      final verse = row['verse'];
      if (verse != null && (verse is! String || !verses.contains(verse))) {
        throw malformed;
      }
      vocabulary.add((
        term: _string(row['term']),
        meaning: _string(row['meaning']),
        verse: verse as String?,
      ));
    }
    return JourneyLessonSections(
      overview: optional(raw['overview']),
      vocabulary: List.unmodifiable(vocabulary),
      reflection: optional(raw['reflection']),
    );
  }
}

class JourneyUnitContent {
  const JourneyUnitContent({
    required this.id,
    required this.title,
    required this.visibility,
    required this.verses,
    required this.lessons,
    required this.activity,
    required this.questions,
    required this.questionCount,
    required this.related,
    this.media = const [],
    this.revision,
    this.offlineLicensed = false,
    this.sections = const {},
    this.documents = const {},
  });

  static const maxBytes = 512 * 1024;
  final String id;
  final JourneyTitle title;
  final JourneyVisibility visibility;
  final List<String> verses;
  final Map<String, JourneyLesson> lessons;
  final String activity;
  final List<JourneyQuestion> questions;
  final int questionCount;
  final List<JourneyRelated> related;
  final List<JourneyMedia> media;
  final String? revision;
  final bool offlineLicensed;

  /// The lesson's optional parts per language, when the document has them.
  final Map<String, JourneyLessonSections> sections;

  JourneyLessonSections sectionsFor(String language) =>
      sections[language] ?? const JourneyLessonSections();

  /// The finished lesson per language, in `madar.lesson/1` markup, drawn by
  /// the same reader as a journey session's lesson. Optional: a unit
  /// without one keeps its verse explanations and lesson text.
  final Map<String, LessonDocument> documents;

  /// The finished lesson for [language], or the other language's as a
  /// stand-in when only that one exists.
  LessonDocument? lessonDocument(String language) =>
      documents[language] ?? documents[language == 'ar' ? 'en' : 'ar'];

  /// The language [lessonDocument] is written in.
  String lessonLanguage(String language) => documents.containsKey(language)
      ? language
      : (language == 'ar' ? 'en' : 'ar');

  bool get canDownload =>
      visibility == JourneyVisibility.published &&
      offlineLicensed &&
      revision != null;

  static JourneyUnitContent decode(
    String text, {
    required int order,
    required List<String> verses,
    required JourneyVisibility expected,
  }) {
    const malformed = FormatException('Invalid Tafsir Journey content');
    final data = jsonDecode(text);
    if (data is! Map<String, dynamic> ||
        data['version'] != 1 ||
        data['id'] != journeyUnitId(order) ||
        data['visibility'] !=
            (expected == JourneyVisibility.privateStaging
                ? 'private_staging'
                : 'published')) {
      throw malformed;
    }
    final keys = data['verses'];
    if (keys is! List || keys.length != verses.length) throw malformed;
    for (var i = 0; i < keys.length; i++) {
      if (keys[i] != verses[i]) throw malformed;
    }
    final revision = data['revision'];
    if (expected == JourneyVisibility.published &&
        (revision is! String ||
            !_revision.hasMatch(revision) ||
            data['editorial'] != 'approved' ||
            data['rights'] != 'cleared')) {
      throw malformed;
    }
    final title = data['title'];
    final documents = data['lessons'];
    if (title is! Map || documents is! Map) throw malformed;

    final sections = <String, JourneyLessonSections>{};
    final finished = <String, LessonDocument>{};
    JourneyLesson lesson(String language) {
      final entry = documents[language];
      if (entry is! Map ||
          entry['verses'] is! Map ||
          entry['text'] is! String) {
        throw malformed;
      }
      final lines = <String, String>{};
      final values = entry['verses'] as Map;
      for (final verse in verses) {
        final paragraph = values[verse];
        if (paragraph is! String || paragraph.isEmpty) throw malformed;
        lines[verse] = paragraph;
      }
      final parts = JourneyLessonSections.decode(entry['sections'], verses);
      if (!parts.isEmpty) sections[language] = parts;
      // A finished lesson is optional. One that is not text is a broken
      // file; one that does not parse is left out, and the unit's older
      // texts stay in its place.
      final markup = entry['lesson'];
      if (markup != null) {
        if (markup is! String) throw malformed;
        if (LessonDocument.parse(markup) case final document?) {
          finished[language] = document;
        }
      }
      return (text: entry['text'] as String, verses: Map.unmodifiable(lines));
    }

    final questionRows = data['questions'];
    final questionCount = data['questionCount'];
    final activity = data['activity'];
    final relationRows = data['related'];
    if (questionRows is! List ||
        questionCount is! int ||
        questionCount < questionRows.length ||
        questionCount > 5 ||
        activity is! String ||
        relationRows is! List) {
      throw malformed;
    }
    final questions = <JourneyQuestion>[];
    final questionIds = <String>{};
    for (final q in questionRows) {
      if (q is! Map || q['options'] is! List) throw malformed;
      final id = _string(q['id']);
      final options = <JourneyOption>[];
      final optionIds = <String>{};
      for (final choice in q['options'] as List) {
        if (choice is! Map) throw malformed;
        final optionId = _string(choice['id']);
        if (!optionIds.add(optionId)) throw malformed;
        options.add((id: optionId, text: _string(choice['text'])));
      }
      final answer = _string(q['answer']);
      if (!questionIds.add(id) ||
          options.length < 2 ||
          options.length > 5 ||
          !optionIds.contains(answer)) {
        throw malformed;
      }
      questions.add((
        id: id,
        prompt: _string(q['prompt']),
        options: List.unmodifiable(options),
        answer: answer,
        answerSource: _string(q['answerSource']),
      ));
    }
    final related = <JourneyRelated>[];
    for (final value in relationRows) {
      if (value is! Map ||
          value['scope'] is! String ||
          value['relation'] is! String) {
        throw malformed;
      }
      if (expected == JourneyVisibility.published &&
          value['publicationStatus'] != 'published') {
        continue;
      }
      final type = _string(value['type']);
      final id = _string(value['id']);
      if (_relatedId.hasMatch(id) &&
          {'article', 'fiqh_issue', 'name_of_allah'}.contains(type)) {
        related.add((
          type: type,
          id: id,
          scope: value['scope'] as String,
          relation: value['relation'] as String,
          previewText: expected == JourneyVisibility.privateStaging
              ? _previewText(value['previewText'])
              : const {},
        ));
      }
    }
    return JourneyUnitContent(
      id: journeyUnitId(order),
      title: (ar: _string(title['ar']), en: _string(title['en'])),
      visibility: expected,
      verses: List.unmodifiable(verses),
      lessons: {'ar': lesson('ar'), 'en': lesson('en')},
      sections: Map.unmodifiable(sections),
      documents: Map.unmodifiable(finished),
      activity: activity,
      questions: List.unmodifiable(questions),
      questionCount: questionCount,
      related: List.unmodifiable(related),
      revision: revision is String ? revision : null,
      offlineLicensed:
          expected == JourneyVisibility.published &&
          data['offlineLicensed'] == true,
      media: expected == JourneyVisibility.published
          ? JourneyMedia.decode(data['media'])
          : const [],
    );
  }
}

Map<String, JourneyResourceText> _previewText(Object? raw) => {
  if (raw is Map)
    for (final locale in ['ar', 'en'])
      if (raw[locale] case {
        'title': final String title,
        'body': final String body,
      })
        if (title.isNotEmpty && body.isNotEmpty)
          locale: (title: title, body: body),
};

final _revision = RegExp(r'^[a-f0-9]{64}$');
final _relatedId = RegExp(r'^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}$');
String _string(Object? value) => value is String && value.trim().isNotEmpty
    ? value
    : throw const FormatException('Missing Tafsir Journey text');

class JourneyMedia {
  const JourneyMedia({
    required this.title,
    required this.url,
    required this.language,
    required this.video,
    required this.bytes,
    required this.digest,
    required this.offlineLicensed,
  });

  final String title;
  final Uri url;
  final String language;
  final bool video;
  final int bytes;
  final String digest;
  final bool offlineLicensed;

  static List<JourneyMedia> decode(Object? rows) {
    if (rows is! List) return const [];
    final result = <JourneyMedia>[];
    for (final row in rows) {
      if (row is! Map ||
          row['editorial'] != 'approved' ||
          row['rights'] != 'cleared' ||
          row['publicationStatus'] != 'published') {
        continue;
      }
      final url = Uri.tryParse(
        row['url'] is String ? row['url'] as String : '',
      );
      final digest = row['sha256'];
      final bytes = row['bytes'];
      final format = row['format'];
      final language = row['language'];
      if (url?.scheme != 'https' ||
          url!.host != 'quran.abdulrahmanalsaeed.com' ||
          url.userInfo.isNotEmpty ||
          url.hasFragment ||
          url.query.isNotEmpty ||
          !url.path.startsWith('/tafsir-journey-media/') ||
          digest is! String ||
          !_revision.hasMatch(digest) ||
          bytes is! int ||
          bytes < 1 ||
          bytes > 100 * 1024 * 1024 ||
          (format != 'audio' && format != 'video') ||
          (language != 'ar' && language != 'en') ||
          row['title'] is! String ||
          (row['title'] as String).trim().isEmpty) {
        continue;
      }
      result.add(
        JourneyMedia(
          title: row['title'] as String,
          url: url,
          language: language as String,
          video: format == 'video',
          bytes: bytes,
          digest: digest,
          offlineLicensed: row['offlineLicensed'] == true,
        ),
      );
    }
    return List.unmodifiable(result);
  }
}
