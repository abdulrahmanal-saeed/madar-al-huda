package com.abdulrahmanalsaeed.madaralhuda

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.job.JobInfo
import android.app.job.JobParameters
import android.app.job.JobScheduler
import android.app.job.JobService
import android.content.ComponentName
import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.os.Build
import com.google.firebase.FirebaseApp
import com.google.firebase.messaging.FirebaseMessaging
import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage
import org.json.JSONArray
import org.json.JSONObject
import java.io.ByteArrayOutputStream
import java.net.HttpURLConnection
import java.net.URI
import java.util.Calendar
import java.util.concurrent.Executors
import java.util.concurrent.Future

internal object ContentNews {
    private const val JOB = 31_021
    private const val CHANNEL = "madar.content.news"
    private const val HELD_JOB = 31_022
    private const val HOST = "https://quran.abdulrahmanalsaeed.com"
    private const val PICTURE_BYTES = 1_100_000

    private fun store(context: Context) = context.getSharedPreferences("madar_content_news", Context.MODE_PRIVATE)
    private fun manager(context: Context) = context.getSystemService(NotificationManager::class.java)
    private fun jobs(context: Context) = context.getSystemService(JobScheduler::class.java)
    private fun now() = System.currentTimeMillis() / 1000
    private fun audience(context: Context) = if (
        context.packageName.endsWith(".dev") || context.packageName.endsWith(".preview") ||
        (context.applicationInfo.flags and android.content.pm.ApplicationInfo.FLAG_DEBUGGABLE) != 0
    ) "dev" else "live"

    private fun openAvailable(context: Context) = store(context).getBoolean("enabled", false) &&
        manager(context).areNotificationsEnabled()

    /** [muted]: the categories the user turned off. The quiet hours are the ones of the reminders. Null keeps what is stored. */
    fun configure(context: Context, enabled: Boolean, locale: String, muted: List<String>? = null,
                  quietStart: Int? = null, quietEnd: Int? = null) {
        val prefs = store(context)
        val allowed = enabled && manager(context).areNotificationsEnabled()
        val wasEnabled = prefs.getBoolean("enabled", false)
        val update = prefs.edit().putBoolean("enabled", allowed).putBoolean("requested", enabled).putString("locale", locale)
        if (allowed && (!wasEnabled || !prefs.contains("since"))) {
            update.putLong("since", now())
        }
        if (muted != null) update.putStringSet("muted", muted.toSet())
        if (quietStart != null && quietEnd != null) update.putInt("quietStart", quietStart).putInt("quietEnd", quietEnd)
        // What waited for the morning goes with the permission: it is not shown later, when the user allows it again.
        if (!allowed) update.remove("held")
        update.apply()
        if (Build.VERSION.SDK_INT >= 26 && allowed) {
            manager(context).createNotificationChannel(NotificationChannel(CHANNEL,
                "Content news · أخبار المحتوى", NotificationManager.IMPORTANCE_DEFAULT))
        }

        if (allowed) schedule(context) else jobs(context).cancel(JOB)
        if (!allowed) jobs(context).cancel(HELD_JOB) else if (prefs.contains("held")) scheduleRelease(context)
        if (FirebaseApp.getApps(context).isEmpty()) return
        val messaging = FirebaseMessaging.getInstance()
        messaging.isAutoInitEnabled = allowed
        val topic = "madar-content-" + audience(context)
        if (allowed) {
            messaging.subscribeToTopic(topic).addOnSuccessListener {
                if (openAvailable(context)) jobs(context).cancel(JOB)
            }
        } else if (wasEnabled) {
            messaging.unsubscribeFromTopic(topic)
        }
    }

    fun refreshPermission(context: Context) {
        val prefs = store(context)
        configure(context, prefs.getBoolean("requested", true), prefs.getString("locale", "ar") ?: "ar")
    }

    private fun schedule(context: Context) {
        if (jobs(context).getPendingJob(JOB) != null) return
        jobs(context).schedule(JobInfo.Builder(JOB, ComponentName(context, ContentNewsJob::class.java))
            .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
            .setPeriodic(30 * 60_000L)
            .setPersisted(true)
            .build())
    }

