package com.abdulrahmanalsaeed.madaralhuda

import android.app.AlarmManager
import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.SharedPreferences
import android.os.Build
import android.os.Bundle
import android.os.PowerManager
import android.os.SystemClock
import android.view.View
import android.widget.RemoteViews
import es.antonborri.home_widget.HomeWidgetPlugin
import es.antonborri.home_widget.HomeWidgetProvider
import org.json.JSONObject
import java.text.NumberFormat
import java.util.Calendar
import java.util.GregorianCalendar
import java.util.Locale
import java.util.TimeZone

/**
 * What the app writes for the home-screen widgets (`homeWidgetData` in
 * prayer_widget_sync.dart), read at [now]: the coming prayer, the last
 * one, the day to show and the verse of the day.
 */
internal class WidgetModel(private val json: JSONObject, val now: Long) {
    private val violet = json.optString("style", "violet") == "violet"

    /** Whether the reader picked the style themselves; a season then leaves it alone. */
    val chosen = json.optBoolean("styleChosen")
    val style = if (violet) WidgetStyle.VIOLET else WidgetStyle.ADAPTIVE
    val arabic = json.optString("lang", "ar") == "ar"
    val place: String = json.optString("place")
    private val days = json.optJSONArray("days").objects()
    private val timeline = json.optJSONArray("timeline").objects()
    val next = timeline.firstOrNull { it.optLong("at") > now }
    val last = timeline.lastOrNull { it.optLong("at") <= now }
    val today = days.lastOrNull { it.optLong("at") <= now }

    /** The day of the coming prayer: after Isha, tomorrow's prayers. */
    val prayerDay = next?.let { days.getOrNull(it.optInt("day")) }
    val prayers = prayerDay?.optJSONArray("prayers").objects()
    val highlight = next?.optInt("slot") ?: -1
    val verse: JSONObject? = today?.optJSONObject("verse")
    val featured: JSONObject? = json.optJSONObject("featured")?.let { panel ->
        val items = panel.optJSONArray("items").objects()
        if (items.size < 2 || !panel.optBoolean("daily")) {
            items.firstOrNull()
        } else {
            val hours = panel.optInt("interval_hours").takeIf { it in 1..23 }
            val slot = if (hours != null) {
                Math.floorDiv(now, hours * 3_600_000L)
            } else {
                val local = GregorianCalendar().apply { timeInMillis = now }
                val midnight = GregorianCalendar(TimeZone.getTimeZone("UTC")).apply {
                    clear()
                    set(local.get(Calendar.YEAR), local.get(Calendar.MONTH), local.get(Calendar.DAY_OF_MONTH))
                }
                midnight.timeInMillis / 86_400_000L
            }
            items[Math.floorMod(slot, items.size.toLong()).toInt()]
        }
    }

    /** Time passed from the last prayer to the next, out of 1000. */
    val progress: Int = if (next == null || last == null) 0 else {
        val span = (next.optLong("at") - last.optLong("at")).coerceAtLeast(1)
        ((now - last.optLong("at")) * 1000 / span).toInt().coerceIn(0, 1000)
    }

    fun label(key: String): String = json.optJSONObject("labels")?.optString(key).orEmpty()
    fun route(key: String): String = json.optJSONObject("routes")?.optString(key).orEmpty()

    fun percent(): String = NumberFormat.getPercentInstance(Locale.forLanguageTag(if (arabic) "ar" else "en"))
        .format(progress / 1000.0)

    private companion object {
        fun org.json.JSONArray?.objects(): List<JSONObject> =
            if (this == null) emptyList() else (0 until length()).mapNotNull { optJSONObject(it) }
    }
}

/** The card of a widget: the brand violet, the phone's own light and dark, or a season (design/brand/season_looks.py). */
internal enum class WidgetStyle(val background: Int, val muted: Int, val seasonal: Boolean = false) {
    ADAPTIVE(0, 0),
    VIOLET(R.drawable.widget_bg_violet, R.color.widget_violet_muted),
    RAMADAN(R.drawable.widget_bg_ramadan, R.color.widget_ramadan_muted, true),
    EID(R.drawable.widget_bg_eid, R.color.widget_eid_muted, true),
    HAJJ(R.drawable.widget_bg_hajj, R.color.widget_hajj_muted, true);

