import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../data/academy_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_activity_engine.dart';
import '../domain/academy_models.dart';

/// Keys for tests and for finding an activity's controls.
abstract final class AcademyOpenKeys {
  static Key prompt(String activityId, String promptId) =>
      ValueKey('academy-open-prompt-$activityId-$promptId');
  static Key model(String activityId) =>
      ValueKey('academy-open-model-$activityId');
  static Key done(String activityId) =>
      ValueKey('academy-open-done-$activityId');
  static Key blank(String activityId, String itemId) =>
      ValueKey('academy-fill-$activityId-$itemId');
  static Key check(String activityId) =>
      ValueKey('academy-fill-check-$activityId');
}

/// The id of the single answer box of an open activity without prompts.
const academyOpenFreeAnswer = 'A';

/// An activity's text blocks as written, in the reading direction of the
/// app's language (a missing side falls back to the other language).
class AcademyActivityBlocks extends StatelessWidget {
  const AcademyActivityBlocks({required this.blocks, super.key});

  final List<AcademyActivityBlock> blocks;

  @override
  Widget build(BuildContext context) {
    final lang = context.l10n.localeName;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (final block in blocks)
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.xs),
            child: switch (block.type) {
              'heading' => Semantics(
                header: true,
                child: Text(
                  block.text?.forLanguage(lang) ?? '',
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              'list_item' => Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text('•  '),
                  Expanded(child: Text(block.text?.forLanguage(lang) ?? '')),
                ],
              ),
              'quote' => Container(
                width: double.infinity,
                padding: const EdgeInsetsDirectional.only(start: AppSpacing.sm),
                decoration: BoxDecoration(
                  border: BorderDirectional(
                    start: BorderSide(color: scheme.primary, width: 3),
                  ),
                ),
                child: Text(
                  block.text?.forLanguage(lang) ?? '',
                  style: theme.textTheme.bodyMedium?.copyWith(
                    fontStyle: FontStyle.italic,
                  ),
                ),
              ),
              'table' => SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                child: Table(
                  defaultColumnWidth: const IntrinsicColumnWidth(),
                  border: TableBorder.all(color: scheme.outlineVariant),
                  children: [
                    for (final row in _square(block.rows))
                      TableRow(
                        children: [
                          for (final cell in row)
                            Padding(
                              padding: const EdgeInsets.all(AppSpacing.xs),
                              child: Text(cell.forLanguage(lang) ?? ''),
                            ),
                        ],
                      ),
                  ],
                ),
              ),
              _ => Text(block.text?.forLanguage(lang) ?? ''),
            },
          ),
      ],
    );
  }

  /// Table rows padded to the same length, which [Table] requires.
  static List<List<AcademyText>> _square(List<List<AcademyText>> rows) {
    final width = rows.fold(0, (w, r) => r.length > w ? r.length : w);
    return [
      for (final r in rows)
        if (width > 0)
          [...r, for (var i = r.length; i < width; i++) const AcademyText()],
    ];
  }
}

/// An open, research or reflective activity: its text as written, a box for
/// each prompt, the model answer on request, then done. What the learner
/// writes is kept on this device so they can come back to it; a private one
/// keeps only that it was done. Never graded.
class AcademyOpenActivity extends ConsumerStatefulWidget {
  const AcademyOpenActivity({
    required this.lessonId,
    required this.activity,
    super.key,
  });

  final String lessonId;
  final AcademyActivity activity;

  @override
  ConsumerState<AcademyOpenActivity> createState() =>
      _AcademyOpenActivityState();
}

class _AcademyOpenActivityState extends ConsumerState<AcademyOpenActivity> {
  final _controllers = <String, TextEditingController>{};
  Timer? _debounce;
  AcademyUserStore? _store;
  bool _modelShown = false;
  bool _done = false;

  AcademyActivity get _activity => widget.activity;
  bool get _private => _activity.isPrivate;

  List<String> get _promptIds => _activity.prompts.isEmpty
      ? const [academyOpenFreeAnswer]
      : [for (final p in _activity.prompts) p.id];

  @override
  void initState() {
    super.initState();
    for (final id in _promptIds) {
      _controllers[id] = TextEditingController()..addListener(_changed);
    }
    unawaited(_restore());
  }

