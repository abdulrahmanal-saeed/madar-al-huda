import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_models.dart';
import '../domain/academy_review.dart';

/// A published card with the schedule row that made it due.
typedef AcademyDueCard = ({AcademyCard card, AcademyReviewCard row});

/// The cards due today (at most [academyDailyReviewSize]). Cards of every
/// published lesson are put in the schedule first, new ones at the first
/// step; the schedule itself lives only on this device.
Future<List<AcademyDueCard>> academyDueCards(
  AcademyUserStore store,
  AcademyCatalog catalog, {
  DateTime? now,
}) async {
  final at = now ?? DateTime.now();
  final byId = <String, AcademyCard>{};
  for (final lesson in catalog.lessons.values) {
    if (lesson.cards.isEmpty) continue;
    await store.syncLessonCards(
      lesson.id,
      lesson.cards.map((c) => c.id),
      now: at,
    );
    for (final c in lesson.cards) {
      byId[c.id] = c;
    }
  }
  final due = await store.dueCards(at, limit: academyDailyReviewSize);
  return [
    for (final row in due)
      if (byId[row.cardId] case final card?) (card: card, row: row),
  ];
}

final academyDueCardsProvider =
    FutureProvider.autoDispose<List<AcademyDueCard>>((ref) async {
      ref.watch(academyProgressVersionProvider);
      final catalog = await ref.watch(academyCatalogProvider.future);
      final store = await ref.watch(academyUserStoreProvider.future);
      if (store == null) return const [];
      return academyDueCards(store, catalog);
    });

class AcademyReviewScreen extends ConsumerStatefulWidget {
  const AcademyReviewScreen({super.key});

  static const Key flipKey = ValueKey('academy-review-flip');
  static const Key rememberedKey = ValueKey('academy-review-remembered');
  static const Key forgotKey = ValueKey('academy-review-forgot');

  @override
  ConsumerState<AcademyReviewScreen> createState() =>
      _AcademyReviewScreenState();
}

class _AcademyReviewScreenState extends ConsumerState<AcademyReviewScreen> {
  List<AcademyDueCard>? _session;
  int _index = 0;
  bool _flipped = false;

  Future<void> _answer(AcademyDueCard due, {required bool remembered}) async {
    final store = await ref.read(academyUserStoreProvider.future);
    await store?.recordReview(due.card.id, remembered: remembered);
    if (!mounted) return;
    setState(() {
      _index++;
      _flipped = false;
    });
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final due = ref.watch(academyDueCardsProvider);
    final store = ref.watch(academyUserStoreProvider);
    Widget body;
    if (kIsWeb || (store.hasValue && store.value == null)) {
      body = Center(child: Text(l10n.academyReviewNeedsApp));
    } else {
      body = due.when(
        loading: () => const Center(child: MadarLoader()),
        error: (_, _) => Center(child: Text(l10n.academyCouldNotLoad)),
        data: (cards) {
          // The session is fixed when it opens, so answering a card does not
          // reshuffle the ones that are left.
          final session = _session ??= cards;
          if (session.isEmpty) {
            return Center(child: Text(l10n.academyReviewNothing));
          }
          if (_index >= session.length) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.gutter),
                child: Text(
                  l10n.academyReviewFinished,
                  style: theme.textTheme.titleMedium,
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }
          final current = session[_index];
          final lang = l10n.localeName;
          return ListView(
            padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
            children: [
              ResponsiveContent(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(
                      l10n.academyReviewProgress(_index + 1, session.length),
                      style: theme.textTheme.labelLarge,
                    ),
                    const SizedBox(height: AppSpacing.md),
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(AppSpacing.lg),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              current.card.front.forLanguage(lang) ?? '',
                              style: theme.textTheme.titleLarge,
                            ),
                            if (_flipped) ...[
                              const Divider(height: AppSpacing.xl),
                              Text(
                                current.card.back.forLanguage(lang) ?? '',
                                style: theme.textTheme.bodyLarge?.copyWith(
                                  height: 1.7,
                                ),
                              ),
                            ],
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    if (!_flipped)
                      FilledButton(
                        key: AcademyReviewScreen.flipKey,
                        onPressed: () => setState(() => _flipped = true),
                        child: Text(l10n.academyReviewShowAnswer),
                      )
                    else
                      Row(
                        children: [
                          Expanded(
                            child: OutlinedButton(
                              key: AcademyReviewScreen.forgotKey,
                              onPressed: () =>
                                  _answer(current, remembered: false),
                              child: Text(l10n.academyReviewForgot),
                            ),
                          ),
                          const SizedBox(width: AppSpacing.md),
                          Expanded(
                            child: FilledButton(
                              key: AcademyReviewScreen.rememberedKey,
                              onPressed: () =>
                                  _answer(current, remembered: true),
                              child: Text(l10n.academyReviewRemembered),
                            ),
                          ),
                        ],
                      ),
                  ],
                ),
              ),
            ],
          );
        },
      );
    }
    return Scaffold(
      appBar: AppBar(title: Text(l10n.academyReviewTitle)),
      body: SafeArea(top: false, child: body),
    );
  }
}
