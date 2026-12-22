package com.abdulrahmanalsaeed.madaralhuda

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.job.JobInfo
import android.app.job.JobParameters
import android.app.job.JobScheduler
import android.app.job.JobService
import android.content.BroadcastReceiver
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.Handler
import android.os.Looper

/**
 * The one notification for the downloads the user started: their progress and
 * a button that stops them. Flutter does the downloading and says what to show
 * (download_notice_sync.dart); everything here runs on the main thread.
 *
 * On Android 14 and later the notification belongs to a user-initiated data
 * transfer job, which keeps the app running while the user is elsewhere.
 * Earlier versions show it without a job, and may pause the download.
 */
internal object DownloadNotices {
    private const val CHANNEL = "madar_downloads"
    private const val ID = 4420
    private const val JOB = 4421
    const val STOP = "madar.downloads.stop"

    /** Longer than two of Flutter's heartbeats: past it, nothing is downloading. */
    private const val STALE_MS = 75_000L

    /** Tells Flutter that the button was pressed. */
    var onStop: (() -> Unit)? = null

    private val main = Handler(Looper.getMainLooper())
    private var notice: Notification? = null
    private var asked = false
    private var job: DownloadJob? = null
    private var stale: Runnable? = null

    fun show(context: Context, values: Map<String, Any?>) {
        val app = context.applicationContext
        val built = build(app, values)
        val first = notice == null
        notice = built
        stale?.let(main::removeCallbacks)
        stale = Runnable { hide(app) }.also { main.postDelayed(it, STALE_MS) }
        // Refused without the notification permission; the download goes on.
        runCatching { manager(app).notify(ID, built) }
        if (first && !asked && Build.VERSION.SDK_INT >= 34) {
            // Refused when the app is not in front: the notification stays.
            asked = runCatching {
                app.getSystemService(JobScheduler::class.java).schedule(
                    JobInfo.Builder(JOB, ComponentName(app, DownloadJob::class.java))
                        .setUserInitiated(true)
                        .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
                        .build()
                ) == JobScheduler.RESULT_SUCCESS
            }.getOrDefault(false)
        }
    }

    fun hide(context: Context) {
        val app = context.applicationContext
        stale?.let(main::removeCallbacks)
        stale = null
        notice = null
        job?.finish()
        job = null
        if (asked) app.getSystemService(JobScheduler::class.java).cancel(JOB)
        asked = false
        manager(app).cancel(ID)
    }

    fun stop(context: Context) {
        val listener = onStop
        if (notice == null || listener == null) hide(context) else listener()
    }

    /** The job started: it takes the notification over. False when nothing is left to do. */
    fun started(service: DownloadJob, params: JobParameters): Boolean {
        val current = notice
        if (current == null || Build.VERSION.SDK_INT < 34) return false
        service.setNotification(params, ID, current, JobService.JOB_END_NOTIFICATION_POLICY_REMOVE)
        job = service
        return true
    }

    /** The system ended the job. Flutter may still be downloading, and updates the notification then. */
    fun ended(service: DownloadJob) {
        if (job === service) job = null
        asked = false
    }

    private fun manager(context: Context) = context.getSystemService(NotificationManager::class.java)

    @Suppress("DEPRECATION")
    private fun build(context: Context, values: Map<String, Any?>): Notification {
        val builder = if (Build.VERSION.SDK_INT >= 26) {
            manager(context).createNotificationChannel(
                NotificationChannel(CHANNEL, context.getString(R.string.download_notifications_channel),
                    NotificationManager.IMPORTANCE_LOW))
            Notification.Builder(context, CHANNEL).setTimeoutAfter(STALE_MS)
        } else {
            Notification.Builder(context).setPriority(Notification.PRIORITY_LOW)
        }
        val total = values["total"] as? Int ?: 0
        builder.setSmallIcon(R.drawable.madar_notification_mark)
            .setContentTitle(values["title"] as? String)
            .setContentText(values["text"] as? String)
            .setProgress(total, values["done"] as? Int ?: 0, total == 0)
            .setContentIntent(WorshipAlarms.open(context, values["route"] as? String ?: "/home", ID))
            .setCategory(Notification.CATEGORY_PROGRESS)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setShowWhen(false)
        val label = values["stop"] as? String
        if (label != null) {
            val press = PendingIntent.getBroadcast(context, ID,
                Intent(context, DownloadStopReceiver::class.java).setAction(STOP),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
            builder.addAction(Notification.Action.Builder(null, label, press).build())
        }
        return builder.build()
    }
}

class DownloadStopReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action == DownloadNotices.STOP) DownloadNotices.stop(context)
    }
}

class DownloadJob : JobService() {
    private var running: JobParameters? = null

    override fun onStartJob(params: JobParameters): Boolean {
        // Started again by the system in a new process: Flutter is not
        // downloading there, and resumes from the download center.
        if (!DownloadNotices.started(this, params)) return false
        running = params
        return true
    }

    fun finish() {
        running?.let { jobFinished(it, false) }
        running = null
    }

    override fun onStopJob(params: JobParameters): Boolean {
        running = null
        DownloadNotices.ended(this)
        return false
    }
}
