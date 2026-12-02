package org.madix.guard.sms

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony
import org.madix.guard.data.GuardStore

/** Receives SMS, groups multipart by sender, and hands each message to the command handler. */
class SmsReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return
        val store = GuardStore.get(context)
        if (!store.isPaired) return
        val messages = Telephony.Sms.Intents.getMessagesFromIntent(intent) ?: return
        val bySender = LinkedHashMap<String, StringBuilder>()
        for (m in messages) {
            val from = m.originatingAddress ?: continue
            bySender.getOrPut(from) { StringBuilder() }.append(m.messageBody ?: "")
        }
        val pending = goAsync()
        val handler = SmsHandler(context)
        Thread {
            try {
                for ((from, body) in bySender) {
                    handler.handle(from, body.toString())
                }
            } finally {
                pending.finish()
            }
        }.start()
    }
}
