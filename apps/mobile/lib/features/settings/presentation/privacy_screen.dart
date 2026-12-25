import 'package:flutter/gestures.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/privacy_policy.dart';

/// The privacy policy inside the app. Only the request form, which needs the
/// server, opens outside it.
class PrivacyScreen extends ConsumerStatefulWidget {
  const PrivacyScreen({super.key});

  @override
  ConsumerState<PrivacyScreen> createState() => _PrivacyScreenState();
}

/// `**bold**`, `` `code` `` and `[words](target)`.
final _marks = RegExp(r'\*\*(.+?)\*\*|`([^`]+)`|\[([^\]]+)\]\(([^)]+)\)');

class _PrivacyScreenState extends ConsumerState<PrivacyScreen> {
  final _links = <TapGestureRecognizer>[];

  @override
  void dispose() {
    for (final link in _links) {
      link.dispose();
    }
    super.dispose();
  }

  Future<void> _openForm() => launchUrl(
    Uri.https(
      'quran.abdulrahmanalsaeed.com',
      '/privacy/',
    ).replace(fragment: 'request'),
    mode: LaunchMode.externalApplication,
  );

  List<InlineSpan> _spans(String text, ColorScheme scheme) {
    final spans = <InlineSpan>[];
    var at = 0;
    for (final mark in _marks.allMatches(text)) {
      spans.add(TextSpan(text: text.substring(at, mark.start)));
      if (mark[1] != null) {
        spans.add(
          TextSpan(
            text: mark[1],
            style: const TextStyle(fontWeight: FontWeight.w700),
          ),
        );
      } else if (mark[2] != null) {
        spans.add(TextSpan(text: mark[2]));
      } else {
        final link = TapGestureRecognizer()..onTap = _openForm;
        _links.add(link);
        spans.add(
          TextSpan(
            text: mark[3],
            recognizer: link,
            style: TextStyle(
              color: scheme.primary,
              decoration: TextDecoration.underline,
            ),
          ),
        );
      }
      at = mark.end;
    }
    spans.add(TextSpan(text: text.substring(at)));
    return spans;
  }

  @override
  Widget build(BuildContext context) {
    final language = Localizations.localeOf(context).languageCode;
    final arabic = language == 'ar';
    final theme = Theme.of(context);
    final policy = ref.watch(privacyPolicyProvider).asData?.value;
    return Scaffold(
      appBar: AppBar(title: Text(arabic ? 'سياسة الخصوصية' : 'Privacy policy')),
      body: policy == null
          ? const Center(child: MadarLoader())
          : ListView(
              key: const ValueKey('privacy-policy'),
              padding: const EdgeInsets.all(AppSpacing.lg),
              children: [
                ResponsiveContent(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text(
                        '${arabic ? 'آخر تحديث: ' : 'Last updated: '}'
                        '${localizedDigits(policy.effective, language)}',
                        style: theme.textTheme.bodySmall,
                      ),
                      ..._blocks(
                        arabic ? policy.arabic : policy.english,
                        theme,
                      ),
                    ],
                  ),
                ),
              ],
            ),
    );
  }

  List<Widget> _blocks(String text, ThemeData theme) {
    for (final link in _links) {
      link.dispose();
    }
    _links.clear();
    final body = theme.textTheme.bodyLarge?.copyWith(height: 1.7);
    return [
      for (final raw in text.split('\n'))
        if (raw.trim() case final line when line.isNotEmpty)
          if (line.startsWith('## '))
            Padding(
              padding: const EdgeInsets.only(
                top: AppSpacing.xl,
                bottom: AppSpacing.sm,
              ),
              child: Semantics(
                header: true,
                child: Text(
                  line.substring(3),
                  style: theme.textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
            )
          else
            Padding(
              padding: const EdgeInsets.only(top: AppSpacing.sm),
              child: Text.rich(
                TextSpan(
                  children: [
                    if (line.startsWith('- ')) const TextSpan(text: '•  '),
                    ..._spans(
                      line.startsWith('- ') ? line.substring(2) : line,
                      theme.colorScheme,
                    ),
                  ],
                ),
                style: body,
              ),
            ),
    ];
  }
}
