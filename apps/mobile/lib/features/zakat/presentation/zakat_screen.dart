import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart' show DateFormat, NumberFormat;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../quran/domain/quran_search_text.dart';
import '../domain/zakat.dart';

/// Keeps a number's own direction inside a sentence.
String isolate(String text) => '\u2068$text\u2069';

/// Reads a typed amount in Western or Arabic digits, with either decimal
/// separator. Empty or invalid input counts as zero.
double parseAmount(String text) {
  final normalized = quranSearchText(text)
      .replaceAll('٫', '.')
      .replaceAll(RegExp(r'[,،٬\s]'), '');
  final value = double.tryParse(normalized);
  return value == null || value < 0 ? 0 : value;
}

/// A simple zakat estimate on money, gold, silver and trade goods. Nothing
/// typed here is saved. A reference price from the owner is offered with its
/// source and date; it is used only when the user takes it.
class ZakatScreen extends ConsumerStatefulWidget {
  const ZakatScreen({super.key});

  @override
  ConsumerState<ZakatScreen> createState() => _ZakatScreenState();
}

class _ZakatScreenState extends ConsumerState<ZakatScreen> {
  final _fields = <String, TextEditingController>{
    for (final key in [
      'cash',
      'gold24',
      'gold21',
      'gold18',
      'silver',
      'trade',
      'owed',
      'debts',
      'goldPrice',
      'silverPrice',
    ])
      key: TextEditingController(),
  };

  /// Null until the user picks one.
  NisabBasis? _chosenBasis;

  @override
  void dispose() {
    for (final field in _fields.values) {
      field.dispose();
    }
    super.dispose();
  }

  double _value(String key) => parseAmount(_fields[key]!.text);

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final money = NumberFormat('#,##0.##', numberLocale(language));
    final owner = ref.watch(libraryDefaultsProvider);
    final basis =
        _chosenBasis ??
        (owner.silverNisab ? NisabBasis.silver : NisabBasis.gold);
    final result = calculateZakat(
      ZakatInput(
        cash: _value('cash'),
        gold24: _value('gold24'),
        gold21: _value('gold21'),
        gold18: _value('gold18'),
        silver: _value('silver'),
        tradeGoods: _value('trade'),
        owedToYou: _value('owed'),
        debts: _value('debts'),
        goldPrice: _value('goldPrice'),
        silverPrice: _value('silverPrice'),
        basis: basis,
      ),
    );

    Widget field(String key, String label, {String? hint, IconData? icon}) =>
        Padding(
          padding: const EdgeInsets.only(bottom: AppSpacing.md),
          child: TextField(
            key: ValueKey('zakat-$key'),
            controller: _fields[key],
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            onChanged: (_) => setState(() {}),
            decoration: InputDecoration(
              labelText: label,
              helperText: hint,
              prefixIcon: icon == null ? null : Icon(icon),
              border: const OutlineInputBorder(
                borderRadius: BorderRadius.all(Radius.circular(12)),
              ),
              isDense: true,
            ),
          ),
        );