    companion object {
        fun season(name: String?): WidgetStyle? = entries.firstOrNull { it.seasonal && it.name.lowercase(Locale.ROOT) == name }
    }
}

/**
 * Colours for one widget. The layouts use the system-following colours
 * (light and dark resources), so a phone switching to dark mode recolours
 * them at once; the violet style and those of the seasons are painted over
 * them here, on dark cards of their own.
 */
internal class WidgetSkin(private val context: Context, private val style: WidgetStyle) {
    /** Painted by us: not the phone's own colours. */
    val painted = style != WidgetStyle.ADAPTIVE
    private fun color(id: Int) = context.getColor(id)

    fun ink(views: RemoteViews, vararg ids: Int) = paint(views, R.color.widget_violet_ink, ids)
    fun muted(views: RemoteViews, vararg ids: Int) = paint(views, style.muted, ids)
    fun accent(views: RemoteViews, vararg ids: Int) =
        paint(views, if (style.seasonal) R.color.widget_season_accent else R.color.widget_violet_accent, ids)

    private fun paint(views: RemoteViews, violetColor: Int, ids: IntArray) {
        if (painted) ids.forEach { views.setTextColor(it, color(violetColor)) }
    }

    fun card(views: RemoteViews, id: Int) = background(views, id, style.background)

    fun background(views: RemoteViews, id: Int, violetRes: Int) {
        if (painted) views.setInt(id, "setBackgroundResource", violetRes)
    }

    fun icon(views: RemoteViews, id: Int, muted: Boolean = false) {
        if (painted) {
            views.setInt(id, "setColorFilter",
                color(if (muted) style.muted else R.color.widget_violet_ink))
        }
    }

    /** Shows the bar drawn for this style and sets all three to [value]. */
    fun bar(views: RemoteViews, plain: Int, violetBar: Int, seasonBar: Int, value: Int) {
        val shown = if (style.seasonal) seasonBar else if (painted) violetBar else plain
        for (bar in intArrayOf(plain, violetBar, seasonBar)) {
            views.setViewVisibility(bar, if (bar == shown) View.VISIBLE else View.GONE)
            views.setProgressBar(bar, 1000, value, false)
        }
    }

    fun active(views: RemoteViews, id: Int) = views.setInt(id, "setBackgroundResource",
        if (style.seasonal) R.drawable.widget_active_season else if (painted) R.drawable.widget_active_violet else R.drawable.widget_active)

    fun tag(views: RemoteViews, id: Int) {
        if (!painted) return
        views.setInt(id, "setBackgroundResource", if (style.seasonal) R.drawable.widget_tag_season else R.drawable.widget_tag_violet)
        views.setTextColor(id, color(if (style.seasonal) R.color.widget_season_tag_ink else R.color.widget_violet_tag_ink))
    }

    /** Text on the coming prayer's cell, light or dark with the phone. */
    fun activeText(views: RemoteViews, vararg ids: Int) {
        val dark = color(if (style.seasonal) R.color.widget_season_active_ink else R.color.widget_violet_active_ink)
        val light = dark.takeIf { painted } ?: 0xFFFFFFFF.toInt()
        ids.forEach { id ->
            if (Build.VERSION.SDK_INT >= 31) {
                views.setColorInt(id, "setTextColor", light, dark)
            } else {
                val night = context.resources.configuration.uiMode and
                    android.content.res.Configuration.UI_MODE_NIGHT_MASK ==
                    android.content.res.Configuration.UI_MODE_NIGHT_YES
                views.setTextColor(id, if (night) dark else light)
            }
        }
    }
}

/** Shared drawing and the list of the app's widgets. */
object MadarWidgets {
    const val KEY = "madar_widgets"