  @override
  void dispose() {
    // Text typed just before leaving is still kept (ref is gone by now).
    final pending = _debounce?.isActive ?? false;
    _debounce?.cancel();
    if (pending) unawaited(_write(_store));
    for (final c in _controllers.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _restore() async {
    final store = _store = await ref.read(academyUserStoreProvider.future);
    final stored = (await store?.activityResults(
      widget.lessonId,
    ))?[_activity.id];
    if (!mounted || stored == null) return;
    final progress = academyOpenDecode(stored);
    setState(() {
      _modelShown = progress.modelShown;
      _done = progress.done;
      if (!_private) {
        for (final e in progress.responses.entries) {
          final c = _controllers[e.key];
          if (c != null && c.text.isEmpty) {
            c.value = TextEditingValue(
              text: e.value,
              selection: TextSelection.collapsed(offset: e.value.length),
            );
          }
        }
      }
    });
  }

  void _changed() {
    if (_private) return; // A private activity's text is never written.
    _debounce?.cancel();
    _debounce = Timer(
      const Duration(milliseconds: 600),
      () => unawaited(_save()),
    );
  }

  AcademyOpenProgress get _progress => (
    responses: {for (final e in _controllers.entries) e.key: e.value.text},
    modelShown: _modelShown,
    done: _done,
  );

  Future<void> _save() async =>
      _write(_store ?? await ref.read(academyUserStoreProvider.future));

  Future<void> _write(AcademyUserStore? store) async {
    if (!_activity.trackCompletion) return;
    await store?.saveActivity(
      _activity.id,
      widget.lessonId,
      result: academyOpenEncode(_progress, private: _private),
    );
  }

  void _toggleModel() {
    setState(() => _modelShown = !_modelShown);
    if (!_private) unawaited(_save());
  }

  void _markDone() {
    setState(() => _done = true);
    if (_activity.trackCompletion) unawaited(_save());
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final lang = l10n.localeName;
    final activity = _activity;
    final byPrompt = activity.modelByPrompt;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          activity.hasModelAnswer
              ? l10n.academyActivityOpenNoteModel
              : l10n.academyActivityOpenNote,
          style: theme.textTheme.bodySmall?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        AcademyActivityBlocks(blocks: activity.blocks),
        for (final (index, id) in _promptIds.indexed) ...[
          if (activity.prompts.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(top: AppSpacing.sm),
              child: Text(
                '${l10n.digits('${index + 1}.')} ${activity.prompts[index].text.forLanguage(lang) ?? ''}',
                style: theme.textTheme.bodyLarge,
              ),
            ),
          const SizedBox(height: AppSpacing.xs),
          TextField(
            key: AcademyOpenKeys.prompt(activity.id, id),
            controller: _controllers[id],
            minLines: 2,
            maxLines: 8,
            keyboardType: TextInputType.multiline,
            decoration: InputDecoration(
              labelText: activity.prompts.isEmpty
                  ? l10n.academyActivityYourAnswer
                  : l10n.digits(l10n.academyActivityAnswerNumber(index + 1)),
              border: const OutlineInputBorder(),
            ),
          ),
          if (_modelShown && (byPrompt[id]?.isNotEmpty ?? false))
            _ModelAnswer(
              children: [
                for (final part in byPrompt[id]!)
                  Text(part.forLanguage(lang) ?? ''),
              ],
            ),
        ],
        Padding(
          padding: const EdgeInsets.only(top: AppSpacing.xs),
          child: Text(
            _private
                ? l10n.academyActivityReflectionPrivate
                : l10n.academyActivitySavedOnDevice,
            style: theme.textTheme.bodySmall,
          ),
        ),
        if (activity.hasModelAnswer)
          TextButton(
            key: AcademyOpenKeys.model(activity.id),
            onPressed: _toggleModel,
            child: Text(
              _modelShown
                  ? l10n.academyActivityHideKey
                  : l10n.academyActivityShowKey,
            ),
          ),
        if (_modelShown && activity.modelBlocks.isNotEmpty)
          _ModelAnswer(
            children: [AcademyActivityBlocks(blocks: activity.modelBlocks)],
          ),
        if (activity.completionNote?.forLanguage(lang) case final note?)
          Padding(
            padding: const EdgeInsets.only(top: AppSpacing.xs),
            child: Text(note, style: theme.textTheme.bodySmall),
          ),
        const SizedBox(height: AppSpacing.sm),
        FilledButton.tonal(
          key: AcademyOpenKeys.done(activity.id),
          onPressed: _done ? null : _markDone,
          child: Text(
            _done ? l10n.academyActivityDone : l10n.academyActivityMarkDone,
          ),
        ),
      ],
    );
  }
}

