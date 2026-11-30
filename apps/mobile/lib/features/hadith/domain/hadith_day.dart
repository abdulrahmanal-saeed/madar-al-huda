/// «Hadith of the day»: the same hadith all day, on every device, with no
/// server and no connection. Every hadith comes up once before any comes up
/// again, and the same hadith never appears on two days in a row.
library;

/// Whole days since 1970-01-01 for the calendar day of [day], whatever the
/// time of day or time zone offset it carries.
int civilDayNumber(DateTime day) =>
    DateTime.utc(day.year, day.month, day.day).millisecondsSinceEpoch ~/
    Duration.millisecondsPerDay;

/// The hadith for [day] among [ids], or null when there are none. [ids] are
/// sorted first, so the choice does not depend on the order they arrive in.
/// Adding a book changes later days; it never makes a day show nothing.
String? hadithOfTheDay(DateTime day, Iterable<String> ids) {
  final sorted = ids.toSet().toList()..sort();
  if (sorted.isEmpty) return null;
  final n = sorted.length;
  if (n == 1) return sorted.single;
  final number = civilDayNumber(day);
  final cycle = number ~/ n;
  final position = number % n;
  final order = _order(n, cycle);
  // A cycle may not start with the hadith the last cycle ended on.
  if (position == 0 && cycle > 0 && order.first == _order(n, cycle - 1).last) {
    final swap = order.length - 1;
    final first = order.first;
    order[0] = order[swap];
    order[swap] = first;
  }
  return sorted[order[position]];
}

/// A fixed shuffle of 0..n-1 for [cycle] (Fisher–Yates with a small
/// deterministic generator), so every device agrees.
List<int> _order(int n, int cycle) {
  final order = List<int>.generate(n, (i) => i);
  var state = (cycle * 2654435761 + 40503) & 0x7fffffff;
  int next() {
    state = (state * 1103515245 + 12345) & 0x7fffffff;
    return state >> 8;
  }

  for (var i = n - 1; i > 0; i--) {
    final j = next() % (i + 1);
    final tmp = order[i];
    order[i] = order[j];
    order[j] = tmp;
  }
  return order;
}
