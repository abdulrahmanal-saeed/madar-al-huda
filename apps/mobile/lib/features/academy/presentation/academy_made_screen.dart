import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_made_data.dart';
import '../domain/academy_made.dart';
import '../domain/academy_path.dart';
import 'academy_labels.dart';
import 'academy_path_widgets.dart';
import 'academy_track_screen.dart';
import 'academy_widgets.dart';

/// The name of a made item, or of the built-in level or subject a condition
/// names (`FND`, `FND-AQD`).
String academyMadeName(
  BuildContext context,
  AcademyMadeOutline outline,
  String id,
) {
  final l10n = context.l10n;
  final node = outline.nodes[id];
  if (node != null) return node.name(l10n.localeName);
  final parts = id.split('-');
  return parts.length == 2
      ? '${academyLevelShortTitle(l10n, parts[0])}'
            '${context.labelSeparator}${academyTrackTitle(l10n, parts[1])}'
      : academyLevelTitle(l10n, id);
}

/// Where an item, or a condition, opens.
String? academyMadeRoute(AcademyMadeOutline outline, String id) {
  final node = outline.nodes[id];
  if (node == null) {
    final parts = id.split('-');
    return parts.length == 2
        ? AppRoutes.academyTrack(parts[0], parts[1])
        : AppRoutes.academyLevel(id);
  }
  return switch (node.kind) {
    AcademyMadeKind.level ||
    AcademyMadeKind.subject => AppRoutes.academyMade(id),
    // A unit is a part of its subject's page.
    AcademyMadeKind.unit => AppRoutes.academyMade(node.parent),
    AcademyMadeKind.lesson => AppRoutes.academyLesson(id),
    AcademyMadeKind.exam => AppRoutes.academyExam(id),
  };
}

/// Opens [id], or says what it waits for.
void openAcademyMade(
  BuildContext context,
  AcademyMadeOutline outline,
  AcademyMadeStanding standing,
  String id, {
  bool replace = false,
}) {
  if (standing.isOpen(id)) {
    final route = academyMadeRoute(outline, id)!;
    if (replace) {
      context.pushReplacement(route);
    } else {
      unawaited(context.push(route));
    }
    return;
  }
  final l10n = context.l10n;
  // A closed holder closes what is in it: name what opens the holder.
  var needs = standing.blockers[id] ?? const <String>[];
  for (var i = 0; i < 4 && needs.length == 1; i++) {
    final inner = standing.blockers[needs.first];
    if (inner == null || inner.isEmpty) break;
    needs = inner;
  }
  final first = needs.firstOrNull;
  final route = first == null ? null : academyMadeRoute(outline, first);
  unawaited(
    showAcademyLockSheet(
      context,
      header: const AcademyLockHeader(),
      title: l10n.academyMadeLockedTitle(academyMadeName(context, outline, id)),
      body: l10n.academyMadeLockedBody,
      ways: [
        for (final need in needs.take(3))
          AcademyWayCard(
            icon: Icons.play_arrow_rounded,
            title: academyMadeName(context, outline, need),
          ),
        if (needs.length > 3)
          Text(
            l10n.digits(l10n.academyMadeAlso(needs.length - 3)),
            textAlign: TextAlign.center,
          ),
      ],
      primaryLabel: first == null
          ? null
          : l10n.academyContinueTrack(academyMadeName(context, outline, first)),
      primaryRoute: route,
    ),
  );
}

AcademyStepStatus _step(
  AcademyMadeOutline outline,
  AcademyMadeStanding standing,
  String id,
) {
  final next = standing.next;
  final here =
      next == id ||
      (next != null &&
          (outline.nodes[next]?.parent == id ||
              outline.nodes[outline.nodes[next]?.parent]?.parent == id ||
              outline
                      .nodes[outline.nodes[outline.nodes[next]?.parent]?.parent]
                      ?.parent ==
                  id));
  return switch (standing.of(id)) {
    AcademyMadeStatus.done => AcademyStepStatus.done,
    AcademyMadeStatus.locked => AcademyStepStatus.locked,
    AcademyMadeStatus.open =>
      here ? AcademyStepStatus.current : AcademyStepStatus.open,
  };
}

