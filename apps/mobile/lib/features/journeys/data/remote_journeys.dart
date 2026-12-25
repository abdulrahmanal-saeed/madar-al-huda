import 'dart:async';

import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/hosted_feed.dart';
import '../../tafsir_journey/domain/tafsir_journey_policy.dart';
import '../domain/journey_definition.dart';
import '../domain/lesson_markup.dart';

/// Journeys the owner released from the dashboard. A standard journey (one
/// that needs no screen of its own) reaches the app through this feed, so it
/// needs no app release. The server lists a journey only when every one of
/// its sessions is approved, and the app checks the definition again.
final journeysFeedUrl = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
  'feed': 'journeys',
});

/// The released words of one session.
Uri journeySessionUrl(String journeyId, String sessionId) => Uri.https(
  'quran.abdulrahmanalsaeed.com',
  '/admin/',
  {'feed': 'journey-session', 'journey': journeyId, 'session': sessionId},
);

/// One released journey and how the owner wants it shown.
class RemoteJourney {
  const RemoteJourney({
    required this.definition,
    this.homeVisible = true,
    this.homePriority = 100,
    this.offline = false,
    this.cover,
  });

  final JourneyDefinition definition;

  /// The picture the owner chose for the journey's card, from the journeys'
  /// own media folder.
  final Uri? cover;

  /// Whether the journey may show on Home. It is always in the journeys list.
  final bool homeVisible;

  /// Lower comes first.
  final int homePriority;

  /// Whether the owner allows the sessions to be kept for offline reading.
  final bool offline;

  String get id => definition.id;
}

/// Reads the journeys feed. Anything this version cannot trust is left out:
/// a definition that is not marked published, one that does not validate,
/// one whose id differs from its row, and the built-in Tafsir Journey, which
/// has its own screen.
List<RemoteJourney> parseRemoteJourneys(Object? raw) {
  if (raw is! Map<String, dynamic> || raw['version'] != 1) {
    throw const FormatException('Unknown journeys feed');
  }
  final rows = raw['journeys'];
  if (rows is! List) throw const FormatException('Missing journeys');
  final seen = <String>{};
  final journeys = <RemoteJourney>[];
  for (final row in rows.whereType<Map<String, dynamic>>()) {
    final definition = JourneyDefinition.parse(row['definition']);
    final id = row['id'];
    if (definition == null ||
        definition.id != id ||
        definition.id == tafsirJourneyId ||
        definition.publication != JourneyPublicationState.published ||
        definition.validate().isNotEmpty ||
        !seen.add(definition.id)) {
      continue;
    }
    final priority = row['homePriority'];
    journeys.add(
      RemoteJourney(
        definition: definition,
        homeVisible: row['homeVisible'] != false,
        homePriority: priority is int ? priority : 100,
        offline: row['offline'] == true,
        cover: journeyCover(row['cover']),
      ),
    );
  }
  journeys.sort((a, b) {
    final byPriority = a.homePriority.compareTo(b.homePriority);
    return byPriority != 0 ? byPriority : a.id.compareTo(b.id);
  });
  return List.unmodifiable(journeys);
}

final _coverPath = RegExp(
  r'^/journey-media/[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._/-]*'
  r'\.(?:jpg|jpeg|png|webp)$',
);

/// The address of a card picture named by the feed, or null: only a picture
/// of the journeys' own media folder is ever loaded.
Uri? journeyCover(Object? path) =>
    path is String && _coverPath.hasMatch(path) && !path.contains('..')
    ? Uri.https(journeysFeedUrl.host, path)
    : null;

final _pictureName = RegExp(r'^[a-z0-9][a-z0-9-]{0,62}\.(?:webp|jpg|png)$');

/// The address of a story's picture: always a file of that journey's own
/// media folder on the app's server, never an address from the text.
Uri? journeyPicture(String journeyId, String file) =>
    isJourneyId(journeyId) && _pictureName.hasMatch(file)
    ? Uri.https(journeysFeedUrl.host, '/journey-media/$journeyId/$file')
    : null;

/// The released journeys, from the last copy the device saved when the
/// server cannot be reached. Empty until the first answer, and when the
/// journeys pages are switched off in this build.
final remoteJourneysProvider = FutureProvider<List<RemoteJourney>>((ref) {
  final lifecycle = AppLifecycleListener(onResume: ref.invalidateSelf);
  ref.onDispose(lifecycle.dispose);
  return ref
      .watch(hostedFeedProvider)
      .load<List<RemoteJourney>>(
        url: journeysFeedUrl,
        cacheName: 'madar-journeys-v1',
        decode: parseRemoteJourneys,
        fallback: () async => const [],
      );
});

