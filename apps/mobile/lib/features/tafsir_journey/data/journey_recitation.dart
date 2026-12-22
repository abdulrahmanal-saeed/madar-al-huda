import 'package:audio_service/audio_service.dart';
import 'package:flutter/foundation.dart' show kIsWeb;

import '../../../core/audio/audio_playback.dart';
import '../../quran/data/chapter_reciters.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../quran/data/quran_services.dart';
import '../../quran/data/verse_timings.dart';

typedef JourneyVerseRange = ({
  int surah,
  int first,
  int last,
  int chapterLength,
});

List<JourneyVerseRange> journeyChapterRanges(
  MushafEdition edition,
  int first,
  int end,
) {
  if (first < 0 || end <= first || end > edition.verses.length) {
    throw ArgumentError('Invalid Journey verse range');
  }
  final firstRef = edition.verses[first].ref;
  final lastRef = edition.verses[end - 1].ref;
  return [
    for (var surah = firstRef.surah; surah <= lastRef.surah; surah++)
      (
        surah: surah,
        first: surah == firstRef.surah ? firstRef.ayah : 1,
        last: surah == lastRef.surah
            ? lastRef.ayah
            : edition.surahs[surah - 1].verses.length,
        chapterLength: edition.surahs[surah - 1].verses.length,
      ),
  ];
}

({Duration start, Duration? end}) journeyClipBounds(
  JourneyVerseRange range,
  Duration? Function(int) starts, {
  Duration? lastAyahEnd,
}) {
  final start =
      starts(range.first) ?? (range.first == 1 ? Duration.zero : null);
  final next = range.last == range.chapterLength
      ? null
      : starts(range.last + 1);
  if (start == null ||
      start.isNegative ||
      (range.last != range.chapterLength && (next == null || next <= start))) {
    throw const VerseTimingUnavailable();
  }
  // End at the publisher's last spoken sample when it precedes the next ayah.
  final end =
      lastAyahEnd != null &&
          lastAyahEnd > start &&
          (next == null || lastAyahEnd < next)
      ? lastAyahEnd
      : next;
  return (start: start, end: end);
}

class JourneyRecitation {
  const JourneyRecitation(this.quran, this.timings);

  final QuranApi quran;
  final VerseTimingApi timings;

  Future<BoundedAudio> clip(
    ChapterReciter reader,
    JourneyVerseRange range,
    MediaItem track, {
    Uri? saved,
  }) async {
    if (!reader.covers(range.surah)) throw const VerseTimingUnavailable();
    // Saved recordings, or the publisher's own when they may be fetched.
    final publisher = saved ?? reader.publisherStream(range.surah);
    final folder = reader.audioFolder;
    final completeChapter =
        range.first == 1 && range.last == range.chapterLength;
    if (publisher != null && completeChapter) {
      return (track: track, url: publisher, start: Duration.zero, end: null);
    }
    // Saved audio comes from the publisher. Apply only that recording's times.
    if (saved != null && publisher != null && folder != null) {
      final timed = await _publisherClip(folder, range, track, saved);
      if (timed != null) return timed;
    }
    if (reader.publisherFirst && publisher != null && folder != null) {
      final timed = await _publisherClip(folder, range, track, publisher);
      if (timed != null) return timed;
    }
    final foundation = reader.foundationId;
    if (foundation != null) {
      try {
        final recording = await quran.chapterTimings(
          range.surah,
          foundation,
          range.chapterLength,
        );
        final clip = journeyClipBounds(range, (ayah) {
          final ms = recording.starts[ayah];
          return ms == null ? null : Duration(milliseconds: ms);
        });
        return (
          track: track,
          url: recording.url,
          start: clip.start,
          end: clip.end,
        );
      } on Exception {
        // Try the publisher with its own exact timing table.
      }
    }
    final edition = reader.downloadBase == null && reader.streamsPublisher
        ? reader.publisher
        : null;
    if (edition != null) {
      final chapter = await timings.publisherChapter(
        edition,
        range.surah,
        range.chapterLength,
      );
      if (chapter != null) {
        final clip = journeyClipBounds(
          range,
          chapter.timeline.verifiedStart,
          // HTML audio reports time updates after the cutoff. Use the end of
          // the last recitation, before any gap leading into the next ayah.
          lastAyahEnd: kIsWeb
              ? Duration(milliseconds: chapter.ends[range.last]!)
              : null,
        );
        return (
          track: track,
          url: chapter.url,
          start: clip.start,
          end: clip.end,
        );
      }
    }
    if (publisher != null && folder != null) {
      final timed = await _publisherClip(folder, range, track, publisher);
      if (timed != null) return timed;
    }
    throw const VerseTimingUnavailable();
  }

  Future<BoundedAudio?> _publisherClip(
    Uri folder,
    JourneyVerseRange range,
    MediaItem track,
    Uri url,
  ) async {
    final timeline = await timings.timeline(
      mp3QuranTiming(folder),
      range.surah,
      verses: range.chapterLength,
    );
    if (timeline == null) return null;
    try {
      final clip = journeyClipBounds(range, timeline.verifiedStart);
      return (track: track, url: url, start: clip.start, end: clip.end);
    } on VerseTimingUnavailable {
      return null;
    }
  }
}