    private val providers = listOf(
        NextPrayerWidget::class.java,
        PrayerTimesWidget::class.java,
        MadarLargeWidget::class.java,
        AyahWidget::class.java,
    )

    internal fun model(data: SharedPreferences, now: Long = System.currentTimeMillis()): WidgetModel? =
        data.getString(KEY, null)?.let { raw ->
            runCatching { WidgetModel(JSONObject(raw), now) }.getOrNull()
        }

    private fun ids(context: Context, provider: Class<*>): IntArray =
        AppWidgetManager.getInstance(context).getAppWidgetIds(ComponentName(context, provider))

    /** Whether any of the app's widgets is on a home screen. */
    fun placed(context: Context) = providers.any { ids(context, it).isNotEmpty() }

    /** The next time a widget's prayer changes, if one is placed. */
    fun changeAt(context: Context, now: Long): Long? =
        if (!placed(context)) null
        else model(HomeWidgetPlugin.getData(context), now)?.next?.optLong("at")

    /** Redraws every placed widget, as the minute tick does. */
    fun updateAll(context: Context) {
        val manager = AppWidgetManager.getInstance(context)
        val data = HomeWidgetPlugin.getData(context)
        for (provider in providers) {
            val ids = ids(context, provider)
            if (ids.isEmpty()) continue
            val widget = provider.getDeclaredConstructor().newInstance() as MadarWidget
            widget.draw(context, manager, ids, data)
        }
    }

    internal fun open(context: Context, route: String): PendingIntent =
        WorshipAlarms.open(context, route.ifBlank { "/home" }, 5700)
}

/**
 * Redraws the countdown notice and the widgets each minute while the screen
 * is on. The alarm does not wake the phone: when it falls due with the
 * screen off it waits, so a sleeping phone pays nothing for it.
 */
object MadarTick {
    fun schedule(context: Context) {
        val now = System.currentTimeMillis()
        val changes = listOfNotNull(
            WorshipAlarms.statusChangeAt(context, now),
            MadarWidgets.changeAt(context, now),
        )
        val alarms = context.getSystemService(AlarmManager::class.java)
        val tick = PendingIntent.getBroadcast(context, 2,
            Intent(context, WorshipAlarmReceiver::class.java).setAction(WorshipAlarms.REFRESH),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        alarms.cancel(tick)
        if (changes.isEmpty()) return
        // The next whole minute, or a prayer starting before it.
        val at = minOf((now / 60_000 + 1) * 60_000, changes.min() + 500)
        if (Build.VERSION.SDK_INT < 31 || alarms.canScheduleExactAlarms()) {
            alarms.setExact(AlarmManager.RTC, at, tick)
        } else {
            alarms.set(AlarmManager.RTC, at, tick)
        }
    }

    fun tick(context: Context) {
        if (context.getSystemService(PowerManager::class.java).isInteractive) {
            WorshipAlarms.refreshStatus(context)
            MadarWidgets.updateAll(context)
        }
        schedule(context)
    }
}

/** A home-screen widget drawn from [WidgetModel]. */
abstract class MadarWidget : HomeWidgetProvider() {
    protected abstract val layout: Int

    internal abstract fun fill(
        context: Context,
        views: RemoteViews,
        model: WidgetModel?,
        skin: WidgetSkin,
        options: Bundle,
    )

    override fun onUpdate(
        context: Context,
        appWidgetManager: AppWidgetManager,
        appWidgetIds: IntArray,
        widgetData: SharedPreferences,
    ) {
        draw(context, appWidgetManager, appWidgetIds, widgetData)
        MadarTick.schedule(context)
    }

    override fun onAppWidgetOptionsChanged(
        context: Context,
        appWidgetManager: AppWidgetManager,
        appWidgetId: Int,
        newOptions: Bundle,
    ) {
        super.onAppWidgetOptionsChanged(context, appWidgetManager, appWidgetId, newOptions)
        draw(context, appWidgetManager, intArrayOf(appWidgetId), HomeWidgetPlugin.getData(context))
    }

