package com.abdulrahmanalsaeed.madaralhuda

import android.app.AlarmManager
import android.app.PendingIntent
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Handler
import android.os.Looper
import org.json.JSONArray
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Locale

/**
 * M7-07: the launcher icon and the widget look of a season. The owner chooses them in a campaign; the app brings the days
 * (season_look_sync.dart) and this applies them, only while the app is not on screen. Every icon is an `activity-alias` in the
 * manifest: one is on, the others are off, and the activity behind them never changes, so links, alarms and notices do not notice.
 */
object SeasonLooks {
    const val ACTION = "madar.season.look"
    private const val REQUEST = 7

    /** The entry of the ordinary icon keeps the name every phone already has on its home screen. */
    private val entries = mapOf(
        SeasonLookRules.ORIGINAL to ".MainActivity",
        "ramadan" to ".IconRamadan",
        "eid" to ".IconEid",
        "hajj" to ".IconHajj",
    )

    private val later = Handler(Looper.getMainLooper())

    private fun store(context: Context) = context.getSharedPreferences("madar_season_looks", Context.MODE_PRIVATE)

    private fun runs(context: Context): List<SeasonLookRules.Run> = runCatching {
        val raw = JSONArray(store(context).getString("runs", "[]"))
        (0 until raw.length()).mapNotNull { raw.optJSONObject(it) }.map {
            SeasonLookRules.Run(it.optString("from"), it.optString("to"), it.optString("icon"), it.optString("widgets"))
        }
    }.getOrDefault(emptyList())

    // Digits of the machine, whatever the phone's language: these are compared, not shown.
    private fun format() = SimpleDateFormat("yyyy-MM-dd", Locale.ROOT)
    private fun today() = format().format(System.currentTimeMillis())
    private fun midnight(day: String, add: Int = 0): Calendar = Calendar.getInstance().apply {
        time = format().parse(day)!!
        add(Calendar.DAY_OF_MONTH, add)
    }

    /** The days the app worked out from the signed configuration. The icon waits until the app is behind. */
    fun plan(context: Context, runs: List<Map<String, Any?>>) {
        store(context).edit().putString("runs", JSONArray(runs).toString()).apply()
        MadarWidgets.updateAll(context)
        schedule(context)
    }

    /** The season's look for the widgets, or null for the reader's own style. */
    internal fun widgets(context: Context, chosen: Boolean): String? =
        SeasonLookRules.widgets(runs(context), today(), chosen)

    /** A little after the app left the screen: opening a picture or another app for a moment changes nothing. */
    fun left(context: Context) {
        val app = context.applicationContext
        later.removeCallbacksAndMessages(null)
        later.postDelayed({ apply(app) }, 5_000)
    }

    fun returned() = later.removeCallbacksAndMessages(null)

    /** One alarm, for the next day on which something changes. It does not wake the phone. */
    private fun schedule(context: Context, retry: Boolean = false) {
        val alarms = context.getSystemService(AlarmManager::class.java)
        val due = PendingIntent.getBroadcast(context, REQUEST,
            Intent(context, WorshipAlarmReceiver::class.java).setAction(ACTION),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        alarms.cancel(due)
        val change = runCatching {
            SeasonLookRules.nextChange(runs(context), today()) { format().format(midnight(it, 1).time) }?.let { midnight(it).timeInMillis + 60_000 }
        }.getOrNull()
        val at = if (retry) minOf(change ?: Long.MAX_VALUE, System.currentTimeMillis() + 1_800_000) else change ?: return
        alarms.set(AlarmManager.RTC, at, due)
    }

    /** From the alarm of a season, a restart, an update of the app or a change of the clock. */
    fun due(context: Context) {
        MadarWidgets.updateAll(context)
        apply(context)
    }

    private fun entry(context: Context, name: String) = ComponentName(context.packageName, "com.abdulrahmanalsaeed.madaralhuda" + entries.getValue(name))

    /** The entries that are on now. The ordinary one is on unless it was turned off; the others only once turned on. */
    private fun on(context: Context): Set<String> = SeasonLookRules.known.filter {
        when (context.packageManager.getComponentEnabledSetting(entry(context, it))) {
            PackageManager.COMPONENT_ENABLED_STATE_ENABLED -> true
            PackageManager.COMPONENT_ENABLED_STATE_DEFAULT -> it == SeasonLookRules.ORIGINAL
            else -> false
        }
    }.toSet()

    /**
     * Makes the icon the one of today. It waits while the app is on screen and while an adhan or the Fajr alarm sounds. Every notice
     * and widget of the app names the activity itself, so none of them passes through an entry that is turned off here.
     */
    fun apply(context: Context) {
        if (MadarActivity.visible) return
        runCatching {
            val steps = SeasonLookRules.switches(SeasonLookRules.icon(runs(context), today()), on(context))
            if (steps.isEmpty()) return schedule(context)
            if (WorshipAudioService.adhanPlaying || FajrAlarmService.ringing) return schedule(context, retry = true)
            val packages = context.packageManager
            if (Build.VERSION.SDK_INT >= 33) {
                // All at once: no moment with two icons or with none.
                packages.setComponentEnabledSettings(steps.map { (name, enabled) ->
                    PackageManager.ComponentEnabledSetting(entry(context, name), state(enabled), PackageManager.DONT_KILL_APP)
                })
            } else {
                steps.forEach { (name, enabled) -> packages.setComponentEnabledSetting(entry(context, name), state(enabled), PackageManager.DONT_KILL_APP) }
            }
            schedule(context)
        }.onFailure {
            // Whatever went wrong, the app can be opened.
            runCatching {
                if (on(context).isEmpty()) context.packageManager.setComponentEnabledSetting(entry(context, SeasonLookRules.ORIGINAL),
                    PackageManager.COMPONENT_ENABLED_STATE_ENABLED, PackageManager.DONT_KILL_APP)
            }
        }
    }

    private fun state(enabled: Boolean) =
        if (enabled) PackageManager.COMPONENT_ENABLED_STATE_ENABLED else PackageManager.COMPONENT_ENABLED_STATE_DISABLED
}
