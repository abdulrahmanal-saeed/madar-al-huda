package com.abdulrahmanalsaeed.madaralhuda

import android.Manifest
import android.content.Intent
import android.content.pm.PackageManager
import android.media.MediaRecorder
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.provider.Settings
import io.flutter.plugin.common.MethodCall
import io.flutter.plugin.common.MethodChannel
import java.io.File

/**
 * Foreground-only AAC/M4A voice recorder for the private Pilot Review reader.
 * The microphone permission is declared only in src/pilot/AndroidManifest.xml.
 * Recording stops when the activity pauses (backgrounding, incoming call).
 */
class PilotAudioRecorder(private val activity: MadarActivity) : MethodChannel.MethodCallHandler {
    private var recorder: MediaRecorder? = null
    private var outputPath: String? = null
    private var state = "idle" // idle, recording, paused, stopped, error
    private var startElapsed = 0L
    private var pausedAt = 0L
    private var pausedAccum = 0L
    private var maxDurationMs = 600_000L
    private var maxBytes = 15L * 1024L * 1024L
    private var reason: String? = null
    private var permissionResult: MethodChannel.Result? = null
    private val handler = Handler(Looper.getMainLooper())
    private val limitTick = object : Runnable {
        override fun run() {
            if (state != "recording" && state != "paused") return
            if (state == "recording") {
                if (elapsedMs() >= maxDurationMs) {
                    stopInternal("limit_duration")
                    return
                }
                val length = outputPath?.let { File(it).length() } ?: 0L
                if (length >= maxBytes) {
                    stopInternal("limit_size")
                    return
                }
            }
            handler.postDelayed(this, 200L)
        }
    }

    private fun hasMicrophone(): Boolean =
        activity.packageManager.hasSystemFeature(PackageManager.FEATURE_MICROPHONE)

    private fun granted(): Boolean =
        activity.checkSelfPermission(Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

    private fun elapsedMs(): Long {
        if (state == "idle") return 0L
        val now = if (state == "paused") pausedAt else SystemClock.elapsedRealtime()
        return maxOf(0L, now - startElapsed - pausedAccum)
    }

    private fun safeOutputFile(requested: String): File {
        val file = File(requested).canonicalFile
        val roots = listOf(activity.filesDir, activity.cacheDir, activity.noBackupFilesDir)
            .map { it.canonicalPath + File.separator }
        if (roots.none { file.path.startsWith(it) }) {
            throw IllegalArgumentException("Recording path must stay in private app storage")
        }
        file.parentFile?.let { if (!it.exists() && !it.mkdirs()) throw IllegalStateException("Cannot create recording folder") }
        if (file.exists()) file.delete()
        return file
    }

    private fun newRecorder(): MediaRecorder =
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            MediaRecorder(activity)
        } else {
            @Suppress("DEPRECATION")
            MediaRecorder()
        }

    private fun releaseRecorder(stop: Boolean): Boolean {
        val rec = recorder
        recorder = null
        handler.removeCallbacks(limitTick)
        if (rec == null) return false
        var ok = true
        if (stop) {
            try {
                rec.stop()
            } catch (_: Exception) {
                ok = false
            }
        }
        try { rec.reset() } catch (_: Exception) {}
        try { rec.release() } catch (_: Exception) {}
        return ok
    }

    private fun statusMap(): Map<String, Any?> {
        val path = outputPath
        val bytes = if (path != null) File(path).length() else 0L
        return mapOf(
            "state" to state,
            "elapsedMs" to elapsedMs(),
            "bytes" to bytes,
            "path" to path,
            "reason" to reason,
        )
    }

    private fun stopInternal(why: String?): Map<String, Any?> {
        if (state != "recording" && state != "paused") return statusMap()
        val duration = elapsedMs()
        val ok = releaseRecorder(true)
        if (!ok) {
            outputPath?.let { runCatching { File(it).delete() } }
            outputPath = null
            state = "error"
            reason = "too_short"
            return statusMap() + mapOf("durationMs" to 0L)
        }
        state = "stopped"
        reason = why
        val path = outputPath
        val bytes = if (path != null) File(path).length() else 0L
        return mapOf(
            "state" to state,
            "elapsedMs" to duration,
            "durationMs" to duration,
            "bytes" to bytes,
            "path" to path,
            "reason" to reason,
        )
    }

