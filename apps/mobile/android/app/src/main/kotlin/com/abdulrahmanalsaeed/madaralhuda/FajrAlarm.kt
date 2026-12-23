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
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioManager
import android.media.MediaPlayer
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.SystemClock
import android.os.VibrationEffect
import android.os.Vibrator
import org.json.JSONObject

/**
 * The optional Fajr alarm. The app plans its times and texts; this keeps them,
 * rings, and handles snoozing and the «are you up?» question. If the user chose
 * full volume, it raises the alarm volume while it rings and then puts it back.
 * It never changes Do Not Disturb.
 *
 * What it needs is kept in device-protected storage, so the alarm still rings
 * when the phone restarted at night and has not been unlocked yet.
 */
internal object FajrAlarm {
    const val RING = "madar.fajr.ring"
    const val STOP = "madar.fajr.stop"
    const val SNOOZE = "madar.fajr.snooze"
    const val AWAKE = "madar.fajr.awake"
    const val REPOST = "madar.fajr.repost"
    const val NOTICE = 31_020
    private const val QUESTION = 31_021
    private const val CHANNEL = "madar.fajr.alarm.v1"
    private const val LOUD_CHANNEL = "madar.fajr.alarm.loud.v1"

    // Without exact-alarm access Android may be up to an hour late.
    private const val LATE_LIMIT = 75 * 60_000L
    private const val WINDOW = 10 * 60_000L
    const val GIVE_UP = 10 * 60_000L
    private const val CHECK_AFTER = 5 * 60_000L
    private const val ANSWER_WITHIN = 3 * 60_000L

    private fun store(context: Context) = (
        if (Build.VERSION.SDK_INT >= 24) context.createDeviceProtectedStorageContext() else context
    ).getSharedPreferences("madar_fajr_alarm", Context.MODE_PRIVATE)

    private fun manager(context: Context) = context.getSystemService(NotificationManager::class.java)

    /** What the app planned: `times`, `sound`, `task`, `texts` and so on. */
    fun plan(context: Context): JSONObject? =
        store(context).getString("plan", null)?.let { runCatching { JSONObject(it) }.getOrNull() }

    /** The choices being tried from the alarm's page; never scheduled. */
    var trial: JSONObject? = null

    /** What rings now: the trial, or the plan. */
    fun ringing(context: Context): JSONObject? = trial ?: plan(context)

    /** Something due outside the plan: a snooze, or the question after waking. */
    private fun pending(context: Context): JSONObject? =
        store(context).getString("pending", null)?.let { runCatching { JSONObject(it) }.getOrNull() }

    private fun setPending(context: Context, value: JSONObject?) {
        store(context).edit().apply {
            if (value == null) remove("pending") else putString("pending", value.toString())
        }.apply()
        schedule(context)
    }

    /**
     * A ring whose sound service Android refused to start from the background,
     * as it does without exact-alarm access. The alarm's own screen may start
     * it, so this waits for that screen.
     */
    fun refused(context: Context): JSONObject? =
        store(context).getString("refused", null)
            ?.let { runCatching { JSONObject(it) }.getOrNull() }
            ?.takeIf { it.optLong("until") > System.currentTimeMillis() }

    fun clearRefused(context: Context) = store(context).edit().remove("refused").apply()

    /** Starts the refused ring; true once Android accepted it. */
    fun startRefused(context: Context): Boolean {
        val ring = refused(context) ?: return false
        return runCatching { start(context, ring.optInt("snoozes"), ring.optBoolean("again"), false) }.isSuccess
    }

    /** Raises the alarm volume to its highest, remembering what it was. */
    fun raiseVolume(context: Context) {
        if (ringing(context)?.optBoolean("fullVolume") != true) return
        val audio = context.getSystemService(AudioManager::class.java)
        val now = audio.getStreamVolume(AudioManager.STREAM_ALARM)
        val top = audio.getStreamMaxVolume(AudioManager.STREAM_ALARM)
        if (now >= top) return
        // Saved before the change, so a killed app still puts it back later.
        if (!store(context).contains("volume")) store(context).edit().putInt("volume", now).commit()
        runCatching { audio.setStreamVolume(AudioManager.STREAM_ALARM, top, 0) }
    }