    override fun onDisabled(context: Context) {
        super.onDisabled(context)
        MadarTick.schedule(context)
    }

    internal fun draw(
        context: Context,
        manager: AppWidgetManager,
        ids: IntArray,
        data: SharedPreferences,
    ) {
        val model = MadarWidgets.model(data)
        val season = WidgetStyle.season(SeasonLooks.widgets(context, model?.chosen == true))
        val skin = WidgetSkin(context, season ?: model?.style ?: WidgetStyle.VIOLET)
        for (id in ids) {
            val views = RemoteViews(context.packageName, layout)
            views.setInt(R.id.w_root, "setLayoutDirection",
                if (model?.arabic != false) View.LAYOUT_DIRECTION_RTL else View.LAYOUT_DIRECTION_LTR)
            skin.card(views, R.id.w_root)
            fill(context, views, model, skin, manager.getAppWidgetOptions(id))
            manager.updateAppWidget(id, views)
        }
    }

    internal fun logo(views: RemoteViews, skin: WidgetSkin) {
        skin.background(views, R.id.w_logo_chip, R.drawable.widget_chip_violet)
        if (skin.painted) views.setImageViewResource(R.id.w_logo, R.drawable.widget_logo_on_dark)
    }

    /** Counts down to [at] without waking the app. */
    protected fun countdown(views: RemoteViews, id: Int, at: Long, now: Long) {
        views.setChronometer(id, SystemClock.elapsedRealtime() + (at - now), null, true)
        views.setChronometerCountDown(id, true)
        views.setViewVisibility(id, View.VISIBLE)
    }

    protected fun line(vararg parts: String) = parts.filter { it.isNotBlank() }.joinToString(" · ")

    /** The five prayers of the coming prayer's day, the coming one lit. */
    internal fun grid(context: Context, views: RemoteViews, model: WidgetModel, skin: WidgetSkin) {
        val cells = intArrayOf(R.id.w_cell0, R.id.w_cell1, R.id.w_cell2, R.id.w_cell3, R.id.w_cell4)
        val names = intArrayOf(R.id.w_name0, R.id.w_name1, R.id.w_name2, R.id.w_name3, R.id.w_name4)
        val times = intArrayOf(R.id.w_time0, R.id.w_time1, R.id.w_time2, R.id.w_time3, R.id.w_time4)
        for (i in cells.indices) {
            val prayer = model.prayers.getOrNull(i)
            views.setTextViewText(names[i], prayer?.optString("name").orEmpty())
            views.setTextViewText(times[i], prayer?.optString("time").orEmpty())
            if (i == model.highlight) {
                skin.active(views, cells[i])
                skin.activeText(views, names[i], times[i])
            } else {
                skin.background(views, cells[i], R.drawable.widget_cell_violet)
                skin.muted(views, names[i])
                skin.ink(views, times[i])
            }
        }
        views.setOnClickPendingIntent(R.id.w_grid, MadarWidgets.open(context, model.route("times")))
    }
}

/** 4×1: the coming prayer, its countdown and the time passed since the last. */
class NextPrayerWidget : MadarWidget() {
    override val layout = R.layout.next_prayer_widget