    private fun start(call: MethodCall, result: MethodChannel.Result) {
        if (!hasMicrophone()) {
            result.error("microphone_unavailable", "No microphone on this device", null)
            return
        }
        if (!granted()) {
            result.error("permission_denied", "Microphone permission is not granted", null)
            return
        }
        if (state == "recording" || state == "paused") {
            result.error("busy", "A recording is already in progress", null)
            return
        }
        val requestedPath = call.argument<String>("path")
        if (requestedPath.isNullOrBlank()) {
            result.error("path", "Recording path is missing", null)
            return
        }
        val file = try {
            safeOutputFile(requestedPath)
        } catch (error: Exception) {
            result.error("path", error.message ?: "Invalid recording path", null)
            return
        }
        maxDurationMs = (call.argument<Number>("maxDurationMs")?.toLong() ?: 600_000L).coerceIn(1_000L, 3_600_000L)
        maxBytes = (call.argument<Number>("maxBytes")?.toLong() ?: 15L * 1024L * 1024L).coerceIn(1024L, 500L * 1024L * 1024L)
        val rec = newRecorder()
        try {
            rec.setAudioSource(MediaRecorder.AudioSource.MIC)
            rec.setOutputFormat(MediaRecorder.OutputFormat.MPEG_4)
            rec.setAudioEncoder(MediaRecorder.AudioEncoder.AAC)
            rec.setAudioChannels(1)
            rec.setAudioSamplingRate(44_100)
            rec.setAudioEncodingBitRate(64_000)
            rec.setOutputFile(file.absolutePath)
            rec.prepare()
            rec.start()
        } catch (error: Exception) {
            try { rec.reset() } catch (_: Exception) {}
            try { rec.release() } catch (_: Exception) {}
            runCatching { file.delete() }
            state = "error"
            reason = "record_failed"
            result.error("record_failed", error.message ?: "Could not start recording", null)
            return
        }
        recorder = rec
        outputPath = file.absolutePath
        startElapsed = SystemClock.elapsedRealtime()
        pausedAt = 0L
        pausedAccum = 0L
        reason = null
        state = "recording"
        handler.postDelayed(limitTick, 200L)
        result.success(statusMap())
    }

    private fun pause(result: MethodChannel.Result) {
        if (state != "recording") {
            result.error("not_recording", "No active recording to pause", null)
            return
        }
        try {
            recorder?.pause()
        } catch (error: Exception) {
            result.error("pause_failed", error.message ?: "Could not pause", null)
            return
        }
        pausedAt = SystemClock.elapsedRealtime()
        state = "paused"
        result.success(statusMap())
    }

    private fun resume(result: MethodChannel.Result) {
        if (state != "paused") {
            result.error("not_paused", "No paused recording to resume", null)
            return
        }
        try {
            recorder?.resume()
        } catch (error: Exception) {
            result.error("resume_failed", error.message ?: "Could not resume", null)
            return
        }
        pausedAccum += SystemClock.elapsedRealtime() - pausedAt
        pausedAt = 0L
        state = "recording"
        result.success(statusMap())
    }

    private fun stop(result: MethodChannel.Result) {
        if (state != "recording" && state != "paused") {
            result.success(statusMap())
            return
        }
        result.success(stopInternal(null))
    }

    private fun cancel(result: MethodChannel.Result) {
        if (state == "recording" || state == "paused") {
            stopInternal("cancelled")
        } else if (recorder != null) {
            releaseRecorder(false)
        }
        outputPath?.let { runCatching { File(it).delete() } }
        outputPath = null
        state = "idle"
        reason = null
        result.success(statusMap())
    }

    override fun onMethodCall(call: MethodCall, result: MethodChannel.Result) {
        when (call.method) {
            "status" -> result.success(statusMap())
            "permissionStatus" -> result.success(
                when {
                    !hasMicrophone() -> "unavailable"
                    granted() -> "granted"
                    else -> "denied"
                }
            )
            "requestPermission" -> {
                if (!hasMicrophone()) {
                    result.success("unavailable")
                } else if (granted()) {
                    result.success("granted")
                } else if (permissionResult != null) {
                    result.error("busy", "A permission request is already open", null)
                } else {
                    permissionResult = result
                    activity.requestPermissions(arrayOf(Manifest.permission.RECORD_AUDIO), 4413)
                }
            }
            "openSettings" -> {
                try {
                    val intent = Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS).apply {
                        data = Uri.fromParts("package", activity.packageName, null)
                        addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                    }
                    activity.startActivity(intent)
                    result.success(null)
                } catch (error: Exception) {
                    result.error("settings", error.message ?: "Could not open settings", null)
                }
            }
            "start" -> start(call, result)
            "pause" -> pause(result)
            "resume" -> resume(result)
            "stop" -> stop(result)
            "cancel" -> cancel(result)
            else -> result.notImplemented()
        }
    }

    fun onPermissionResult(requestCode: Int, grantResults: IntArray) {
        if (requestCode != 4413) return
        val pending = permissionResult ?: return
        permissionResult = null
        val status = when {
            grantResults.isNotEmpty() && grantResults[0] == PackageManager.PERMISSION_GRANTED -> "granted"
            !hasMicrophone() -> "unavailable"
            !activity.shouldShowRequestPermissionRationale(Manifest.permission.RECORD_AUDIO) -> "permanently_denied"
            else -> "denied"
        }
        pending.success(status)
    }

    fun onHostPause() {
        if (state == "recording" || state == "paused") {
            stopInternal("interrupted")
        }
    }

    fun dispose() {
        if (state == "recording" || state == "paused") {
            stopInternal("disposed")
        } else if (recorder != null) {
            releaseRecorder(false)
        }
        handler.removeCallbacks(limitTick)
        permissionResult?.success("denied")
        permissionResult = null
    }
}
