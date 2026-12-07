/// Practice activities: pure checking, no storage and no scoring toward a
/// certificate. A matching, classification or sorting activity is checked
/// item by item against the published key. An ordering activity whose key
/// gives every item one position (P1, P2, ... or 1, 2, ...) is checked
/// position by position. A short answer is written, then compared by the
/// learner with the model answer (never auto-graded). A reflection is written
/// for the learner alone: it is never stored or sent. Anything else is shown
/// with its model answer when the learner asks.
library;

import 'academy_models.dart';

enum AcademyActivityMode {
  /// The learner assigns each item a target; the key checks it.
  assign,

  /// Each item has its own explicitly supplied choices.
  choice,

  /// The learner puts the items in order; the key's positions check it.
  order,

  /// The learner writes a short answer, then sees the model answer.
  write,

  /// The learner writes for themselves; nothing is kept or sent.
  reflect,

  /// Nothing is graded; the learner studies, then marks it done.
  study,
}

const _assignTypes = {'matching', 'classification', 'sorting'};

AcademyActivityMode academyActivityMode(AcademyActivity activity) {
  if (activity.isPrivate || activity.type == 'reflection') {
    return AcademyActivityMode.reflect;
  }
  if (activity.itemOptions.isNotEmpty && activity.type != 'ordering') {
    return academyActivityHasValidChoices(activity)
        ? AcademyActivityMode.choice
        : AcademyActivityMode.study;
  }
  if (activity.type == 'ordering') {
    return academyActivityPositions(activity) != null
        ? AcademyActivityMode.order
        : AcademyActivityMode.study;
  }
  if (activity.type == 'short_answer') return AcademyActivityMode.write;
  return _assignTypes.contains(activity.type) &&
          activity.key.isNotEmpty &&
          academyActivityTargets(activity).length >= 2
      ? AcademyActivityMode.assign
      : AcademyActivityMode.study;
}

/// Do not grade an incomplete mixed activity or invent distractors.
bool academyActivityHasValidChoices(AcademyActivity activity) {
  if (activity.items.isEmpty) return false;
  final ids = activity.items.map((item) => item.id).toSet();
  if (ids.length != activity.items.length ||
      activity.key.length != ids.length ||
      activity.itemOptions.length != ids.length) {
    return false;
  }
  for (final item in activity.items) {
    final options = activity.itemOptions[item.id] ?? const [];
    final optionIds = options.map((o) => o.id).toSet();
    final key = activity.key[item.id] ?? const [];
    if (options.length < 2 ||
        optionIds.length != options.length ||
        key.length != 1 ||
        !optionIds.contains(key.single)) {
      return false;
    }
  }
  return true;
}

final _position = RegExp(r'^[A-Z]*(\d+)$');

/// Item id to its 1-based position, when the key gives each item exactly one
/// position and the positions are 1..n with none repeated; otherwise null.
Map<String, int>? academyActivityPositions(AcademyActivity activity) {
  if (activity.items.length < 2) return null;
  final out = <String, int>{};
  for (final item in activity.items) {
    final targets = activity.key[item.id];
    if (targets == null || targets.length != 1) return null;
    final m = _position.firstMatch(targets.single);
    if (m == null) return null;
    out[item.id] = int.parse(m.group(1)!);
  }
  final positions = out.values.toSet();
  final n = activity.items.length;
  if (positions.length != n) return null;
  for (var i = 1; i <= n; i++) {
    if (!positions.contains(i)) return null;
  }
  return out;
}

/// Checks an ordering: [order] lists item ids from first to last.
AcademyActivityOutcome academyActivityCheckOrder(
  AcademyActivity activity,
  List<String> order,
) {
  final positions = academyActivityPositions(activity) ?? const {};
  final perItem = <String, bool>{for (final id in positions.keys) id: false};
  for (var i = 0; i < order.length; i++) {
    if (positions[order[i]] == i + 1) perItem[order[i]] = true;
  }
  return (
    correct: perItem.values.where((v) => v).length,
    total: perItem.length,
    perItem: perItem,
  );
}

/// The items the learner places, in published order: those the key names.
List<AcademyOption> academyActivityPlaceable(AcademyActivity activity) => [
  for (final item in activity.items)
    if (activity.key.containsKey(item.id)) item,
];

/// What an item can be assigned to: the categories when there are any,
/// otherwise the items the key points at.
List<AcademyOption> academyActivityTargets(AcademyActivity activity) {
  if (activity.categories.isNotEmpty) return activity.categories;
  final targetIds = {for (final t in activity.key.values) ...t};
  return [
    for (final item in activity.items)
      if (targetIds.contains(item.id)) item,
  ];
}

typedef AcademyActivityOutcome = ({
  int correct,
  int total,
  Map<String, bool> perItem,
});

/// Checks [answers] (item id to chosen target id). An unanswered item counts
/// as wrong, so a partial attempt can never read as complete.
AcademyActivityOutcome academyActivityCheck(
  AcademyActivity activity,
  Map<String, String> answers,
) {
  final perItem = <String, bool>{};
  for (final item in academyActivityPlaceable(activity)) {
    final chosen = answers[item.id];
    perItem[item.id] =
        chosen != null &&
        (activity.key[item.id] ?? const []).contains(chosen) &&
        (!activity.itemOptions.containsKey(item.id) ||
            activity.itemOptions[item.id]!.any((o) => o.id == chosen));
  }
  return (
    correct: perItem.values.where((v) => v).length,
    total: perItem.length,
    perItem: perItem,
  );
}

/// How a result is stored with the activity: `3/4`, or `done` for study.
String academyActivityResultText(AcademyActivityOutcome outcome) =>
    '${outcome.correct}/${outcome.total}';

/// The order an ordering activity starts in: the published items rotated so
/// the answer is never shown already in place (the same every time).
List<String> academyActivityStartOrder(AcademyActivity activity) {
  final ids = [for (final i in activity.items) i.id];
  final positions = academyActivityPositions(activity);
  if (positions == null || ids.length < 2) return ids;
  final solved = [...ids]
    ..sort((a, b) => positions[a]!.compareTo(positions[b]!));
  var start = [...ids.skip(1), ids.first];
  for (var shift = 1; shift < ids.length; shift++) {
    start = [...ids.skip(shift), ...ids.take(shift)];
    if (!_sameOrder(start, solved)) return start;
  }
  return start;
}

bool _sameOrder(List<String> a, List<String> b) {
  for (var i = 0; i < a.length; i++) {
    if (a[i] != b[i]) return false;
  }
  return true;
}
