import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_text.dart';

void main() {
  test('splits paragraphs and headings', () {
    final blocks = parseTafsirHtml(
      '<div class=ar lang=ar><h3>عنوان</h3><p>الفقرة الأولى</p>'
      '<p>الفقرة الثانية</p></div>',
    );
    expect(blocks, hasLength(3));
    expect(blocks.first.level, 3);
    expect(blocks.first.text, 'عنوان');
    expect(blocks[1].text, 'الفقرة الأولى');
    expect(blocks[2].text, 'الفقرة الثانية');
  });

  test('keeps bold and italic, drops everything else', () {
    final blocks = parseTafsirHtml(
      '<p>عادي <b>عريض</b> <i>مائل</i> <u>خط</u></p>',
    );
    final runs = blocks.single.runs;
    expect(runs.map((run) => run.text).join(), 'عادي عريض مائل خط');
    expect(runs.any((run) => run.bold && run.text.contains('عريض')), isTrue);
    expect(runs.any((run) => run.italic && run.text.contains('مائل')), isTrue);
  });

  test('never renders a script, style or event handler', () {
    final blocks = parseTafsirHtml(
      '<p onclick="steal()">نص<script>alert(1)</script>'
      '<style>p{}</style></p><img src=x onerror=y>',
    );
    final text = blocks.map((block) => block.text).join();
    expect(text.contains('alert'), isFalse);
    expect(text.contains('steal'), isFalse);
    expect(text.contains('p{}'), isFalse);
    expect(text, contains('نص'));
  });

  test('decodes entities and numeric references', () {
    final blocks = parseTafsirHtml(
      '<p>A &amp; B &lt;x&gt; &#39;q&#39; &#x645;&#x631;</p>',
    );
    expect(blocks.single.text, "A & B <x> 'q' مر");
  });

  test('marks Quranic quotations as right to left', () {
    final blocks = parseTafsirHtml(
      '<p lang=en>Allah says, <span class="qpc-hafs">﴿بسم الله﴾</span> here</p>',
    );
    final runs = blocks.single.runs;
    final quote = runs.firstWhere((run) => run.text.contains('بسم'));
    expect(quote.rtl, isTrue);
    expect(runs.first.rtl, isFalse);
  });

  test('honours an explicit dir attribute', () {
    final blocks = parseTafsirHtml('<span dir="rtl">مرحبا</span>');
    expect(blocks.single.runs.single.rtl, isTrue);
  });

  test('turns line breaks into newlines, not tags', () {
    final blocks = parseTafsirHtml('<p>سطر<br>ثانٍ</p>');
    expect(blocks.single.text, 'سطر\nثانٍ');
  });

  test('plain text strips markup and keeps words', () {
    final text = tafsirPlainText(
      '<div><p>سطر <b>أول</b></p><p>سطر ثانٍ</p></div>',
    );
    expect(text, 'سطر أول\n\nسطر ثانٍ');
    expect(text.contains('<'), isFalse);
  });

  test('unbalanced markup still yields readable text', () {
    final blocks = parseTafsirHtml('<p>بداية <b>عريض');
    expect(blocks, isNotEmpty);
    expect(blocks.map((block) => block.text).join(), contains('بداية'));
  });

  test('an empty passage yields no blocks', () {
    expect(parseTafsirHtml(''), isEmpty);
    expect(tafsirPlainText('<p> </p>'), '');
  });
}
