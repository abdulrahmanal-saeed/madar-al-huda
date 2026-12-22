import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/learning/data/learning_catalog.dart'
    show LessonFormat;
import 'package:madar_al_huda/features/library/domain/library_sections.dart';

// M4-04 (REQ-032/033): the shipped reader keeps identifying a series by its id and an episode by its number, whatever the server adds
// around them (order, aliases, covers, content types). These tests run the real parser against the shapes the server now publishes.

const seasonId = 'season-0123456789abcdef';

Map<String, Object?> episode(
  int number,
  String name, [
  Map<String, Object?> extra = const {},
  int file = 0,
]) => {
  'id': 'ep-$number',
  'number': number,
  'title': {'ar': 'حلقة $name', 'en': 'Episode $name'},
  'media': {
    'audio': {
      'file': 'Library-${(number + file).toString().padLeft(32, '0')}.mp3',
      'bytes': 2048,
    },
  },
  ...extra,
};

Map<String, Object?> section(
  List<Map<String, Object?>> episodes, [
  Map<String, Object?> extra = const {},
]) => {
  'id': 's-seerah',
  'kind': 'links',
  'visible': true,
  'title': {'ar': 'السيرة', 'en': 'Seerah'},
  'items': <Object?>[],
  'seasons': [
    {
      'id': seasonId,
      'title': {'ar': 'الأول', 'en': 'One'},
      'episodes': episodes,
    },
  ],
  ...extra,
};

Map<String, Object?> feed(Map<String, Object?> series) => {
  'version': 1,
  'appearance': {
    'sections': [series],
  },
};

LinksEntry read(Map<String, Object?> series) =>
    librarySectionsFrom(feed(series)).whereType<LinksEntry>().single;

void main() {
  test('episodes are identified by number: a custom order moves their place only; aliases, covers and a content type change no reference', () {
    final plain = read(
      section([episode(1, 'a'), episode(2, 'b'), episode(3, 'c')]),
    );
    // What the server publishes after the owner moved episode 2 to the top and added aliases, a cover and a content type.
    final moved = read(
      section(
        [
          episode(2, 'b', {'order': 1}),
          episode(1, 'a', {'order': 2}),
          episode(3, 'c', {'order': 3}),
        ],
        {
          'contentType': 'seerah',
          'aliases': ['seerah-old', 'السيرة القديمة'],
          'cover': 'https://example.org/cover.png',
        },
      ),
    );
    expect(plain.id, moved.id);
    expect(plain.seasons.single.episodes.map((e) => e.number), [1, 2, 3]);
    // M4-12: the owner's order is what is shown.
    expect(moved.seasons.single.episodes.map((e) => e.number), [2, 1, 3]);
    Set<String> references(LinksEntry entry) => {
      for (final episode in entry.seasons.single.episodes)
        entry.seasons.single.trackId(episode),
    };
    expect(references(moved), references(plain));
    final before = plain.seasons.single.queue(LessonFormat.audio, 2).first;
    final after = moved.seasons.single.queue(LessonFormat.audio, 2).first;
    expect(after.number, before.number);
    expect(after.media.keys, before.media.keys);
    expect(
      after.media[LessonFormat.audio]?.fileName,
      before.media[LessonFormat.audio]?.fileName,
    );
  });

  test('the resume key of a season episode survives a season being reordered or covered', () {
    final first = read(section([episode(1, 'a'), episode(2, 'b')]));
    final reordered = librarySectionsFrom({
      'version': 1,
      'appearance': {
        'sections': [
          {
            ...section([episode(1, 'a'), episode(2, 'b')]),
            'seasons': [
              {
                'id': 'season-fedcba9876543210',
                'title': {'ar': 'الثاني', 'en': 'Two'},
                'cover': 'https://example.org/season.png',
                'episodes': [episode(1, 'z', const {}, 100)],
              },
              {
                'id': seasonId,
                'title': {'ar': 'الأول', 'en': 'One'},
                'episodes': [episode(1, 'a'), episode(2, 'b')],
              },
            ],
          },
        ],
      },
    }).whereType<LinksEntry>().single;
    Map<String, List<int>> seasonKey(LinksEntry entry) => {
      for (final season in entry.seasons)
        season.id: season.episodes.map((e) => e.number).toList(),
    };
    expect(
      seasonKey(reordered)[first.seasons.single.id],
      seasonKey(first)[first.seasons.single.id],
    );
  });

  test(
    'an episode without a usable file never becomes a different episode',
    () {
      final broken = read(
        section([
          episode(1, 'a'),
          {
            ...episode(2, 'b'),
            'media': {
              'audio': {'file': '../escape.mp3', 'bytes': 2048},
            },
          },
        ]),
      );
      expect(broken.seasons.single.episodes.map((e) => e.number), [1]);
    },
  );

  test('a series that carries only server-side fields is still the same series for the app', () {
    final legacy = librarySectionsFrom({
      'version': 1,
      'appearance': {
        'sections': [
          {
            'id': 's-companions',
            'kind': 'links',
            'visible': true,
            'title': {'ar': 'الصحابة', 'en': 'Companions'},
            'items': [
              {
                'title': {'ar': 'رابط', 'en': 'Link'},
                'url': 'https://example.org/a',
              },
            ],
            'contentType': 'companions',
            'aliases': ['sahaba'],
          },
        ],
      },
    }).whereType<LinksEntry>().single;
    expect(legacy.id, 's-companions');
    expect(legacy.links, hasLength(1));
  });
}
