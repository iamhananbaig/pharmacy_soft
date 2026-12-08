package com.pharmacysoft.pos

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import org.json.JSONArray
import org.json.JSONObject
import java.security.KeyStore
import java.util.UUID
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

data class BranchRef(val id: Int, val code: String, val name: String)

/**
 * Who is signed in, where, and on which server — kept across app restarts.
 * The refresh token is encrypted with a key that never leaves the Android Keystore;
 * the 15-minute access token lives in memory only.
 */
class Session(context: Context) {
    private val prefs = context.applicationContext.getSharedPreferences("session", Context.MODE_PRIVATE)

    var server: String
        get() = prefs.getString("server", "") ?: ""
        set(value) = prefs.edit().putString("server", value).apply()

    var email: String
        get() = prefs.getString("email", "") ?: ""
        set(value) = prefs.edit().putString("email", value).apply()

    /** Made up once per install; the server registers the device under it. */
    val deviceId: String
        get() = prefs.getString("device_id", null) ?: UUID.randomUUID().toString().also { prefs.edit().putString("device_id", it).apply() }

    var refreshToken: String?
        get() = prefs.getString("refresh_token", null)?.let { Secrets.decrypt(it) }
        set(value) = prefs.edit().apply { if (value == null) remove("refresh_token") else putString("refresh_token", Secrets.encrypt(value)) }.apply()

    val isSignedIn: Boolean get() = prefs.contains("refresh_token")

    val userId: Int get() = prefs.getInt("user_id", 0)
    val userName: String get() = prefs.getString("user_name", "") ?: ""
    val permissions: Set<String> get() = prefs.getStringSet("permissions", emptySet()) ?: emptySet()
    val isSuperAdmin: Boolean get() = prefs.getBoolean("super_admin", false)

    val branches: List<BranchRef>
        get() = runCatching {
            JSONArray(prefs.getString("branches", "[]")).let { a -> (0 until a.length()).map { a.getJSONObject(it).let { b -> BranchRef(b.getInt("id"), b.optString("code"), b.optString("name")) } } }
        }.getOrDefault(emptyList())

    /** The branch this device works in (X-Branch-Id); 0 = not chosen yet. */
    var branchId: Int
        get() = prefs.getInt("branch_id", 0)
        set(value) = prefs.edit().putInt("branch_id", value).apply()

    /** Set by an admin on the Devices page: this phone only works in that branch. */
    var lockedBranchId: Int
        get() = prefs.getInt("locked_branch_id", 0)
        set(value) = prefs.edit().putInt("locked_branch_id", value).apply()

    val branch: BranchRef? get() = branches.firstOrNull { it.id == branchId }

    /** Last completed sale on this device, for "Reprint last receipt". */
    var lastSaleId: Int
        get() = prefs.getInt("last_sale_id", 0)
        set(value) = prefs.edit().putInt("last_sale_id", value).apply()

    var lastUpdateCheck: Long
        get() = prefs.getLong("last_update_check", 0)
        set(value) = prefs.edit().putLong("last_update_check", value).apply()

    val apiBase: String get() = server.trimEnd('/') + "/api/v1"

    fun can(permission: String) = isSuperAdmin || permission in permissions

    /** From the login / me response's `user`. */
    fun saveUser(user: JSONObject) {
        val perms = user.optJSONArray("permissions")?.let { a -> (0 until a.length()).map { a.getString(it) }.toSet() } ?: emptySet()
        val roles = user.optJSONArray("roles")?.let { a -> (0 until a.length()).map { a.getString(it) } } ?: emptyList()
        val branches = user.optJSONArray("branches") ?: JSONArray()
        prefs.edit()
            .putInt("user_id", user.optInt("id"))
            .putString("user_name", user.optString("name"))
            .putStringSet("permissions", perms)
            .putBoolean("super_admin", "super-admin" in roles)
            .putString("branches", branches.toString())
            .apply()
        if (branchId != 0 && this.branches.none { it.id == branchId }) branchId = 0
    }

    fun signOut() {
        Api.accessToken = null
        prefs.edit().remove("refresh_token").remove("user_id").remove("user_name").remove("permissions")
            .remove("super_admin").remove("branches").remove("last_sale_id").apply()
    }

    companion object {
        /** "pos.example.com" → "https://pos.example.com"; drops a trailing /api/v1 or slash. */
        fun normalizeServer(input: String): String {
            var s = input.trim().trimEnd('/')
            if (s.isEmpty()) return s
            if (!s.startsWith("http://", ignoreCase = true) && !s.startsWith("https://", ignoreCase = true)) s = "https://$s"
            return s.removeSuffix("/api/v1").removeSuffix("/api").trimEnd('/')
        }
    }
}

/** AES-GCM with a key kept in the Android Keystore (can't be copied off the phone). */
private object Secrets {
    private const val ALIAS = "pharmacy-pos-session"

    private fun key(): SecretKey {
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (ks.getKey(ALIAS, null) as? SecretKey)?.let { return it }
        return KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore").apply {
            init(KeyGenParameterSpec.Builder(ALIAS, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .build())
        }.generateKey()
    }

    fun encrypt(plain: String): String {
        val cipher = Cipher.getInstance("AES/GCM/NoPadding").apply { init(Cipher.ENCRYPT_MODE, key()) }
        val out = cipher.iv + cipher.doFinal(plain.toByteArray(Charsets.UTF_8))
        return Base64.encodeToString(out, Base64.NO_WRAP)
    }

    /** null if it can't be read (e.g. the key was wiped) — the user just signs in again. */
    fun decrypt(stored: String): String? = runCatching {
        val bytes = Base64.decode(stored, Base64.NO_WRAP)
        val cipher = Cipher.getInstance("AES/GCM/NoPadding").apply { init(Cipher.DECRYPT_MODE, key(), GCMParameterSpec(128, bytes, 0, 12)) }
        String(cipher.doFinal(bytes, 12, bytes.size - 12), Charsets.UTF_8)
    }.getOrNull()
}
