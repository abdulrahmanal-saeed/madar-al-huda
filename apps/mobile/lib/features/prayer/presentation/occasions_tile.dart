import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/localization/hijri_occasions.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';

/// The next Islamic occasion after [today]; it opens the list of the coming
/// ones. Nothing here schedules a reminder.
class OccasionsTile extends ConsumerWidget {
  const OccasionsTile({required this.today, super.key});

  final DateTime today;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final coming = upcomingOccasions(
      ref.watch(libraryDefaultsProvider.select((d) => d.calendar)),
      today,
    );
    if (coming.isEmpty) return const SizedBox.shrink();
    final language = Localizations.localeOf(context).languageCode;
    final next = coming.first;
    return MadarCard(
      padding: EdgeInsets.zero,
      child: ListTile(
        key: const Key('prayer-occasions'),
        leading: const MadarRowIcon(Icons.event_outlined),
        title: Text(next.occasion.name(language)),
        subtitle: Text(_when(context, next)),
        trailing: const Icon(Icons.expand_more),
        onTap: () => showModalBottomSheet<void>(
          context: context,
          isScrollControlled: true,
          useSafeArea: true,
          showDragHandle: true,
          builder: (sheet) => ListView(
            shrinkWrap: true,
            padding: const EdgeInsets.fromLTRB(
              AppSpacing.lg,
              0,
              AppSpacing.lg,
              AppSpacing.xl,
            ),
            children: [
              Text(
                context.l10n.occasionsTitle,
                style: Theme.of(context).textTheme.titleLarge,
              ),
              const SizedBox(height: AppSpacing.sm),
              for (final row in coming)
                ListTile(
                  key: ValueKey('occasion-${row.occasion.id}'),
                  contentPadding: EdgeInsets.zero,
                  title: Text(row.occasion.name(language)),
                  subtitle: Text(_when(context, row)),
                ),
              const SizedBox(height: AppSpacing.sm),
              Text(
                context.l10n.occasionsNote,
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ],
          ),
        ),
      ),
    );
  }

  String _when(BuildContext context, OccasionDate row) {
    final l10n = context.l10n;
    final from = DateTime.utc(today.year, today.month, today.day);
    return [
      DateFormat.yMMMEd(Localizations.localeOf(context).toLanguageTag())
          .format(row.date),
      l10n.digits(l10n.occasionInDays(row.date.difference(from).inDays)),
      if (row.sighted) l10n.occasionSighted,
    ].join(context.labelSeparator);
  }
}