    /** Puts the volume back, unless the user changed it while it rang. */
    fun restoreVolume(context: Context) {
        val before = store(context).getInt("volume", -1)
        if (before < 0) return
        val audio = context.getSystemService(AudioManager::class.java)
        if (audio.getStreamVolume(AudioManager.STREAM_ALARM) == audio.getStreamMaxVolume(AudioManager.STREAM_ALARM)) {
            runCatching { audio.setStreamVolume(AudioManager.STREAM_ALARM, before, 0) }
        }
        store(context).edit().remove("volume").apply()
    }

    fun text(context: Context, key: String): String =
        ringing(context)?.optJSONObject("texts")?.optString(key).orEmpty()

    /** Replaces the plan; null turns the alarm off. */
    fun replace(context: Context, data: Map<String, Any?>?) {
        store(context).edit().apply {
            if (data == null) {
                remove("plan")
                remove("pending")
            } else {
                putString("plan", JSONObject(data).toString())
            }
        }.apply()
        if (data == null) manager(context).cancel(QUESTION)
        schedule(context)
    }

    private fun ringIntent(context: Context, request: Int = 0) = PendingIntent.getBroadcast(
        context, request, Intent(context, FajrAlarmReceiver::class.java).setAction(RING),
        PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
    )

    private fun nextPlanned(context: Context, now: Long): Long? {
        val times = plan(context)?.optJSONArray("times") ?: return null
        return (0 until times.length()).map(times::optLong).filter { it > now }.minOrNull()
    }

