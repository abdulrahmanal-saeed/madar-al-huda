import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/numbers.dart';

void main() {
  test('Arabic labels are joined with a comma, never a middle dot', () {
    final label = joinLabels('ar', [
      'جارية',
      '${decimalFormat('ar').format(17)} من ${decimalFormat('ar').format(120)}',
    ]);
    expect(label, 'جارية، ١٧ من ١٢٠');
    expect(label, isNot(contains('·')));
  });

  test('other languages keep the middle dot', () {
    expect(
      joinLabels('en', ['In progress', '17 of 120']),
      'In progress · 17 of 120',
    );
  });
}
