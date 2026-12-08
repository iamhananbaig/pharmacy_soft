package com.pharmacysoft.pos

import android.content.Context
import android.content.Intent
import androidx.core.content.FileProvider
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.withContext
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.security.MessageDigest

/**
 * Self-update from the pharmacy's own server: GET /api/v1/app/android (set on the web app's
 * Devices page) says the latest version, where the APK is, and its SHA-256. The APK must be
 * signed with the same key as the installed app, or Android refuses the update.
 */
object Updater {
    data class Release(
        val version: String,
        val notes: String,
        val apkUrl: String,
        /** Bytes; 0 = unknown until the download starts. */
        val size: Long,
        /** Lower-case hex; the download is refused if it doesn't match. */
        val sha256: String?,
        /** Oldest version the server still lets in. */
        val minVersion: String?,
    )

    fun installedVersion(context: Context): String =
        context.packageManager.getPackageInfo(context.packageName, 0).versionName ?: "0"

    /** 1.10 > 1.9; missing parts count as 0. */
    fun isNewer(candidate: String, current: String): Boolean {
        val a = candidate.split('.').map { it.toIntOrNull() ?: 0 }
        val b = current.split('.').map { it.toIntOrNull() ?: 0 }
        for (i in 0 until maxOf(a.size, b.size)) {
            val x = a.getOrElse(i) { 0 }
            val y = b.getOrElse(i) { 0 }
            if (x != y) return x > y
        }
        return false
    }

    /** What the server offers, or null if no update is published. */
    suspend fun latest(server: String): Release? = withContext(Dispatchers.IO) {
        val conn = URL(server.trimEnd('/') + "/api/v1/app/android").openConnection() as HttpURLConnection
        try {
            conn.connectTimeout = 10_000
            conn.readTimeout = 20_000
            conn.setRequestProperty("Accept", "application/json")
            conn.setRequestProperty("X-Client", "android")
            if (conn.responseCode != 200) throw IOException("The server answered ${conn.responseCode}")
            val o = JSONObject(conn.inputStream.bufferedReader().use { it.readText() })
            val version = o.optStringOrNull("latest_version") ?: return@withContext null
            val url = o.optStringOrNull("download_url") ?: return@withContext null
            Release(version, o.optStringOrNull("notes") ?: "", url, 0, o.optStringOrNull("sha256")?.lowercase(), o.optStringOrNull("min_version"))
        } finally {
            conn.disconnect()
        }
    }

    /** Downloads into the app's cache and checks size and checksum. [onProgress] gets 0–100. */
    suspend fun download(context: Context, release: Release, onProgress: (Int) -> Unit): File = withContext(Dispatchers.IO) {
        val dir = File(context.cacheDir, "updates").apply { mkdirs() }
        dir.listFiles()?.forEach { it.delete() } // only ever keep the one being installed
        val file = File(dir, "pharmacy-pos-${release.version}.apk")

        // HttpURLConnection follows https → https redirects (e.g. GitHub release downloads).
        val conn = URL(release.apkUrl).openConnection() as HttpURLConnection
        try {
            conn.connectTimeout = 15_000
            conn.readTimeout = 30_000
            conn.setRequestProperty("User-Agent", "pharmacy-pos-android")
            if (conn.responseCode != 200) throw IOException("Download failed (${conn.responseCode})")
            val total = conn.contentLengthLong.takeIf { it > 0 } ?: release.size
            val digest = MessageDigest.getInstance("SHA-256")
            var done = 0L
            var lastPercent = -1
            conn.inputStream.use { input ->
                file.outputStream().use { output ->
                    val buf = ByteArray(16 * 1024)
                    while (true) {
                        ensureActive()
                        val n = input.read(buf)
                        if (n < 0) break
                        output.write(buf, 0, n)
                        digest.update(buf, 0, n)
                        done += n
                        if (total > 0) {
                            val percent = (done * 100 / total).toInt()
                            if (percent != lastPercent) {
                                lastPercent = percent
                                withContext(Dispatchers.Main) { onProgress(percent) }
                            }
                        }
                    }
                }
            }
            if (total > 0 && done != total) throw IOException("Download incomplete. Try again.")
            val hex = digest.digest().joinToString("") { "%02x".format(it) }
            if (release.sha256 != null && hex != release.sha256) {
                file.delete()
                throw IOException("The download is damaged (checksum mismatch). Try again.")
            }
            file
        } catch (e: Exception) {
            file.delete()
            throw e
        } finally {
            conn.disconnect()
        }
    }

    /** Opens Android's installer for [apk]. */
    fun install(context: Context, apk: File) {
        val uri = FileProvider.getUriForFile(context, "${context.packageName}.updates", apk)
        val intent = Intent(Intent.ACTION_VIEW)
            .setDataAndType(uri, "application/vnd.android.package-archive")
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK)
        context.startActivity(intent)
    }
}