    fun schedule(context: Context) {
        // Left high only if Android ended the app while it rang.
        if (!FajrAlarmService.ringing && refused(context) == null) restoreVolume(context)
        val alarms = context.getSystemService(AlarmManager::class.java)
        val operation = ringIntent(context)
        val second = ringIntent(context, 1)
        alarms.cancel(operation)
        alarms.cancel(second)
        val now = System.currentTimeMillis()
        val next = listOfNotNull(
            nextPlanned(context, now),
            pending(context)?.optLong("at")?.coerceAtLeast(now + 1000),
        ).minOrNull() ?: return
        // One of these is late in deep sleep and the other outside it. The
        // first to arrive rings and cancels the other.
        fun inexact() {
            alarms.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, next, operation)
            alarms.setWindow(AlarmManager.RTC_WAKEUP, next, WINDOW, second)
        }
        try {
            if (Build.VERSION.SDK_INT < 31 || alarms.canScheduleExactAlarms()) {
                // Exact even while the phone dozes, and shown as the next alarm.
                alarms.setAlarmClock(
                    AlarmManager.AlarmClockInfo(next, WorshipAlarms.open(context, "/worship/fajr-alarm", NOTICE)),
                    operation,
                )
            } else {
                inexact()
            }
        } catch (_: SecurityException) {
            inexact()
        }
    }

    /** The system fired [RING]: a planned time, a snooze or the question. */
    fun due(context: Context) {
        val now = System.currentTimeMillis()
        val waiting = pending(context)?.takeIf { it.optLong("at") <= now + 1000 }
        // The planned time that has come, unless it already rang.
        val planned = plan(context)?.optJSONArray("times")?.let { times ->
            (0 until times.length()).map(times::optLong).lastOrNull { it in (now - LATE_LIMIT)..(now + 1000) }
        }?.takeIf { it != store(context).getLong("rang", 0) }
        when {
            waiting?.optString("kind") == "question" -> askAwake(context)
            waiting != null -> {
                store(context).edit().remove("pending").apply()
                ring(context, waiting.optInt("snoozes"), again = waiting.optString("kind") == "again")
            }
            planned != null -> {
                store(context).edit().putLong("rang", planned).remove("pending").apply()
                manager(context).cancel(QUESTION)
                ring(context, plan(context)?.optInt("snoozes") ?: 0, again = false)
            }
        }
        schedule(context)
    }

    /** Rings now. [again] is the second ring after an unanswered question. */
    fun ring(context: Context, snoozes: Int, again: Boolean, test: Boolean = false) {
        runCatching { start(context, snoozes, again, test) }.onFailure {
            // Android refused the service. The notice rings by itself, and the
            // screen it opens over the lock starts the chosen sound.
            store(context).edit().putString("refused", JSONObject()
                .put("snoozes", snoozes).put("again", again)
                .put("until", System.currentTimeMillis() + GIVE_UP).toString()).commit()
            raiseVolume(context)
            manager(context).notify(NOTICE, notice(context, snoozes, loud = true))
        }
    }

    private fun start(context: Context, snoozes: Int, again: Boolean, test: Boolean) {
        val intent = Intent(context, FajrAlarmService::class.java)
            .putExtra("snoozes", snoozes).putExtra("again", again).putExtra("test", test)
        if (Build.VERSION.SDK_INT >= 26) context.startForegroundService(intent)
        else context.startService(intent)
    }

    /** The notice was swiped away while the alarm still rings: put it back. */
    fun repost(context: Context) {
        if (FajrAlarmService.ringing) return FajrAlarmService.repost()
        val ring = refused(context) ?: return restoreVolume(context)
        manager(context).notify(NOTICE, notice(context, ring.optInt("snoozes"), loud = true))
    }

    fun snooze(context: Context) {
        val left = if (FajrAlarmService.ringing) FajrAlarmService.snoozesLeft
        else refused(context)?.optInt("snoozes") ?: 0
        if (left <= 0) return
        val minutes = plan(context)?.optInt("snoozeMinutes", 5) ?: 5
        val test = FajrAlarmService.testing
        clearRefused(context)
        if (!FajrAlarmService.ringing) restoreVolume(context)
        context.stopService(Intent(context, FajrAlarmService::class.java))
        manager(context).cancel(NOTICE)
        if (test) return
        setPending(context, JSONObject()
            .put("kind", "snooze").put("snoozes", left - 1)
            .put("at", System.currentTimeMillis() + minutes * 60_000L))
    }

    /** The user stopped the ringing. */
    fun stop(context: Context) {
        val test = FajrAlarmService.testing
        val again = FajrAlarmService.ringingAgain || refused(context)?.optBoolean("again") == true
        clearRefused(context)
        if (!FajrAlarmService.ringing) restoreVolume(context)
        context.stopService(Intent(context, FajrAlarmService::class.java))
        manager(context).cancel(NOTICE)
        // Asked once a morning: not after the second ring, nor after a trial.
        if (!test && !again && plan(context)?.optBoolean("awakeCheck") == true) {
            setPending(context, JSONObject().put("kind", "question")
                .put("at", System.currentTimeMillis() + CHECK_AFTER))
        }
    }

    private fun askAwake(context: Context) {
        val awake = PendingIntent.getBroadcast(context, 3,
            Intent(context, FajrAlarmReceiver::class.java).setAction(AWAKE),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        manager(context).notify(QUESTION, builder(context)
            .setContentTitle(text(context, "question"))
            .setContentText(text(context, "questionBody"))
            .setContentIntent(awake)
            .addAction(Notification.Action.Builder(null, text(context, "awake"), awake).build())
            .setAutoCancel(true)
            .build())
        setPending(context, JSONObject().put("kind", "again").put("snoozes", 0)
            .put("at", System.currentTimeMillis() + ANSWER_WITHIN))
    }

    fun awake(context: Context) {
        manager(context).cancel(QUESTION)
        setPending(context, null)
    }

    /** The tone of the notice that has to ring by itself. */
    private fun tone(context: Context): Uri =
        Uri.parse("android.resource://${context.packageName}/${R.raw.alarm_loud}")

    private val alarmSound = AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_ALARM)
        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION).build()

    private fun builder(context: Context, loud: Boolean = false): Notification.Builder {
        if (Build.VERSION.SDK_INT >= 26 && loud) {
            manager(context).createNotificationChannel(
                NotificationChannel(LOUD_CHANNEL, "Fajr alarm sound · صوت منبه الفجر",
                    NotificationManager.IMPORTANCE_HIGH).apply {
                    setSound(tone(context), alarmSound)
                    enableVibration(true)
                    lockscreenVisibility = Notification.VISIBILITY_PUBLIC
                },
            )
        } else if (Build.VERSION.SDK_INT >= 26) {
            manager(context).createNotificationChannel(
                NotificationChannel(CHANNEL, "Fajr alarm · منبه الفجر", NotificationManager.IMPORTANCE_HIGH).apply {
                    // The service plays the sound, so it can grow louder.
                    setSound(null, null)
                    lockscreenVisibility = Notification.VISIBILITY_PUBLIC
                },
            )
        }
        val b = if (Build.VERSION.SDK_INT >= 26) Notification.Builder(context, if (loud) LOUD_CHANNEL else CHANNEL)
        else @Suppress("DEPRECATION") Notification.Builder(context).setPriority(Notification.PRIORITY_MAX)
        return b.setSmallIcon(R.drawable.madar_notification_mark)
            .setCategory(Notification.CATEGORY_ALARM)
            .setVisibility(Notification.VISIBILITY_PUBLIC)
    }

    fun screen(context: Context) = Intent(context, FajrAlarmActivity::class.java)
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_NO_USER_ACTION)

    /** The ringing notice: it opens the full screen, over the lock when allowed. */
    fun notice(context: Context, snoozes: Int, loud: Boolean = false): Notification {
        val open = PendingIntent.getActivity(context, 4, screen(context),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        fun action(action: String, request: Int) = PendingIntent.getBroadcast(context, request,
            Intent(context, FajrAlarmReceiver::class.java).setAction(action),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        val b = builder(context, loud)
            .setContentTitle(text(context, "title"))
            .setContentText(text(context, "body"))
            .setContentIntent(open)
            .setFullScreenIntent(open, true)
            .setDeleteIntent(action(REPOST, 5))
            .setOngoing(true)
        if (ringing(context)?.optString("task", "none") == "none") {
            b.addAction(Notification.Action.Builder(null, text(context, "stop"), action(STOP, 6)).build())
        } else {
            b.addAction(Notification.Action.Builder(null, text(context, "openTask"), open).build())
        }
        if (snoozes > 0) {
            b.addAction(Notification.Action.Builder(null, text(context, "snooze"), action(SNOOZE, 7)).build())
        }
        if (Build.VERSION.SDK_INT >= 31) b.setForegroundServiceBehavior(Notification.FOREGROUND_SERVICE_IMMEDIATE)
        if (loud && Build.VERSION.SDK_INT >= 26) b.setTimeoutAfter(GIVE_UP)
        return b.build().apply {
            // Its tone repeats until the alarm is opened or stopped.
            if (loud) flags = flags or Notification.FLAG_INSISTENT
        }
    }

    /** What the phone allows now, for the alarm's page. */
    fun status(context: Context): Map<String, Any?> {
        val alarms = context.getSystemService(AlarmManager::class.java)
        val audio = context.getSystemService(AudioManager::class.java)
        val notices = manager(context)
        val channelOff = Build.VERSION.SDK_INT >= 26 &&
            notices.getNotificationChannel(CHANNEL)?.importance == NotificationManager.IMPORTANCE_NONE
        return mapOf(
            "notifications" to (notices.areNotificationsEnabled() && !channelOff),
            "exact" to (Build.VERSION.SDK_INT < 31 || alarms.canScheduleExactAlarms()),
            "fullScreen" to (Build.VERSION.SDK_INT < 34 || notices.canUseFullScreenIntent()),
            "volume" to audio.getStreamVolume(AudioManager.STREAM_ALARM),
        )
    }
}

class FajrAlarmReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        when (intent.action) {
            FajrAlarm.RING -> FajrAlarm.due(context)
            FajrAlarm.STOP -> FajrAlarm.stop(context)
            FajrAlarm.SNOOZE -> FajrAlarm.snooze(context)
            FajrAlarm.AWAKE -> FajrAlarm.awake(context)
            FajrAlarm.REPOST -> FajrAlarm.repost(context)
            // Restart, update, or a change of the clock or of a permission.
            else -> FajrAlarm.schedule(context)
        }
    }
}

