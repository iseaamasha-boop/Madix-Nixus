package org.madix.guard.fcm

import android.content.Context
import com.google.firebase.FirebaseApp
import com.google.firebase.FirebaseOptions
import com.google.firebase.messaging.FirebaseMessaging
import org.madix.guard.data.GuardStore

/**
 * Initializes the default Firebase app from the config the server sends (no google-services.json is
 * baked in), so one APK works for any owner's Firebase project. Push is optional; without Firebase
 * configured the app simply polls on its interval. FirebaseMessagingService uses the default app.
 */
object FcmSetup {

    fun initialize(context: Context) {
        val cfg = GuardStore.get(context).config.firebase ?: return
        val projectId = cfg.stringOrNull("project_id") ?: return
        val appId = cfg.stringOrNull("app_id") ?: return
        val apiKey = cfg.stringOrNull("api_key") ?: return
        val senderId = cfg.stringOrNull("sender_id") ?: return
        runCatching {
            if (FirebaseApp.getApps(context).isEmpty()) {
                FirebaseApp.initializeApp(
                    context,
                    FirebaseOptions.Builder()
                        .setProjectId(projectId)
                        .setApplicationId(appId)
                        .setApiKey(apiKey)
                        .setGcmSenderId(senderId)
                        .build()
                )
            }
            FirebaseMessaging.getInstance().token.addOnSuccessListener { token ->
                val store = GuardStore.get(context)
                if (store.fcmToken != token) {
                    store.fcmToken = token
                    org.madix.guard.service.GuardService.sync(context, "fcm_token")
                }
            }
        }
    }
}
