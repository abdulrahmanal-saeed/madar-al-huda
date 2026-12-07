/// Practice activities: pure checking, no storage and no scoring toward a
/// certificate. A matching, classification or sorting activity is checked
/// item by item against the published key; anything else (ordering,
/// scenarios, short answers, reflections) is shown with its model answer
/// when the learner asks, and is never auto-graded.
library;

import 'academy_models.dart';

enum AcademyActivityMode {
  /// The learner assigns each item a target; the key checks it.
  assign,

  /// Nothing is graded; the learner studies, then marks it done.
  study,
}

const _assignTypes = {'matching', 'classification', 'sorting'};

AcademyActivityMode academyActivityMode(AcademyActivity activity) =>
    _assignTypes.contains(activity.type) &&
        activity.key.isNotEmpty &&
        academyActivityTargets(activity).length >= 2
    ? AcademyActivityMode.assign
    : AcademyActivityMode.study;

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
        chosen != null && (activity.key[item.id] ?? const []).contains(chosen);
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