/// Lessons and exams under [node], and how many are finished.
({int done, int total}) _steps(
  AcademyMadeNode node,
  AcademyMadeStanding standing,
) {
  var done = 0;
  var total = 0;
  void visit(AcademyMadeNode n) {
    if (n.isStep) {
      total++;
      if (standing.isDone(n.id)) done++;
    }
    n.children.forEach(visit);
    n.exams.forEach(visit);
  }

  visit(node);
  return (done: done, total: total);
}

/// A made level (its subjects) or a made subject (its units).
class AcademyMadeScreen extends ConsumerWidget {
  const AcademyMadeScreen({required this.id, super.key});
  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final outline = ref.watch(academyMadeProvider).asData?.value;
    final standing = ref.watch(academyMadeStandingProvider).asData?.value;
    if (outline == null || standing == null) {
      return Scaffold(
        appBar: AppBar(),
        body: const Center(child: MadarLoader()),
      );
    }
    final node = outline.nodes[id];
    if (node == null || node.isStep || node.kind == AcademyMadeKind.unit) {
      return Scaffold(
        appBar: AppBar(),
        body: Padding(
          padding: const EdgeInsets.all(AppSpacing.gutter),
          child: Center(child: Text(l10n.academyLessonUnavailable)),
        ),
      );
    }
    final number = decimalFormat(l10n.localeName).format;
    final steps = _steps(node, standing);
    final description = node.description?.forLanguage(l10n.localeName);
    final parent = outline.nodes[node.parent];
    return Scaffold(
      appBar: AppBar(title: Text(node.name(l10n.localeName))),
      body: SafeArea(
        top: false,
        child: SingleChildScrollView(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
          child: ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                AcademyTrackHeader(
                  icon: node.kind == AcademyMadeKind.level
                      ? Icons.school_outlined
                      : Icons.menu_book_outlined,
                  position:
                      parent?.name(l10n.localeName) ??
                      (AcademyCore.levels.contains(node.parent)
                          ? academyLevelTitle(l10n, node.parent)
                          : node.name(l10n.localeName)),
                  status: academyStatusLabel(
                    context,
                    _step(outline, standing, id),
                  ),
                  facts: [
                    l10n.digits(l10n.academyStepsDone(steps.done, steps.total)),
                    if (node.optional) l10n.academyMadeOptional,
                  ],
                  progress: steps.total == 0 ? 0 : steps.done / steps.total,
                ),
                if (description != null) ...[
                  const SizedBox(height: AppSpacing.md),
                  Text(
                    description,
                    style: Theme.of(context).textTheme.bodyLarge
                        ?.copyWith(height: 1.8),
                  ),
                ],
                if (!standing.isOpen(id)) ...[
                  const SizedBox(height: AppSpacing.md),
                  OutlinedButton.icon(
                    onPressed: () =>
                        openAcademyMade(context, outline, standing, id),
                    icon: const Icon(Icons.lock_outline),
                    label: Text(
                      l10n.academyMadeLockedTitle(node.name(l10n.localeName)),
                    ),
                  ),
                ],
                const SizedBox(height: AppSpacing.md),
                if (node.kind == AcademyMadeKind.level)
                  for (final subject in node.children)
                    AcademyMadeTile(
                      outline: outline,
                      standing: standing,
                      node: subject,
                    )
                else
                  for (final unit in node.children)
                    _Unit(outline: outline, standing: standing, unit: unit),
                if (node.exams.isNotEmpty) ...[
                  AcademySectionHeading(l10n.academyExamsHeading),
                  for (final (i, exam) in node.exams.indexed)
                    _StepRow(
                      outline: outline,
                      standing: standing,
                      node: exam,
                      number: number(i + 1),
                      last: i == node.exams.length - 1,
                    ),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _Unit extends StatelessWidget {
  const _Unit({
    required this.outline,
    required this.standing,
    required this.unit,
  });

  final AcademyMadeOutline outline;
  final AcademyMadeStanding standing;
  final AcademyMadeNode unit;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final number = decimalFormat(l10n.localeName).format;
    final description = unit.description?.forLanguage(l10n.localeName);
    final notes = [
      if (unit.optional) l10n.academyMadeOptional,
      if (unit.minLessons > 0)
        l10n.digits(l10n.academyMadeMinLessons(unit.minLessons)),
    ];
    return Column(
      key: ValueKey('academy-made-${unit.id}'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AcademySectionHeading(unit.name(l10n.localeName)),
        if (description != null || notes.isNotEmpty)
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.md),
            child: Text(
              [
                ?description,
                if (notes.isNotEmpty) notes.join(context.labelSeparator),
              ].join('\n'),
              style: theme.textTheme.bodyMedium?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
                height: 1.6,
              ),
            ),
          ),
        for (final (i, item) in unit.children.indexed)
          _StepRow(
            outline: outline,
            standing: standing,
            node: item,
            number: number(i + 1),
            last: i == unit.children.length - 1,
          ),
      ],
    );
  }
}

class _StepRow extends StatelessWidget {
  const _StepRow({
    required this.outline,
    required this.standing,
    required this.node,
    required this.number,
    required this.last,
  });