/// Document kinds a session can carry and the app shows as text.
///
/// `lesson` is one finished lesson in the `madar.lesson/1` markup (see
/// [LessonDocument]). Apps from before it skip it, since they keep only
/// the kinds they know, and go on showing the session's `overview`.
///
/// `story` is the same lesson with its pictures and a question (see
/// [LessonDocument]). Apps from before it go on showing the `lesson`.
const journeyDocumentKinds = {
  'overview',
  'detailed',
  'reflection',
  'note',
  'vocabulary',
  'lesson',
  'story',
};

/// The reviewed words of one session, as the owner released them.
class JourneySessionContent {
  const JourneySessionContent({
    required this.journeyId,
    required this.sessionId,
    this.title,
    this.documents = const [],
  });

  final String journeyId;
  final String sessionId;
  final JourneyText? title;
  final List<({String kind, String language, String text})> documents;

  /// The text of [kind] in [language]. Arabic stands in when a document has
  /// no English yet, since the reviewed words are Arabic first.
  String? text(String kind, String language) {
    String? pick(String lang) => documents
        .where((doc) => doc.kind == kind && doc.language == lang)
        .map((doc) => doc.text)
        .where((text) => text.trim().isNotEmpty)
        .firstOrNull;
    return pick(language) ?? (language == 'ar' ? null : pick('ar'));
  }

  /// The finished lesson in [language], or null when the session has none
  /// or its markup does not parse. Arabic stands in for a missing English
  /// lesson, as for the other documents; [lessonLanguage] says which one
  /// was found, so it is drawn in its own direction.
  LessonDocument? lesson(String language) {
    if (text('story', language) case final raw?) {
      if (LessonDocument.parse(raw, story: true) case final story?) {
        return story;
      }
    }
    final raw = text('lesson', language);
    return raw == null ? null : LessonDocument.parse(raw);
  }

  /// The language of the lesson [lesson] returns for [language].
  String lessonLanguage(String language) =>
      documents.any(
        (doc) =>
            doc.kind == 'lesson' &&
            doc.language == language &&
            doc.text.trim().isNotEmpty,
      )
      ? language
      : 'ar';

  /// A vocabulary document lists one `term: meaning` pair a line.
  List<({String term, String meaning})> vocabulary(String language) {
    final raw = text('vocabulary', language);
    if (raw == null) return const [];
    return [
      for (final line in raw.split('\n'))
        if (line.indexOf(':') case final at when at > 0)
          if (line.substring(0, at).trim() case final term when term.isNotEmpty)
            if (line.substring(at + 1).trim() case final meaning
                when meaning.isNotEmpty)
              (term: term, meaning: meaning),
    ];
  }

  static JourneySessionContent parse(
    Object? raw, {
    required String journeyId,
    required String sessionId,
  }) {
    if (raw is! Map<String, dynamic> ||
        raw['version'] != 1 ||
        raw['journeyId'] != journeyId ||
        raw['id'] != sessionId ||
        raw['documents'] is! List) {
      throw const FormatException('Unknown session content');
    }
    return JourneySessionContent(
      journeyId: journeyId,
      sessionId: sessionId,
      title: JourneyText.parse(raw['title']),
      documents: List.unmodifiable([
        for (final doc
            in (raw['documents'] as List).whereType<Map<String, dynamic>>())
          if (doc['kind'] case final String kind
              when journeyDocumentKinds.contains(kind))
            if (doc['language'] case final String language
                when language == 'ar' || language == 'en')
              if (doc['plainText'] case final String text)
                (kind: kind, language: language, text: text),
      ]),
    );
  }
}

/// The name of the copy of one session's words kept on the device.
String journeySessionCacheName(String journeyId, String sessionId) =>
    'madar-journey-$journeyId-$sessionId';

/// One session's released words, kept on the device after the first read so
/// a session opened once can be read again offline.
final journeySessionContentProvider = FutureProvider.autoDispose
    .family<JourneySessionContent?, ({String journeyId, String sessionId})>((
      ref,
      key,
    ) {
      if (!isJourneyId(key.journeyId) || !isJourneyId(key.sessionId)) {
        return Future.value();
      }
      return ref
          .watch(hostedFeedProvider)
          .load<JourneySessionContent?>(
            url: journeySessionUrl(key.journeyId, key.sessionId),
            cacheName: journeySessionCacheName(key.journeyId, key.sessionId),
            decode: (raw) => JourneySessionContent.parse(
              raw,
              journeyId: key.journeyId,
              sessionId: key.sessionId,
            ),
            fallback: () async => null,
          );
    });
