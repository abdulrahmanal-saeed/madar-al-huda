/// «Hadith of the day»: the same hadith all day, on every device, with no
/// server and no connection. Every hadith comes up once before any comes up
/// again, and the same hadith never appears on two days in a row.
///
/// How: the days are cut into cycles of `n` days (`n` = how many hadiths are
/// installed). Each cycle shows every hadith exactly once, in a fixed shuffled
/// order that depends only on the cycle number and `n`. The only extra rule
/// is that a cycle may not start with the hadith the previous cycle ended on;
/// it is applied by swapping the first two places of the whole order, so the
/// order stays one real permutation and the last place (which the next cycle
/// compares against) never changes. That keeps every call to a single shuffle,
/// with no recursion.
///
/// The generator only uses numbers below 2^53, so a phone and the web build
/// agree.
library;

/// Whole days since 1970-01-01 for the calendar day of [day], whatever the
/// time of day or time zone offset it carries.
int civilDayNumber(DateTime day) =>
    DateTime.utc(day.year, day.month, day.day).millisecondsSinceEpoch ~/
    Duration.millisecondsPerDay;

/// [moment] as a calendar day: local midnight of the date it falls on.
DateTime hadithCalendarDay(DateTime moment) =>
    DateTime(moment.year, moment.month, moment.day);

/// How long until the next calendar day starts at [now] (a second past
/// midnight, so the new date is certainly in force). Follows the real length
/// of the day, including when clocks change.
Duration hadithUntilNextDay(DateTime now) {
  final next = DateTime(now.year, now.month, now.day + 1);
  final wait = next.difference(now) + const Duration(seconds: 1);
  return wait > Duration.zero ? wait : const Duration(minutes: 1);
}

/// The hadith for [day] among [ids], or null when there are none. [ids] are
/// sorted first, so the choice does not depend on the order they arrive in.
/// The answer is always one of [ids], so installing or removing a book never
/// leaves a day empty; the "every hadith once" promise holds for as long as
/// the installed set stays the same.
String? hadithOfTheDay(DateTime day, Iterable<String> ids) {
  final sorted = ids.toSet().toList()..sort();
  if (sorted.isEmpty) return null;
  return sorted[hadithDayIndex(civilDayNumber(day), sorted.length)];
}

/// The index (0..n-1) shown on civil day [number] when [n] hadiths are
/// installed. Exposed so tests can check whole cycles.
int hadithDayIndex(int number, int n) {
  if (n <= 1) return 0;
  final cycle = number ~/ n;
  final position = number % n;
  return _cycleOrder(n, cycle)[position];
}

// The order of the most recent cycle, so the days of one cycle cost one
// shuffle in total.
({int n, int cycle, List<int> order})? _memo;

List<int> _cycleOrder(int n, int cycle) {
  final memo = _memo;
  if (memo != null && memo.n == n && memo.cycle == cycle) return memo.order;
  final order = _order(n, cycle);
  // Two hadiths just take turns. For three or more, the first place is
  // swapped with the second when the cycle would start with the hadith the
  // last one ended on (the last place of a cycle is never moved).
  if (n > 2 && order.first == _rawLast(n, cycle - 1)) {
    final first = order[0];
    order[0] = order[1];
    order[1] = first;
  }
  _memo = (n: n, cycle: cycle, order: order);
  return order;
}

/// The hadith last in the shuffle for [cycle]: the first draw of the
/// shuffle decides it, so it costs nothing.
int _rawLast(int n, int cycle) => _Rng(n, cycle).next() % n;

/// A fixed shuffle of 0..n-1 for [cycle] (Fisher–Yates), so every device
/// agrees. Two hadiths always alternate, as `[0, 1]` for every cycle.
List<int> _order(int n, int cycle) {
  final order = List<int>.generate(n, (i) => i);
  if (n <= 2) return order;
  final rng = _Rng(n, cycle);
  for (var i = n - 1; i > 0; i--) {
    final j = rng.next() % (i + 1);
    final tmp = order[i];
    order[i] = order[j];
    order[j] = tmp;
  }
  return order;
}

/// Park–Miller generator: every product stays under 2^47.
final class _Rng {
  _Rng(int n, int cycle) {
    // `% m` keeps a negative cycle (the one before cycle 0) a valid seed.
    _state = ((cycle * 40503 + n * 7919 + 12345) % _m + _m) % _m;
    if (_state == 0) _state = 1;
    // The first outputs of this kind of generator follow the seed closely.
    for (var i = 0; i < 3; i++) {
      next();
    }
  }

  static const _m = 2147483647;
  late int _state;

  int next() {
    _state = (_state * 48271) % _m;
    return _state;
  }
}