    /** Minutes until the quiet hours end, by the phone's clock where it is now; 0 when it is not quiet. */
    private fun quietFor(context: Context): Int {
        val prefs = store(context)
        val clock = Calendar.getInstance()
        return ContentNewsRules.quietFor(clock.get(Calendar.HOUR_OF_DAY) * 60 + clock.get(Calendar.MINUTE),
            prefs.getInt("quietStart", 23 * 60), prefs.getInt("quietEnd", 6 * 60))
    }

    private fun scheduleRelease(context: Context) {
        jobs(context).schedule(JobInfo.Builder(HELD_JOB, ComponentName(context, ContentNewsJob::class.java))
            .setMinimumLatency(quietFor(context) * 60_000L)
            .setOverrideDeadline(quietFor(context) * 60_000L + 15 * 60_000L)
            .setPersisted(true)
            .build())
    }

    private fun hold(context: Context, id: Long, news: JSONObject) {
        val prefs = store(context)
        val held = runCatching { JSONObject(prefs.getString("held", null) ?: "{}") }.getOrDefault(JSONObject())
        if (held.length() >= 20 && !held.has(id.toString())) return
        prefs.edit().putString("held", held.put(id.toString(), news).toString()).apply()
        scheduleRelease(context)
    }

    /** At the end of the quiet hours. The server is asked again first, so what was stopped in the night is not shown. */
    fun release(context: Context) {
        if (!openAvailable(context)) return
        if (quietFor(context) > 0) { scheduleRelease(context); return }
        val prefs = store(context)
        val held = runCatching { JSONObject(prefs.getString("held", null) ?: "{}") }.getOrDefault(JSONObject())
        prefs.edit().remove("held").apply()
        if (held.length() == 0) return
        val current = runCatching { fetch(context) }.getOrNull()
        if (current != null) return showAll(context, current)
        for (id in held.keys()) held.optJSONObject(id)?.let { show(context, it) }
    }

    /**
     * One message: from the feed (texts by language), from Firebase (the Arabic text in the old fields and the rest in
     * `v2`), or in the form versions before 9 were sent.
     */
    @Synchronized
    fun show(context: Context, news: JSONObject) {
        if (!openAvailable(context) || news.optString("channel") != audience(context)) return
        val prefs = store(context)
        val id = news.optLong("id", -1)
        val created = news.optLong("created_at", 0)
        val time = now()
        val language = if (prefs.getString("locale", "ar") == "ar") "ar" else "en"
        val rich = if (news.opt("title") is JSONObject) news
            else news.optString("v2").takeIf { it.isNotBlank() }?.let { runCatching { JSONObject(it) }.getOrNull() }
        fun text(field: String): String {
            val old = news.opt(field) as? String ?: ""
            if (rich == null) return old.trim()
            val made = rich.optJSONObject(field)
            return ContentNewsRules.textFor(language, made?.optString("ar").orEmpty().ifEmpty { old },
                made?.optString("en").orEmpty())
        }
        val title = text("title")
        val body = text("body")
        val category = rich?.optString("category").orEmpty()
        if (id < 1 || title.isBlank() || title.length > 160 || body.isBlank() || body.length > 440 ||
            category in prefs.getStringSet("muted", emptySet()).orEmpty() ||
            !ContentNewsRules.fresh(created, prefs.getLong("since", time), time)) return
        val seen = prefs.getStringSet("seen", emptySet()).orEmpty()
        if (seen.any { it.substringBefore(':') == id.toString() }) return
        if (quietFor(context) > 0) return hold(context, id, news)
        val route = ContentNewsRules.destination((rich ?: news).optString("route"), rich?.optString("section").orEmpty())
        val request = (id % Int.MAX_VALUE).toInt()
        val action = WorshipAlarms.open(context, route, request)
        val picture = ContentNewsRules.picturePath(rich?.optString("image").orEmpty())
            ?.let { runCatching { picture(it) }.getOrNull() }
        val builder = if (Build.VERSION.SDK_INT >= 26) Notification.Builder(context, CHANNEL)
            else Notification.Builder(context)
        builder.setSmallIcon(R.drawable.madar_notification_mark)
            .setContentTitle(title).setContentText(body)
            .setStyle(Notification.BigTextStyle().bigText(body))
            .setContentIntent(action)
            .setAutoCancel(true)
            .addAction(Notification.Action.Builder(null, if (language == "ar") "افتح" else "Open", action).build())
        if (picture != null) {
            builder.setLargeIcon(picture).setStyle(Notification.BigPictureStyle().bigPicture(picture)
                .bigLargeIcon(null as Bitmap?).setSummaryText(body))
        }
        manager(context).notify("madar-content-$id", 0, builder.build())
        val recent = seen.filter { (it.substringAfter(':').toLongOrNull() ?: 0) >= time - ContentNewsRules.WEEK_SECONDS }.toMutableSet()
        recent.add("$id:$created")
        prefs.edit().putStringSet("seen", recent).apply()
    }