class _ModelAnswer extends StatelessWidget {
  const _ModelAnswer({required this.children});
  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      liveRegion: true,
      label: context.l10n.academyActivityModelHeading,
      child: Container(
        width: double.infinity,
        margin: const EdgeInsets.only(top: AppSpacing.xs),
        padding: const EdgeInsets.all(AppSpacing.sm),
        decoration: BoxDecoration(
          color: scheme.secondaryContainer.withValues(alpha: .5),
          borderRadius: context.corners(12),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              context.l10n.academyActivityModelHeading,
              style: Theme.of(context).textTheme.labelLarge,
            ),
            ...children,
          ],
        ),
      ),
    );
  }
}

/// Fill in the blanks: one box per item, checked only against the answers
/// the key accepts (spelling variants folded, never a different word).
class AcademyFillActivity extends ConsumerStatefulWidget {
  const AcademyFillActivity({
    required this.lessonId,
    required this.activity,
    super.key,
  });

  final String lessonId;
  final AcademyActivity activity;

  @override
  ConsumerState<AcademyFillActivity> createState() =>
      _AcademyFillActivityState();
}

class _AcademyFillActivityState extends ConsumerState<AcademyFillActivity> {
  late final Map<String, TextEditingController> _controllers = {
    for (final item in widget.activity.items)
      item.id: TextEditingController()..addListener(_clear),
  };
  AcademyActivityOutcome? _outcome;

  void _clear() {
    if (_outcome != null) setState(() => _outcome = null);
  }

  @override
  void dispose() {
    for (final c in _controllers.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _check() async {
    final outcome = academyActivityCheckBlanks(widget.activity, {
      for (final e in _controllers.entries) e.key: e.value.text,
    });
    setState(() => _outcome = outcome);
    if (!widget.activity.trackCompletion) return;
    final store = await ref.read(academyUserStoreProvider.future);
    await store?.saveActivity(
      widget.activity.id,
      widget.lessonId,
      result: academyActivityResultText(outcome),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final lang = l10n.localeName;
    final activity = widget.activity;
    final outcome = _outcome;
    final scheme = Theme.of(context).colorScheme;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        AcademyActivityBlocks(blocks: activity.blocks),
        Text(
          l10n.academyActivityFillHint,
          style: Theme.of(context).textTheme.bodySmall,
        ),
        for (final item in activity.items) ...[
          const SizedBox(height: AppSpacing.sm),
          Text(item.text.forLanguage(lang) ?? ''),
          const SizedBox(height: AppSpacing.xs),
          TextField(
            key: AcademyOpenKeys.blank(activity.id, item.id),
            controller: _controllers[item.id],
            textInputAction: TextInputAction.next,
            decoration: InputDecoration(
              labelText: l10n.academyActivityYourAnswer,
              border: const OutlineInputBorder(),
              suffixIcon: switch (outcome?.perItem[item.id]) {
                true => Icon(
                  Icons.check_circle,
                  color: scheme.primary,
                  semanticLabel: l10n.academyActivityRight,
                ),
                false => Icon(
                  Icons.cancel,
                  color: scheme.error,
                  semanticLabel: l10n.academyActivityWrong,
                ),
                null => null,
              },
            ),
          ),
          if (outcome != null)
            if (activity.feedback[item.id] case final f?)
              if ((outcome.perItem[item.id] ?? false ? f.correct : f.incorrect)
                      ?.forLanguage(lang)
                  case final text?)
                Text(text),
        ],
        const SizedBox(height: AppSpacing.sm),
        FilledButton(
          key: AcademyOpenKeys.check(activity.id),
          onPressed: _check,
          child: Text(l10n.academyActivityCheck),
        ),
        if (outcome != null)
          Semantics(
            liveRegion: true,
            child: Text(
              l10n.digits(
                l10n.academyActivityResult(outcome.correct, outcome.total),
              ),
              style: Theme.of(context).textTheme.titleSmall,
            ),
          ),
      ],
    );
  }
}
