package com.pharmacysoft.pos

import android.os.Build
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import org.json.JSONObject
import org.json.JSONTokener
import java.io.IOException
import java.net.HttpURLConnection
import java.net.SocketTimeoutException
import java.net.URL
import java.net.URLEncoder
import javax.net.ssl.SSLException

/**
 * [status] is the HTTP status, or 0 when the server could not be reached. [code] is the
 * server's `code` (e.g. `device_blocked`, `upgrade_required`), [body] the whole answer.
 */
class ApiException(val status: Int, message: String, val code: String? = null, val body: JSONObject? = null) : Exception(message)

/**
 * JSON client for /api/v1 (see API.md). Every request carries the Android headers
 * (`X-Client`, `X-Device-Id`, `X-App-Version`…) and the branch. An expired access token
 * is renewed once with the refresh token — one refresh at a time, because the server signs
 * the whole session out if a used refresh token is ever sent again.
 */
class Api(private val session: Session, private val appVersion: String) {

    suspend fun get(path: String, query: Map<String, Any?> = emptyMap()): Any = request("GET", path + queryString(query), null)

    suspend fun post(path: String, body: JSONObject = JSONObject()): Any = request("POST", path, body)

    suspend fun delete(path: String): Any = request("DELETE", path, null)

    suspend fun put(path: String, body: JSONObject): Any = request("PUT", path, body)

    /** POST /auth/login → the response (tokens saved, user saved). */
    suspend fun login(email: String, password: String): JSONObject {
        val res = send("POST", "/auth/login", JSONObject().put("email", email).put("password", password).put("device_name", deviceName()), auth = false) as JSONObject
        saveTokens(res)
        session.saveUser(res.getJSONObject("user"))
        session.lockedBranchId = res.optJSONObject("device")?.optInt("branch_id", 0) ?: 0
        return res
    }

    suspend fun logout() {
        runCatching { request("POST", "/auth/logout", JSONObject()) }
        session.signOut()
    }

    private suspend fun request(method: String, path: String, body: JSONObject?): Any {
        if (accessToken == null) refresh(null)
        return try {
            send(method, path, body, auth = true)
        } catch (e: ApiException) {
            if (e.status != 401) throw e
            refresh(accessToken)
            send(method, path, body, auth = true)
        }
    }

    /** New access token; [stale] is the one that just failed (skip if another call already refreshed). */
    private suspend fun refresh(stale: String?) = refreshLock.withLock {
        if (accessToken != null && accessToken != stale) return@withLock
        val token = session.refreshToken ?: throw ApiException(401, "Signed out. Please sign in again.")
        try {
            saveTokens(send("POST", "/auth/refresh", JSONObject().put("refresh_token", token), auth = false) as JSONObject)
        } catch (e: ApiException) {
            if (e.status == 401) session.signOut()
            throw e
        }
    }

    private fun saveTokens(res: JSONObject) {
        accessToken = res.getString("access_token")
        res.optString("refresh_token").takeIf { it.isNotEmpty() }?.let { session.refreshToken = it }
    }

    private suspend fun send(method: String, path: String, body: JSONObject?, auth: Boolean): Any = withContext(Dispatchers.IO) {
        val conn: HttpURLConnection
        try {
            conn = URL(session.apiBase + path).openConnection() as HttpURLConnection
        } catch (e: Exception) {
            throw ApiException(0, "Invalid server address")
        }
        try {
            conn.requestMethod = method
            conn.connectTimeout = 10_000
            conn.readTimeout = 30_000
            conn.useCaches = false
            conn.setRequestProperty("Accept", "application/json")
            conn.setRequestProperty("X-Client", "android")
            conn.setRequestProperty("X-Device-Id", session.deviceId)
            conn.setRequestProperty("X-App-Version", appVersion)
            conn.setRequestProperty("X-Device-Model", deviceName())
            conn.setRequestProperty("X-Os-Version", Build.VERSION.RELEASE)
            if (session.branchId > 0) conn.setRequestProperty("X-Branch-Id", session.branchId.toString())
            if (auth) accessToken?.let { conn.setRequestProperty("Authorization", "Bearer $it") }
            if (body != null) {
                conn.doOutput = true
                conn.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                conn.outputStream.use { it.write(body.toString().toByteArray(Charsets.UTF_8)) }
            }
            val code = conn.responseCode
            val stream = if (code in 200..299) conn.inputStream else conn.errorStream
            val text = stream?.bufferedReader(Charsets.UTF_8)?.use { it.readText() }.orEmpty()
            if (code !in 200..299) {
                val json = runCatching { JSONObject(text) }.getOrNull()
                throw ApiException(code, errorMessage(code, json), json?.optString("code")?.takeIf { it.isNotEmpty() }, json)
            }
            if (text.isBlank()) JSONObject() else JSONTokener(text).nextValue()
        } catch (e: SSLException) {
            throw ApiException(0, "Secure connection failed: ${e.message}")
        } catch (e: SocketTimeoutException) {
            throw ApiException(0, "The server took too long to answer. Try again.")
        } catch (e: IOException) {
            throw ApiException(0, "Can't reach the server. Check Wi-Fi / mobile data.")
        } finally {
            conn.disconnect()
        }
    }

    private fun errorMessage(code: Int, json: JSONObject?): String {
        // Validation errors: the first field message is the most specific.
        json?.optJSONObject("errors")?.let { errors ->
            val keys = errors.keys()
            if (keys.hasNext()) errors.optJSONArray(keys.next())?.optString(0)?.takeIf { it.isNotBlank() }?.let { return it }
        }
        json?.optString("message")?.takeIf { it.isNotBlank() && it != "Unauthenticated." }?.let { return it }
        return when (code) {
            401 -> "Signed out. Please sign in again."
            403 -> "You don't have permission for this."
            404 -> "Not found."
            426 -> "This app is too old. Update it."
            429 -> "Too many attempts. Wait a minute and try again."
            in 500..599 -> "Server error ($code). Try again."
            else -> "Request failed ($code)"
        }
    }

    companion object {
        /** In memory only; renewed from the refresh token after a restart. */
        @Volatile var accessToken: String? = null
        private val refreshLock = Mutex()

        fun deviceName(): String {
            val maker = Build.MANUFACTURER.replaceFirstChar { it.uppercase() }
            return if (Build.MODEL.startsWith(Build.MANUFACTURER, ignoreCase = true)) Build.MODEL else "$maker ${Build.MODEL}"
        }

        fun queryString(query: Map<String, Any?>): String {
            val parts = query.filterValues { it != null && it.toString().isNotEmpty() }
                .map { (k, v) -> "${URLEncoder.encode(k, "UTF-8")}=${URLEncoder.encode(v.toString(), "UTF-8")}" }
            return if (parts.isEmpty()) "" else "?" + parts.joinToString("&")
        }
    }
}