  final AcademyMadeOutline outline;
  final AcademyMadeStanding standing;
  final AcademyMadeNode node;
  final String number;
  final bool last;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final exam = node.kind == AcademyMadeKind.exam;
    return AcademyLessonRow(
      key: ValueKey('academy-made-${node.id}'),
      number: number,
      title: node.name(l10n.localeName),
      caption: [
        if (exam) l10n.academyExamGenericName,
        if (exam) l10n.digits(l10n.academyPassMarkLine(node.passMark)),
        if (exam && !node.required) l10n.academyMadeOptional,
        if (!exam && node.minutes > 0)
          l10n.digits(l10n.academyMadeMinutes(node.minutes)),
      ].join(context.labelSeparator),
      status: _step(outline, standing, node.id),
      last: last,
      onTap: () => openAcademyMade(context, outline, standing, node.id),
    );
  }
}

/// A made level or subject as a card, with how far the learner is.
class AcademyMadeTile extends StatelessWidget {
  const AcademyMadeTile({
    required this.outline,
    required this.standing,
    required this.node,
    super.key,
  });

  final AcademyMadeOutline outline;
  final AcademyMadeStanding standing;
  final AcademyMadeNode node;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final steps = _steps(node, standing);
    final status = _step(outline, standing, node.id);
    return AcademyTile(
      key: ValueKey('academy-made-${node.id}'),
      leading: AcademyStatusNode(
        status: status,
        icon: node.kind == AcademyMadeKind.level
            ? Icons.school_outlined
            : Icons.menu_book_outlined,
        size: 44,
      ),
      title: node.name(l10n.localeName),
      subtitle: [
        academyStatusLabel(context, status),
        if (node.optional) l10n.academyMadeOptional,
        l10n.digits(l10n.academyStepsDone(steps.done, steps.total)),
      ].join(context.labelSeparator),
      progress: steps.total == 0 ? null : steps.done / steps.total,
      done: status == AcademyStepStatus.done,
      route: AppRoutes.academyMade(node.id),
      onTap: () => openAcademyMade(context, outline, standing, node.id),
    );
  }
}

/// On the Academy page: subjects added under [level], and with [levels] the
/// added levels and the subjects of levels that [shown] does not list.
class AcademyMadeSection extends ConsumerWidget {
  const AcademyMadeSection({
    super.key,
    this.level,
    this.levels = false,
    this.shown = const [],
  });

  final String? level;
  final bool levels;
  final List<String> shown;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final outline = ref.watch(academyMadeProvider).asData?.value;
    if (outline == null || outline.isEmpty) return const SizedBox.shrink();
    final standing = ref.watch(academyMadeStandingProvider).asData?.value;
    if (standing == null) return const SizedBox.shrink();
    final l10n = context.l10n;
    List<Widget> under(String code) => [
      if (outline.attached[code]?.isNotEmpty ?? false) ...[
        AcademySectionHeading(
          l10n.academyMadeSubjects(academyLevelTitle(l10n, code)),
        ),
        for (final node in outline.attached[code]!)
          AcademyMadeTile(outline: outline, standing: standing, node: node),
      ],
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (level != null) ...under(level!),
        if (levels) ...[
          for (final code in outline.core.levelOrder)
            if (!shown.contains(code) &&
                !outline.core.hiddenLevels.contains(code))
              ...under(code),
          if (outline.levels.isNotEmpty) ...[
            AcademySectionHeading(l10n.academyMadeHeading),
            for (final node in outline.levels)
              AcademyMadeTile(outline: outline, standing: standing, node: node),
          ],
        ],
      ],
    );
  }
}
