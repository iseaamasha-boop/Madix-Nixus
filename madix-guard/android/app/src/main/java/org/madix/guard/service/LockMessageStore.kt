package org.madix.guard.service

import android.content.Context
import org.madix.guard.data.protectedContext

/** The message shown on the lost screen, kept in device-protected storage. */
object LockMessageStore {
    private fun prefs(context: Context) =
        context.protectedContext().getSharedPreferences("guard_lock", Context.MODE_PRIVATE)

    fun set(context: Context, text: String, number: String) {
        prefs(context).edit().putString("text", text).putString("number", number).apply()
    }

    fun text(context: Context): String = prefs(context).getString("text", "") ?: ""
    fun number(context: Context): String = prefs(context).getString("number", "") ?: ""
}
