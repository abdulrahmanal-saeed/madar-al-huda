package com.abdulrahmanalsaeed.madaralhuda

/* M7-07: SeasonLookRules without a phone. Run by season_look_rules_check.py with the compiler Gradle already has. */
private fun ok(value: Boolean, message: String) { if (!value) throw IllegalStateException("FAILED: $message") }

fun main() {
    val r = SeasonLookRules
    val runs = listOf(SeasonLookRules.Run("2027-02-08", "2027-03-08", "ramadan", "ramadan"), SeasonLookRules.Run("2027-03-09", "2027-03-11", "eid", "original"))
    ok(r.icon(runs, "2027-02-07") == "original" && r.icon(runs, "2027-02-08") == "ramadan", "it starts on its first day")
    ok(r.icon(runs, "2027-03-08") == "ramadan" && r.icon(runs, "2027-03-09") == "eid" && r.icon(runs, "2027-03-12") == "original", "it ends by itself after its last day")
    ok(r.icon(emptyList(), "2027-02-10") == "original", "a stopped campaign brings the original back")
    ok(r.icon(listOf(SeasonLookRules.Run("2027-02-08", "2027-03-08", "spring", "spring")), "2027-02-10") == "original", "a drawing this version does not have")
    ok(r.icon(listOf(SeasonLookRules.Run("", "zzzz", "eid", "eid")), "2027-02-10") == "original", "days that are not days")
    ok(r.widgets(runs, "2027-02-10", false) == "ramadan" && r.widgets(runs, "2027-02-10", true) == null, "a style the reader chose stays")
    ok(r.widgets(runs, "2027-03-10", false) == null && r.widgets(runs, "2027-04-10", false) == null, "the original look changes nothing")
    val after = { day: String -> java.time.LocalDate.parse(day).plusDays(1).toString() }
    ok(r.nextChange(runs, "2027-01-01", after) == "2027-02-08", "the next change is the first day")
    ok(r.nextChange(runs, "2027-02-08", after) == "2027-03-09", "then the day after the last")
    ok(r.nextChange(runs, "2027-03-10", after) == "2027-03-12" && r.nextChange(runs, "2027-03-12", after) == null, "then nothing more")
    // From every possible state, whatever is wanted: exactly one is left, and there is never a moment with none.
    for (wanted in r.known + "spring") for (mask in 0 until (1 shl r.known.size)) {
        val on = r.known.filterIndexed { i, _ -> mask shr i and 1 == 1 }.toMutableSet()
        val began = on.isNotEmpty()
        for ((name, enabled) in r.switches(wanted, on.toSet())) {
            if (enabled) on += name else on -= name
            ok(on.isNotEmpty() || !began, "never without an icon: $wanted from $mask")
        }
        ok(on == setOf(if (wanted in r.known) wanted else "original"), "exactly one icon: $wanted from $mask gives $on")
        ok(r.switches(wanted, on).isEmpty(), "and nothing is touched twice")
    }
    println("Season look rules passed.")
}
