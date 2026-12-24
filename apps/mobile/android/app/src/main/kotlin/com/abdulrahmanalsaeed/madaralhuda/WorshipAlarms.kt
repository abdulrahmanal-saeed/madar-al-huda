package com.abdulrahmanalsaeed.madaralhuda

import android.app.AlarmManager
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Shader
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioManager
import android.media.MediaPlayer
import android.media.session.MediaSession
import android.media.session.PlaybackState
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.SystemClock
import android.widget.RemoteViews
import org.json.JSONArray
import org.json.JSONObject
import java.io.File

internal object WorshipAlarms {
    private const val STORE = "madar_worship_alarms"
    private const val RECEIVE = "madar.worship.alarm"
    const val LATER = "madar.worship.later"
    const val REFRESH = "madar.worship.status.refresh"
    private const val LATER_MS = 2 * 60 * 60_000L
    private const val SHORT = "madar.worship.alarm.sound.v1"
    private const val PLAYING = "madar.worship.alarm.recording.v1"
    private const val UPCOMING = "madar.worship.prayer.status.v1"
    private const val STATUS_ID = 31_017

    /** The app's own short tone, always there to fall back on. */
    const val TONE = "worship_tone"
    const val LOUD_TONE = "alarm_loud"
    private const val DELAY_LIMIT = 180_000L
    private val attributes = AudioAttributes.Builder()
        .setUsage(AudioAttributes.USAGE_ALARM)
        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
        .build()

    private fun store(context: Context) = context.getSharedPreferences(STORE, Context.MODE_PRIVATE)
    private fun alarms(context: Context) = context.getSystemService(AlarmManager::class.java)
    private fun manager(context: Context) = context.getSystemService(NotificationManager::class.java)
    private fun alarmIntent(context: Context) = PendingIntent.getBroadcast(
        context, 0, Intent(context, WorshipAlarmReceiver::class.java).setAction(RECEIVE),
        PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
    )

    private fun array(raw: String?): List<JSONObject> {
        if (raw.isNullOrEmpty()) return emptyList()
        val values = JSONArray(raw)
        return (0 until values.length()).mapNotNull(values::optJSONObject)
    }

    fun replace(context: Context, items: List<Map<String, Any?>>) {
        // Reminders the user put off with «later» stay until they are shown.
        val now = System.currentTimeMillis()
        val deferred = events(context).filter { it.optBoolean("deferred") && it.optLong("at") > now }
        store(context).edit()
            .putString("events", JSONArray(items.map(::JSONObject) + deferred).toString()).apply()
        schedule(context)
    }

    fun replaceStatus(context: Context, data: Map<String, Any?>) {
        store(context).edit().putString("status", JSONObject(data).toString()).apply()
        updateStatus(context)
        schedule(context)
    }

    private fun events(context: Context) = array(store(context).getString("events", null))
    private fun status(context: Context) = JSONObject(store(context).getString("status", "{}")!!)

