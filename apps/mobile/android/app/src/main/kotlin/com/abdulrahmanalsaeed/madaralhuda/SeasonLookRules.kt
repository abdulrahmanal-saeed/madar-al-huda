package com.abdulrahmanalsaeed.madaralhuda

/**
 * M7-07: which drawing goes with a day. The app writes the days ahead of time; the phone reads them at its own midnight, with no
 * connection. Nothing here touches Android, so it can be tried without a phone (hosting/tests/season_look_rules.kt).
 */
internal object SeasonLookRules {
    const val ORIGINAL = "original"

    /** The icons and widget looks inside this version. One that is no longer drawn must keep its launcher entry in the manifest. */
    val known = listOf(ORIGINAL, "ramadan", "eid", "hajj")

    /** Days `yyyy-MM-dd`, both included, in the phone's own calendar. */
    class Run(val from: String, val to: String, val icon: String, val widgets: String)

    private val day = Regex("\\d{4}-\\d{2}-\\d{2}")

    fun open(runs: List<Run>, today: String): Run? =
        runs.firstOrNull { it.from.matches(day) && it.to.matches(day) && today in it.from..it.to }

    /** The original for no season, and for a drawing this version does not have. */
    fun icon(runs: List<Run>, today: String): String = open(runs, today)?.icon?.takeIf { it in known } ?: ORIGINAL

    /** Null keeps the reader's own style. */
    fun widgets(runs: List<Run>, today: String, chosen: Boolean): String? =
        if (chosen) null else open(runs, today)?.widgets?.takeIf { it in known && it != ORIGINAL }

    /** The first day after [today] on which something changes, or null when the plan has nothing more. */
    fun nextChange(runs: List<Run>, today: String, dayAfter: (String) -> String): String? =
        runs.filter { it.from.matches(day) && it.to.matches(day) }.flatMap { listOf(it.from, dayAfter(it.to)) }.filter { it > today }.minOrNull()

    /**
     * What to turn on and off so that exactly one launcher entry is left: the wanted one first, then every other that is not off
     * already. Empty when nothing has to change. [on] holds the entries that are on now.
     */
    fun switches(wanted: String, on: Set<String>): List<Pair<String, Boolean>> {
        val target = wanted.takeIf { it in known } ?: ORIGINAL
        val steps = mutableListOf<Pair<String, Boolean>>()
        if (target !in on) steps += target to true
        known.filter { it != target && it in on }.forEach { steps += it to false }
        return steps
    }
}
