import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../domain/academy_links.dart';
import '../domain/academy_models.dart';

/// The lesson's resolved references, one level deep: each opens the item or
/// section in its own screen and never expands further.
class AcademyLinksPanel extends StatelessWidget {
  const AcademyLinksPanel({required this.links, super.key});

  static Key linkKey(AcademyLink link) =>
      Key('academy-link-${link.type}-${link.ref}');

  final List<AcademyLink> links;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final open = [
      for (final link in links)
        if (academyLinkLocation(link) != null) link,
    ];
    if (open.isEmpty) return const SizedBox.shrink();
    String label(AcademyLink link) => switch (link.type) {
      'quran_verse' => l10n.academyLinkQuran(link.ref),
      'hadith' => l10n.academyLinkHadith(link.ref),
      'fiqh_issue' => l10n.academyLinkFiqh(link.ref),
      'adhkar' => l10n.academyLinkAdhkar(link.ref),
      'article' => l10n.academyLinkArticle(link.ref),
      _ => l10n.academyLinkStory(link.ref),
    };
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              l10n.academyLinksTitle,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            for (final link in open)
              ListTile(
                key: linkKey(link),
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.link),
                title: Text(label(link)),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => context.push(academyLinkLocation(link)!),
              ),
          ],
        ),
      ),
    );
  }
}
