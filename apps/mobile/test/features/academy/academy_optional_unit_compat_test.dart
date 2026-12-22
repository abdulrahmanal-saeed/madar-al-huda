import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/domain/academy_path.dart';

// M4-01 / REQ-044. Synthetic ids only.
//
// The server publishes optional curriculum units through a separate, additive
// projection and never through the lesson feed this reader (and every
// installed copy of it) uses to compute the required path. These tests pin the
// two facts that design relies on:
//  1. an installed reader given the same lesson feed, with or without the
//     additive curriculum data beside it, opens exactly the same steps;
//  2. a lesson published into a track the legacy way WOULD change the path,
//     which is why the server refuses to publish unit lessons that way.
Map<String, Object?> _lesson(String id) => {
  'revision': 1,
  'lesson': {
    'id': id,
    'title': const {'en': 'T'},
    'blocks': const <Object?>[],
  },
};

Map<String, Object?> _feed({
  List<String> aqd = const ['FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03'],
  Map<String, Object?> extra = const {},
}) => {
  'catalog': {
    'levels': {
      'FND': {
        'AQD': aqd,
        'PUR': ['FND-PUR-01'],
      },
      'INT': {
        'AQD': ['INT-AQD-01'],
      },
    },
  },
  'lessons': {
    'FND': {
      'AQD': {for (final id in aqd) id: _lesson(id)},
      'PUR': {'FND-PUR-01': _lesson('FND-PUR-01')},
    },
    'INT': {
      'AQD': {'INT-AQD-01': _lesson('INT-AQD-01')},
    },
  },
  ...extra,
};

// What a curriculum-aware server would add beside the lesson feed.
const _curriculum = {
  'schema': 1,
  'version': 1,
  'units': [
    {
      'key': 'bonus-unit',
      'level': 'FND',
      'track': 'AQD',
      'optional': true,
      'after': 'FND-AQD-02',
      'lessons': [
        {'id': 'FND-AQD-101', 'revision': 1, 'hash': 'x'},
      ],
    },
  ],
};

/// Every step status the learner sees, as one comparable map.
Map<String, String> _snapshot(AcademyCatalog catalog, AcademyPath path) => {
  for (final level in path.levels)
    for (final track in path.tracks[level] ?? const <String>[]) ...{
      'track:$level-$track': path.track(level, track).name,
      for (final id in catalog.levels[level]?[track] ?? const <String>[])
        id: path.lesson(id).name,
    },
};

void main() {
  final legacy = AcademyCatalog.fromFeed(_feed());
  final withUnit = AcademyCatalog.fromFeed(
    _feed(extra: {'curriculum': _curriculum}),
  );

  test('additive curriculum data beside the lesson feed does not change the catalog an installed reader builds', () {
    expect(withUnit.levels, legacy.levels);
    expect(withUnit.lessons.keys.toList(), legacy.lessons.keys.toList());
    expect(withUnit.lessons.containsKey('FND-AQD-101'), isFalse);
  });

  test('a new learner and a part-way learner open exactly the same steps', () {
    final done = {'FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03', 'FND-PUR-01'};
    for (final completed in [
      <String>{},
      done,
      {'FND-AQD-01'},
    ]) {
      final before = computeAcademyPath(
        catalog: legacy,
        completed: completed,
        touched: completed,
      );
      final after = computeAcademyPath(
        catalog: withUnit,
        completed: completed,
        touched: completed,
      );
      expect(_snapshot(withUnit, after), _snapshot(legacy, before));
    }
  });

  test('a learner who cleared a track keeps it cleared and the next track stays open', () {
    final done = {'FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03'};
    final path = computeAcademyPath(
      catalog: withUnit,
      completed: done,
      touched: done,
    );
    expect(path.track('FND', 'AQD'), AcademyStepStatus.done);
    expect(path.track('FND', 'PUR').isOpen, isTrue);
    expect(path.lesson('FND-PUR-01'), AcademyStepStatus.current);
  });

  test('contrast: a lesson published the legacy way into the track reopens it, which is why units never take that route', () {
    final done = {'FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03'};
    final leaked = AcademyCatalog.fromFeed(
      _feed(aqd: ['FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03', 'FND-AQD-101']),
    );
    final path = computeAcademyPath(
      catalog: leaked,
      completed: done,
      touched: done,
    );
    expect(path.track('FND', 'AQD'), isNot(AcademyStepStatus.done));
    expect(path.track('FND', 'PUR').isOpen, isFalse);
    // The same learner is protected only if the app remembered the clearance.
    final remembered = computeAcademyPath(
      catalog: leaked,
      completed: done,
      touched: done,
      rememberedTracks: {academyTrackKey('FND', 'AQD')},
    );
    expect(remembered.track('FND', 'AQD').isCleared, isTrue);
  });
}