    private fun schedule(context: Context) {
        val alarm = alarms(context)
        val operation = alarmIntent(context)
        alarm.cancel(operation)
        val now = System.currentTimeMillis()
        val data = status(context)
        val statusBoundary = if (data.optBoolean("enabled")) {
            (array(data.optJSONArray("prayers")?.toString()) +
                array(data.optJSONArray("dates")?.toString()))
                .map { it.optLong("at") }.filter { it > now }.minOrNull()
        } else null
        val next = (events(context).map { it.optLong("at") }.filter { it > now } +
            listOfNotNull(statusBoundary)).minOrNull() ?: return
        try {
            if (Build.VERSION.SDK_INT < 31 || alarm.canScheduleExactAlarms()) {
                alarm.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, next, operation)
            } else {
                alarm.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, next, operation)
            }
        } catch (_: SecurityException) {
            alarm.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, next, operation)
        }
    }

    private fun shortSound(context: Context) =
        Uri.parse("android.resource://${context.packageName}/${R.raw.worship_tone}")

    /** One channel per reminder family, so each can be muted on its own. */
    private val families = listOf(
        "prayer" to "Prayer · الصلاة",
        "adhkar" to "Remembrance · الأذكار",
        "quran" to "Quran · القرآن",
        "learning" to "Learning · التعلّم",
        "dua" to "Supplication and hadith · الدعاء والحديث",
        "fasting" to "Fasting and seasons · الصيام والمواسم",
    )

    private fun familyChannel(family: String) =
        "madar.reminders.${families.firstOrNull { it.first == family }?.first ?: "prayer"}.v1"

    private fun channels(context: Context) {
        if (Build.VERSION.SDK_INT < 26) return
        val manager = manager(context)
        // The single reminder channel of earlier versions: its sound and
        // importance, which the user may have changed, carry over to the new
        // channels once, then it goes.
        val previous = manager.getNotificationChannel(SHORT)
        manager.createNotificationChannels(families.map { (family, name) ->
            NotificationChannel(familyChannel(family), name,
                previous?.importance ?: NotificationManager.IMPORTANCE_HIGH).apply {
                setSound(previous?.sound ?: shortSound(context), attributes)
            }
        })
        if (previous != null) manager.deleteNotificationChannel(SHORT)
        manager.createNotificationChannels(listOf(
            NotificationChannel(PLAYING, "Worship audio · صوت التذكيرات", NotificationManager.IMPORTANCE_DEFAULT).apply {
                setSound(null, null)
            },
            NotificationChannel(UPCOMING, "Prayer countdown · عداد الصلاة", NotificationManager.IMPORTANCE_LOW).apply {
                setSound(null, null)
            },
        ))
    }

    private fun builder(context: Context, channel: String): Notification.Builder {
        channels(context)
        val b = if (Build.VERSION.SDK_INT >= 26) Notification.Builder(context, channel)
        else Notification.Builder(context)
        return b.setSmallIcon(R.drawable.madar_notification_mark)
    }

    internal fun open(context: Context, route: String, request: Int): PendingIntent {
        val uri = Uri.parse("https://quran.abdulrahmanalsaeed.com/app" + route)
        return PendingIntent.getActivity(context, request,
            Intent(Intent.ACTION_VIEW, uri, context, MadarActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
    }

    fun showShort(context: Context, reminder: JSONObject, audible: Boolean = true) {
        val id = reminder.optInt("id") + 110_000
        val text = reminder.optString("body")
        val b = builder(context, if (audible) familyChannel(reminder.optString("family")) else PLAYING)
            .setContentTitle(reminder.optString("title"))
            .setContentText(text)
            .setStyle(Notification.BigTextStyle().bigText(text))
            .setCategory(Notification.CATEGORY_REMINDER)
            .setAutoCancel(true)
            .setContentIntent(open(context, reminder.optString("route"), id))
        style(context, b, reminder)
        actions(context, reminder, id).forEach(b::addAction)
        val later = reminder.optString("later")
        if (later.isNotBlank()) {
            val defer = PendingIntent.getBroadcast(context, id,
                Intent(context, WorshipAlarmReceiver::class.java).setAction(LATER)
                    .putExtra("event", reminder.toString()),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
            b.addAction(Notification.Action.Builder(null, later, defer).build())
        }
        if (audible && Build.VERSION.SDK_INT < 26) {
            b.setSound(shortSound(context), attributes)
        }
        manager(context).notify(id, b.build())
    }

    /** The reminder's accent and its icon in a circle of that colour. */
    private fun style(context: Context, b: Notification.Builder, reminder: JSONObject) {
        if (!reminder.has("accent")) return
        val accent = reminder.optInt("accent")
        b.setColor(accent)
        iconFor(reminder.optString("icon"))?.let { res ->
            runCatching { b.setLargeIcon(circleIcon(context, res, accent)) }
        }
    }

    private fun iconFor(name: String): Int? = when (name) {
        "reminder_bell" -> R.drawable.reminder_bell
        "reminder_clock" -> R.drawable.reminder_clock
        "reminder_mosque" -> R.drawable.reminder_mosque
        "reminder_sun" -> R.drawable.reminder_sun
        "reminder_moon" -> R.drawable.reminder_moon
        "reminder_calendar" -> R.drawable.reminder_calendar
        "reminder_heart" -> R.drawable.reminder_heart
        "reminder_book" -> R.drawable.reminder_book
        "reminder_cards" -> R.drawable.reminder_cards
        "reminder_flame" -> R.drawable.reminder_flame
        "reminder_pin" -> R.drawable.reminder_pin
        "reminder_star" -> R.drawable.reminder_star
        else -> null
    }

    private fun circleIcon(context: Context, res: Int, accent: Int): Bitmap {
        val size = (48 * context.resources.displayMetrics.density).toInt().coerceAtLeast(48)
        val bitmap = Bitmap.createBitmap(size, size, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        val light = Color.argb(255,
            Color.red(accent) + (255 - Color.red(accent)) * 3 / 10,
            Color.green(accent) + (255 - Color.green(accent)) * 3 / 10,
            Color.blue(accent) + (255 - Color.blue(accent)) * 3 / 10)
        val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            shader = LinearGradient(0f, 0f, size.toFloat(), size.toFloat(), light, accent, Shader.TileMode.CLAMP)
        }
        canvas.drawCircle(size / 2f, size / 2f, size / 2f, paint)
        context.getDrawable(res)?.let { icon ->
            val inset = size * 27 / 100
            icon.setBounds(inset, inset, size - inset, size - inset)
            icon.draw(canvas)
        }
        return bitmap
    }

    /** Buttons that open a screen, as the app planned them. */
    private fun actions(context: Context, reminder: JSONObject, id: Int): List<Notification.Action> {
        val list = reminder.optJSONArray("actions") ?: return emptyList()
        return (0 until list.length()).mapNotNull { index ->
            val action = list.optJSONObject(index) ?: return@mapNotNull null
            val label = action.optString("label")
            val route = action.optString("route")
            if (label.isBlank() || !route.startsWith("/")) return@mapNotNull null
            Notification.Action.Builder(null, label, open(context, route, id * 4 + index + 1)).build()
        }
    }

    /**
     * «Later»: the reminder comes back once in two hours, without the button.
     * It is kept when the app plans its reminders again.
     */
    fun later(context: Context, raw: String?) {
        val event = raw?.let { runCatching { JSONObject(it) }.getOrNull() } ?: return
        manager(context).cancel(event.optInt("id") + 110_000)
        event.remove("later")
        event.remove("sound")
        event.put("at", System.currentTimeMillis() + LATER_MS)
        event.put("deferred", true)
        val list = events(context).filterNot { it.optInt("id") == event.optInt("id") && it.optBoolean("deferred") }
        store(context).edit().putString("events", JSONArray(list + event).toString()).apply()
        schedule(context)
    }

    private fun rawId(sound: String): Int = when (sound) {
        "adhan_alternate" -> R.raw.adhan_alternate
        "adhan_makkah" -> R.raw.adhan_makkah
        "adhan_fajr" -> R.raw.adhan_fajr
        TONE -> R.raw.worship_tone
        LOUD_TONE -> R.raw.alarm_loud
        else -> 0
    }

    private fun file(context: Context, sound: String): File? {
        if (!sound.matches(Regex("Library-[a-f0-9]{32}[.]mp3"))) return null
        return File(context.filesDir, "devotional/$sound").takeIf { it.isFile }
    }

    fun source(context: Context, player: MediaPlayer, sound: String) {
        val raw = rawId(sound)
        if (raw != 0) {
            context.resources.openRawResourceFd(raw).use {
                player.setDataSource(it.fileDescriptor, it.startOffset, it.length)
            }
        } else {
            player.setDataSource(requireNotNull(file(context, sound)).absolutePath)
        }
    }

    /**
     * Whether a reminder that follows the ringtone must stay quiet now: the
     * phone is silent, on vibrate or in Do Not Disturb. Its notice still shows.
     */
    private fun hushed(context: Context, event: JSONObject): Boolean {
        if (!event.optBoolean("ringer")) return false
        val audio = context.getSystemService(AudioManager::class.java)
        return audio.ringerMode != AudioManager.RINGER_MODE_NORMAL ||
            audio.getStreamVolume(AudioManager.STREAM_RING) == 0 ||
            manager(context).currentInterruptionFilter > NotificationManager.INTERRUPTION_FILTER_ALL
    }

    fun due(context: Context, onAlarm: Boolean) {
        val now = System.currentTimeMillis()
        if (onAlarm) {
            val list = events(context)
            val pending = list.filter { it.optLong("at") > now }
            store(context).edit().putString("events", JSONArray(pending).toString()).apply()
            if (manager(context).areNotificationsEnabled()) {
                val due = list.filter { it.optLong("at") in (now - DELAY_LIMIT)..now }
                    .sortedByDescending { it.optString("kind") == "adhan" }
                var audioStarted = false
                for (event in due) {
                    val sound = event.optString("sound")
                    val hushed = hushed(context, event)
                    val audioAllowed = !hushed && !audioStarted && !FajrAlarmService.ringing && (rawId(sound) != 0 || file(context, sound) != null) &&
                        (Build.VERSION.SDK_INT < 31 || alarms(context).canScheduleExactAlarms())
                    if (audioAllowed) {
                        val intent = Intent(context, WorshipAudioService::class.java).putExtra("event", event.toString())
                        audioStarted = runCatching {
                            if (Build.VERSION.SDK_INT >= 26) context.startForegroundService(intent)
                            else context.startService(intent)
                        }.isSuccess
                        if (!audioStarted) showShort(context, event)
                    } else {
                        showShort(context, event, audible = !hushed && !audioStarted && !FajrAlarmService.ringing)
                    }
                }
            }
        }
        updateStatus(context)
        schedule(context)
    }

    fun playbackNotice(context: Context, event: JSONObject): Notification {
        val stop = PendingIntent.getBroadcast(context, 1,
            Intent(context, WorshipAlarmReceiver::class.java).setAction("madar.worship.stop"),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        val arabic = event.optString("stop") == "إيقاف"
        val hint = if (event.optString("kind") == "adhan") {
            if (arabic) "اضغط زر الصوت مرتين متتاليتين أو اضغط مطوّلًا لإيقاف الأذان."
            else "Press a volume key twice quickly, or hold it, to stop the adhan."
        } else ""
        val text = listOf(event.optString("body"), hint).filter { it.isNotBlank() }.joinToString("\n")
        val b = builder(context, PLAYING)
            .setContentTitle(event.optString("title"))
            .setContentText(text)
            .setStyle(Notification.BigTextStyle().bigText(text))
            .setContentIntent(open(context, event.optString("route"), 1))
            .addAction(Notification.Action.Builder(null, event.optString("stop", "Stop"), stop).build())
            .setOngoing(true)
        style(context, b, event)
        actions(context, event, 1).forEach(b::addAction)
        return b.build()
    }

    private fun updateStatus(context: Context) {
        val prefs = status(context)
        if (!prefs.optBoolean("enabled") || !manager(context).areNotificationsEnabled()) {
            manager(context).cancel(STATUS_ID)
            MadarTick.schedule(context)
            return
        }
        val now = System.currentTimeMillis()
        val prayers = array(prefs.optJSONArray("prayers")?.toString())
        val next = prayers.firstOrNull { it.optLong("at") > now }
        val last = prayers.lastOrNull { it.optLong("at") <= now }
        val place = prefs.optString("place")
        val hijri = array(prefs.optJSONArray("dates")?.toString())
            .lastOrNull { it.optLong("at") <= now }?.optString("label").orEmpty()
        val heading = listOf(place, hijri).filter { it.isNotBlank() }.joinToString("  |  ")
        val title = prefs.optString("title")
        val route = prefs.optString("route", "/worship/prayer-times")
        val locationRoute = prefs.optString("locationRoute", "$route?location=1")
        val arabic = prefs.optString("lang", "ar") == "ar"
        val times = open(context, route, STATUS_ID)
        val location = open(context, locationRoute, STATUS_ID + 3)
        val openLabel = prefs.optString("open", if (arabic) "مواقيت الصلاة" else "Prayer times")
        val locationLabel = if (next == null) {
            prefs.optString("choose", if (arabic) "اختيار المدينة" else "Choose city")
        } else {
            prefs.optString("refresh", if (arabic) "تحديث الموقع" else "Update location")
        }
        val b = builder(context, UPCOMING)
            .setContentTitle(heading.ifBlank { title })
            .setColor(prefs.optLong("accent").toInt())
            .setOnlyAlertOnce(true).setOngoing(true)
            .setContentIntent(if (next == null) location else times)
            .addAction(Notification.Action.Builder(null, openLabel, times).build())
            .addAction(Notification.Action.Builder(null, locationLabel, location).build())
        if (next == null) {
            b.setContentText(prefs.optString("unknown"))
        } else {
            val label = prayerLine(next)
            b.setContentText(label)
                .setWhen(next.optLong("at")).setShowWhen(true)
                .setUsesChronometer(true).setChronometerCountDown(true)
            if (last != null && Build.VERSION.SDK_INT >= 24) {
                val clock = SystemClock.elapsedRealtime()
                val lastLabel = prayerLine(last)
                val expanded = RemoteViews(context.packageName, R.layout.prayer_notification_expanded).apply {
                    setTextViewText(R.id.prayer_status_place, heading.ifBlank { title })
                    setTextViewText(R.id.prayer_status_next, label)
                    setContentDescription(R.id.prayer_status_next, prefs.optString("next") + " · " + label)
                    setTextViewText(R.id.prayer_status_last, lastLabel)
                    setContentDescription(R.id.prayer_status_last, prefs.optString("last") + " · " + lastLabel)
                    // The progress from the last prayer to the next one,
                    // redrawn each minute while the screen is on.
                    val span = (next.optLong("at") - last.optLong("at")).coerceAtLeast(1)
                    setProgressBar(R.id.prayer_status_progress, 1000,
                        ((now - last.optLong("at")) * 1000 / span).toInt().coerceIn(0, 1000), false)
                    // The clock stays left to right inside Arabic text.
                    setChronometer(
                        R.id.prayer_status_countdown, clock + next.optLong("at") - now,
                        if (arabic) "بعد \u2066%s\u2069" else "in %s", true,
                    )
                    setChronometerCountDown(R.id.prayer_status_countdown, true)
                    setChronometer(
                        R.id.prayer_status_elapsed, clock + last.optLong("at") - now,
                        if (arabic) "منذ \u2066%s\u2069" else "%s ago", true,
                    )
                }
                b.setStyle(Notification.DecoratedCustomViewStyle()).setCustomBigContentView(expanded)
            }
        }
        manager(context).notify(STATUS_ID, b.build())
        MadarTick.schedule(context)
    }

    /** Called by the minute tick: moves the progress bar on. */
    fun refreshStatus(context: Context) = updateStatus(context)

    /**
     * The next time the countdown notice changes, or null when it is not
     * shown with a countdown (so the minute tick need not run for it).
     */
    fun statusChangeAt(context: Context, now: Long): Long? {
        val prefs = status(context)
        if (!prefs.optBoolean("enabled") || !manager(context).areNotificationsEnabled()) return null
        val prayers = array(prefs.optJSONArray("prayers")?.toString())
        if (prayers.none { it.optLong("at") <= now }) return null
        return prayers.firstOrNull { it.optLong("at") > now }?.optLong("at")
    }

    private fun prayerLine(prayer: JSONObject) =
        listOf(prayer.optString("label"), prayer.optString("time"))
            .filter { it.isNotBlank() }.joinToString(" · ")
}

class WorshipAlarmReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action == "madar.worship.stop") {
            context.stopService(Intent(context, WorshipAudioService::class.java))
            return
        }
        if (intent.action == WorshipAlarms.LATER) {
            WorshipAlarms.later(context, intent.getStringExtra("event"))
            return
        }
        if (intent.action == WorshipAlarms.REFRESH) {
            MadarTick.tick(context)
            return
        }
        if (intent.action == SeasonLooks.ACTION) {
            SeasonLooks.due(context)
            return
        }
        // A restart, an update of the app or a change of the clock.
        if (intent.action != "madar.worship.alarm") SeasonLooks.due(context)
        WorshipAlarms.due(context, intent.action == "madar.worship.alarm")
    }
}

