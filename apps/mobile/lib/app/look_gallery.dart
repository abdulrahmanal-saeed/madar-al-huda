import 'package:material_ui/material_ui.dart';

import '../core/theme/app_look.dart';
import '../core/theme/app_tokens.dart';
import '../core/widgets/app_style.dart';
import '../core/widgets/madar_loader.dart';
import '../core/widgets/madar_surfaces.dart';
import '../core/widgets/responsive_content.dart';

/// Every shared part of the app in each of its states, drawn by the app
/// itself, for the owner's private preview. Readers never reach it: the router
/// opens it only while a private preview is running. Nothing here saves,
/// sends or deletes anything.
class LookGallery extends StatefulWidget {
  const LookGallery({super.key});

  @override
  State<LookGallery> createState() => _LookGalleryState();
}

class _LookGalleryState extends State<LookGallery> {
  bool _on = true;
  bool _busy = false;
  final _form = GlobalKey<FormState>();

  bool get _ar => Localizations.localeOf(context).languageCode == 'ar';

  String _t(String ar, String en) => _ar ? ar : en;

  void _say(String text) => ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(text)));

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text(_t('معرض الأشكال', 'Gallery of parts'))),
    body: ScreenBackground(
      screen: M3Screen.home,
      child: SingleChildScrollView(
        padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
        child: ResponsiveContent(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ..._part(_t('الأزرار', 'Buttons'), _buttons()),
              ..._part(_t('الكروت', 'Cards'), _cards()),
              ..._part(_t('الحقول', 'Fields'), _fields()),
              ..._part(_t('التحميل والتقدم', 'Loading and progress'), _work()),
              ..._part(_t('النوافذ', 'Windows'), _windows()),
              ..._part(_t('حالات الشاشة', 'States of a screen'), _states()),
              ..._part(_t('الانتقال بين الشاشات', 'Moving between screens'), [
                OutlinedButton(
                  key: const ValueKey('gallery-move'),
                  onPressed: () => Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => Scaffold(
                        appBar: AppBar(
                          title: Text(_t('شاشة ثانية', 'A second screen')),
                        ),
                      ),
                    ),
                  ),
                  child: Text(
                    _t('افتح شاشة وارجع', 'Open a screen, then back'),
                  ),
                ),
              ]),
            ],
          ),
        ),
      ),
    ),
  );

  List<Widget> _part(String title, List<Widget> children) => [
    Semantics(
      header: true,
      child: Text(title, style: Theme.of(context).textTheme.titleLarge),
    ),
    const SizedBox(height: AppSpacing.md),
    for (final child in children)
      Padding(
        padding: const EdgeInsets.only(bottom: AppSpacing.md),
        child: child,
      ),
    const SizedBox(height: AppSpacing.lg),
  ];

  List<Widget> _buttons() => [
    FilledButton(
      onPressed: () => _say(_t('ضغطة تجربة', 'A trial press')),
      child: Text(_t('زر أساسي', 'Main button')),
    ),
    FilledButton(
      onPressed: null,
      child: Text(_t('زر معطّل', 'Disabled button')),
    ),
    FilledButton(
      key: const ValueKey('gallery-busy'),
      onPressed: _busy
          ? null
          : () async {
              setState(() => _busy = true);
              await Future<void>.delayed(const Duration(seconds: 2));
              if (mounted) setState(() => _busy = false);
            },
      child: _busy
          ? SizedBox.square(
              dimension: 22,
              child: MadarLoader(
                color: Theme.of(context).colorScheme.onSurface,
              ),
            )
          : Text(_t('زر ينتظر', 'Button that waits')),
    ),
    OutlinedButton(
      onPressed: () => _say(_t('ضغطة تجربة', 'A trial press')),
      child: Text(_t('زر ثانوي', 'Second button')),
    ),
    TextButton(
      onPressed: () => _say(_t('ضغطة تجربة', 'A trial press')),
      child: Text(_t('زر نصي', 'Text button')),
    ),
    SwitchListTile(
      value: _on,
      onChanged: (value) => setState(() => _on = value),
      title: Text(_t('مفتاح', 'Switch')),
    ),
  ];

  List<Widget> _cards() => [
    MadarCard(
      child: Text(_t('كارت من كروت التطبيق', 'One of the app’s cards')),
    ),
    Card(
      child: ListTile(
        leading: const Icon(Icons.menu_book_outlined),
        title: Text(_t('صف داخل كارت', 'A row in a card')),
        subtitle: Text(
          _t('نص ثانوي أهدأ من العنوان', 'Second text, calmer than the title'),
        ),
        onTap: () {},
      ),
    ),
    MadarHero(child: Text(_t('الكارت الليلي', 'The night card'))),
  ];

  List<Widget> _fields() => [
    Form(
      key: _form,
      child: TextFormField(
        key: const ValueKey('gallery-field'),
        decoration: InputDecoration(
          labelText: _t('حقل مطلوب', 'A required field'),
          helperText: _t('نص يساعد القارئ', 'A text that helps the reader'),
        ),
        validator: (value) => (value ?? '').trim().isEmpty
            ? _t('اكتب شيئًا أولًا.', 'Write something first.')
            : null,
      ),
    ),
    OutlinedButton(
      key: const ValueKey('gallery-check'),
      onPressed: () => _form.currentState!.validate(),
      child: Text(_t('أظهر حالة الخطأ', 'Show the error state')),
    ),
    TextField(
      enabled: false,
      decoration: InputDecoration(
        labelText: _t('حقل معطّل', 'A disabled field'),
      ),
    ),
  ];

  List<Widget> _work() => [
    const Center(child: MadarLoader(size: 64)),
    Semantics(
      label: _t('ثلث العمل تم', 'A third is done'),
      child: const LinearProgressIndicator(value: 1 / 3),
    ),
    Semantics(
      label: _t('عمل لا يُعرف طوله', 'Work of unknown length'),
      child: const LinearProgressIndicator(),
    ),
  ];

  List<Widget> _windows() => [
    OutlinedButton(
      key: const ValueKey('gallery-dialog'),
      onPressed: () => showDialog<void>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text(_t('حذف التجربة؟', 'Delete the trial?')),
          content: Text(
            _t(
              'هذه نافذة تأكيد للعرض. لا تحذف شيئًا.',
              'A confirmation to look at. It deletes nothing.',
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context),
              child: Text(_t('إلغاء', 'Cancel')),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(context),
              child: Text(_t('حذف', 'Delete')),
            ),
          ],
        ),
      ),
      child: Text(_t('نافذة تأكيد', 'A confirmation')),
    ),
    OutlinedButton(
      key: const ValueKey('gallery-sheet'),
      onPressed: () => showModalBottomSheet<void>(
        context: context,
        showDragHandle: true,
        isScrollControlled: true,
        useSafeArea: true,
        builder: (context) => Padding(
          padding: EdgeInsets.fromLTRB(
            24,
            0,
            24,
            24 + MediaQuery.viewInsetsOf(context).bottom,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(_t('ورقة سفلية', 'A bottom sheet')),
              const SizedBox(height: AppSpacing.md),
              TextField(
                decoration: InputDecoration(
                  labelText: _t('اكتب هنا', 'Write here'),
                ),
              ),
            ],
          ),
        ),
      ),
      child: Text(_t('ورقة سفلية', 'A bottom sheet')),
    ),
  ];

  List<Widget> _states() => [
    MadarCard(
      child: AppStatePanel.empty(
        _t('لم يُضف محتوى هنا بعد.', 'Nothing has been added here yet.'),
        icon: Icons.inbox_outlined,
      ),
    ),
    MadarCard(
      child: AppStatePanel.problem(
        _t(
          'تعذّر التحميل. تحقق من اتصالك ثم أعد المحاولة.',
          'It could not be loaded. Check your connection and try again.',
        ),
        icon: Icons.cloud_off_outlined,
        onRetry: () => _say(_t('إعادة محاولة تجربة', 'A trial retry')),
      ),
    ),
    ClipRRect(
      borderRadius: context.corners(18),
      child: AnimatedContainer(
        duration: AppLook.of(context).time(const Duration(milliseconds: 300)),
        height: _on ? 12 : 48,
        color: Theme.of(context).colorScheme.primaryContainer,
      ),
    ),
  ];
}