/** Plays the alarm: it repeats, grows louder over half a minute, and vibrates. */
class FajrAlarmService : Service() {
    private val handler = Handler(Looper.getMainLooper())
    private val audio by lazy { getSystemService(AudioManager::class.java) }

    @Suppress("DEPRECATION")
    private val vibrator by lazy { getSystemService(Context.VIBRATOR_SERVICE) as? Vibrator }
    private var player: MediaPlayer? = null
    private var focus: AudioFocusRequest? = null
    private var snoozes = 0
    private var again = false
    private var test = false
    private var startedAt = 0L

    companion object {
        private var current: FajrAlarmService? = null
        private const val GROW_MS = 30_000L
        private const val QUIETEST = 0.08f
        private const val TRIAL_MS = 60_000L

        val ringing: Boolean get() = current != null
        val testing: Boolean get() = current?.test == true
        val ringingAgain: Boolean get() = current?.again == true
        val snoozesLeft: Int get() = current?.snoozes ?: 0

        /** Since when it rings, on the elapsed clock; 0 when it does not. */
        val since: Long get() = current?.startedAt ?: 0L

        /** Android 14 lets an ongoing notice be swiped away: put it back. */
        fun repost() {
            val service = current ?: return
            service.getSystemService(NotificationManager::class.java)
                .notify(FajrAlarm.NOTICE, FajrAlarm.notice(service, service.snoozes))
        }
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        snoozes = intent?.getIntExtra("snoozes", 0) ?: 0
        again = intent?.getBooleanExtra("again", false) == true
        test = intent?.getBooleanExtra("test", false) == true
        // A real alarm during a trial takes over.
        if (!test) FajrAlarm.trial = null
        startedAt = SystemClock.elapsedRealtime()
        current = this
        if (FajrAlarm.refused(this) != null) {
            // The notice stops ringing: this service has the sound now.
            FajrAlarm.clearRefused(this)
            getSystemService(NotificationManager::class.java).cancel(FajrAlarm.NOTICE)
        }
        startForeground(FajrAlarm.NOTICE, FajrAlarm.notice(this, snoozes))
        release()
        FajrAlarm.raiseVolume(this)
        val plan = FajrAlarm.ringing(this)
        val attributes = AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_ALARM)
            .setContentType(AudioAttributes.CONTENT_TYPE_MUSIC).build()
        // An adhan that began at the same minute gives way to the alarm.
        if (Build.VERSION.SDK_INT >= 26) {
            focus = AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT)
                .setAudioAttributes(attributes).build().also(audio::requestAudioFocus)
        } else {
            @Suppress("DEPRECATION")
            audio.requestAudioFocus(null, AudioManager.STREAM_ALARM, AudioManager.AUDIOFOCUS_GAIN_TRANSIENT)
        }
        play(plan?.optString("sound").orEmpty(), attributes, plan?.optBoolean("gradual", true) != false)
        vibrate(attributes)
        handler.postDelayed({ stopSelf() }, if (test) TRIAL_MS else FajrAlarm.GIVE_UP)
        return START_NOT_STICKY
    }

    private fun play(sound: String, attributes: AudioAttributes, gradual: Boolean) {
        fun start(name: String) {
            val media = MediaPlayer()
            player = media
            media.setAudioAttributes(attributes)
            WorshipAlarms.source(this, media, name)
            media.isLooping = true
            if (gradual) media.setVolume(QUIETEST, QUIETEST)
            media.setOnPreparedListener {
                if (player !== it) return@setOnPreparedListener
                it.start()
                if (gradual) grow(it)
            }
            media.prepareAsync()
        }
        runCatching { start(sound) }.onFailure {
            player?.release()
            player = null
            // The chosen recording could not be read: the built-in tone rings.
            runCatching { start(WorshipAlarms.LOUD_TONE) }
        }
    }

    private fun grow(media: MediaPlayer) {
        val from = SystemClock.elapsedRealtime()
        handler.post(object : Runnable {
            override fun run() {
                if (player !== media) return
                val part = ((SystemClock.elapsedRealtime() - from).toFloat() / GROW_MS).coerceIn(0f, 1f)
                // Hearing is not linear: squaring makes the growth feel even.
                val level = QUIETEST + (1 - QUIETEST) * part * part
                runCatching { media.setVolume(level, level) }
                if (part < 1f) handler.postDelayed(this, 500)
            }
        })
    }

    @Suppress("DEPRECATION")
    private fun vibrate(attributes: AudioAttributes) {
        val pattern = longArrayOf(0, 600, 900)
        if (Build.VERSION.SDK_INT >= 26) {
            vibrator?.vibrate(VibrationEffect.createWaveform(pattern, 0), attributes)
        } else {
            vibrator?.vibrate(pattern, 0, attributes)
        }
    }

    private fun release() {
        handler.removeCallbacksAndMessages(null)
        player?.release()
        player = null
        vibrator?.cancel()
        if (Build.VERSION.SDK_INT >= 26) focus?.let(audio::abandonAudioFocusRequest)
        focus = null
    }

    override fun onDestroy() {
        if (current === this) current = null
        release()
        FajrAlarm.restoreVolume(this)
        FajrAlarm.trial = null
        FajrAlarmActivity.finishOpen()
        super.onDestroy()
    }
}