    override fun fill(context: Context, views: RemoteViews, model: WidgetModel?, skin: WidgetSkin, options: Bundle) {
        logo(views, skin)
        skin.muted(views, R.id.w_meta, R.id.w_last, R.id.w_next)
        skin.ink(views, R.id.w_countdown)
        val next = model?.next
        views.setOnClickPendingIntent(R.id.w_root, MadarWidgets.open(context, model?.route("times").orEmpty()))
        if (model == null || next == null) {
            views.setTextViewText(R.id.w_meta, context.getString(R.string.widget_open_app))
            views.setViewVisibility(R.id.w_countdown, View.GONE)
            views.setViewVisibility(R.id.w_progress_column, View.GONE)
            return
        }
        views.setTextViewText(R.id.w_meta, line(next.optString("label"), next.optString("time"), model.place))
        countdown(views, R.id.w_countdown, next.optLong("at"), model.now)
        // Narrow placements keep the countdown and drop the bar.
        val wide = options.getInt(AppWidgetManager.OPTION_APPWIDGET_MIN_WIDTH, 250) >= 220
        views.setViewVisibility(R.id.w_progress_column, if (wide && model.last != null) View.VISIBLE else View.GONE)
        skin.bar(views, R.id.w_progress, R.id.w_progress_violet, R.id.w_progress_season, model.progress)
        val last = model.last
        views.setTextViewText(R.id.w_last, if (last == null) "" else "${last.optString("label")} ${last.optString("time")}")
        views.setTextViewText(R.id.w_next, "${next.optString("label")} ${next.optString("time")}")
    }
}

/** 4×2: the date, the coming prayer's countdown and the day's five prayers. */
class PrayerTimesWidget : MadarWidget() {
    override val layout = R.layout.prayer_times_widget

    override fun fill(context: Context, views: RemoteViews, model: WidgetModel?, skin: WidgetSkin, options: Bundle) {
        logo(views, skin)
        skin.muted(views, R.id.w_date, R.id.w_place)
        skin.ink(views, R.id.w_prayer)
        skin.accent(views, R.id.w_countdown)
        views.setOnClickPendingIntent(R.id.w_root, MadarWidgets.open(context, model?.route("times").orEmpty()))
        val next = model?.next
        if (model == null || next == null) {
            views.setTextViewText(R.id.w_prayer, context.getString(R.string.widget_open_app))
            views.setViewVisibility(R.id.w_countdown, View.GONE)
            views.setViewVisibility(R.id.w_grid, View.GONE)
            return
        }
        views.setTextViewText(R.id.w_date, model.today?.optString("date").orEmpty())
        views.setTextViewText(R.id.w_prayer, next.optString("label"))
        countdown(views, R.id.w_countdown, next.optLong("at"), model.now)
        skin.bar(views, R.id.w_progress, R.id.w_progress_violet, R.id.w_progress_season, model.progress)
        grid(context, views, model, skin)
        views.setTextViewText(R.id.w_place, model.place)
    }
}

/** 4×4: place, coming prayer with a ring, the five prayers, the verse and shortcuts. */
class MadarLargeWidget : MadarWidget() {
    override val layout = R.layout.madar_large_widget

