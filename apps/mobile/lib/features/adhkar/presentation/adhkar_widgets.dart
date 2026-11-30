import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../settings/application/settings_controller.dart';
import '../../settings/domain/app_settings.dart';
import '../data/adhkar_layout.dart';

extension AdhkarContext on BuildContext {
  String get adhkarLanguage => Localizations.localeOf(this).languageCode;
}

Future<void> adhkarSave(BuildContext context, Future<void> action) async {
  try {
    await action;
  } catch (_) {
    if (context.mounted) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(context.l10n.localSaveFailed)));
    }
  }
}

Future<void> openAdhkarPage(BuildContext context, Widget screen) =>
    Navigator.of(context).push<void>(MaterialPageRoute(builder: (_) => screen));

class AdhkarLanguageButton extends ConsumerWidget {
  const AdhkarLanguageButton({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final english = context.adhkarLanguage == 'ar';
    return TextButton(
      onPressed: () => adhkarSave(
        context,
        ref
            .read(settingsControllerProvider.notifier)
            .setLanguage(english ? AppLanguage.english : AppLanguage.arabic),
      ),
      child: Text(english ? 'EN' : 'العربية'),
    );
  }
}

class AdhkarPage extends StatelessWidget {
  const AdhkarPage({
    required this.title,
    required this.body,
    this.actions = const [],
    this.bottomNavigationBar,
    super.key,
  });

  final String title;
  final Widget body;
  final List<Widget> actions;
  final Widget? bottomNavigationBar;

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(title),
      actions: [...actions, const AdhkarLanguageButton()],
    ),
    body: SafeArea(
      top: false,
      bottom: bottomNavigationBar == null,
      child: body,
    ),
    bottomNavigationBar: bottomNavigationBar,
  );
}

class AdhkarHero extends StatelessWidget {
  const AdhkarHero({required this.child, this.onTap, super.key});

  final Widget child;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) => MadarPanel(
    color: Theme.of(context).colorScheme.surfaceContainerHighest,
    onTap: onTap,
    child: DefaultTextStyle.merge(
      style: TextStyle(color: Theme.of(context).colorScheme.onSurface),
      child: child,
    ),
  );
}

/// Switches between one card at a time and a scrolling list.
class AdhkarLayoutButton extends ConsumerWidget {
  const AdhkarLayoutButton({required this.scope, super.key});

  final AdhkarLayoutScope scope;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final cards = ref.watch(adhkarLayoutProvider(scope)) == AdhkarLayout.cards;
    final arabic = context.adhkarLanguage == 'ar';
    return IconButton(
      key: const Key('adhkar-layout'),
      tooltip: cards
          ? (arabic ? 'عرض كقائمة' : 'Show as a list')
          : (arabic ? 'عرض بطاقة بطاقة' : 'Show one at a time'),
      icon: Icon(cards ? Icons.view_agenda_outlined : Icons.style_outlined),
      onPressed: () => adhkarSave(
        context,
        ref.read(adhkarLayoutProvider(scope).notifier).toggle(),
      ),
    );
  }
}

/// Cards one at a time: swipe, or the previous and next buttons, with the
/// position in between. Each card scrolls on its own when it is long.
class CardPager extends StatefulWidget {
  const CardPager({
    required this.itemCount,
    required this.itemBuilder,
    this.initialIndex = 0,
    super.key,
  });

  final int itemCount;
  final IndexedWidgetBuilder itemBuilder;
  final int initialIndex;

  @override
  State<CardPager> createState() => _CardPagerState();
}

class _CardPagerState extends State<CardPager> {
  late final _pages = PageController(initialPage: widget.initialIndex);
  late int _index = widget.initialIndex;

  @override
  void dispose() {
    _pages.dispose();
    super.dispose();
  }

  void _go(int index) {
    final reduce = MediaQuery.of(context).disableAnimations;
    if (reduce) {
      _pages.jumpToPage(index);
    } else {
      _pages.animateToPage(
        index,
        duration: const Duration(milliseconds: 280),
        curve: Curves.easeOutCubic,
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = context.adhkarLanguage;
    final count = widget.itemCount;
    final index = _index.clamp(0, count == 0 ? 0 : count - 1);
    return Column(
      children: [
        Expanded(
          child: PageView.builder(
            key: const Key('card-pager'),
            controller: _pages,
            itemCount: count,
            onPageChanged: (value) => setState(() => _index = value),
            itemBuilder: (context, index) => SingleChildScrollView(
              padding: const EdgeInsets.fromLTRB(12, 8, 12, 12),
              child: widget.itemBuilder(context, index),
            ),
          ),
        ),
        if (count > 0)
          SafeArea(
            top: false,
            child: Padding(
              padding: const EdgeInsets.fromLTRB(8, 0, 8, 4),
              child: Row(
                children: [
                  TextButton.icon(
                    key: const Key('card-pager-previous'),
                    onPressed: index > 0 ? () => _go(index - 1) : null,
                    icon: const Icon(Icons.arrow_back),
                    label: Text(l10n.adhkarPrevious),
                  ),
                  Expanded(
                    child: Text(
                      l10n.adhkarPosition(
                        _digits(index + 1, language),
                        _digits(count, language),
                      ),
                      textAlign: TextAlign.center,
                      style: Theme.of(context).textTheme.labelLarge,
                    ),
                  ),
                  TextButton.icon(
                    key: const Key('card-pager-next'),
                    onPressed: index + 1 < count ? () => _go(index + 1) : null,
                    label: Text(l10n.adhkarNext),
                    icon: const Icon(Icons.arrow_forward),
                  ),
                ],
              ),
            ),
          ),
      ],
    );
  }

  static String _digits(int value, String language) =>
      decimalFormat(language).format(value);
}
