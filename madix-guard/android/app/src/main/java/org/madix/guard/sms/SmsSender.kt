package org.madix.guard.sms

import android.annotation.SuppressLint
import android.telephony.SmsManager

/** Sends a reply SMS, split into parts when long. Best-effort. */
object SmsSender {
    @SuppressLint("MissingPermission")
    fun send(to: String, text: String): Boolean = runCatching {
        @Suppress("DEPRECATION")
        val manager = SmsManager.getDefault()
        val parts = manager.divideMessage(text)
        if (parts.size > 1) manager.sendMultipartTextMessage(to, null, parts, null, null)
        else manager.sendTextMessage(to, null, text, null, null)
        true
    }.getOrDefault(false)
}
