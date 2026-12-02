package org.madix.guard.sms

import android.content.Context
import org.madix.guard.data.protectedContext

/** Stops SMS command processing after 5 wrong codes within an hour (then an alert, per COMMANDS.md). */
object SmsThrottle {
    private const val MAX = 5
    private const val WINDOW = 3600_000L

    private fun prefs(context: Context) =
        context.protectedContext().getSharedPreferences("guard_sms_throttle", Context.MODE_PRIVATE)

    fun blocked(context: Context): Boolean {
        val p = prefs(context)
        val start = p.getLong("start", 0)
        val count = p.getInt("count", 0)
        return System.currentTimeMillis() - start < WINDOW && count >= MAX
    }

    fun record(context: Context) {
        val p = prefs(context)
        val now = System.currentTimeMillis()
        val start = p.getLong("start", 0)
        if (now - start >= WINDOW) p.edit().putLong("start", now).putInt("count", 1).apply()
        else p.edit().putInt("count", p.getInt("count", 0) + 1).apply()
    }

    fun clear(context: Context) = prefs(context).edit().remove("count").remove("start").apply()
}
