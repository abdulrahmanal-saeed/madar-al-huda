import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_tokens.dart';

/// What each tajweed colour means. The names and colours are the published
/// legend of the QCF V4 font the pages are drawn with (quran.com), one colour
/// for light paper and one for dark, matching the font's two palettes.
const tajweedRules = [
  (
    ar: 'الحرف الساكن',
    en: 'Silent letter',
    light: Color(0xFFA5A5A5),
    dark: Color(0xFF999999),
  ),
  (
    ar: 'مدّ حركتان',
    en: 'Normal madd (2)',
    light: Color(0xFFCE9E00),
    dark: Color(0xFFFFC1E0),
  ),
  (
    ar: 'المد المنفصل (2 / 4 / 6 حركات)',
    en: 'Separated madd (2/4/6)',
    light: Color(0xFFFF7B00),
    dark: Color(0xFFFF8E3B),
  ),
  (
    ar: 'المد المتصل (4 أو 5 حركات)',
    en: 'Connected madd (4/5)',
    light: Color(0xFFF40000),
    dark: Color(0xFFFF5E8E),
  ),
  (
    ar: 'المد اللازم (6 حركات)',
    en: 'Necessary madd (6)',
    light: Color(0xFFB50000),
    dark: Color(0xFFE30000),
  ),
  (
    ar: 'غنة / إخفاء',
    en: 'Ghunna/ikhfa’',
    light: Color(0xFF09B000),
    dark: Color(0xFF26B55D),
  ),
  (
    ar: 'قلقلة',
    en: 'Qalqala (echo)',
    light: Color(0xFF2FADFF),
    dark: Color(0xFF00DEFF),
  ),
  (
    ar: 'تفخيم الصوت',
    en: 'Tafkhim (heavy)',
    light: Color(0xFF3F48E6),
    dark: Color(0xFF3C84D5),
  ),
];

class TajweedLegend extends StatelessWidget {
  const TajweedLegend({required this.dark, required this.arabic, super.key});

  /// Whether the pages are drawn on dark paper.
  final bool dark;
  final bool arabic;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme.bodySmall;
    return Wrap(
      key: const ValueKey('tajweed-legend'),
      spacing: AppSpacing.md,
      runSpacing: AppSpacing.xs,
      children: [
        for (final rule in tajweedRules)
          Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 12,
                height: 12,
                decoration: BoxDecoration(
                  color: dark ? rule.dark : rule.light,
                  shape: BoxShape.circle,
                ),
              ),
              const SizedBox(width: AppSpacing.xs),
              Flexible(child: Text(arabic ? rule.ar : rule.en, style: style)),
            ],
          ),
      ],
    );
  }
}
