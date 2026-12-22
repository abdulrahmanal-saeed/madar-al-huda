import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/config/m3_config_controller.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/localization/app_locales.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/search_text.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../domain/app_tools.dart';

/// Everything the app offers on one page, in groups, with a search that knows
/// both languages and ignores Arabic vowel marks.
class ToolsScreen extends ConsumerStatefulWidget {
  const ToolsScreen({super.key});

  @override
  ConsumerState<ToolsScreen> createState() => _ToolsScreenState();
}

class _ToolsScreenState extends ConsumerState<ToolsScreen> {
  static final _languages = [
    lookupAppLocalizations(const Locale('ar')),
    lookupAppLocalizations(const Locale('en')),
  ];

  String _query = '';

  static bool _matches(AppTool tool, String query) =>
      query.isEmpty ||
      [
        for (final language in _languages) tool.label(language),
        ...tool.words,
      ].any((name) => normalizeSearch(name).contains(query));

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final settings = ref.watch(appSettingsProvider);
    final runtime = ref.watch(m3RuntimeConfigProvider);
    final client = ref.watch(m3ClientContextProvider);
    final installId = ref.watch(
      m3ConfigControllerProvider.select((state) => state.installId),
    );
    final now = DateTime.now();
    final query = normalizeSearch(_query);
    final tools = [
      for (final tool in appTools)
        if ((tool.feature == null || settings.shows(tool.feature!)) &&
            runtime.isRouteAllowed(
              tool.route,
              context: client,
              now: now,
              installId: installId,
            ) &&
            _matches(tool, query))
          tool,
    ];
    String title(ToolGroup group) => switch (group) {
      ToolGroup.prayer => l10n.toolsPrayer,
      ToolGroup.quran => l10n.navQuran,
      ToolGroup.remembrance => l10n.navAdhkar,
      ToolGroup.learning => l10n.toolsLearning,
      ToolGroup.more => l10n.toolsMore,
    };
    const tints = {
      ToolGroup.prayer: MadarCategory.academy,
      ToolGroup.quran: MadarCategory.quran,
      ToolGroup.remembrance: MadarCategory.adhkar,
      ToolGroup.learning: MadarCategory.library,
      ToolGroup.more: MadarCategory.now,
    };

    return Scaffold(
      appBar: AppBar(title: Text(l10n.toolsTitle)),
      body: ListView(
        padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                TextField(
                  key: const Key('tools-search'),
                  textInputAction: TextInputAction.search,
                  decoration: InputDecoration(
                    hintText: l10n.toolsSearch,
                    prefixIcon: const Icon(Icons.search),
                  ),
                  onChanged: (value) => setState(() => _query = value),
                ),
                if (tools.isEmpty)
                  Padding(
                    padding: const EdgeInsets.symmetric(
                      vertical: AppSpacing.xl,
                    ),
                    child: Text(
                      l10n.toolsNothing,
                      key: const Key('tools-nothing'),
                      textAlign: TextAlign.center,
                    ),
                  ),
                for (final group in ToolGroup.values)
                  if (tools.any((tool) => tool.group == group)) ...[
                    MadarSectionTitle(title(group)),
                    MadarCard(
                      padding: EdgeInsets.zero,
                      child: Column(
                        children: [
                          for (final tool in tools)
                            if (tool.group == group)
                              ListTile(
                                key: ValueKey('tool-${tool.id}'),
                                leading: MadarRowIcon(
                                  tool.icon,
                                  category: tints[group],
                                ),
                                title: Text(tool.label(l10n)),
                                trailing: const Icon(Icons.chevron_right),
                                onTap: () => tool.push
                                    ? context.push(tool.route)
                                    : context.go(tool.route),
                              ),
                        ],
                      ),
                    ),
                  ],
              ],
            ),
          ),
        ],
      ),
    );
  }
}