    /** From the app's own site only, with a limit on time, bytes and size. The message goes without it when anything is off. */
    private fun picture(path: String): Bitmap? {
        val bytes = get(HOST + path, PICTURE_BYTES) ?: return null
        val size = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeByteArray(bytes, 0, bytes.size, size)
        if (size.outWidth !in 1..4096 || size.outHeight !in 1..4096) return null
        var sample = 1
        while (maxOf(size.outWidth, size.outHeight) / sample > 1280) sample *= 2
        return BitmapFactory.decodeByteArray(bytes, 0, bytes.size, BitmapFactory.Options().apply { inSampleSize = sample })
    }

    private fun get(url: String, limit: Int): ByteArray? {
        val connection = URI(url).toURL().openConnection() as HttpURLConnection
        try {
            connection.instanceFollowRedirects = false
            connection.connectTimeout = 6000
            connection.readTimeout = 6000
            if (connection.responseCode != 200 || connection.contentLength > limit) return null
            val until = System.currentTimeMillis() + 12_000
            return connection.inputStream.use { input ->
                val buffer = ByteArray(32768)
                val result = ByteArrayOutputStream()
                while (true) {
                    val count = input.read(buffer)
                    if (count < 0) break
                    result.write(buffer, 0, count)
                    if (result.size() > limit || System.currentTimeMillis() > until) return null
                }
                result.toByteArray()
            }
        } finally {
            connection.disconnect()
        }
    }

    private fun fetch(context: Context): JSONArray? =
        get("$HOST/admin/?feed=content-news&v=2&channel=" + audience(context), 131_072)
            ?.let { JSONObject(String(it, Charsets.UTF_8)).optJSONArray("items") }

    private fun showAll(context: Context, items: JSONArray) {
        for (index in items.length() - 1 downTo 0) items.optJSONObject(index)?.let { show(context, it) }
    }

    fun poll(context: Context) {
        if (openAvailable(context)) fetch(context)?.let { showAll(context, it) }
    }

    fun run(context: Context, job: Int) = if (job == HELD_JOB) release(context) else poll(context)
}

class ContentNewsJob : JobService() {
    private val executor = Executors.newSingleThreadExecutor()
    private val running = mutableMapOf<Int, Future<*>>()

    override fun onStartJob(params: JobParameters): Boolean {
        running[params.jobId] = executor.submit {
            try { ContentNews.run(this, params.jobId) } catch (_: Exception) {
                // A constrained device can try again on the next scheduled run.
            } finally { jobFinished(params, false) }
        }
        return true
    }

    override fun onStopJob(params: JobParameters): Boolean {
        running.remove(params.jobId)?.cancel(true)
        return true
    }

    override fun onDestroy() {
        executor.shutdownNow()
        super.onDestroy()
    }
}

class MadarContentMessagingService : FirebaseMessagingService() {
    override fun onMessageReceived(message: RemoteMessage) {
        ContentNews.show(this, JSONObject(message.data))
    }
}