class WorshipAudioService : Service() {
    private val handler = Handler(Looper.getMainLooper())
    private var player: MediaPlayer? = null
    private var focus: AudioFocusRequest? = null
    private var volumeSession: MediaSession? = null
    private var activeAdhan = false

    /** The volume the recording plays at: the alarm's, or the ringtone's. */
    private var stream = AudioManager.STREAM_ALARM
    private var lastPressAt = 0L
    internal val audio: AudioManager by lazy { getSystemService(AudioManager::class.java) }
    private val focusListener = AudioManager.OnAudioFocusChangeListener {
        if (it < 0) stopSelf()
    }

    companion object {
        private var current: WorshipAudioService? = null

        /** Whether an adhan is playing now, so the activity routes volume keys to it. */
        val adhanPlaying: Boolean get() = current?.activeAdhan == true

        /**
         * A volume key pressed while the app is open. One press changes the
         * adhan's volume; a second press within [DOUBLE_PRESS_MS], or
         * holding the key, stops it.
         */
        fun volumeKeyFromActivity(direction: Int, repeat: Boolean) {
            val service = current?.takeIf { it.activeAdhan } ?: return
            if (repeat) {
                service.stopSelf()
                return
            }
            val stream = service.stream
            val before = service.audio.getStreamVolume(stream)
            // Android refuses to take the ringtone to silent without Do Not Disturb access.
            runCatching { service.audio.adjustStreamVolume(stream, direction, AudioManager.FLAG_SHOW_UI) }
            // At the end of the range the volume does not move, so the
            // stream watcher would miss it: count the press here.
            if (service.audio.getStreamVolume(stream) == before) service.notePresses(1)
        }

        private const val DOUBLE_PRESS_MS = 700L
        private const val POLL_MS = 100L
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val event = intent?.getStringExtra("event")?.let(::JSONObject) ?: run {
            stopSelf()
            return START_NOT_STICKY
        }
        if (activeAdhan && event.optString("kind") != "adhan") return START_NOT_STICKY
        player?.release()
        player = null
        volumeSession?.release()
        volumeSession = null
        handler.removeCallbacksAndMessages(null)
        focus?.let { if (Build.VERSION.SDK_INT >= 26) audio.abandonAudioFocusRequest(it) }
        focus = null
        current = this
        activeAdhan = event.optString("kind") == "adhan"
        startForeground(31_018, WorshipAlarms.playbackNotice(this, event))
        val ringer = event.optBoolean("ringer")
        stream = if (ringer) AudioManager.STREAM_RING else AudioManager.STREAM_ALARM
        if (audio.getStreamVolume(stream) == 0) {
            playbackFailed(event, audible = false)
            return START_NOT_STICKY
        }
        val attrs = AudioAttributes.Builder()
            .setUsage(if (ringer) AudioAttributes.USAGE_NOTIFICATION_RINGTONE else AudioAttributes.USAGE_ALARM)
            .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build()
        val granted = if (Build.VERSION.SDK_INT >= 26) {
            val request = AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT)
                .setAudioAttributes(attrs).setOnAudioFocusChangeListener(focusListener).build()
            focus = request
            audio.requestAudioFocus(request)
        } else {
            audio.requestAudioFocus(focusListener, stream, AudioManager.AUDIOFOCUS_GAIN_TRANSIENT)
        }
        if (granted != AudioManager.AUDIOFOCUS_REQUEST_GRANTED) {
            playbackFailed(event, audible = false)
            return START_NOT_STICKY
        }
        runCatching {
            val media = MediaPlayer()
            player = media
            media.setAudioAttributes(attrs)
            WorshipAlarms.source(this, media, event.getString("sound"))
            media.setOnPreparedListener { if (player === it) it.start() }
            media.setOnCompletionListener { stopSelf() }
            media.setOnErrorListener { failed, _, _ ->
                if (player === failed) playbackFailed(event, audible = true)
                true
            }
            media.prepareAsync()
            if (activeAdhan) watchVolume(attrs)
            handler.postDelayed({ stopSelf() }, 10 * 60_000L)
        }.onFailure { playbackFailed(event, audible = true) }
        return START_NOT_STICKY
    }

    private fun playbackFailed(event: JSONObject, audible: Boolean) {
        if (event.optString("kind") in setOf("dailyDua", "dua")) {
            WorshipAlarms.showShort(this, event, audible)
        }
        stopSelf()
    }

    /**
     * Volume keys during the adhan. A local media session with the
     * recording's attributes makes Android send the keys to its stream, so one press
     * changes the adhan's own volume, even with the screen locked. Each change
     * of a watched stream counts as a press; two presses within
     * [DOUBLE_PRESS_MS] (or holding a key, which repeats) stop the adhan.
     * Phones that tie the ringtone and notification volumes move both with one
     * press, so the largest change counts, not the sum.
     * Streams other than its own are watched for phones that ignore the
     * session and send the keys elsewhere.
     */
    private fun watchVolume(attrs: AudioAttributes) {
        volumeSession = MediaSession(this, "MadarAdhan").apply {
            setPlaybackToLocal(attrs)
            setPlaybackState(PlaybackState.Builder()
                .setState(PlaybackState.STATE_PLAYING, 0, 1f).build())
            isActive = true
        }
        val streams = listOf(
            AudioManager.STREAM_ALARM,
            AudioManager.STREAM_MUSIC,
            AudioManager.STREAM_RING,
            AudioManager.STREAM_NOTIFICATION,
        )
        var last = streams.map(audio::getStreamVolume)
        val check = object : Runnable {
            override fun run() {
                if (!activeAdhan) return
                val now = streams.map(audio::getStreamVolume)
                val steps = now.zip(last).maxOf { (a, b) -> kotlin.math.abs(a - b) }
                last = now
                if (steps > 0) notePresses(steps)
                handler.postDelayed(this, POLL_MS)
            }
        }
        handler.postDelayed(check, POLL_MS)
    }

    internal fun notePresses(count: Int) {
        val now = SystemClock.elapsedRealtime()
        if (count >= 2 || now - lastPressAt <= DOUBLE_PRESS_MS) {
            stopSelf()
            return
        }
        lastPressAt = now
    }

    override fun onDestroy() {
        if (current === this) current = null
        handler.removeCallbacksAndMessages(null)
        volumeSession?.release()
        player?.release()
        if (Build.VERSION.SDK_INT >= 26) focus?.let(audio::abandonAudioFocusRequest)
        else audio.abandonAudioFocus(focusListener)
        super.onDestroy()
    }
}
