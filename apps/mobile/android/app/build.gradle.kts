plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

// Distribution channel and signing come from environment variables so no
// key material or passwords ever live in the repository (P00-11).
//   MADAR_CHANNEL=dev            → dev build: app id suffix ".dev"
//   MADAR_CHANNEL=play           → store AAB with a separate upload key
//   MADAR_CHANNEL=preview        → side-by-side test build: app id suffix ".preview"
//   MADAR_VERSION_SUFFIX         → e.g. "-dev.42" (shown in Settings/Obtainium)
//   MADAR_SIGNING_STORE_FILE     → path to the keystore (decoded in CI)
//   MADAR_SIGNING_STORE_PASSWORD, MADAR_SIGNING_KEY_ALIAS,
//   MADAR_SIGNING_KEY_PASSWORD
// Without them, release builds fall back to debug keys for local runs only.
val madarChannel: String = System.getenv("MADAR_CHANNEL") ?: "local"
val isDevChannel = madarChannel == "dev"
val isPlayChannel = madarChannel == "play"
val isPreviewChannel = madarChannel == "preview"
val madarSigningStore: String? = System.getenv("MADAR_SIGNING_STORE_FILE")

android {
    namespace = "com.abdulrahmanalsaeed.madaralhuda"
    // flutter_local_notifications 23 and androidx.core 1.19 compile against
    // API 37. Only the compile SDK moves; targetSdk and minSdk are unchanged.
    compileSdk = maxOf(flutter.compileSdkVersion, 37)
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
        // Required by flutter_local_notifications for scheduled reminders.
        isCoreLibraryDesugaringEnabled = true
    }

    signingConfigs {
        if (madarSigningStore != null) {
            create("madar") {
                storeFile = file(madarSigningStore)
                storePassword = System.getenv("MADAR_SIGNING_STORE_PASSWORD")
                keyAlias = System.getenv("MADAR_SIGNING_KEY_ALIAS")
                keyPassword = System.getenv("MADAR_SIGNING_KEY_PASSWORD")
            }
        }
    }

    // The Firebase values below become resources; without this the build stops
    // as soon as they are set.
    buildFeatures {
        resValues = true
    }

    defaultConfig {
        // Candidate ID from docs/BRAND.md (decision O-08): confirm before the
        // first store release; it can never change once published.
        applicationId = "com.abdulrahmanalsaeed.madaralhuda"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = if (isPlayChannel) maxOf(flutter.targetSdkVersion, 36) else flutter.targetSdkVersion
        // Uses the version code from pubspec.yaml. When using split APKs, 1000 * ABI_VERSION
        // is added automatically by Flutter. (https://developer.android.com/studio/build/configure-apk-splits#configure-APK-versions)
        // You can force using the value of versionCode by specifying the `-P force-version-code-ignoring-abi=true`
        // flag during build.
        versionCode = flutter.versionCode
        versionName = flutter.versionName

        val firebase = mapOf(
            "google_app_id" to System.getenv("MADAR_FIREBASE_APP_ID"),
            "google_api_key" to System.getenv("MADAR_FIREBASE_API_KEY"),
            "gcm_defaultSenderId" to System.getenv("MADAR_FIREBASE_SENDER_ID"),
            "project_id" to System.getenv("MADAR_FIREBASE_PROJECT_ID"),
            // What Google sign-in says the account is for (the web client).
            "default_web_client_id" to System.getenv("MADAR_FIREBASE_WEB_CLIENT_ID"),
        )
        if (firebase.values.all { !it.isNullOrBlank() }) {
            firebase.forEach { (name, value) -> resValue("string", name, value!!) }
        }

        if (isDevChannel) {
            // Installs beside (never over) a future store build.
            applicationIdSuffix = ".dev"
            versionNameSuffix = System.getenv("MADAR_VERSION_SUFFIX") ?: "-dev"
        } else if (isPreviewChannel) {
            applicationIdSuffix = ".preview"
            versionNameSuffix = "-preview"
        } else if (madarChannel == "pilot") {
            // The private lesson reader (lib/main_pilot.dart), beside the app.
            applicationIdSuffix = ".pilot"
            versionNameSuffix = "-pilot"
        }
    }

    // Ship only the languages the app supports (also trims library strings).
    androidResources {
        localeFilters += listOf("ar", "en")
    }

    buildTypes {
        release {
            signingConfig = when {
                madarSigningStore != null -> signingConfigs.getByName("madar")
                // A published dev build must always carry the fixed dev key,
                // or installed copies could never be updated.
                isDevChannel || isPlayChannel -> throw GradleException(
                    "Published dev and Play builds require MADAR_SIGNING_* variables.",
                )
                // Local `flutter run --release` only.
                else -> signingConfigs.getByName("debug")
            }
        }
    }
}

// Builds installed from an APK (dev, preview, local) update themselves by
// opening Android's installer; the store build is updated by Play and must
// not ask for this permission.
if (madarChannel == "pilot") {
    android.sourceSets.getByName("release").manifest.srcFile("src/pilot/AndroidManifest.xml")
} else if (!isPlayChannel) {
    android.sourceSets.getByName("release").manifest.srcFile("src/sideload/AndroidManifest.xml")
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}

dependencies {
    implementation("com.google.firebase:firebase-messaging:26.0.0")
    // In-app updates for the Google Play build.
    implementation("com.google.android.play:app-update:2.1.0")
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.5")
    // FileProvider for sharing verse images; same version the plugins use.
    implementation("androidx.core:core:1.19.0")
}
