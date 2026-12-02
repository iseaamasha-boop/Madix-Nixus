package org.madix.guard.service

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.Context
import android.os.Build
import org.madix.guard.R

/** The foreground notification. Kept low-key in normal mode; the app relies on policy, not hiding. */
object Notifications {
    const val FOREGROUND_ID = 1001
    private const val CHANNEL = "guard_service"

    fun ensureChannels(context: Context) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val manager = context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        val channel = NotificationChannel(CHANNEL, context.getString(R.string.channel_service), NotificationManager.IMPORTANCE_MIN).apply {
            description = context.getString(R.string.channel_service_desc)
            setShowBadge(false)
            lockscreenVisibility = Notification.VISIBILITY_SECRET
        }
        manager.createNotificationChannel(channel)
    }

    fun foreground(context: Context, mode: String): Notification {
        val text = when (mode) {
            "silent", "lost" -> context.getString(R.string.notif_active)
            "guard" -> context.getString(R.string.notif_guard)
            else -> context.getString(R.string.notif_normal)
        }
        val builder = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O)
            Notification.Builder(context, CHANNEL) else @Suppress("DEPRECATION") Notification.Builder(context)
        return builder
            .setContentTitle(context.getString(R.string.app_name))
            .setContentText(text)
            .setSmallIcon(R.drawable.ic_guard)
            .setOngoing(true)
            .setCategory(Notification.CATEGORY_SERVICE)
            .setVisibility(Notification.VISIBILITY_SECRET)
            .build()
    }
}
