import java.util.Properties

plugins {
    id("com.android.application")
}

// Release signing key lives outside the repo. Point PHARMACY_POS_SIGNING at another
// properties file to override; without one, release builds come out unsigned.
val signingProps = Properties().apply {
    val path = System.getenv("PHARMACY_POS_SIGNING") ?: "${System.getProperty("user.home")}/.android-keys/pharmacy-pos.properties"
    file(path).takeIf { it.exists() }?.inputStream()?.use { load(it) }
}

val appVersionName = (findProperty("appVersionName") as String?) ?: "1.0"

/** 1.2.3 → 10203. Must only ever go up: Android refuses to install a lower versionCode. */
fun versionCodeFor(name: String): Int {
    val parts = name.split('.').map { it.toIntOrNull() ?: error("Version must be numbers like 1.2 or 1.2.3, got $name") }
    require(parts.size in 2..3 && parts.all { it in 0..99 }) { "Version must be like 1.2 or 1.2.3 (each part 0-99), got $name" }
    return parts[0] * 10000 + parts[1] * 100 + parts.getOrElse(2) { 0 }
}

android {
    namespace = "com.pharmacysoft.pos"
    compileSdk = 37

    defaultConfig {
        applicationId = "com.pharmacysoft.pos"
        minSdk = 24 // Sunmi V2 and other handhelds on Android 7
        targetSdk = 37
        versionName = appVersionName
        // -PappVersionCode only for testing the updater against an older release.
        versionCode = (findProperty("appVersionCode") as String?)?.toInt() ?: versionCodeFor(appVersionName)
    }

    signingConfigs {
        if (signingProps.containsKey("storeFile")) {
            create("release") {
                storeFile = file(signingProps.getProperty("storeFile"))
                storePassword = signingProps.getProperty("storePassword")
                keyAlias = signingProps.getProperty("keyAlias")
                keyPassword = signingProps.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        release {
            signingConfig = signingConfigs.findByName("release")
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
}

dependencies {
    implementation("androidx.activity:activity-ktx:1.13.0")
    implementation("androidx.recyclerview:recyclerview:1.4.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.11.0")
    // Camera scanning: CameraX + ML Kit with the model bundled (no Play Services needed — Sunmi devices have none).
    implementation("androidx.camera:camera-camera2:1.7.0")
    implementation("androidx.camera:camera-lifecycle:1.7.0")
    implementation("androidx.camera:camera-view:1.7.0")
    implementation("com.google.mlkit:barcode-scanning:17.3.0")
    // Built-in printer on Sunmi handhelds (ignored on other phones).
    implementation("com.sunmi:printerlibrary:1.0.24")
}
