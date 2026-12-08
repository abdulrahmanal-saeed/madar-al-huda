import 'dart:async';
import 'dart:ui' as ui;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../data/academy_overview.dart';
import '../data/academy_user_store.dart';
import '../data/certificate_renderer.dart';
import '../data/certificate_sharer.dart';
import '../domain/academy_progress.dart';
import 'academy_labels.dart';

String _achievementName(AppLocalizations l10n, String id) => switch (id) {
  'first-lesson' => l10n.academyAchievementfirstlesson,
  'ten-lessons' => l10n.academyAchievementtenlessons,
  'fifty-lessons' => l10n.academyAchievementfiftylessons,
  'first-quiz-passed' => l10n.academyAchievementfirstquizpassed,
  'first-track-complete' => l10n.academyAchievementfirsttrackcomplete,
  'first-level-complete' => l10n.academyAchievementfirstlevelcomplete,
  'first-exam-passed' => l10n.academyAchievementfirstexampassed,
  _ => id,
};

String _offerTitle(
  AppLocalizations l10n,
  AcademyCertificateKind kind,
  String scope,
) => switch (kind) {
  AcademyCertificateKind.track => l10n.academyCertificateTrack(
    '${academyLevelTitle(l10n, scope.split('-').first)} — '
    '${academyTrackTitle(l10n, scope.split('-').last)}',
  ),
  AcademyCertificateKind.level => l10n.academyCertificateLevel(
    academyLevelTitle(l10n, scope),
  ),
  AcademyCertificateKind.academy => l10n.academyCertificateAcademy,
};

/// Statistics, achievements and locally issued certificates.
class AcademyProgressScreen extends ConsumerWidget {
  const AcademyProgressScreen({super.key});

  static const Key issueKey = ValueKey('academy-issue');
  static const Key shareKey = ValueKey('academy-share');

