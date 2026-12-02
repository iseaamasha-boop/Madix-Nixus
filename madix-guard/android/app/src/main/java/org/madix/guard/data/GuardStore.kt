package org.madix.guard.data

import android.content.Context
import android.content.SharedPreferences
import android.util.Base64
import org.madix.guard.core.Json
import java.security.SecureRandom

/**
 * Pairing state, config and counters. Kept in device-protected storage so the service runs and
 * signs requests before the first unlock after boot. The stored secret is the device's own HMAC
 * key (not user data); it never leaves the device except as a signature.
 */
class GuardStore private constructor(private val prefs: SharedPreferences) {

    val isPaired: Boolean get() = deviceId > 0 && secret != null

    var serverUrl: String
        get() = prefs.getString(SERVER, "") ?: ""
        set(v) = prefs.edit().putString(SERVER, v.trimEnd('/')).apply()

    val deviceId: Int get() = prefs.getInt(DEVICE_ID, 0)

    val secret: ByteArray?
        get() = prefs.getString(SECRET, null)?.let {
            runCatching { Base64.decode(it, Base64.NO_WRAP) }.getOrNull()
        }

    fun savePairing(serverUrl: String, deviceId: Int, secretB64: String) {
        prefs.edit()
            .putString(SERVER, serverUrl.trimEnd('/'))
            .putInt(DEVICE_ID, deviceId)
            .putString(SECRET, secretB64)
            .putLong(STREAM, newStream())
            .remove(FCM_TOKEN)
            .apply()
    }

    fun clearPairing() {
        prefs.edit().remove(DEVICE_ID).remove(SECRET).remove(STREAM).remove(CONFIG).apply()
    }

    /** Random positive integer below 2^53, chosen once per pairing (docs/PROTOCOL.md section 3). */
    val stream: Long
        get() {
            var s = prefs.getLong(STREAM, 0)
            if (s <= 0) { s = newStream(); prefs.edit().putLong(STREAM, s).apply() }
            return s
        }

    var configText: String
        get() = prefs.getString(CONFIG, "") ?: ""
        set(v) = prefs.edit().putString(CONFIG, v).apply()

    val config: GuardConfig get() = GuardConfig.from(configText)

    /** Server/device clock offset in seconds, learned from a clock_skew answer. */
    var timeOffset: Long
        get() = prefs.getLong(TIME_OFFSET, 0)
        set(v) = prefs.edit().putLong(TIME_OFFSET, v).apply()

    fun now(): Long = System.currentTimeMillis() / 1000 + timeOffset

    var mode: String
        get() = prefs.getString(MODE, "normal") ?: "normal"
        set(v) = prefs.edit().putString(MODE, v).apply()

    var trackingInterval: Int
        get() = prefs.getInt(TRACKING, 0)
        set(v) = prefs.edit().putInt(TRACKING, v).apply()

    var guardAnchor: String?
        get() = prefs.getString(GUARD_ANCHOR, null)
        set(v) = prefs.edit().putString(GUARD_ANCHOR, v).apply()

    var fcmToken: String?
        get() = prefs.getString(FCM_TOKEN, null)
        set(v) = prefs.edit().putString(FCM_TOKEN, v).apply()

    var lastSims: String
        get() = prefs.getString(LAST_SIMS, "") ?: ""
        set(v) = prefs.edit().putString(LAST_SIMS, v).apply()

    /** Ids of commands already executed, so one is never run twice even if resent. */
    fun wasHandled(id: Long): Boolean = prefs.getStringSet(HANDLED, emptySet())!!.contains(id.toString())

    fun markHandled(id: Long) {
        val set = HashSet(prefs.getStringSet(HANDLED, emptySet())!!)
        set.add(id.toString())
        // keep the most recent 400 ids
        val trimmed = set.map { it.toLong() }.sortedDescending().take(400).map { it.toString() }.toSet()
        prefs.edit().putStringSet(HANDLED, trimmed).apply()
    }

    // SMS daily counter (resets each calendar day in device time).
    fun smsCountToday(): Int {
        val day = (System.currentTimeMillis() / 86_400_000L).toInt()
        return if (prefs.getInt(SMS_DAY, -1) == day) prefs.getInt(SMS_COUNT, 0) else 0
    }

    fun recordSmsSent() {
        val day = (System.currentTimeMillis() / 86_400_000L).toInt()
        val count = if (prefs.getInt(SMS_DAY, -1) == day) prefs.getInt(SMS_COUNT, 0) + 1 else 1
        prefs.edit().putInt(SMS_DAY, day).putInt(SMS_COUNT, count).apply()
    }

    var lastStolenSmsAt: Long
        get() = prefs.getLong(SMS_LOC_AT, 0)
        set(v) = prefs.edit().putLong(SMS_LOC_AT, v).apply()

    fun flag(key: String, value: Boolean) = prefs.edit().putBoolean("flag_$key", value).apply()
    fun flag(key: String): Boolean = prefs.getBoolean("flag_$key", false)

    private fun newStream(): Long = (SecureRandom().nextLong() and 0x1F_FFFF_FFFF_FFFFL).let { if (it < 1) 1 else it }

    companion object {
        private const val SERVER = "server"
        private const val DEVICE_ID = "device_id"
        private const val SECRET = "secret"
        private const val STREAM = "stream"
        private const val CONFIG = "config"
        private const val TIME_OFFSET = "time_offset"
        private const val MODE = "mode"
        private const val TRACKING = "tracking"
        private const val GUARD_ANCHOR = "guard_anchor"
        private const val FCM_TOKEN = "fcm_token"
        private const val LAST_SIMS = "last_sims"
        private const val HANDLED = "handled"
        private const val SMS_DAY = "sms_day"
        private const val SMS_COUNT = "sms_count"
        private const val SMS_LOC_AT = "sms_loc_at"

        @Volatile private var instance: GuardStore? = null

        fun get(context: Context): GuardStore = instance ?: synchronized(this) {
            instance ?: GuardStore(
                context.protectedContext().getSharedPreferences("guard", Context.MODE_PRIVATE)
            ).also { instance = it }
        }

        fun parseLastSims(text: String): Set<String> =
            text.split("|").filter { it.isNotEmpty() }.toSet()
    }
}
