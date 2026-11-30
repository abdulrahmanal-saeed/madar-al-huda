package com.abdulrahmanalsaeed.madaralhuda

import android.app.Activity
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.core.content.FileProvider
import com.google.android.play.core.appupdate.AppUpdateManagerFactory
import com.google.android.play.core.appupdate.AppUpdateOptions
import com.google.android.play.core.install.model.AppUpdateType
import com.google.android.play.core.install.model.UpdateAvailability
import io.flutter.plugin.common.MethodChannel
import java.io.File

/**
 * Updates the installed app from inside it.
 *
 * Store build: Google Play's in-app update (immediate flow), so Play
 * downloads and installs the new version; if Play has none to offer yet,
 * the store page opens. Dev and preview builds (installed from an APK):
 * the app downloads its signed APK (in Dart, checked against its SHA-256)
 * and this hands it to Android's installer, which always asks the user once.
 * The store build never installs APKs itself (Play policy) and has no
 * REQUEST_INSTALL_PACKAGES permission.
 */
internal object AppUpdater {
    private const val PLAY_REQUEST = 4413

    /** True while a started Play update should resume when the app returns. */
    private var playUpdateStarted = false

    fun playUpdate(activity: Activity, result: MethodChannel.Result) {
        val manager = AppUpdateManagerFactory.create(activity)
        manager.appUpdateInfo
            .addOnSuccessListener { info ->
                val available = info.updateAvailability() == UpdateAvailability.UPDATE_AVAILABLE ||
                    info.updateAvailability() == UpdateAvailability.DEVELOPER_TRIGGERED_UPDATE_IN_PROGRESS
                if (available && info.isUpdateTypeAllowed(AppUpdateType.IMMEDIATE)) {
                    try {
                        playUpdateStarted = manager.startUpdateFlowForResult(
                            info,
                            activity,
                            AppUpdateOptions.defaultOptions(AppUpdateType.IMMEDIATE),
                            PLAY_REQUEST,
                        )
                        result.success(if (playUpdateStarted) "started" else openStore(activity))
                    } catch (_: Exception) {
                        result.success(openStore(activity))
                    }
                } else {
                    result.success(openStore(activity))
                }
            }
            .addOnFailureListener { result.success(openStore(activity)) }
    }

    /** An immediate Play update left half way (the user switched apps) resumes. */
    fun resumePlayUpdate(activity: Activity) {
        if (!playUpdateStarted) return
        val manager = AppUpdateManagerFactory.create(activity)
        manager.appUpdateInfo.addOnSuccessListener { info ->
            if (info.updateAvailability() == UpdateAvailability.DEVELOPER_TRIGGERED_UPDATE_IN_PROGRESS) {
                runCatching {
                    manager.startUpdateFlowForResult(
                        info,
                        activity,
                        AppUpdateOptions.defaultOptions(AppUpdateType.IMMEDIATE),
                        PLAY_REQUEST,
                    )
                }
            } else {
                playUpdateStarted = false
            }
        }
    }

    private fun openStore(activity: Activity): String {
        val name = activity.packageName
        return try {
            activity.startActivity(
                Intent(Intent.ACTION_VIEW, Uri.parse("market://details?id=$name"))
                    .setPackage("com.android.vending"),
            )
            "store"
        } catch (_: ActivityNotFoundException) {
            try {
                activity.startActivity(
                    Intent(Intent.ACTION_VIEW, Uri.parse("https://play.google.com/store/apps/details?id=$name")),
                )
                "store"
            } catch (_: ActivityNotFoundException) {
                "unavailable"
            }
        }
    }

    /**
     * Opens Android's installer for a downloaded APK in cache/updates/. The
     * first time, Android asks to allow installs from this app: its settings
     * page opens and "permission" is returned, so the user taps update again.
     */
    fun installApk(activity: Activity, path: String): String {
        if (UpdateNotifications.channel(activity) !in setOf("dev", "preview")) return "unsupported"
        val folder = File(activity.cacheDir, "updates").canonicalFile
        val file = File(path).canonicalFile
        if (file.parentFile != folder || !file.name.matches(Regex("madar-[0-9]{1,10}\\.apk")) || !file.isFile) {
            return "invalid"
        }
        if (Build.VERSION.SDK_INT >= 26 && !activity.packageManager.canRequestPackageInstalls()) {
            activity.startActivity(
                Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:${activity.packageName}")),
            )
            return "permission"
        }
        val uri = FileProvider.getUriForFile(activity, "${activity.packageName}.share", file)
        @Suppress("DEPRECATION")
        val intent = Intent(Intent.ACTION_INSTALL_PACKAGE)
            .setDataAndType(uri, "application/vnd.android.package-archive")
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
            .putExtra(Intent.EXTRA_NOT_UNKNOWN_SOURCE, false)
        return try {
            activity.startActivity(intent)
            "started"
        } catch (_: ActivityNotFoundException) {
            "unavailable"
        }
    }
}