    /// The owner's price beside [key]: where it is from, how old it is, and a
    /// button to use it. One past its age is shown, not offered.
    Widget reference(String key, MetalPrice price) {
      final now = DateTime.now();
      final old = metalPriceIsOld(price, now);
      final date = DateFormat.yMMMd(
        Localizations.localeOf(context).toLanguageTag(),
      ).format(price.asOf);
      return Padding(
        key: ValueKey('zakat-reference-$key'),
        padding: const EdgeInsets.only(bottom: AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              l10n.zakatReference(
                isolate('${money.format(price.perGram)} ${price.currency}'),
              ),
              style: theme.textTheme.bodyMedium,
            ),
            Text(
              l10n.zakatReferenceSource(price.source, date),
              style: theme.textTheme.bodySmall?.copyWith(
                color: scheme.onSurfaceVariant,
              ),
            ),
            if (old)
              Text(
                l10n.digits(l10n.zakatReferenceOld(metalPriceAge(price, now))),
                style: theme.textTheme.bodySmall?.copyWith(color: scheme.error),
              ),
            Wrap(
              children: [
                if (!old)
                  TextButton(
                    key: ValueKey('zakat-use-$key'),
                    onPressed: () =>
                        setState(() => _fields[key]!.text = '${price.perGram}'),
                    child: Text(l10n.zakatReferenceUse),
                  ),
                if (price.link case final link?)
                  TextButton(
                    onPressed: () =>
                        launchUrl(link, mode: LaunchMode.externalApplication),
                    child: Text(l10n.zakatReferenceOpen),
                  ),
              ],
            ),
          ],
        ),
      );
    }

    Widget group(String title, List<Widget> children) => Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.md),
      child: MadarCard(
        padding: const EdgeInsets.fromLTRB(16, 14, 16, 2),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              title,
              style: theme.textTheme.labelMedium?.copyWith(
                fontSize: 12,
                fontWeight: FontWeight.w600,
                color: scheme.onSurfaceVariant,
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            ...children,
          ],
        ),
      ),
    );

    final String verdict;
    if (result.nisab == null) {
      verdict = l10n.zakatNeedPrice;
    } else if (result.reachesNisab) {
      verdict = l10n.zakatDue;
    } else {
      verdict = l10n.zakatBelowNisab;
    }

    return Scaffold(
      appBar: AppBar(title: Text(l10n.zakatTitle)),
      body: ListView(
        padding: const EdgeInsets.all(AppSpacing.lg),
        children: [
          // The board's result hero; it stays on top so the amount
          // changes in view as the fields fill in.
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.md),
            child: MadarHero(
              key: const Key('zakat-result'),
              child: DefaultTextStyle.merge(
                style: const TextStyle(color: Color(0xDBFFFFFF), fontSize: 13),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      verdict,
                      style: const TextStyle(
                        color: Colors.white,
                        fontSize: 13,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.xs),
                    Text(
                      bigFigure(money.format(result.due)),
                      semanticsLabel: money.format(result.due),
                      style: const TextStyle(
                        color: Colors.white,
                        fontSize: 34,
                        fontWeight: FontWeight.w700,
                        fontFeatures: [FontFeature.tabularFigures()],
                      ),
                    ),
                    const SizedBox(height: AppSpacing.sm),
                    Text(
                      l10n.zakatWealth(
                        isolate(bigFigure(money.format(result.wealth))),
                      ),
                    ),
                    if (result.nisab != null)
                      Text(
                        l10n.zakatNisab(isolate(money.format(result.nisab))),
                      ),
                  ],
                ),
              ),
            ),
          ),
          group(l10n.zakatPrices, [
            SegmentedButton<NisabBasis>(
              showSelectedIcon: false,
              segments: [
                ButtonSegment(
                  value: NisabBasis.gold,
                  label: Text(l10n.zakatBasisGold),
                ),
                ButtonSegment(
                  value: NisabBasis.silver,
                  label: Text(l10n.zakatBasisSilver),
                ),
              ],
              selected: {basis},
              onSelectionChanged: (value) =>
                  setState(() => _chosenBasis = value.single),
            ),
            const SizedBox(height: AppSpacing.md),
            field('goldPrice', l10n.zakatGoldPrice, icon: Icons.sell_outlined),
            if (owner.gold case final price?) reference('goldPrice', price),
            field(
              'silverPrice',
              l10n.zakatSilverPrice,
              icon: Icons.sell_outlined,
            ),
            if (owner.silver case final price?) reference('silverPrice', price),
          ]),
          group(l10n.zakatAssets, [
            field(
              'cash',
              l10n.zakatCash,
              hint: l10n.zakatCashHint,
              icon: Icons.payments_outlined,
            ),
            field('gold24', l10n.zakatGold(localizedDigits('24', language))),
            field('gold21', l10n.zakatGold(localizedDigits('21', language))),
            field('gold18', l10n.zakatGold(localizedDigits('18', language))),
            field('silver', l10n.zakatSilver),
            field(
              'trade',
              l10n.zakatTrade,
              hint: l10n.zakatTradeHint,
              icon: Icons.storefront_outlined,
            ),
            field('owed', l10n.zakatOwed, icon: Icons.call_received),
          ]),
          group(l10n.zakatLiabilities, [
            field(
              'debts',
              l10n.zakatDebts,
              hint: l10n.zakatDebtsHint,
              icon: Icons.call_made,
            ),
          ]),
          Text(
            l10n.zakatDisclaimer,
            textAlign: TextAlign.center,
            style: theme.textTheme.bodySmall?.copyWith(
              color: scheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: AppSpacing.xl),
        ],
      ),
    );
  }
}
