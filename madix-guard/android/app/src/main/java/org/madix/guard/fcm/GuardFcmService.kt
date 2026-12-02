package org.madix.guard.fcm

import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage
import org.madix.guard.data.GuardStore
import org.madix.guard.service.GuardService

/** Wakes the phone for an immediate sync when the server queues a command (docs/PROTOCOL.md section 7). */
class GuardFcmService : FirebaseMessagingService() {

    override fun onNewToken(token: String) {
        val store = GuardStore.get(this)
        if (store.fcmToken != token) {
            store.fcmToken = token
            GuardService.sync(this, "fcm_token")
        }
    }

    override fun onMessageReceived(message: RemoteMessage) {
        if (!GuardStore.get(this).isPaired) return
        if (message.data["t"] == "sync") {
            GuardService.sync(this, "push")
        }
    }
}