  Future<void> _issue(
    BuildContext context,
    WidgetRef ref,
    AcademyCertificateOffer offer,
  ) async {
    final l10n = context.l10n;
    final controller = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(_offerTitle(l10n, offer.kind, offer.scope)),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            TextField(
              controller: controller,
              decoration: InputDecoration(
                labelText: l10n.academyCertificateNameLabel,
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            Text(l10n.academyCertificateLocalNote),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text(l10n.academyCancel),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: Text(l10n.academyIssueCertificate),
          ),
        ],
      ),
    );
    final name = controller.text;
    controller.dispose();
    if (ok != true) return;
    final store = await ref.read(academyUserStoreProvider.future);
    if (store == null) return;
    await issueCertificate(store, offer, name: name);
    ref.read(academyProgressVersionProvider.notifier).bump();
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final overview = ref.watch(academyOverviewProvider);
    return Scaffold(
      appBar: AppBar(title: Text(l10n.academyProgressTitle)),
      body: SafeArea(
        top: false,
        child: overview.when(
          loading: () => const Center(child: MadarLoader()),
          error: (_, _) => Center(child: Text(l10n.academyCouldNotLoad)),
          data: (data) => SingleChildScrollView(
            padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
            child: ResponsiveContent(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    l10n.academyLessonsCompletedLine(
                      data.stats.completedLessons,
                      data.stats.publishedLessons,
                    ),
                    style: theme.textTheme.titleMedium,
                  ),
                  for (final level in academyLevelOrder)
                    if ((data.stats.publishedByLevel[level] ?? 0) > 0)
                      Text(
                        '${academyLevelTitle(l10n, level)}: ${l10n.academyLessonsProgress(data.stats.completedByLevel[level] ?? 0, data.stats.publishedByLevel[level]!)}',
                      ),
                  Text(l10n.academyQuizzesPassedLine(data.stats.quizzesPassed)),
                  Text(l10n.academyExamsPassedLine(data.stats.examsPassed)),
                  AcademyBreakdownList(data.stats.skills, l10n.academyBySkill),
                  const SizedBox(height: AppSpacing.xl),
                  Text(
                    l10n.academyAchievementsHeading,
                    style: theme.textTheme.titleMedium,
                  ),
                  if (data.achievements.isEmpty)
                    Text(l10n.academyNoAchievementsYet)
                  else
                    for (final id in data.achievements.keys)
                      ListTile(
                        dense: true,
                        leading: const Icon(Icons.emoji_events_outlined),
                        title: Text(_achievementName(l10n, id)),
                      ),
                  const SizedBox(height: AppSpacing.xl),
                  Text(
                    l10n.academyCertificatesHeading,
                    style: theme.textTheme.titleMedium,
                  ),
                  if (data.offers.isEmpty && data.issued.isEmpty)
                    Text(l10n.academyNoCertificatesYet),
                  for (final offer in data.offers)
                    ListTile(
                      title: Text(_offerTitle(l10n, offer.kind, offer.scope)),
                      trailing: FilledButton(
                        key: issueKey,
                        onPressed: () => unawaited(_issue(context, ref, offer)),
                        child: Text(l10n.academyIssueCertificate),
                      ),
                    ),
                  for (final record in data.issued) _IssuedTile(record: record),
                  if (data.offers.isNotEmpty || data.issued.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: AppSpacing.sm),
                      child: Text(
                        l10n.academyCertificateLocalNote,
                        style: theme.textTheme.bodySmall,
                      ),
                    ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// "heading, then name: correct/total" for statistics.
class AcademyBreakdownList extends StatelessWidget {
  const AcademyBreakdownList(this.rows, this.title, {super.key});
  final Map<String, ({int correct, int total})> rows;
  final String title;

  @override
  Widget build(BuildContext context) {
    if (rows.isEmpty) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const SizedBox(height: AppSpacing.md),
        Text(title, style: Theme.of(context).textTheme.titleSmall),
        for (final e in rows.entries)
          Text('${e.key}: ${e.value.correct}/${e.value.total}'),
      ],
    );
  }
}

class _IssuedTile extends ConsumerStatefulWidget {
  const _IssuedTile({required this.record});
  final AcademyCertificateRecord record;

  @override
  ConsumerState<_IssuedTile> createState() => _IssuedTileState();
}

class _IssuedTileState extends ConsumerState<_IssuedTile> {
  Future<ui.Image>? _image;

  Future<void> _share(BuildContext context) async {
    final l10n = context.l10n;
    final messenger = ScaffoldMessenger.of(context);
    final record = widget.record;
    final pdf = await certificatePdf(certificateContentFor(record));
    final result = await ref
        .read(certificateSharerProvider)
        .share(pdf, certificateFileName(record.id));
    if (result == CertificateShareResult.unavailable) {
      messenger.showSnackBar(SnackBar(content: Text(l10n.academyShareFailed)));
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final r = widget.record;
    final content = certificateContentFor(r);
    final scope = l10n.localeName == 'ar' ? content.scopeAr : content.scopeEn;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        ListTile(
          leading: const Icon(Icons.workspace_premium_outlined),
          title: Text(scope),
          subtitle: Text(
            '${l10n.academyCertificateIssuedOn(content.dateText)} • ${r.id}',
          ),
          onTap: () => setState(
            () => _image = _image == null
                ? renderCertificateImage(content)
                : null,
          ),
        ),
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: TextButton.icon(
            key: AcademyProgressScreen.shareKey,
            onPressed: () => unawaited(_share(context)),
            icon: const Icon(Icons.ios_share),
            label: Text(l10n.academyShareCertificate),
          ),
        ),
        if (_image != null)
          FutureBuilder<ui.Image>(
            future: _image,
            builder: (context, snapshot) => snapshot.hasData
                ? RawImage(image: snapshot.data, fit: BoxFit.contain)
                : const LinearProgressIndicator(),
          ),
      ],
    );
  }
}