    override fun fill(context: Context, views: RemoteViews, model: WidgetModel?, skin: WidgetSkin, options: Bundle) {
        logo(views, skin)
        skin.muted(views, R.id.w_date, R.id.w_next_meta, R.id.w_of_time, R.id.w_verse_title,
            R.id.w_short_label_mushaf, R.id.w_short_label_qibla, R.id.w_short_label_adhkar, R.id.w_short_label_academy)
        skin.ink(views, R.id.w_place, R.id.w_prayer, R.id.w_percent, R.id.w_verse)
        skin.accent(views, R.id.w_countdown)
        skin.icon(views, R.id.w_pin)
        skin.background(views, R.id.w_verse_box, R.drawable.widget_cell_violet)
        val shortcuts = listOf(
            Triple("mushaf", R.id.w_short_mushaf, R.id.w_short_label_mushaf) to R.id.w_short_icon_mushaf,
            Triple("qibla", R.id.w_short_qibla, R.id.w_short_label_qibla) to R.id.w_short_icon_qibla,
            Triple("adhkar", R.id.w_short_adhkar, R.id.w_short_label_adhkar) to R.id.w_short_icon_adhkar,
            Triple("academy", R.id.w_short_academy, R.id.w_short_label_academy) to R.id.w_short_icon_academy,
        )
        for ((shortcut, icon) in shortcuts) {
            val (key, button, label) = shortcut
            skin.background(views, button, R.drawable.widget_chip_violet)
            skin.icon(views, icon)
            views.setTextViewText(label, model?.label(key).orEmpty())
            views.setContentDescription(button, model?.label(key).orEmpty())
            views.setOnClickPendingIntent(button, MadarWidgets.open(context, model?.route(key).orEmpty()))
        }
        views.setOnClickPendingIntent(R.id.w_root, MadarWidgets.open(context, model?.route("times").orEmpty()))
        skin.bar(views, R.id.w_ring, R.id.w_ring_violet, R.id.w_ring_season, model?.progress ?: 0)
        val next = model?.next
        if (model == null || next == null) {
            views.setTextViewText(R.id.w_prayer, context.getString(R.string.widget_open_app))
            views.setViewVisibility(R.id.w_countdown, View.GONE)
            views.setViewVisibility(R.id.w_grid, View.GONE)
            views.setViewVisibility(R.id.w_verse_box, View.GONE)
            return
        }
        views.setTextViewText(R.id.w_date, model.today?.optString("date").orEmpty())
        views.setTextViewText(R.id.w_place, model.place)
        views.setTextViewText(R.id.w_next_meta, line(model.label("next"), next.optString("time")))
        views.setTextViewText(R.id.w_prayer, next.optString("label"))
        countdown(views, R.id.w_countdown, next.optLong("at"), model.now)
        views.setTextViewText(R.id.w_percent, if (model.last == null) "" else model.percent())
        views.setTextViewText(R.id.w_of_time, if (model.last == null) "" else model.label("ofTime"))
        grid(context, views, model, skin)
        val verse = model.verse
        if (verse == null) {
            views.setViewVisibility(R.id.w_verse_box, View.GONE)
        } else {
            views.setTextViewText(R.id.w_verse_title, line(model.label("verse"), verse.optString("source")))
            views.setTextViewText(R.id.w_verse, "«${verse.optString("text")}»")
            views.setOnClickPendingIntent(R.id.w_verse_box, MadarWidgets.open(context, verse.optString("route")))
        }
    }
}

/** 4×2: dashboard content or the verse of the day. */
class AyahWidget : MadarWidget() {
    override val layout = R.layout.ayah_widget

    override fun fill(context: Context, views: RemoteViews, model: WidgetModel?, skin: WidgetSkin, options: Bundle) {
        skin.ink(views, R.id.w_verse)
        skin.muted(views, R.id.w_hint)
        skin.icon(views, R.id.w_book)
        skin.icon(views, R.id.w_share, muted = true)
        skin.tag(views, R.id.w_tag)
        val featured = model?.featured
        val item = featured ?: model?.verse
        if (model == null || item == null) {
            views.setTextViewText(R.id.w_tag, model?.label("verse").orEmpty())
            views.setTextViewText(R.id.w_verse, context.getString(R.string.app_name))
            views.setViewVisibility(R.id.w_share, View.GONE)
            views.setOnClickPendingIntent(R.id.w_root, MadarWidgets.open(context, ""))
            return
        }
        val source = item.optString("source")
        val text = if (featured == null) "«${item.optString("text")}»" else item.optString("text")
        val title = if (featured == null) model.label("verse")
            else featured.optString("title").ifBlank { model.label("featured") }
        views.setTextViewText(R.id.w_tag, line(title, source))
        views.setTextViewText(R.id.w_verse, text)
        views.setTextViewText(R.id.w_hint, model.label(if (featured == null) "tapVerse" else "tapFeatured"))
        val route = if (featured == null) item.optString("route") else model.route("featured")
        views.setOnClickPendingIntent(R.id.w_root, MadarWidgets.open(context, route))
        val share = Intent(Intent.ACTION_SEND).setType("text/plain")
            .putExtra(Intent.EXTRA_TEXT, listOf(text, source).filter { it.isNotBlank() }.joinToString("\n"))
        views.setContentDescription(R.id.w_share, model.label("share"))
        views.setOnClickPendingIntent(R.id.w_share, PendingIntent.getActivity(context, 5701,
            Intent.createChooser(share, model.label("share")),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE))
    }
}
